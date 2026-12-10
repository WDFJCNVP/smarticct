<?php

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;

use App\Models\User;
use App\Services\UserService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Database\QueryException;

new #[Layout('layouts.public-account-setup')] class extends Component
{
    // Primary identifier: used to sign in. Stored as 09XXXXXXXXX.
    #[Validate('required|string|regex:/^09\d{9}$/|unique:users,phone_number')]
    public string $phone_number = '';

    #[Validate('required|string|confirmed|min:8')]
    public string $password = '';
    public string $password_confirmation = '';

    protected function messages(): array
    {
        return [
            'phone_number.regex'  => 'Enter a valid mobile number, e.g. 09463637401.',
            'phone_number.unique' => 'This mobile number is already registered.',
        ];
    }

    private function throttleKey(): string
    {
        return 'registration|' . request()->ip();
    }

    public function register()
    {
        if (RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            $seconds = RateLimiter::availableIn($this->throttleKey());
            $this->addError('phone_number', "Too many attempts. Please try again in {$seconds} seconds.");
            return;
        }

        RateLimiter::hit($this->throttleKey(), 60);

        // Accept 09XXXXXXXXX, 9XXXXXXXXX, 639XXXXXXXXX and +639XXXXXXXXX; store as 09XXXXXXXXX.
        $this->phone_number = User::normalizePhoneNumber($this->phone_number);

        $this->validate();

        try {
            $user = app(UserService::class)->create([
                'phone_number' => $this->phone_number,
                'password'     => $this->password,
                'role'         => 'commuter',
            ]);
        } catch (QueryException $e) {
            // Unique index caught a race between validate() and insert.
            $this->addError('phone_number', 'This mobile number is already registered.');
            return;
        }

        if ($user) {
            auth()->login($user);
            request()->session()->regenerate();
            return $this->redirect('/register/setup');
        }
    }
};
?>

<div class="flex min-h-full md:h-full overflow-y-auto md:overflow-hidden p-4 sm:p-6 md:p-10!" x-data="{ loaded: false }" x-init="setTimeout(() => loaded = true, 100)">

    {{-- HERO PANEL – same image, phrase: "Start your SMART journey." --}}
    <div 
    x-show="loaded" 
    x-transition:enter.duration.700
    x-transition:enter.start.opacity-0.-translate-x-5
    x-transition:enter.end.opacity-100.translate-x-0
    class="hidden md:flex w-5/12 h-full relative flex-col p-8 overflow-hidden"
>
    <div class="absolute inset-0 overflow-hidden">
        <a href="/">
            <img src="{{ asset('images/terminal-bg-2.jpeg') }}" alt="SmartICCT" 
                 class="h-10 w-auto md:h-full scale-105 transition-transform duration-[20s] ease-in-out hover:scale-110">
        </a>
        <div class="absolute inset-0 bg-gradient-to-t from-[#0B0F2A]/90 via-[#1A1F3A]/60 to-transparent"></div>
    </div>

    <div class="relative z-10 flex flex-col justify-end h-full pb-12">
        <h1 class="font-primary text-4xl md:text-5xl font-extrabold text-white leading-[1.1] max-w-sm">
            Start your <br>SMART journey.
        </h1>
        <p class="font-secondary text-base md:text-lg text-white/80 mt-4 max-w-xs leading-relaxed">
            Rent, pay, and queue – all in one place at SmartICCT.
        </p>
        <div class="mt-6 flex items-center gap-4">
            <span class="w-10 h-0.5 bg-secondary"></span>
            <span class="text-xs text-white/40 font-secondary">#MoveSmartIriga</span>
        </div>
    </div>
