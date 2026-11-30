<?php

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use App\Models\Card;
use App\Models\CardTransaction;
use App\Models\Notification;
use App\Models\UserNotification;
use App\Events\NotificationEvent;
use App\Services\OperatorDisbursementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Flux\Flux;

use Livewire\Attributes\Locked;

use Illuminate\Support\Str;
use App\Models\TerminalAccount;

use App\Events\PaymongoMoneyTransferEvent;
use App\Events\PaymongoMoneyTransferErrorEvent;

new class extends Component
{

    #[Locked] public bool $awaitingResult = false;
    #[Locked] public ?string $pendingReference = null;
    #[Locked] public ?string $resultStatus = null;     // null | 'success' | 'failed'
    #[Locked] public ?string $resultReference = null;  // shown on the result screen
    #[Locked] public bool $resultRevealed = false;     // false = result known, still showing spinner

    public string $withdrawAmount = '';
    public string $provider = 'instapay'; // defaults to instant
    public string $institutionCategory = 'ewallet';
    public string $selectedBic = '';
    public string $accountNumber = '';
    public string $accountName = '';

    public function setInstitutionCategory(string $category)
    {
        $this->institutionCategory = $category;
        $this->selectedBic = '';
    }

    #[Computed]
    public function userCard(): ?Card
    {
        return Card::where('user_id', auth()->id())->first();
    }

    #[Computed]
    public function currentBalance(): float
    {
        if (auth()->user()->role === 'admin') {
            $totalQueuingEarnings = (float) CardTransaction::where('transaction_type', 'queueing_fee')
                ->where('status', 'success')
                ->sum('amount');

            $totalWithdrawn = (float) CardTransaction::where('transaction_type', 'admin_withdrawal')
                ->whereIn('status', ['pending', 'success'])
                ->sum('amount');

            return max(0.0, $totalQueuingEarnings - $totalWithdrawn);
        }

        $card = $this->userCard;
        if (!$card) {
            return 0.0;
        }

        $pendingWithdrawals = (float) CardTransaction::where('card_id', $card->id)
            ->where('transaction_type', 'withdrawal')
            ->where('status', 'pending')
            ->sum('amount');

        return max(0.0, (float) $card->balance - $pendingWithdrawals);
    }

    #[Computed]
    public function receivingInstitutions()
    {
        return \Illuminate\Support\Facades\Cache::remember(
            "paymongo:receiving_institutions:{$this->provider}",
            now()->addHours(6),
            fn () => app(\App\Services\PaymongoDisbursementService::class)->listReceivingInstitutions($this->provider)
        );
    }

    #[Computed]
    public function categorizedInstitutions()
    {
        $ewalletNames = collect(config('paymongo.ewallets', []))->map(fn ($n) => strtolower($n));

        return collect($this->receivingInstitutions)->filter(function ($institution) use ($ewalletNames) {
            $name = strtolower($institution['attributes']['name'] ?? '');
            $isEwallet = $ewalletNames->contains($name);

            return $this->institutionCategory === 'ewallet' ? $isEwallet : ! $isEwallet;
        })->values();
    }

    #[Computed]
    public function fee(): float
    {
        return $this->provider === 'instapay' ? 10.00 : 0.00;
    }

    #[Computed]
    public function amountAsFloat(): float
    {
        return is_numeric($this->withdrawAmount) ? (float) $this->withdrawAmount : 0.0;
    }

    #[Computed]
    public function totalDeduction(): float
    {
        return $this->amountAsFloat + $this->fee;
    }

    #[Computed]
    public function balanceAfter(): float
    {
        return max(0.0, $this->currentBalance - $this->totalDeduction);
    }

    #[Computed]
    public function hasSufficientBalance(): bool
    {
        return $this->amountAsFloat > 0 && $this->totalDeduction <= $this->currentBalance;
    }

    #[Computed]
    public function selectedInstitutionName(): ?string
    {
        return collect($this->receivingInstitutions)
            ->first(fn ($i) => ($i['attributes']['provider_code'] ?? null) === $this->selectedBic)['attributes']['name'] ?? null;
    }

    public function submitWithdrawal()
    {
        // Never allow a second submit while waiting or while a result is on screen.
        if ($this->awaitingResult || $this->resultStatus !== null) {
            return;
        }

        $validated = $this->validate([
            'withdrawAmount' => 'required|numeric|min:1',
            'provider'       => 'required|in:instapay,pesonet',
            'selectedBic'    => 'required|string',
            'accountNumber'  => 'required|string',
            'accountName'    => 'required|string',
        ]);

        $isAdmin = auth()->user()->role === 'admin';
        $card = $this->userCard;

        if (!$isAdmin && !$card) {
            $this->addError('withdrawAmount', 'No card linked to your account.');
            Flux::toast(variant: 'danger', duration: 4000, heading: 'No card linked.', text: 'No card is linked to your account.');
            return;
        }

        if (!$this->hasSufficientBalance) {
            $this->addError('withdrawAmount', 'Insufficient balance to cover this withdrawal plus the transfer fee.');
            Flux::toast(variant: 'warning', duration: 4000, heading: 'Insufficient balance.', text: 'Your balance can\'t cover this withdrawal plus the transfer fee.');
            return;
        }

        $totalDeduction = $this->totalDeduction;
        $balanceBefore = $this->currentBalance;
        $institutionName = $this->selectedInstitutionName;

        //Create CardTransaction record
        try {
            $transaction = DB::transaction(function () use ($card, $validated, $totalDeduction, $isAdmin, $institutionName) {

                if ($isAdmin) {
                    $account   = TerminalAccount::locked();
                    $available = $account->available();
                    $settled   = (float) $account->balance;
                } else {
                    $lockedCard = Card::lockForUpdate()->findOrFail($card->id);
                    $pending = (float) CardTransaction::where('card_id', $card->id)
                        ->where('transaction_type', 'withdrawal')->where('status', 'pending')->sum('amount');
                    $settled   = (float) $lockedCard->balance;
                    $available = max(0.0, $settled - $pending);
                }

                if ($available < $totalDeduction) {
                    throw new \RuntimeException('Insufficient balance.');
                }

                return CardTransaction::create([
                    'card_id'          => $isAdmin ? null : $card->id,
                    'processed_by'     => auth()->id(),
                    'transaction_type' => $isAdmin ? 'admin_withdrawal' : 'withdrawal',
                    'reference_no'     => 'WD-' . now()->format('YmdHis') . '-' . Str::random(4),
                    'amount'           => $totalDeduction,
                    'balance_before'   => $settled,
                    'balance_after'    => $settled, 
                    'status'           => 'pending',
                    'transaction_time' => now(),
                    'source'           => $isAdmin ? 'admin_withdraw_page' : 'operator_withdraw_page',
                    'message'          => "Withdrawal via {$validated['provider']} to {$institutionName} ({$validated['accountNumber']})",
                    'metadata' => [
                            'requested_amount' => (float) $validated['withdrawAmount'],
                            'fee'              => $this->fee,
                            'provider'         => $validated['provider'],
                            'institution_name' => $institutionName,
                            'account_name'     => $validated['accountName'],
                            'account_last4'    => substr(preg_replace('/\D/', '', $validated['accountNumber']), -4),
                        ],
                ]);
            });
        } catch (\RuntimeException $e) {
            $this->addError('withdrawAmount', 'Insufficient balance to cover this withdrawal plus the transfer fee.');
            return;
        }

        //Submit the gathered info with the reference_no
        try {
            $result = app(OperatorDisbursementService::class)->createWithdrawal([
                'provider'         => $validated['provider'],
                'amount'           => $validated['withdrawAmount'],
                'account_number'   => $validated['accountNumber'],
                'account_name'     => $validated['accountName'],
                'bic'              => $validated['selectedBic'],
                'operator_id'      => auth()->id(),
                'reference_number' => $transaction->reference_no,
            ]);
        } catch (\Throwable $e) {
            
            Log::critical('Withdrawal outcome unknown, left pending', [
                'reference_no' => $transaction->reference_no, 'error' => $e->getMessage(),
            ]);
            Flux::toast(variant: 'warning', duration: 6000, heading: 'Status unknown.',
                text: 'The transfer may still go through. Check the dashboard before retrying.');
            return;
        }

        if (!$result['successful']) {
            $transaction->update([
                'status'   => 'failed',
                'metadata' => array_merge((array) $transaction->metadata, (array) $result['response']),
            ]);

            // PayMongo rejected the request outright, so no webhook will ever arrive.
            // Show the failed result screen now instead of waiting.
            $this->resultStatus    = 'failed';
            $this->resultReference = $transaction->reference_no;
            $this->resultRevealed  = true;
            return;
        }

        $transaction->update([
            'metadata' => array_merge((array) $transaction->metadata, (array) $result['response']),
        ]);

        $this->pendingReference = $transaction->reference_no;
        $this->awaitingResult = true;

        try {
            broadcast(new NotificationEvent());
        } catch (\Exception $e) {
            Log::warning('Withdrawal succeeded but notification broadcast failed', ['error' => $e->getMessage()]);
        }
    }

    #[On('echo:paymongo-money-transfer-event,.PaymongoMoneyTransferEvent')]
    public function onMoneyTransferEventSuccess() { $this->checkWithdrawalStatus(); }

    #[On('echo:paymongo-money-transfer-error-event,.PaymongoMoneyTransferErrorEvent')]
    public function onMoneyTransferEventError() { $this->checkWithdrawalStatus(); }

    public function checkWithdrawalStatus(): void
    {
        if (! $this->pendingReference) {
            return;
        }

        $transaction = CardTransaction::where('reference_no', $this->pendingReference)
            ->where('processed_by', auth()->id())
            ->first();

        // Event was for someone else's withdrawal, or not settled yet: keep waiting.
        if (! $transaction || $transaction->status === 'pending') {
            return;
        }

        // Swap the spinner for the final status. The user leaves via the buttons.
        $this->awaitingResult   = false;
        $this->pendingReference = null;
        $this->resultReference  = $transaction->reference_no;
        $this->resultStatus     = $transaction->status === 'success' ? 'success' : 'failed';
        $this->resultRevealed   = false; // the spinner stays ~5s, then revealResult() is called
    }

    /** Called by the 5-second timer in the modal after the webhook result arrives. */
    public function revealResult(): void
    {
        if ($this->resultStatus !== null) {
            $this->resultRevealed = true;
        }
    }

    /** "Try again" on the failed screen: close the modal, keep the form values. */
    public function dismissResult(): void
    {
        $this->resultStatus    = null;
        $this->resultReference = null;
        $this->resultRevealed  = false;
    }

    /** "Back to dashboard" on the success screen. */
    public function goToDashboard()
    {
        if ($this->resultStatus === 'success') {
            // Flashed here (not when the webhook lands) so a Livewire poll or
            // Echo request in between can't consume it before the dashboard loads.
            session()->flash('withdrawal_submitted', true);
        }

        $url = auth()->user()->role === 'admin' ? route('admin.dashboard') : route('operator.dashboard');

        return $this->redirect($url, navigate: true);
    }

    public function render()
    {
        $role = auth()->user()->role;
        return $this->view()->layout('layouts.' . $role . '-layout');
    }
}; ?>

