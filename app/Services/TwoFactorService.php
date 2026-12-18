<?php

namespace App\Services;

use App\Mail\VerificationCodeEmail;
use App\Models\User;
use App\Services\Security\SecurityQuestionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class TwoFactorService
{
    private const CODE_TTL = 600;

    private const MAX_CODE_ATTEMPTS = 5;

    public function __construct(
        private UserService $userService,
        private SecurityQuestionService $securityQuestions
    ) {
    }

    private function stateKey(): string
    {
        return 'auth:state:' . hash(
                'sha256',
                session()->getId()
            );
    }

    private function lockKey(): string
    {
        return $this->stateKey() . ':lock';
    }

    private function codeAttemptsKey(int $userId): string
    {
        return 'auth:code-attempts:' . $userId;
    }

    private function codeHash(
        string $code,
        string $nonce
    ): string {
        return hash_hmac(
            'sha256',
            $nonce . ':' . $code,
            config('app.key')
        );
    }

    public static function codeGenerate($length = 6): string
    {
        $characters =
            '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $characters[
            random_int(0, strlen($characters) - 1)
            ];
        }

        return $code;
    }

    /**
     * Получение текущего серверного состояния.
     */
    private function state(): ?array
    {
        $state = Cache::get($this->stateKey());

        if (!is_array($state)) {
            return null;
        }

        if (($state['expires_at'] ?? 0) <= time()) {
            Cache::forget($this->stateKey());

            return null;
        }

        return $state;
    }


    public function securityAttemptState(): array
    {
        $result = [
            'max_attempts' => (int) config(
                'security_questions.max_attempts',
                5
            ),
            'remaining_attempts' => null,
            'locked' => false,
            'retry_after' => 0,
        ];

        $state = $this->state();

        if (
            !$state
            || $state['stage'] !== 'question'
            || Auth::check()
        ) {
            return $result;
        }

        $user = User::find($state['user_id']);

        if (!$user || $user->email !== $state['email']) {
            return $result;
        }

        $locked = $this->securityQuestions->isLocked($user);

        $result['locked'] = $locked;

        $result['remaining_attempts'] = $locked
            ? 0
            : $this->securityQuestions->remainingAttempts($user);

        $result['retry_after'] = $locked
            ? $this->securityQuestions->retryAfter($user)
            : 0;

        return $result;
    }


    /**
     * Данные, которые разрешено передавать в интерфейс.
     */
    public function formState(): array
    {
        $state = $this->state();

        return [
            'stage' => $state['stage'] ?? 'email',

            'expires_at' => $state['expires_at'] ?? null,

            'question' => isset($state['question_id'])
                ? $this->securityQuestions->question(
                    $state['question_id']
                )
                : null,
        ];
    }

    /**
     * Отправка кода на email.
     */
    public function enter(string $email): array
    {
        return Cache::lock($this->lockKey(), 30)
            ->block(5, function () use ($email) {

                if (Auth::check()) {
                    throw ValidationException::withMessages([
                        'email' => 'You are already signed in.',
                    ]);
                }

                $email = trim($email);

                $currentState = $this->state();

                if ($currentState !== null) {
                    throw ValidationException::withMessages([
                        'email' => 'An authentication request is already active.',
                    ]);
                }

                $emailKey = 'auth:send:email:' . hash(
                        'sha256',
                        mb_strtolower($email)
                    );

                $ipKey = 'auth:send:ip:' . hash(
                        'sha256',
                        request()->ip() ?? 'unknown'
                    );

                if (
                    RateLimiter::tooManyAttempts($emailKey, 3)
                    || RateLimiter::tooManyAttempts($ipKey, 20)
                ) {
                    throw ValidationException::withMessages([
                        'email' => 'Too many requests. Please try again later.',
                    ]);
                }

                RateLimiter::hit($emailKey, 600);
                RateLimiter::hit($ipKey, 600);

                $user = $this->userService->findUser($email);

                $code = self::codeGenerate();

                $nonce = bin2hex(random_bytes(32));

                $expiresAt = time() + self::CODE_TTL;

                $state = [
                    'stage' => 'code',

                    'user_id' => $user?->id,

                    'email' => $email,

                    'nonce' => $nonce,

                    'code_hash' => $this->codeHash(
                        $code,
                        $nonce
                    ),

                    'expires_at' => $expiresAt,
                ];

                Cache::put(
                    $this->stateKey(),
                    $state,
                    self::CODE_TTL
                );

                try {
                    if ($user) {
                        Mail::to($user->email)->queue(
                            new VerificationCodeEmail(
                                $user,
                                $code
                            )
                        );
                    }
                } catch (\Throwable $e) {
                    Cache::forget($this->stateKey());

                    throw $e;
                }

                return [
                    'expires_at' => $expiresAt,
                ];
            });
    }

    /**
     * Проверка кода без авторизации пользователя.
     */
    public function verifyCode(string $inputCode): bool
    {
        return Cache::lock($this->lockKey(), 30)
            ->block(5, function () use ($inputCode) {

                $state = $this->state();

                if (
                    !$state
                    || $state['stage'] !== 'code'
                    || empty($state['user_id'])
                    || Auth::check()
                ) {
                    return false;
                }

                $user = User::find($state['user_id']);

                if (
                    !$user
                    || strcasecmp(
                        $user->email,
                        $state['email']
                    ) !== 0
                ) {
                    Cache::forget($this->stateKey());

                    return false;
                }

                return Cache::lock(
                    'auth:code-user-lock:' . $user->id,
                    30
                )->block(5, function () use (
                    $user,
                    $state,
                    $inputCode
                ) {

                    $attemptsKey = $this->codeAttemptsKey(
                        $user->id
                    );

                    if (RateLimiter::tooManyAttempts(
                        $attemptsKey,
                        self::MAX_CODE_ATTEMPTS
                    )) {
                        return false;
                    }

                    RateLimiter::hit(
                        $attemptsKey,
                        self::CODE_TTL
                    );

                    $valid = hash_equals(
                        $state['code_hash'],
                        $this->codeHash(
                            $inputCode,
                            $state['nonce']
                        )
                    );

                    if (!$valid) {
                        return false;
                    }

                    RateLimiter::clear($attemptsKey);

                    $ttl = (int) config(
                        'security_questions.challenge_ttl',
                        300
                    );

                    $configured =
                        $this->securityQuestions
                            ->isConfigured($user);

                    $newState = [
                        'stage' => $configured
                            ? 'question'
                            : 'setup',

                        'user_id' => $user->id,

                        'email' => $user->email,

                        'expires_at' => time() + $ttl,
                    ];

                    if ($configured) {
                        $newState['question_id'] =
                            $this->securityQuestions
                                ->randomQuestionId($user);
                    }

                    Cache::put(
                        $this->stateKey(),
                        $newState,
                        $ttl
                    );

                    return true;
                });
            });
    }

    /**
     * Первоначальное сохранение ответов.
     */
    public function setupAnswers(array $answers): bool
    {
        return Cache::lock($this->lockKey(), 60)
            ->block(5, function () use ($answers) {

                $state = $this->state();

                if (
                    !$state
                    || $state['stage'] !== 'setup'
                    || Auth::check()
                ) {
                    return false;
                }

                $user = User::find($state['user_id']);

                if (
                    !$user
                    || $user->email !== $state['email']
                ) {
                    return false;
                }

                $this->securityQuestions->setup(
                    $user,
                    $answers
                );

                if (($state['expires_at'] ?? 0) <= time()) return false;
                $this->completeLogin($user);

                return true;
            });
    }

    /**
     * Проверка случайного контрольного вопроса.
     */
    public function verifyAnswer(string $answer): bool
    {
        return Cache::lock($this->lockKey(), 30)
            ->block(5, function () use ($answer) {

                $state = $this->state();

                if (
                    !$state
                    || $state['stage'] !== 'question'
                    || empty($state['question_id'])
                    || Auth::check()
                ) {
                    return false;
                }

                $user = User::find($state['user_id']);

                if (
                    !$user
                    || $user->email !== $state['email']
                ) {
                    return false;
                }

                $current = $this->securityQuestions->randomQuestionId($user);
                if ($current !== (int)$state['question_id']) {
                    $state['question_id'] = $current;
                    Cache::put($this->stateKey(),$state,max(1,$state['expires_at']-time()));
                    return false; // The displayed question was stale, do not charge an attempt.
                }

                $valid = $this->securityQuestions->verify(
                    $user,
                    (int) $state['question_id'],
                    $answer
                );

                if (!$valid) {
                    $state['question_id']=$this->securityQuestions->randomQuestionId($user);
                    Cache::put($this->stateKey(),$state,max(1,$state['expires_at']-time()));
                    return false;
                }

                if (($state['expires_at'] ?? 0) <= time()) return false;
                $this->completeLogin($user);

                return true;
            });
    }

    /**
     * Завершение полной авторизации.
     */
    private function completeLogin(User $user): void
    {
        Cache::forget($this->stateKey());

        Auth::login($user, false);

        session()->regenerate();

        session()->put(
            'security_verified_user_id',
            $user->id
        );
    }

    /**
     * Отмена незавершённой авторизации.
     */
    public function cancel(): void
    {
        Cache::lock($this->lockKey(), 30)
            ->block(5, function () {
                Cache::forget($this->stateKey());
            });
    }
}
