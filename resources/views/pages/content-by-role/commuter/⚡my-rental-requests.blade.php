<?php

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

use Flux\Flux;

use App\Services\RentalNotifier;
use Illuminate\Support\Facades\Log;

use App\Enums\RentalRequestStatus;
use App\Models\RentalRequest;
use App\Services\RentalCheckoutService;
use App\Services\RentalRequestService;

new #[Layout('layouts.commuter-layout')] class extends Component
{
    use WithPagination;

    /** Set by PayMongo's success / cancel redirect: ?payment=return | cancelled */
    #[Url]
    public ?string $payment = null;

    /** The request shown in the "Pay now" modal. */
    public ?int $payingRequestId = null;

    /** Status filter: 'all' or one of the keys in statusOptions(). Kept in the URL as ?status=... */
    #[Url(as: 'status')]
    public string $statusFilter = 'all';

    /** Back to the first page whenever the filter changes. */
    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    /** The statuses offered in the dropdown (value => label). */
    #[Computed]
    public function statusOptions(): array
    {
        return [
            RentalRequestStatus::AwaitingPayment->value => 'Awaiting first payment',
            RentalRequestStatus::Confirmed->value       => RentalRequestStatus::Confirmed->label(),
            RentalRequestStatus::Completed->value       => RentalRequestStatus::Completed->label(),
            RentalRequestStatus::Cancelled->value       => RentalRequestStatus::Cancelled->label(),
            RentalRequestStatus::Expired->value         => RentalRequestStatus::Expired->label(),
        ];
    }

    /**
     * Matches what the cards show: a request whose quote, payment or reply
     * deadline has passed is displayed as "Expired" even if its stored status
     * has not been updated yet, so the Expired filter includes those too and
     * the Awaiting filter leaves them out.
     */
    private function applyStatusFilter($query)
    {
        $now = now();

        if ($this->statusFilter === RentalRequestStatus::Expired->value) {
            return $query->where(function ($q) use ($now) {
                $q->where('status', RentalRequestStatus::Expired->value)
                    ->orWhere(fn ($q2) => $q2->where('status', RentalRequestStatus::Quoted->value)
                        ->whereNotNull('quote_expires_at')->where('quote_expires_at', '<', $now))
                    ->orWhere(fn ($q2) => $q2->where('status', RentalRequestStatus::AwaitingPayment->value)
                        ->whereNotNull('hold_expires_at')->where('hold_expires_at', '<', $now))
                    ->orWhere(fn ($q2) => $q2->where('status', RentalRequestStatus::Pending->value)
                        ->whereNotNull('respond_by')->where('respond_by', '<', $now));
            });
        }

        if ($this->statusFilter === RentalRequestStatus::AwaitingPayment->value) {
            return $query->where('status', RentalRequestStatus::AwaitingPayment->value)
                ->where(fn ($q) => $q->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>=', $now));
        }

        return $query->where('status', $this->statusFilter);
    }

    #[Computed]
    public function requests()
    {
        return RentalRequest::forPassenger(auth()->user())
            ->with('vehicle.user:id,name,phone_number')
            ->when(
                array_key_exists($this->statusFilter, $this->statusOptions),
                fn ($q) => $this->applyStatusFilter($q)
            )
            // Quotes to answer and payments to make come first, then newest.
            ->orderByRaw('CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END', [
                RentalRequestStatus::Quoted->value,
                RentalRequestStatus::AwaitingPayment->value,
            ])
            ->latest()
            ->paginate(8);
    }

    /** The request currently open in the Pay now modal. */
    #[Computed]
    public function paying(): ?RentalRequest
    {
        return $this->payingRequestId
            ? RentalRequest::forPassenger(auth()->user())->with('vehicle')->find($this->payingRequestId)
            : null;
    }

    /** The request shown in the details window (confirmed bookings). */
    public ?int $viewingRequestId = null;

    #[Computed]
    public function viewing(): ?RentalRequest
    {
        return $this->viewingRequestId
            ? RentalRequest::forPassenger(auth()->user())->with('vehicle.user')->find($this->viewingRequestId)
            : null;
    }

    public function openDetails(int $id): void
    {
        $this->mine($id);

        $this->viewingRequestId = $id;

        Flux::modal('request-details')->show();
    }

    public function dismissPaymentNotice(): void
    {
        $this->payment = null;
    }

    public function acceptQuote(int $id, RentalRequestService $service, RentalNotifier $notifier): void
    {
        $request = $this->mine($id);

        try {
            $updated = $service->acceptQuote($request, auth()->user());
        } catch (\DomainException $e) {
            $this->toastError('Cannot accept this quote', $e->getMessage());
            return;
        }

        $this->notify(fn () => $notifier->quoteAccepted($updated), $updated->id);

        Flux::toast(
            variant: 'success',
            heading: 'Quote accepted',
            duration: 4000,
            text: 'The dates are held for you. Pay the Down Payment to confirm your booking.',
        );

        // The payment window appears right away.
        $this->openPayment($id);
    }

    public function rejectQuote(int $id, RentalRequestService $service, RentalNotifier $notifier): void
    {
        try {
            $updated = $service->rejectQuote($this->mine($id), auth()->user());
        } catch (\DomainException $e) {
            $this->toastError('Cannot decline this quote', $e->getMessage());
            return;
        }

        $this->notify(fn () => $notifier->quoteDeclined($updated), $updated->id);

        Flux::toast(variant: 'success', heading: 'Quote declined', duration: 3000, text: 'The operator will see that you declined.');
    }

    public function cancel(int $id, RentalRequestService $service, RentalNotifier $notifier): void
    {
        $request     = $this->mine($id);
        // Read before cancelling: the notification says whether held dates were freed.
        $heldDates   = $request->status === RentalRequestStatus::AwaitingPayment;

        try {
            $updated = $service->cancel($this->mine($id), auth()->user());
        } catch (\DomainException $e) {
            $this->toastError('Cannot cancel this request', $e->getMessage());
            return;
        }

        $this->notify(fn () => $notifier->requestCancelled($updated, $heldDates), $updated->id);


        Flux::toast(variant: 'success', heading: 'Request cancelled', duration: 3000, text: 'Your request was cancelled.');
    }

    private function notify(\Closure $send, int $requestId): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            Log::error('Rental notification failed', ['request_id' => $requestId, 'error' => $e->getMessage()]);
        }
    }

    /** Opens the payment procedure modal for a request waiting for its first payment. */
    public function openPayment(int $id): void
    {
        $request = $this->mine($id);

        if ($request->status !== RentalRequestStatus::AwaitingPayment
            || ! $request->hold_expires_at
            || $request->hold_expires_at->isPast()) {
            $this->toastError('Payment not available', 'The payment time for this request has passed.');
            return;
        }

        $this->payingRequestId = $id;
        $this->resetErrorBag();

        Flux::modal('pay-now')->show();
    }

    /** "Continue to payment": creates the PayMongo checkout and sends the passenger there. */
    public function startPayment(RentalCheckoutService $checkout): void
    {
        $request = $this->paying;

        if (! $request) {
            $this->addError('payment', 'Please reopen the payment and try again.');
            return;
        }

        try {
            $url = $checkout->createCheckout($request, auth()->user());
        } catch (\DomainException $e) {
            $this->addError('payment', $e->getMessage());
            return;
        }

        // External PayMongo page, so a normal redirect (not wire:navigate).
        $this->redirect($url);
    }

    /** Only the passenger's own requests can be acted on. */
    private function mine(int $id): RentalRequest
    {
        return RentalRequest::forPassenger(auth()->user())->findOrFail($id);
    }

    private function toastError(string $heading, string $text): void
    {
        Flux::toast(variant: 'danger', heading: $heading, duration: 5000, text: $text);
    }
};
?>

