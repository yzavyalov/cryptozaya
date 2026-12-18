<?php

namespace App\Livewire;

use App\Services\Security\SecurityQuestionService;
use App\Services\TwoFactorService;
use Livewire\Component;

class Enterform extends Component
{
    public string $email = '';

    public string $code = '';

    public string $answer = '';

    public array $answers = [];

    public function sendCode(): void
    {
        $this->resetErrorBag();

        $this->validate([
            'email' => [
                'required',
                'email',
                'max:255',
            ],
        ]);

        app(TwoFactorService::class)
            ->enter($this->email);

        $this->reset('code', 'answer', 'answers');
    }

    public function resendCode(): void
    {
        $this->sendCode();
    }

    public function verifyCode()
    {
        $this->resetErrorBag();

        $this->validate([
            'code' => [
                'required',
                'string',
                'size:6',
                'regex:/^[a-zA-Z0-9]{6}$/',
            ],
        ]);

        $code = $this->code;

        $this->reset('code');

        $valid = app(TwoFactorService::class)
            ->verifyCode($code);

        if (!$valid) {
            $this->addError(
                'code',
                'Invalid or expired code. Please check your code or try again later.'
            );
        }
    }

    public function setupSecurity()
    {
        $this->resetErrorBag();

        $answers = $this->answers;

        $this->reset('answers');

        $valid = app(TwoFactorService::class)
            ->setupAnswers($answers);

        if (!$valid) {
            $this->addError(
                'security',
                'Your authentication request has expired.'
            );

            return;
        }

        return $this->redirectRoute('cabinet');
    }

    public function verifySecurity()
    {
        $this->resetErrorBag();

        $service = app(TwoFactorService::class);

        $state = $service->formState();

        if ($state['stage'] !== 'question') {
            $this->reset('answer');

            $this->addError(
                'security',
                'Your authentication request has expired. Please sign in again.'
            );

            return;
        }

        $attempts = $service->securityAttemptState();

        if ($attempts['locked']) {
            $this->reset('answer');

            $this->addError(
                'answer',
                'Too many incorrect answers. Your account is temporarily locked.'
            );

            return;
        }

        $this->validate([
            'answer' => [
                'required',
                'string',
                'max:200',
            ],
        ]);

        $answer = $this->answer;

        $this->reset('answer');

        $valid = $service->verifyAnswer($answer);

        if ($valid) {
            return $this->redirectRoute('cabinet');
        }

        $state = $service->formState();

        $attempts = $service->securityAttemptState();

        if ($state['stage'] !== 'question') {
            $this->addError(
                'security',
                'Your authentication request has expired. Please sign in again.'
            );

            return;
        }

        if ($attempts['locked']) {
            $this->addError(
                'answer',
                'Too many incorrect answers. Your account is temporarily locked.'
            );

            return;
        }

        $this->addError(
            'answer',
            'Incorrect answer. Please try again using the original language.'
        );
    }

    public function cancelAuthentication(): void
    {
        app(TwoFactorService::class)->cancel();

        $this->reset(
            'email',
            'code',
            'answer',
            'answers'
        );

        $this->resetErrorBag();
    }

    public function render()
    {
        $service = app(TwoFactorService::class);

        $state = $service->formState();

        $attempts = $service->securityAttemptState();

        return view('livewire.enterform', [
            'stage' => $state['stage'],

            'expiresAt' => $state['expires_at'],

            'question' => $state['question'],

            'questions' => app(
                SecurityQuestionService::class
            )->questions(),

            'maxAttempts' => $attempts['max_attempts'],

            'remainingAttempts' => $attempts['remaining_attempts'],

            'securityLocked' => $attempts['locked'],

            'securityRetryAfter' => $attempts['retry_after'],
        ]);
    }
}
