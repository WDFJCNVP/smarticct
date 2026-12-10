<?php

namespace App\Livewire;

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use App\Mail\PasswordResetOtpMail;
use Flux\Flux;

new class extends Component
{
    // Step tracking. #[Locked] stops the browser from flipping these to skip a step.
    #[Locked]
    public bool $otpSent = false;

    #[Locked]
    public bool $otpVerified = false;

    // Form Fields
    public string $email = '';
    public string $otp = '';
    public string $password = '';
    public string $password_confirmation = '';

    private function throttleKey(): string
    {
        return 'password-otp|' . request()->ip();
    }

    private function issueOtp(string $email): void
    {
        $code = random_int(100000, 999999);

        session()->put('password_reset_otp', [
            'code'       => $code,
            'email'      => $email,
            'expires_at' => now()->addMinutes(10),
            'verified'   => false,
            'attempts'   => 0,
        ]);

        Mail::to($email)->send(new PasswordResetOtpMail($code));
    }

    public function sendOtp()
    {
        $this->email = trim($this->email);

        $this->validate(
            [
                // Only accounts that can actually log in (a password is set).
                // No-account operators can never be activated through this page.
                'email' => ['required', 'email', Rule::exists('users', 'email_address')->whereNotNull('password')],
            ],
            [
                'email.required' => 'Please enter your email address.',
                'email.email'    => 'Please enter a valid email address.',
                'email.exists'   => 'We couldn\'t find an account with that email address.',
            ]
        );

        if (RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            $this->addError('email', 'Too many requests. Please try again later.');
            return;
        }
        RateLimiter::hit($this->throttleKey(), 600);

        $this->issueOtp($this->email);

        $this->otpSent = true;
        $this->otpVerified = false; // Ensure this is reset if they restart
    }

    public function resendOtp()
    {
        // Resend only to the address of the code that was already issued;
        // never to whatever the browser puts in $email.
        $existing = session()->get('password_reset_otp');

        if (! $existing) {
            return;
        }

        if (RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            $this->addError('otp', 'Too many requests. Please try again later.');
            return;
        }
        RateLimiter::hit($this->throttleKey(), 600);

        $this->email = $existing['email'];
        $this->issueOtp($existing['email']);

        Flux::toast(
            duration: 4000,
            variant: 'success',
            heading: 'Code resent!',
            text: 'A new verification code has been sent to your email.',
        );
    }

    public function verifyOtp()
    {
        $this->otp = trim($this->otp);

        $this->validate(
            [
                'otp' => 'required|string|size:6',
            ],
            [
                'otp.required' => 'Please enter the 6-digit verification code.',
                'otp.size'     => 'The verification code must be 6 digits.',
            ]
        );

        $otpData = session()->get('password_reset_otp');

        if (! $otpData || now()->greaterThan($otpData['expires_at'])) {
            $this->addError('otp', 'The verification code is invalid or has expired.');
            return;
        }

        if (! hash_equals((string) $otpData['code'], $this->otp)) {
            $otpData['attempts'] = ($otpData['attempts'] ?? 0) + 1;

            // Too many wrong guesses: kill the code so it can't be brute-forced.
            if ($otpData['attempts'] >= 5) {
                session()->forget('password_reset_otp');
                $this->otpSent = false;
                $this->otp = '';
                $this->addError('email', 'Too many incorrect codes. Please request a new one.');
                return;
            }

            session()->put('password_reset_otp', $otpData);
            $this->addError('otp', 'The verification code is invalid or has expired.');
            return;
        }

        // OTP is correct. Remember it on the server, not just in component state.
        $otpData['verified'] = true;
        session()->put('password_reset_otp', $otpData);

        $this->otpVerified = true;
    }

    public function saveNewPassword()
    {
        $otpData = session()->get('password_reset_otp');

        // Trust the server-side session, never the component state sent by the browser.
        if (! $otpData || empty($otpData['verified']) || now()->greaterThan($otpData['expires_at'])) {
            $this->otpSent = false;
            $this->otpVerified = false;
            $this->addError('email', 'Your verification expired. Please start again.');
            return;
        }

        $this->validate(
            [
                'password' => 'required|string|min:8|confirmed',
            ],
            [
                'password.required'  => 'Please enter a new password.',
                'password.min'       => 'Your password must be at least 8 characters.',
                'password.confirmed' => 'The password confirmation does not match.',
            ]
        );

        // The address comes from the verified session, not from $this->email.
        $user = User::where('email_address', $otpData['email'])
            ->whereNotNull('password')
            ->first();

        if (! $user || $user->isDeleted()) {
            session()->forget('password_reset_otp');
            $this->otpSent = false;
            $this->otpVerified = false;
            $this->addError('email', 'This account cannot be reset.');
            return;
        }

        $user->update([
            'password' => Hash::make($this->password)
        ]);

        session()->forget('password_reset_otp');

        session()->flash('status', 'Your password has been successfully reset! Please log in.');
        return $this->redirectRoute('login');
    }

    public function changeEmail()
    {
        session()->forget('password_reset_otp');
        $this->otpSent = false;
        $this->otpVerified = false;
        $this->otp = '';
        $this->resetErrorBag();
    }
};
?>

