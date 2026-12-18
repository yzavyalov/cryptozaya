<div class="card-body p-4">

    {{-- Logo --}}
    <div class="mb-4">
        <img
            src="{{ asset('images/zaya_logo2.png') }}"
            alt="CryptoZaya"
            style="width: 150px; height: auto;"
        >
    </div>

    {{-- Email --}}
    @if ($stage === 'email')

        <h4 class="text-center mb-4">
            Sign In
        </h4>

        <form wire:submit="sendCode">

            <div class="mb-3">

                <label for="email" class="form-label">
                    Email address
                </label>

                <input
                    type="email"
                    id="email"
                    class="form-control"
                    wire:model="email"
                    autocomplete="email"
                    required
                >

                <div class="form-text">
                    We'll send a verification code to your email.
                </div>

            </div>

            <div class="d-grid">

                <button
                    type="submit"
                    class="btn btn-primary"
                    wire:loading.attr="disabled"
                >
                    Send Code
                </button>

            </div>

        </form>

        {{-- Email verification code --}}
    @elseif ($stage === 'code')

        <h4 class="text-center mb-3">
            Enter Code
        </h4>

        <p class="text-muted text-center">
            If your email is registered, you will receive
            a verification code.
        </p>

        <form wire:submit="verifyCode">

            <div class="mb-3">

                <label for="code" class="form-label">
                    Verification code
                </label>

                <input
                    type="text"
                    id="code"
                    class="form-control"
                    wire:model="code"
                    autocomplete="one-time-code"
                    maxlength="6"
                    autocapitalize="off"
                    spellcheck="false"
                    required
                >

            </div>

            <div class="d-grid">

                <button
                    type="submit"
                    class="btn btn-primary"
                    wire:loading.attr="disabled"
                >
                    Verify Code
                </button>

            </div>

        </form>

        {{-- Initial security questions setup --}}
    @elseif ($stage === 'setup')

        <h4 class="text-center mb-3">
            Security Setup
        </h4>

        <p class="text-muted text-center">
            Please answer all five security questions
            to protect your account and transactions.
        </p>

        <form
            wire:submit="setupSecurity"
            autocomplete="off"
        >

            @foreach ($questions as $id => $text)

                <div
                    class="mb-3"
                    wire:key="security-setup-{{ $id }}"
                >

                    <label
                        for="answer-{{ $id }}"
                        class="form-label fw-medium"
                    >
                        {{ $id }}. {{ $text }}
                    </label>

                    <div
                        class="input-group"
                        x-data="{ showAnswer: false }"
                    >

                        <input
                            type="password"
                            x-bind:type="showAnswer ? 'text' : 'password'"
                            id="answer-{{ $id }}"
                            class="form-control"
                            wire:model="answers.{{ $id }}"
                            maxlength="200"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            placeholder="Your answer"
                            required
                        >

                        <button
                            type="button"
                            class="btn btn-outline-secondary"
                            x-on:click="showAnswer = !showAnswer"
                            x-bind:aria-label="showAnswer ? 'Hide answer' : 'Show answer'"
                            x-bind:title="showAnswer ? 'Hide answer' : 'Show answer'"
                            x-bind:aria-pressed="showAnswer"
                        >

                            {{-- Show answer icon --}}
                            <svg
                                x-show="!showAnswer"
                                xmlns="http://www.w3.org/2000/svg"
                                width="20"
                                height="20"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>

                            {{-- Hide answer icon --}}
                            <svg
                                x-show="showAnswer"
                                style="display: none;"
                                xmlns="http://www.w3.org/2000/svg"
                                width="20"
                                height="20"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="m3 3 18 18"/>
                                <path d="M10.6 10.7a2 2 0 0 0 2.7 2.7"/>
                                <path d="M9.9 5.2A10.9 10.9 0 0 1 12 5c6.4 0 10 7 10 7a13.6 13.6 0 0 1-2.2 3.1"/>
                                <path d="M6.6 6.6C3.6 8.5 2 12 2 12s3.6 7 10 7a10.2 10.2 0 0 0 5.4-1.6"/>
                            </svg>

                        </button>

                    </div>

                    @error('answers.' . $id)
                    <div class="text-danger small mt-1">
                        {{ $message }}
                    </div>
                    @enderror

                </div>

            @endforeach

            <div class="alert alert-light border small mb-3">

                <div class="fw-semibold mb-2">
                    Important
                </div>

                <div class="mb-1">
                    Please remember the language you use
                    for your security answers.
                </div>

                <div class="mb-1">
                    Answers written in different languages
                    or alphabets are not interchangeable.
                </div>

                <div>
                    Answers are case-insensitive.
                    Use the eye icon to check your answers
                    before saving.
                </div>

            </div>

            <div class="d-grid">

                <button
                    type="submit"
                    class="btn btn-primary"
                    wire:loading.attr="disabled"
                >
                    Save and Continue
                </button>

            </div>

            <div class="form-text text-center mt-3">
                Your answers are securely hashed.
            </div>

        </form>

        {{-- Security question verification --}}
    @elseif ($stage === 'question')

        <h4 class="text-center mb-3">
            Security Verification
        </h4>

        <p class="text-muted text-center">
            Answer your security question to continue.
        </p>

        <form
            wire:submit="verifySecurity"
            autocomplete="off"
        >

            <div class="mb-3">

                <label
                    for="security-answer"
                    class="form-label fw-semibold"
                >
                    {{ $question }}
                </label>

                <div
                    class="input-group"
                    x-data="{ showAnswer: false }"
                >

                    <input
                        type="password"
                        x-bind:type="showAnswer ? 'text' : 'password'"
                        id="security-answer"
                        class="form-control"
                        wire:model="answer"
                        maxlength="200"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        placeholder="Your answer"
                        @disabled($securityLocked)
                        required
                    >

                    <button
                        type="button"
                        class="btn btn-outline-secondary"
                        x-on:click="showAnswer = !showAnswer"
                        x-bind:aria-label="showAnswer ? 'Hide answer' : 'Show answer'"
                        x-bind:title="showAnswer ? 'Hide answer' : 'Show answer'"
                        x-bind:aria-pressed="showAnswer"
                        @disabled($securityLocked)
                    >

                        {{-- Show answer icon --}}
                        <svg
                            x-show="!showAnswer"
                            xmlns="http://www.w3.org/2000/svg"
                            width="20"
                            height="20"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.7"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>

                        {{-- Hide answer icon --}}
                        <svg
                            x-show="showAnswer"
                            style="display: none;"
                            xmlns="http://www.w3.org/2000/svg"
                            width="20"
                            height="20"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.7"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="m3 3 18 18"/>
                            <path d="M10.6 10.7a2 2 0 0 0 2.7 2.7"/>
                            <path d="M9.9 5.2A10.9 10.9 0 0 1 12 5c6.4 0 10 7 10 7a13.6 13.6 0 0 1-2.2 3.1"/>
                            <path d="M6.6 6.6C3.6 8.5 2 12 2 12s3.6 7 10 7a10.2 10.2 0 0 0 5.4-1.6"/>
                        </svg>

                    </button>

                </div>

                @unless($securityLocked)

                    <div class="form-text">
                        Use the same language as when you saved
                        your security answers.
                        Answers are case-insensitive.
                    </div>

                @endunless

            </div>

            {{-- Remaining security attempts --}}
            @if ($remainingAttempts !== null)

                <div class="mb-3">

                    <div
                        class="d-flex align-items-center
                               justify-content-between gap-2"
                    >

                        <span
                            class="small fw-semibold
                                {{ $remainingAttempts <= 2
                                    ? 'text-danger'
                                    : 'text-secondary' }}"
                        >
                            Attempts remaining:
                            {{ $remainingAttempts }} of {{ $maxAttempts }}
                        </span>

                        <div
                            class="d-flex align-items-center gap-1"
                            aria-hidden="true"
                        >

                            @for ($i = 0; $i < $maxAttempts; $i++)

                                <span
                                    style="
                                        display: inline-block;
                                        width: 10px;
                                        height: 10px;
                                        border-radius: 50%;
                                        background-color:
                                            {{ $i < $remainingAttempts
                                                ? ($remainingAttempts <= 2
                                                    ? '#dc3545'
                                                    : '#006bff')
                                                : '#e0e5ec' }};
                                    "
                                ></span>

                            @endfor

                        </div>

                    </div>

                    {{-- Last attempt warning --}}
                    @if ($remainingAttempts === 1 && !$securityLocked)

                        <div class="alert alert-warning small mt-3 mb-0">

                            <div class="fw-semibold mb-1">
                                Last attempt
                            </div>

                            One more incorrect answer will
                            temporarily lock security verification.

                            Please check your answer and
                            keyboard language carefully.

                        </div>

                    @endif

                </div>

            @endif

            {{-- Security lockout --}}
            @if ($securityLocked)

                <div
                    class="alert alert-danger small mb-3"
                    role="alert"
                >

                    <div class="d-flex align-items-center gap-2 mb-2">

                        <svg
                            xmlns="http://www.w3.org/2000/svg"
                            width="22"
                            height="22"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.7"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <rect
                                x="3"
                                y="11"
                                width="18"
                                height="11"
                                rx="2"
                            />
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                            <path d="M12 15v3"/>
                        </svg>

                        <span class="fw-semibold">
                            Account temporarily locked
                        </span>

                    </div>

                    <div>
                        Too many incorrect answers.
                        Security verification is temporarily unavailable.
                    </div>

                    {{-- Lockout countdown --}}
                    <div
                        wire:key="security-lockout-{{ $securityRetryAfter }}"
                        x-data="{
                            unlockAt: Date.now() + {{ (int) $securityRetryAfter }} * 1000,
                            remaining: {{ (int) $securityRetryAfter }},
                            interval: null,

                            init() {
                                this.tick();

                                if (this.remaining > 0) {
                                    this.interval = setInterval(
                                        () => this.tick(),
                                        1000
                                    );
                                }
                            },

                            tick() {
                                this.remaining = Math.max(
                                    0,
                                    Math.ceil(
                                        (this.unlockAt - Date.now()) / 1000
                                    )
                                );

                                if (this.remaining === 0) {
                                    clearInterval(this.interval);
                                }
                            },

                            destroy() {
                                clearInterval(this.interval);
                            },

                            get formatted() {
                                const minutes = Math.floor(
                                    this.remaining / 60
                                );

                                const seconds = this.remaining % 60;

                                return String(minutes).padStart(2, '0')
                                    + ':'
                                    + String(seconds).padStart(2, '0');
                            }
                        }"
                        class="text-center mt-3"
                    >

                        <div x-show="remaining > 0">

                            <div class="small">
                                Try again in
                            </div>

                            <div
                                class="fs-3 fw-bold"
                                style="font-variant-numeric: tabular-nums;"
                                x-text="formatted"
                            ></div>

                        </div>

                        <div
                            x-show="remaining === 0"
                            style="display: none;"
                        >
                            The displayed lockout period has ended.
                            Please start the sign-in process again.
                        </div>

                    </div>

                </div>

            @endif

            {{-- Verify security answer --}}
            <div class="d-grid">

                <button
                    type="submit"
                    class="btn btn-primary"
                    wire:loading.attr="disabled"
                    @disabled($securityLocked)
                >

                    @if ($securityLocked)
                        Temporarily Locked
                    @else
                        Verify and Sign In
                    @endif

                </button>

            </div>

        </form>

    @endif

    {{-- Validation errors --}}
    @if ($errors->any())

        <div
            class="alert alert-danger mt-3 mb-0 small"
            role="alert"
        >

            @foreach ($errors->getMessages() as $field => $messages)

                @if (
                    !($stage === 'question'
                        && $securityLocked
                        && $field === 'answer')
                    && !($stage === 'setup'
                        && str_starts_with($field, 'answers.'))
                )

                    @foreach ($messages as $error)

                        <div>
                            {{ $error }}
                        </div>

                    @endforeach

                @endif

            @endforeach

        </div>

    @endif

    {{-- Authentication countdown --}}
    @if ($stage !== 'email' && $expiresAt && !$securityLocked)

        <div
            wire:key="auth-timer-{{ $expiresAt }}"
            x-data="{
                expiresAt: {{ (int) $expiresAt }},
                remaining: 0,
                interval: null,

                init() {
                    this.tick();

                    if (this.remaining > 0) {
                        this.interval = setInterval(
                            () => this.tick(),
                            1000
                        );
                    }
                },

                tick() {
                    this.remaining = Math.max(
                        0,
                        this.expiresAt -
                        Math.floor(Date.now() / 1000)
                    );

                    if (this.remaining === 0) {
                        clearInterval(this.interval);
                    }
                },

                destroy() {
                    clearInterval(this.interval);
                },

                get formatted() {
                    const minutes = Math.floor(
                        this.remaining / 60
                    );

                    const seconds = this.remaining % 60;

                    return String(minutes).padStart(2, '0')
                        + ':'
                        + String(seconds).padStart(2, '0');
                }
            }"
            class="text-center text-muted small mt-3"
        >

            <div x-show="remaining > 0">

                Request expires in

                <span
                    class="fw-semibold"
                    x-text="formatted"
                ></span>

            </div>

            <div
                x-show="remaining === 0"
                style="display: none;"
                class="text-danger"
            >
                Request expired. Please start again.
            </div>

        </div>

    @endif

    {{-- Cancel authentication --}}
    @if ($stage !== 'email')

        <div class="text-center mt-3">

            <button
                type="button"
                class="btn btn-link text-decoration-none"
                wire:click="cancelAuthentication"
                wire:loading.attr="disabled"
            >
                Cancel and start again
            </button>

        </div>

    @endif

</div>