<div>
    <x-page-header
        description="Transfer your card balance to your linked e-wallet or bank account."
        class="mb-3"
    >
    </x-page-header>

    <div class="max-w-4xl mx-auto">
    <div class="mb-5">
        <flux:breadcrumbs>
            <flux:breadcrumbs.item :href="auth()->user()->role === 'admin' ? route('admin.dashboard') : route('operator.dashboard')" wire:navigate>Back to Dashboard</flux:breadcrumbs.item>
            <flux:breadcrumbs.item>Withdraw</flux:breadcrumbs.item>
        </flux:breadcrumbs>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-5 gap-4 items-start">

        {{-- ===================== FORM ===================== --}}
        <form wire:submit="submitWithdrawal" class="lg:col-span-3 space-y-5">
            <flux:card class="p-5 space-y-5">

                <flux:input wire:model.live="withdrawAmount" label="Amount to withdraw" type="number" step="0.01" placeholder="₱ 0.00"/>

                <div>
                    <flux:text size="sm" class="mb-1.5">Send to</flux:text>
                    <div class="grid grid-cols-2 gap-2">
                        <flux:button type="button" wire:click="setInstitutionCategory('ewallet')"
                            variant="{{ $institutionCategory === 'ewallet' ? 'primary' : 'outline' }}" class="w-full">
                             E-Wallet
                        </flux:button>
                        <flux:button type="button" wire:click="setInstitutionCategory('bank')"
                            variant="{{ $institutionCategory === 'bank' ? 'primary' : 'outline' }}" class="w-full">
                             Bank
                        </flux:button>
                    </div>
                </div>

                <flux:select wire:model.live="selectedBic" label="{{ $institutionCategory === 'ewallet' ? 'Choose your e-wallet' : 'Choose your bank' }}">
                    <flux:select.option value="">Select one</flux:select.option>
                    @foreach ($this->categorizedInstitutions as $institution)
                        <flux:select.option value="{{ $institution['attributes']['provider_code'] }}">
                            {{ $institution['attributes']['name'] }}
                        </flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="accountName" label="Account name" placeholder="Exact name registered on the account" />
                <flux:input wire:model="accountNumber" label="Account / mobile number" />

                <flux:button type="submit" variant="primary" class="w-full"
                    wire:loading.attr="disabled" wire:target="submitWithdrawal"
                    :disabled="!$this->hasSufficientBalance || $awaitingResult">
                    Confirm Withdrawal
                </flux:button>
            </flux:card>
        </form>

        {{-- ===================== SUMMARY ===================== --}}
        <div class="lg:col-span-2 lg:sticky lg:top-4">
            <flux:card class="p-5 space-y-3">
                <flux:heading size="lg">Summary</flux:heading>

                <div class="flex justify-between text-sm">
                    <span class="text-light-txt-muted dark:text-dark-txt-muted">Your current balance</span>
                    <span class="font-semibold">₱{{ number_format($this->currentBalance, 2) }}</span>
                </div>

                <hr class="border-light-bd-default dark:border-dark-bd-default">

                <div class="flex justify-between text-sm">
                    <span class="text-light-txt-muted dark:text-dark-txt-muted">Amount to withdraw</span>
                    <span>₱{{ number_format($this->amountAsFloat, 2) }}</span>
                </div>

                <div class="flex justify-between text-sm">
                    <span class="text-light-txt-muted dark:text-dark-txt-muted">
                        Transfer fee
                        @if ($provider === 'instapay')
                            <span class="text-xs">(InstaPay)</span>
                        @else
                            <span class="text-xs">(PESONet — free)</span>
                        @endif
                    </span>
                    <span class="{{ $this->fee > 0 ? 'text-warning' : '' }}">
                        {{ $this->fee > 0 ? '+ ₱' . number_format($this->fee, 2) : '₱0.00' }}
                    </span>
                </div>

                <hr class="border-light-bd-default dark:border-dark-bd-default">

                <div class="flex justify-between font-semibold">
                    <span>Total deducted from balance</span>
                    <span>₱{{ number_format($this->totalDeduction, 2) }}</span>
                </div>

                <div class="flex justify-between text-sm">
                    <span class="text-light-txt-muted dark:text-dark-txt-muted">Balance after this withdrawal</span>
                    <span class="{{ $this->hasSufficientBalance ? '' : 'text-danger font-semibold' }}">
                        ₱{{ number_format($this->balanceAfter, 2) }}
                    </span>
                </div>

                @if (!$this->hasSufficientBalance && $this->amountAsFloat > 0)
                    <div class="bg-danger/10 text-danger text-sm rounded-lg p-3">
                        You don't have enough balance to cover this withdrawal plus the ₱{{ number_format($this->fee, 2) }} fee.
                    </div>
                @endif

                @if ($selectedBic && $this->selectedInstitutionName)
                    <div class="text-sm text-light-txt-muted dark:text-dark-txt-muted">
                        Sending to: <span class="font-medium text-light-txt-primary dark:text-dark-txt-primary">{{ $this->selectedInstitutionName }}</span>
                    </div>
                @endif
            </flux:card>
        </div>
    </div>
    </div>

    {{-- 1) Spinner shown only while the submit request itself is in flight. --}}
    <div
        wire:loading.flex
        wire:target="submitWithdrawal"
        class="hidden fixed inset-0 z-[100] items-center justify-center bg-black/60 backdrop-blur-sm p-4"
        role="dialog" aria-modal="true"
    >
        <flux:card class="w-full max-w-sm p-6 text-center space-y-3">
            <flux:icon.loading class="mx-auto size-10" />
            <flux:heading size="lg">Processing your transaction…</flux:heading>
            <flux:text size="sm">Please wait while we process your transaction. Don't close or refresh this page.</flux:text>
        </flux:card>
    </div>

    {{-- 2) Full-page modal driven only by server state (no wire:loading / inline styles). --}}
    @if ($awaitingResult || $resultStatus !== null)
        <div
            class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4"
            role="dialog" aria-modal="true" aria-live="polite"
        >
            {{-- Fallback in case the Echo event is missed. --}}
            @if ($awaitingResult)
                <div wire:key="poll" wire:poll.5s="checkWithdrawalStatus"></div>
            @endif

            {{-- Result is known: keep the spinner 5 more seconds, then reveal it. --}}
            @if ($resultStatus !== null && ! $resultRevealed)
                <div wire:key="reveal-timer" x-data x-init="setTimeout(() => $wire.revealResult(), 5000)"></div>
            @endif

            @if ($resultRevealed && $resultStatus === 'success')
                {{-- ===== SUCCESS ===== --}}
                <div wire:key="result-success" class="w-full max-w-sm">
                    <flux:card class="p-6 text-center space-y-3">
                        <div class="mx-auto flex size-14 items-center justify-center rounded-full bg-green-500/10">
                            <flux:icon.check-circle class="size-9 text-green-500" />
                        </div>
                        <flux:heading size="lg">Transaction successful</flux:heading>
                        <flux:text size="sm">Your money has been sent to the receiving bank or e-wallet.</flux:text>
                        @if ($resultReference)
                            <flux:text size="xs">Ref: {{ $resultReference }}</flux:text>
                        @endif
                        <flux:button variant="primary" class="w-full" wire:click="goToDashboard">
                            Back to dashboard
                        </flux:button>
                    </flux:card>
                </div>

            @elseif ($resultRevealed && $resultStatus === 'failed')
                {{-- ===== FAILED ===== --}}
                <div wire:key="result-failed" class="w-full max-w-sm">
                    <flux:card class="p-6 text-center space-y-3">
                        <div class="mx-auto flex size-14 items-center justify-center rounded-full bg-danger/10">
                            <flux:icon.x-circle class="size-9 text-danger" />
                        </div>
                        <flux:heading size="lg">Transaction failed</flux:heading>
                        <flux:text size="sm">
                            We couldn't complete this transfer. No money was deducted from your balance.
                            Please check your account details and try again.
                        </flux:text>
                        @if ($resultReference)
                            <flux:text size="xs">Ref: {{ $resultReference }}</flux:text>
                        @endif
                        <div class="flex flex-col gap-2">
                            <flux:button variant="primary" class="w-full" wire:click="dismissResult">
                                Try again
                            </flux:button>
                            <flux:button variant="ghost" class="w-full" wire:navigate
                                :href="auth()->user()->role === 'admin' ? route('admin.dashboard') : route('operator.dashboard')">
                                Back to dashboard
                            </flux:button>
                        </div>
                    </flux:card>
                </div>

            @else
                {{-- ===== PROCESSING ===== --}}
                <div wire:key="processing" class="w-full max-w-sm"
                     x-data="{ slow: false }" x-init="setTimeout(() => slow = true, 45000)">
                    <flux:card class="p-6 text-center space-y-3">
                        <flux:icon.loading class="mx-auto size-10" />
                        <flux:heading size="lg">Processing your transaction…</flux:heading>
                        <flux:text size="sm">Please wait while we process your transaction. Don't close or refresh this page.</flux:text>

                        @if ($resultStatus === null)
                            <div x-show="slow" style="display:none" class="space-y-2">
                                <flux:text size="sm">This is taking longer than usual. Your request was sent, so you can check the dashboard for the final status.</flux:text>
                                <flux:button size="sm" variant="ghost" wire:navigate
                                    :href="auth()->user()->role === 'admin' ? route('admin.dashboard') : route('operator.dashboard')">
                                    Go to dashboard
                                </flux:button>
                            </div>
                        @endif
                    </flux:card>
                </div>
            @endif
        </div>
    @endif
</div>