<div class="flex min-h-screen flex-col items-center justify-center px-6 py-4 sm:px-8">
  <div class="sm:mx-auto sm:w-full sm:max-w-sm text-center">
    <p class="font-secondary text-nav-label font-semibold uppercase tracking-widest text-secondary mb-1">Account recovery</p>
    <h2 class="font-primary text-page-title font-bold text-light-txt-primary dark:text-dark-txt-primary">Reset your password</h2>
  </div>

  <div class="w-full max-w-sm">

    @if(! $otpSent)
        <div wire:key="recovery-step-1" class="space-y-4">
            <p class="font-secondary text-body text-light-txt-muted dark:text-dark-txt-muted text-center">
                Enter the email address on your account and we'll send you a verification code.
            </p>

            <flux:field>
                <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">Email address</flux:label>
                <flux:input
                    wire:model="email"
                    wire:keydown.enter="sendOtp"
                    id="email"
                    type="email"
                    placeholder="Enter your registered email"
                    class="font-secondary text-table-row bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default placeholder:text-light-txt-muted dark:placeholder:text-dark-txt-muted transition-shadow duration-200 focus:ring-2 focus:ring-secondary/50"
                />
                {{-- Flux looks up the message by name and also turns the input red --}}
                <flux:error name="email" class="font-secondary text-helper mt-1" />
            </flux:field>

            <flux:button wire:click="sendOtp" wire:loading.attr="disabled" variant="primary" class="w-full justify-center">
                <span wire:loading.remove wire:target="sendOtp">Send OTP</span>
                <span wire:loading wire:target="sendOtp">Sending...</span>
            </flux:button>

            <div class="text-center">
                <flux:link href="{{ route('login') }}" wire:navigate class="font-secondary text-table-row font-medium text-secondary hover:text-secondary/80">← Back to login</flux:link>
            </div>
        </div>

    {{-- ── STEP 2: VERIFY OTP ── --}}
    @elseif($otpSent && ! $otpVerified)
        <div wire:key="recovery-step-2" class="space-y-4">
            <div class="text-center mb-2">
                <p class="font-secondary text-body text-light-txt-muted dark:text-dark-txt-muted">
                    We sent a 6-digit verification code to <br>
                    <span class="font-semibold text-light-txt-primary dark:text-dark-txt-primary">{{ $email }}</span>
                </p>
            </div>

            <flux:field>
                <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">Verification code</flux:label>
                <flux:input
                    wire:model="otp"
                    wire:keydown.enter="verifyOtp"
                    id="otp"
                    type="text"
                    inputmode="numeric"
                    maxlength="6"
                    placeholder="000000"
                    class="font-mono text-center tracking-widest text-lg bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default placeholder:text-light-txt-muted dark:placeholder:text-dark-txt-muted transition-shadow duration-200 focus:ring-2 focus:ring-secondary/50"
                />
                <flux:error name="otp" class="font-secondary text-helper mt-1 text-center" />
            </flux:field>

            <flux:button wire:click="verifyOtp" wire:loading.attr="disabled" variant="primary" class="w-full justify-center">
                <span wire:loading.remove wire:target="verifyOtp">Verify code</span>
                <span wire:loading wire:target="verifyOtp">Verifying...</span>
            </flux:button>

            <div class="text-center space-y-1">
                <p class="font-secondary text-table-row text-light-txt-muted dark:text-dark-txt-muted">
                    Didn't receive the code?
                    <button type="button" wire:click="resendOtp" class="font-medium text-secondary hover:text-secondary/80 underline">Resend</button>
                </p>
                <button type="button" wire:click="changeEmail" class="font-secondary text-table-row font-medium text-light-txt-muted dark:text-dark-txt-muted hover:text-light-txt-primary dark:hover:text-dark-txt-primary">← Change email address</button>
            </div>
        </div>

    {{-- ── STEP 3: NEW PASSWORD ── --}}
    @elseif($otpVerified)
        <div wire:key="recovery-step-3" class="space-y-4">
            <div class="text-center mb-2">
                <p class="font-secondary text-table-row text-success dark:text-dark-success font-medium">
                    ✓ Code verified successfully
                </p>
                <p class="font-secondary text-body text-light-txt-muted dark:text-dark-txt-muted mt-1">Please enter your new password below.</p>
            </div>

            <flux:field>
                <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">New password</flux:label>
                <flux:input
                    wire:model="password"
                    id="password"
                    type="password"
                    viewable
                    class="font-secondary text-table-row bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default placeholder:text-light-txt-muted dark:placeholder:text-dark-txt-muted transition-shadow duration-200 focus:ring-2 focus:ring-secondary/50"
                />
                <flux:error name="password" class="font-secondary text-helper mt-1" />
            </flux:field>

            <flux:field>
                <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">Confirm new password</flux:label>
                <flux:input
                    wire:model="password_confirmation"
                    wire:keydown.enter="saveNewPassword"
                    id="password_confirmation"
                    type="password"
                    viewable
                    class="font-secondary text-table-row bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default placeholder:text-light-txt-muted dark:placeholder:text-dark-txt-muted transition-shadow duration-200 focus:ring-2 focus:ring-secondary/50"
                />
            </flux:field>

            <flux:button wire:click="saveNewPassword" wire:loading.attr="disabled" variant="primary" class="w-full justify-center">
                <span wire:loading.remove wire:target="saveNewPassword">Save new password</span>
                <span wire:loading wire:target="saveNewPassword">Saving...</span>
            </flux:button>
        </div>
    @endif

  </div>
</div>