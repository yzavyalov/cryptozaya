<?php

namespace App\Services\Security;

use App\Models\User;
use App\Models\UserSecurityAnswer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Illuminate\Support\Facades\Cache;

class SecurityQuestionService
{
    /**
     * Получение всех контрольных вопросов.
     */
    public function questions(): array
    {
        return config('security_questions.questions', []);
    }

    /**
     * Получение вопроса по ID.
     */
    public function question(int $questionId): ?string
    {
        return $this->questions()[$questionId] ?? null;
    }

    /**
     * Проверка завершения первоначальной настройки.
     */
    public function isConfigured(User $user): bool
    {
        $questionIds = array_keys($this->questions());

        if (count($questionIds) !== 5) {
            return false;
        }

        return $user->securityAnswers()
                ->whereIn('question_id', $questionIds)
                ->count() === count($questionIds);
    }

    /**
     * Нормализация ответа перед хешированием.
     */
    private function normalize(string $answer): string
    {
        $answer = preg_replace(
            '/\s+/u',
            ' ',
            $answer
        ) ?? '';

        return mb_strtolower(
            trim($answer),
            'UTF-8'
        );
    }

    /**
     * Первоначальное сохранение пяти ответов.
     *
     * Повторная настройка через этот метод запрещена.
     * Вызывать только после проверки email-кода.
     */
    public function setup(User $user, array $answers): void
    {
        $questions = $this->questions();

        if (count($questions) !== 5) {
            throw new RuntimeException(
                'Invalid security questions configuration.'
            );
        }

        if (count($answers) !== count($questions)) {
            throw ValidationException::withMessages([
                'answers' => 'Please answer all five questions.',
            ]);
        }

        $prepared = [];

        foreach ($questions as $questionId => $question) {

            $answer = $answers[$questionId] ?? null;

            if (!is_string($answer)) {
                throw ValidationException::withMessages([
                    "answers.{$questionId}" => 'Answer is required.',
                ]);
            }

            if (mb_strlen($answer, 'UTF-8') > 200) {
                throw ValidationException::withMessages([
                    "answers.{$questionId}" => 'Answer is too long.',
                ]);
            }

            $normalized = $this->normalize($answer);

            if ($normalized === '') {
                throw ValidationException::withMessages([
                    "answers.{$questionId}" => 'Answer is required.',
                ]);
            }

            $prepared[$questionId] = Hash::driver('argon2id')
                ->make($normalized);
        }

        DB::transaction(function () use ($user, $prepared) {

            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedUser->securityAnswers()->exists()) {
                throw ValidationException::withMessages([
                    'answers' => 'Security answers are already configured.',
                ]);
            }

            foreach ($prepared as $questionId => $hash) {

                UserSecurityAnswer::create([
                    'user_id' => $lockedUser->id,
                    'question_id' => $questionId,
                    'answer_hash' => $hash,
                ]);
            }
        });
    }

    /**
     * Выбор случайного контрольного вопроса.
     */
    public function randomQuestionId(User $user): int
    {
        if (!$this->isConfigured($user)) {
            throw new RuntimeException(
                'Security questions are not configured.'
            );
        }

        return DB::transaction(function () use ($user) {
            $row = DB::table('users')->where('id',$user->id)->lockForUpdate()->first();
            $ids = array_keys($this->questions());
            if ($row->security_question_id && in_array((int)$row->security_question_id,$ids,true)) return (int)$row->security_question_id;
            $id = (int)$ids[random_int(0,count($ids)-1)];
            DB::table('users')->where('id',$user->id)->update(['security_question_id'=>$id]);
            return $id;
        });
    }
    private function attemptState(User $user): object {
        return DB::table('users')->where('id',$user->id)->first(['security_failures','security_locked_until','security_question_id']);
    }
    public function isLocked(User $user): bool { return $this->retryAfter($user)>0; }
    public function retryAfter(User $user): int { return max(0,(int)$this->attemptState($user)->security_locked_until-time()); }
    public function remainingAttempts(User $user): int {
        $row=$this->attemptState($user); $max=(int)config('security_questions.max_attempts',5);
        if ((int)$row->security_locked_until>time()) return 0;
        return max(0,$max-((int)$row->security_locked_until ? 0 : (int)$row->security_failures));
    }
    public function verify(User $user,int $questionId,string $answer): bool {
        return DB::transaction(function () use ($user,$questionId,$answer) {
            $query=DB::table('users')->where('id',$user->id);
            $row=(clone $query)->lockForUpdate()->first();
            if ((int)$row->security_locked_until>time() || (int)$row->security_question_id!==$questionId) return false;
            $failures=(int)$row->security_locked_until ? 0 : (int)$row->security_failures;
            $normalized=mb_strlen($answer,'UTF-8')<=200 ? $this->normalize($answer) : '';
            $record=$user->securityAnswers()->where('question_id',$questionId)->first();
            $valid=(int)$row->security_question_id===$questionId && $normalized!=='' && $this->question($questionId)!==null && $record && Hash::driver('argon2id')->check($normalized,$record->answer_hash);
            if ($valid) {
                $query->update(['security_failures'=>0,'security_locked_until'=>0,'security_question_id'=>null]);
                return true;
            }
            $failures++;
            $query->update(['security_failures'=>$failures,'security_locked_until'=>$failures >= (int)config('security_questions.max_attempts',5) ? time()+(int)config('security_questions.lockout_seconds',1800) : 0]);
            return false;
        });
    }
}