</div>

    {{-- FORM PANEL --}}
    <div
        x-show="loaded"
        x-transition:enter.duration.700.delay.200
        x-transition:enter.start.opacity-0.translate-x-5
        x-transition:enter.end.opacity-100.translate-x-0
        class="flex flex-1 flex-col justify-center px-6 py-8 sm:px-10 md:px-12 bg-white/80 dark:bg-dark-secondary/80 backdrop-blur-sm overflow-y-auto md:overflow-hidden min-h-full md:h-full"
    >
        <div class="w-full max-w-sm mx-auto">

            {{-- Mobile Brand Header --}}
            <div class="block md:hidden mb-5">
                <div class="flex items-center justify-center gap-3">
                    <a href="/" class="shrink-0">
                        <img 
                            src="{{ asset('images/logo.png') }}" 
                            alt="SmartICCT" 
                            class="h-10 w-auto"
                        >
                    </a>
                    <div>
                        <p class="font-primary text-base font-bold text-light-txt-primary dark:text-dark-txt-primary leading-tight">
                            Iriga City
                        </p>
                        <p class="font-secondary text-xs text-light-txt-muted dark:text-dark-txt-muted leading-tight -mt-0.5">
                            Central Terminal
                        </p>
                    </div>
                </div>
                <div class="w-full h-0.5 bg-secondary/60 dark:bg-secondary/80 mx-auto mt-3"></div>
            </div>

            @if (session('status'))
                <div class="mb-3 font-secondary text-sm font-medium text-success dark:text-dark-success">
                    {{ session('status') }}
                </div>
            @endif

            <p class="font-secondary text-nav-label font-semibold uppercase tracking-widest text-secondary mb-1">Register</p>
            <h2 class="font-primary text-page-title font-bold text-light-txt-primary dark:text-dark-txt-primary mb-1">
                Create your account
            </h2>
            <p class="font-secondary text-body text-light-txt-muted dark:text-dark-txt-muted mb-3">
                Step 1 of 2 — Account credentials
            </p>

            <div class="flex gap-1.5 mb-4">
                <div class="flex-1 h-[3px] rounded-full bg-secondary"></div>
                <div class="flex-1 h-[3px] rounded-full transition-colors duration-300 bg-light-bd-default dark:bg-dark-bd-default"></div>
            </div>

                <div wire:key="step-1-inputs">

                    <flux:field class="mt-3">
                        <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">
                            Mobile Number
                        </flux:label>
                        <flux:input
                            type="tel"
                            inputmode="tel"
                            autocomplete="tel"
                            wire:key="input-phone"
                            wire:model="phone_number"
                            placeholder="e.g. 09463637401"
                            class="font-secondary text-table-row rounded-lg bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default placeholder:text-light-txt-muted dark:placeholder:text-dark-txt-muted transition-shadow duration-200 focus:ring-2 focus:ring-secondary/50"
                        />
                        <flux:error name="phone_number" class="font-secondary text-helper text-danger dark:text-dark-danger mt-1" />
                    </flux:field>

                    <flux:field class="mt-3">
                        <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">
                            Password
                        </flux:label>
                        <flux:input
                            type="password"
                            wire:key="input-password"
                            wire:model="password"
                            placeholder="Min. 8 characters"
                            viewable
                            class="font-secondary text-table-row rounded-lg bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default placeholder:text-light-txt-muted dark:placeholder:text-dark-txt-muted transition-shadow duration-200 focus:ring-2 focus:ring-secondary/50"
                        />
                        <flux:error name="password" class="font-secondary text-helper text-danger dark:text-dark-danger mt-1" />
                    </flux:field>

                    <flux:field class="mt-3">
                        <flux:label class="font-secondary text-table-row font-medium text-light-txt-body dark:text-dark-txt-primary">
                            Confirm Password
                        </flux:label>
                        <flux:input
                            type="password"
                            wire:key="input-password-confirmation"
                            wire:model="password_confirmation"
                            placeholder="Re-enter your password"
                            viewable
                            class="font-secondary text-table-row rounded-lg bg-light-primary dark:bg-dark-surface text-light-txt-body dark:text-dark-txt-primary border-light-bd-default dark:border-dark-bd-default placeholder:text-light-txt-muted dark:placeholder:text-dark-txt-muted transition-shadow duration-200 focus:ring-2 focus:ring-secondary/50"
                        />
                        <flux:error name="password_confirmation" class="font-secondary text-helper text-danger dark:text-dark-danger mt-1" />
                    </flux:field>

                    <flux:button
                        wire:click="register"
                        wire:loading.attr="disabled"
                        wire:target="register"
                        class="font-primary hover:bg-secondary! dark:hover:bg-secondary! text-table-row !bg-primary !text-white !font-semibold w-full mt-4 transition-transform duration-200 hover:scale-[1.02] active:scale-[0.97]"
                        variant="filled"
                    >
                        <span wire:loading.remove wire:target="register">Continue →</span>
                        <span wire:loading wire:target="register" class="inline-flex items-center justify-center gap-1.5">
                            <flux:icon name="arrow-path" class="size-3.5 animate-spin shrink-0" />
                            Creating account...
                        </span>
                    </flux:button>

                </div>

            <div class="pt-4">
                <flux:text class="font-secondary text-timestamp text-light-txt-muted dark:text-dark-txt-muted">
                    Already have an account?
                    <flux:link href="{{ route('login') }}" class="font-secondary text-timestamp text-secondary font-medium">Sign in</flux:link>
                </flux:text>
            </div>

        </div>
    </div>

</div>