@php
    $S = \App\Enums\RentalRequestStatus::class;
@endphp

<div>
    <x-page-header heading="My Rental Requests"></x-page-header>

    <div class="mb-6 flex items-center justify-between gap-3">
        <div class="min-w-0">
            <x-heading
                class="!font-primary !font-bold !text-light-txt-primary dark:!text-dark-txt-primary"
                style="font-size: var(--text-section-heading)"
            >
                Your requests and quotes
            </x-heading>
            <x-text class="mt-1 text-sm text-light-txt-muted dark:text-dark-txt-muted">
                Check the operator's price, accept it, and pay the Down Payment to confirm your booking.
            </x-text>
        </div>

        <flux:button
            variant="ghost"
            icon="arrow-left"
            x-on:click="window.history.back()"
            class="shrink-0 font-secondary"
        >
            Back to vehicles
        </flux:button>
    </div>

    {{-- ===================== STATUS FILTER ===================== --}}
    <div class="mb-4 flex justify-end">
        <flux:dropdown align="end">
            <flux:button icon="funnel" icon:trailing="chevron-down" class="font-secondary">
                Status: {{ $this->statusOptions[$this->statusFilter] ?? 'All' }}
            </flux:button>

            <flux:menu>
                <flux:menu.radio.group wire:model.live="statusFilter">
                    <flux:menu.radio value="all">All statuses</flux:menu.radio>
                    @foreach ($this->statusOptions as $value => $label)
                        <flux:menu.radio value="{{ $value }}">{{ $label }}</flux:menu.radio>
                    @endforeach
                </flux:menu.radio.group>
            </flux:menu>
        </flux:dropdown>
    </div>

    {{-- Shown after PayMongo sends the passenger back --}}
    @if ($payment === 'return')
        <div wire:poll.5s class="mb-4 flex items-start justify-between gap-3 rounded-lg border border-primary/30 bg-primary/10 dark:bg-primary/20 p-3 text-sm text-light-txt-body dark:text-dark-txt-body">
            <p>Thank you. If you just paid, your booking is confirmed automatically once the payment is received. This page updates by itself.</p>
            <button type="button" wire:click="dismissPaymentNotice" class="shrink-0 text-light-txt-muted dark:text-dark-txt-muted" aria-label="Dismiss">
                <flux:icon.x-mark class="w-4 h-4" />
            </button>
        </div>
    @elseif ($payment === 'cancelled')
        <div class="mb-4 flex items-start justify-between gap-3 rounded-lg border border-warning/40 bg-warning/10 dark:bg-dark-warning/10 p-3 text-sm text-light-txt-body dark:text-dark-txt-body">
            <p>The payment was not completed. You can try again with Pay now before the deadline.</p>
            <button type="button" wire:click="dismissPaymentNotice" class="shrink-0 text-light-txt-muted dark:text-dark-txt-muted" aria-label="Dismiss">
                <flux:icon.x-mark class="w-4 h-4" />
            </button>
        </div>
    @endif

    {{-- ===================== REQUESTS TABLE ===================== --}}
    <flux:card class="mb-4 p-0! overflow-hidden">
        <div class="overflow-x-auto">
            <flux:table container:class="md:max-h-160">
                <flux:table.columns sticky class="bg-light-secondary/50 items-center bg-light-subtle/50 dark:bg-dark-secondary/50 font-secondary text-nav-label text-light-txt-muted dark:text-dark-txt-muted">
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Service</flux:table.column>
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Vehicle</flux:table.column>
                    <flux:table.column align="center" class="hidden md:table-cell px-2 md:px-4 py-2">Route</flux:table.column>
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Trip date</flux:table.column>
                    <flux:table.column align="center" class="hidden sm:table-cell px-2 md:px-4 py-2">Passengers</flux:table.column>
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Full Payment</flux:table.column>
                    <flux:table.column align="center" class="hidden md:table-cell px-2 md:px-4 py-2">Down Payment</flux:table.column>
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Status</flux:table.column>
                    <flux:table.column align="center" class="hidden lg:table-cell px-2 md:px-4 py-2">Requested</flux:table.column>
                    <flux:table.column align="center" class="px-2 md:px-4 py-2">Action</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->requests as $request)
                        @php
                            // A request past its deadline already reads "Expired", even before the clean-up job runs.
                            $lapsed = $request->isLapsed();
                            // The down payment locked into the quote, or the one shown when the request was sent.
                            $down   = (float) ($request->quoted_first_payment ?? $request->down_payment_amount ?? 0);
                            $total  = $request->quoted_total !== null ? (float) $request->quoted_total : null;

                            $badgeColor = $lapsed ? 'red' : match ($request->status) {
                                $S::Pending         => 'yellow',
                                $S::Quoted          => 'blue',
                                $S::AwaitingPayment => 'orange',
                                $S::Confirmed       => 'green',
                                $S::Completed       => 'zinc',
                                default             => 'red',
                            };

                            // One line under the badge: the deadline to act on, or why it closed.
                            $statusNote = null;
                            if ($lapsed) {
                                $statusNote = match ($request->status) {
                                    $S::Quoted          => 'The quote was not answered in time.',
                                    $S::AwaitingPayment => 'The payment time passed.',
                                    default             => 'The operator did not reply in time.',
                                };
                            } elseif ($request->status === $S::Pending && $request->respond_by) {
                                $statusNote = 'Operator replies by ' . $request->respond_by->format('M d, g:i A');
                            } elseif ($request->status === $S::Quoted && $request->quote_expires_at) {
                                $statusNote = 'Answer by ' . $request->quote_expires_at->format('M d, g:i A');
                            } elseif ($request->status === $S::AwaitingPayment && $request->hold_expires_at) {
                                $statusNote = 'Pay by ' . $request->hold_expires_at->format('M d, g:i A');
                            } elseif (filled($request->status_reason) && $request->status !== $S::Confirmed) {
                                $statusNote = $request->status_reason;
                            }
                        @endphp

                        <flux:table.row :key="$request->id">
                            <flux:table.cell align="center" class="px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-table-row text-light-txt-body dark:text-dark-txt-body">
                                {{ $request->event_name }}
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-table-row text-light-txt-body dark:text-dark-txt-body">
                                <span class="font-mono">{{ $request->vehicle->plate_number }}</span>
                                <span class="block text-[10px] md:text-xs text-light-txt-muted dark:text-dark-txt-muted">{{ $request->vehicle->vehicle_type }}</span>
                            </flux:table.cell>

                            <flux:table.cell align="center" class="hidden md:table-cell px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-timestamp text-light-txt-body dark:text-dark-txt-body">
                                {{ $request->pickup_municipality }} → {{ $request->destination_municipality }}
                                <span class="block max-w-[16rem] truncate text-xs text-light-txt-muted dark:text-dark-txt-muted" title="{{ $request->pickup_details }} → {{ $request->destination_details }}">
                                    {{ $request->pickup_details }} → {{ $request->destination_details }}
                                </span>
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-timestamp text-light-txt-muted dark:text-dark-txt-muted">
                                {{ $request->trip_start_at->format('M d, Y') }}
                                @if ($request->whole_day)
                                    <span class="block text-xs">
                                        {{ $request->trip_end_at->isSameDay($request->trip_start_at) ? 'Whole day' : 'to ' . $request->trip_end_at->format('M d, Y') . ' · Whole day' }}
                                    </span>
                                @else
                                    <span class="block text-xs">{{ $request->trip_start_at->format('g:i A') }} – {{ $request->trip_end_at->format($request->trip_end_at->isSameDay($request->trip_start_at) ? 'g:i A' : 'M d, g:i A') }}</span>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell align="center" class="hidden sm:table-cell px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-table-row text-light-txt-body dark:text-dark-txt-body tabular-nums">
                                {{ $request->passenger_count }}
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-table-row text-light-txt-body dark:text-dark-txt-body tabular-nums">
                                @if ($total !== null)
                                    ₱{{ number_format($total, 2) }}
                                    @if ($request->status === $S::Quoted && ! $lapsed && filled($request->quote_note))
                                        <span class="block max-w-[12rem] truncate text-xs text-light-txt-muted dark:text-dark-txt-muted" title="{{ $request->quote_note }}">Note: {{ $request->quote_note }}</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </flux:table.cell>

                            <flux:table.cell align="center" class="hidden md:table-cell px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-table-row text-light-txt-body dark:text-dark-txt-body tabular-nums">
                                ₱{{ number_format($down, 2) }}
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2 md:px-4 py-1.5 md:py-2">
                                <flux:badge :color="$badgeColor" size="sm" class="font-secondary text-badge text-xs">
                                    {{ $lapsed ? 'Expired' : $request->status->label() }}
                                </flux:badge>
                            </flux:table.cell>

                            <flux:table.cell align="center" class="hidden lg:table-cell px-2 md:px-4 py-1.5 md:py-2 font-secondary text-xs md:text-timestamp text-light-txt-muted dark:text-dark-txt-muted whitespace-nowrap" title="{{ $request->created_at->format('M d, Y · g:i A') }}">
                                {{ $request->created_at->diffForHumans() }}
                            </flux:table.cell>

                            <flux:table.cell align="center" class="px-2 md:px-4 py-1.5 md:py-2">
                                <div class="flex flex-wrap items-center justify-center gap-1.5">
                                    @if ($lapsed)
                                        {{-- Expired: no action --}}
                                        <span class="text-light-txt-muted dark:text-dark-txt-muted">—</span>

                                    @elseif ($request->status === $S::Pending)
                                        <flux:button
                                            wire:click="cancel({{ $request->id }})"
                                            wire:confirm="Cancel this request?"
                                            size="sm" variant="danger" class="font-secondary"
                                        >Cancel request</flux:button>

                                    @elseif ($request->status === $S::Quoted)
                                        <flux:button
                                            wire:click="rejectQuote({{ $request->id }})"
                                            wire:confirm="Decline this price?"
                                            size="sm" variant="ghost" class="font-secondary"
                                        >Decline</flux:button>
                                        <flux:button
                                            wire:click="acceptQuote({{ $request->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="acceptQuote({{ $request->id }})"
                                            size="sm" variant="primary" class="font-secondary"
                                        >Accept quote</flux:button>

                                    @elseif ($request->status === $S::AwaitingPayment)
                                        <flux:button
                                            wire:click="cancel({{ $request->id }})"
                                            wire:confirm="Cancel this booking? The dates will be released."
                                            size="sm" variant="ghost" class="font-secondary"
                                        >Cancel booking</flux:button>
                                        <flux:button
                                            wire:click="openPayment({{ $request->id }})"
                                            size="sm" variant="primary" class="font-secondary"
                                        >Pay now</flux:button>

                                    @elseif ($request->status === $S::Confirmed)
                                        {{-- Operator contact and the cash balance live in the details window --}}
                                        <flux:button
                                            wire:click="openDetails({{ $request->id }})"
                                            size="sm" variant="primary" class="font-secondary"
                                        >Details</flux:button>

                                    @else
                                        {{-- Completed, declined, quote rejected, cancelled: no action --}}
                                        <span class="text-light-txt-muted dark:text-dark-txt-muted">—</span>
                                    @endif
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="10" class="px-2 md:px-4 py-4">
                                <div class="flex flex-col items-center justify-center py-6 md:py-12 gap-2">
                                    <flux:icon.inbox-stack class="w-6 h-6 md:w-8 md:h-8 text-light-txt-muted dark:text-dark-txt-muted" />
                                    <x-text class="font-secondary text-sm md:text-table-row text-light-txt-muted dark:text-dark-txt-muted">
                                        @if (isset($this->statusOptions[$this->statusFilter]))
                                            You have no "{{ $this->statusOptions[$this->statusFilter] }}" requests.
                                        @else
                                            You have not sent any rental requests yet.
                                        @endif
                                    </x-text>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    </flux:card>

    @if ($this->requests->hasPages())
        <div class="flex justify-end">{{ $this->requests->links() }}</div>
    @endif

    {{-- ===================== PAY NOW MODAL ===================== --}}
    <flux:modal name="pay-now" class="w-[calc(100%-2rem)] sm:max-w-lg mx-auto rounded-xl">
        @if ($this->paying)
            @php
                $p      = $this->paying;
                $pFirst = (float) ($p->quoted_first_payment ?? 0);
                $pTotal = (float) $p->quoted_total;
            @endphp

            <div class="flex flex-col gap-4 max-h-[75vh] overflow-y-auto p-1">
                <div>
                    <flux:heading size="xl" class="!font-primary !font-bold text-light-txt-primary dark:text-dark-txt-primary">Pay your Down Payment</flux:heading>
                    <flux:text class="mt-1 font-secondary text-sm text-light-txt-muted dark:text-dark-txt-muted">
                        {{ $p->event_name }} · {{ $p->vehicle->plate_number }} · {{ $p->trip_start_at->format('M d, Y') }}
                    </flux:text>
                </div>

                @error('payment')
                    <div class="rounded-lg border border-danger/40 bg-danger/10 dark:bg-dark-danger/10 p-3 text-sm text-danger dark:text-dark-danger">{{ $message }}</div>
                @enderror

                <div class="rounded-lg bg-light-subtle dark:bg-dark-subtle p-3 sm:p-4 tabular-nums">
                    <div class="flex items-center justify-between text-sm text-light-txt-body dark:text-dark-txt-body">
                        <span>Total price</span><span>₱{{ number_format($pTotal, 2) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-sm text-light-txt-body dark:text-dark-txt-body mt-1">
                        <span>Cash to the operator on the trip</span><span>₱{{ number_format(max(0, $pTotal - $pFirst), 2) }}</span>
                    </div>
                    <div class="flex items-center justify-between mt-2 pt-2 border-t border-light-bd-default dark:border-dark-bd-default font-bold text-light-txt-primary dark:text-dark-txt-primary">
                        <span>Pay now (online)</span><span>₱{{ number_format($pFirst, 2) }}</span>
                    </div>
                </div>

                <div>
                    <p class="text-sm font-medium text-light-txt-primary dark:text-dark-txt-primary mb-2">How paying works</p>
                    <ol class="space-y-2 text-sm text-light-txt-body dark:text-dark-txt-body list-decimal pl-5">
                        <li>Press <strong>Continue to payment</strong>. You are taken to PayMongo's secure payment page.</li>
                        <li>Choose GCash, Maya, a card, or QR Ph, and pay <strong>₱{{ number_format($pFirst, 2) }}</strong>.</li>
                        <li>You return to this page. Your booking is confirmed automatically once the payment is received.</li>
                        <li>On the trip, pay the remaining <strong>₱{{ number_format(max(0, $pTotal - $pFirst), 2) }}</strong> in cash to the operator.</li>
                    </ol>
                </div>

                <div class="rounded-lg border border-warning/40 bg-warning/10 dark:bg-dark-warning/10 p-3 text-xs text-light-txt-body dark:text-dark-txt-body space-y-1">
                    <p>Pay before <strong>{{ $p->hold_expires_at->format('M d, g:i A') }}</strong>. After that the request expires and the dates are released.</p>
                    <p>Please pay only once. Your Down Payment is part of the total price.</p>
                </div>

                <div class="flex flex-col-reverse sm:flex-row justify-end gap-2 pt-2 border-t border-light-bd-default dark:border-dark-bd-default">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost" class="w-full sm:w-auto justify-center font-secondary">Not now</flux:button>
                    </flux:modal.close>
                    <flux:button
                        wire:click="startPayment"
                        wire:loading.attr="disabled"
                        wire:target="startPayment"
                        variant="primary"
                        class="w-full sm:w-auto justify-center font-secondary"
                    >Continue to payment</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
    {{-- ===================== DETAILS MODAL (confirmed bookings) ===================== --}}
    <flux:modal name="request-details" class="w-[calc(100%-2rem)] sm:max-w-lg mx-auto rounded-xl">
        @if ($this->viewing)
            @php
                $d      = $this->viewing;
                $dFirst = (float) ($d->quoted_first_payment ?? 0);
                $dTotal = (float) ($d->quoted_total ?? 0);
                $place  = fn ($town, $brgy, $details) => collect([$town, filled($brgy) ? "Brgy. {$brgy}" : null, $details])->filter()->implode(', ');
            @endphp

            <div class="flex flex-col gap-4 max-h-[75vh] overflow-y-auto p-1">
                <div>
                    <flux:heading size="xl" class="!font-primary !font-bold text-light-txt-primary dark:text-dark-txt-primary">Booking details</flux:heading>
                    <flux:text class="mt-1 font-secondary text-sm text-light-txt-muted dark:text-dark-txt-muted">
                        {{ $d->event_name }} · {{ $d->vehicle->plate_number }} ({{ $d->vehicle->vehicle_type }})
                    </flux:text>
                </div>

                <div class="space-y-2 text-sm text-light-txt-body dark:text-dark-txt-body">
                    <p><span class="text-light-txt-muted dark:text-dark-txt-muted">From:</span> {{ $place($d->pickup_municipality, $d->pickup_barangay, $d->pickup_details) }}</p>
                    <p><span class="text-light-txt-muted dark:text-dark-txt-muted">To:</span> {{ $place($d->destination_municipality, $d->destination_barangay, $d->destination_details) }}</p>
                    <p><span class="text-light-txt-muted dark:text-dark-txt-muted">Trip:</span> {{ $d->tripLabel() }}</p>
                    <p><span class="text-light-txt-muted dark:text-dark-txt-muted">Passengers:</span> {{ $d->passenger_count }}</p>
                    @if (filled($d->notes))
                        <p class="break-words"><span class="text-light-txt-muted dark:text-dark-txt-muted">Your notes:</span> {{ $d->notes }}</p>
                    @endif
                </div>

                <div class="rounded-lg bg-light-subtle dark:bg-dark-subtle p-3 sm:p-4 tabular-nums text-sm text-light-txt-body dark:text-dark-txt-body space-y-1">
                    <div class="flex items-center justify-between"><span>Total price</span><span>₱{{ number_format($dTotal, 2) }}</span></div>
                    <div class="flex items-center justify-between"><span>Paid online</span><span>₱{{ number_format($dFirst, 2) }}</span></div>
                    <div class="flex items-center justify-between pt-2 mt-1 border-t border-light-bd-default dark:border-dark-bd-default font-bold text-light-txt-primary dark:text-dark-txt-primary">
                        <span>Cash to the operator on the trip</span><span>₱{{ number_format(max(0, $dTotal - $dFirst), 2) }}</span>
                    </div>
                </div>

                <div class="text-sm text-light-txt-body dark:text-dark-txt-body">
                    <p>
                        Operator: <strong>{{ $d->vehicle->user?->name ?? '—' }}</strong>
                        @if (filled($d->vehicle->user?->phone_number))
                            · {{ $d->vehicle->user->phone_number }}
                        @endif
                    </p>
                    @if (filled($d->vehicle->driver_name))
                        <p>Driver: <strong>{{ $d->vehicle->driver_name }}</strong></p>
                    @endif
                </div>

                <div class="flex justify-end pt-2 border-t border-light-bd-default dark:border-dark-bd-default">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost" class="w-full sm:w-auto justify-center font-secondary">Close</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>
</div>