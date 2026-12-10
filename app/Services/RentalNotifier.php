<?php

namespace App\Services;

use App\Events\NotificationEvent;
use App\Mail\OperatorRentalMail;
use App\Mail\PassengerRentalMail;
use App\Mail\RentalRequestReceivedMail;
use App\Mail\VehicleRentalAvailabilityMail;
use App\Models\Notification;
use App\Models\RentalRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\UserNotification;
use App\Support\Peso;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Every rental notification lives here: who is told, the title, and the message.
 *
 * A message is a short first line that says what happened, then one line per detail
 * (request number, service, vehicle, route, trip dates, amounts), then a closing line.
 *   - On the notification page the lines are shown one under the other.
 *   - In the bell and in the list, the lines run together and are cut to fit.
 * So the first line always carries the main news.
 *
 * Written the same way as the top-up and withdrawal notifications
 * (Notification + UserNotification, then a broadcast).
 *
 * Call these AFTER the money or status transaction has committed, inside a try/catch:
 * a notification problem must never undo a payment or a status change.
 */
class RentalNotifier
{
    /** notifications.message is a TEXT column, so this is only a sanity guard. */
    public const MESSAGE_LIMIT = 2000;

    // ------------------------------------------------------------------ passenger -> operator

    /** 1. The passenger sent a request. */
    public function newRequest(RentalRequest $r): void
    {
        $r = $this->prepare($r);

        $lead    = "{$this->passenger($r)} sent you a rental request.";
        $details = [
            ...$this->common($r),
            'Passengers'   => (string) $r->passenger_count,
            'Down payment' => Peso::format($r->down_payment_amount),
            ...$this->notesLine($r),
        ];
        $closing = $r->respond_by ? 'Please reply by ' . $r->respond_by->format('M d, g:i A') . '.' : null;

        $this->send(
            [$this->operatorId($r)],
            'New rental request',
            $this->compose($lead, $details, $closing),
            $this->meta($r, 'request_sent'),
        );

        $this->emailOperatorOfNewRequest($r, $lead, $details, $closing);
    }

    /**
     * Same news, by email, to the operator who owns the vehicle.
     * Sent right away (one email, no queue worker needed). A mail problem is only logged:
     * the request and the web notification are already saved.
     */
    private function emailOperatorOfNewRequest(RentalRequest $r, string $lead, array $details, ?string $closing): void
    {
        try {
            $operator = $r->vehicle->user;
            $email    = $operator?->email_address;

            if (! $operator || blank($email) || str_ends_with($email, '@deleted.local')) {
                return;
            }

            $url = Route::has('rental-request-review')
                ? route('rental-request-review', ['rentalRequest' => $r->id])
                : (Route::has('rental-details') ? route('rental-details', ['vehicle' => $r->vehicle_id]) : null);

            Mail::to($email)->send(new RentalRequestReceivedMail(
                $operator->name,
                "New rental request for {$r->vehicle->plate_number}",
                $lead,
                $details,
                $closing,
                $url,
            ));
        } catch (\Throwable $e) {
            Log::warning('New-request email to operator failed', ['request_id' => $r->id, 'error' => $e->getMessage()]);
        }
    }

    /** 4. The passenger accepted the quote. */
    public function quoteAccepted(RentalRequest $r): void
    {
        $r = $this->prepare($r);

        $this->notifyOperator(
            $r,
            'Quote accepted',
            "{$this->passenger($r)} accepted your quote.",
            [
                ...$this->common($r),
                'Full payment' => Peso::format($r->quoted_total),
                'Down payment' => Peso::format($r->quoted_first_payment) . ' (waiting for payment)',
            ],
            $r->hold_expires_at ? 'The dates are held until ' . $r->hold_expires_at->format('M d, g:i A') . ' while the down payment is paid.' : null,
            $this->meta($r, 'quote_accepted'),
        );
    }

    /** 5. The passenger declined the quote. */
    public function quoteDeclined(RentalRequest $r): void
    {
        $r = $this->prepare($r);

        $this->notifyOperator(
            $r,
            'Quote declined',
            "{$this->passenger($r)} declined your quote.",
            [...$this->common($r), 'Full payment' => Peso::format($r->quoted_total)],
            'The request is closed.',
            $this->meta($r, 'quote_declined'),
        );
    }

    /** The passenger cancelled before paying. */
    public function requestCancelled(RentalRequest $r, bool $heldDates): void
    {
        $r = $this->prepare($r);

        $this->notifyOperator(
            $r,
            'Request cancelled',
            "{$this->passenger($r)} cancelled the request.",
            $this->common($r),
            $heldDates ? 'The dates that were held are free again.' : null,
            $this->meta($r, 'request_cancelled'),
        );
    }

    // ------------------------------------------------------------------ operator -> passenger

    /** 2. The operator sent a quote. */
    public function quoteSent(RentalRequest $r): void
    {
        $r = $this->prepare($r);

        $balance = max(0, (float) $r->quoted_total - (float) $r->quoted_first_payment);

        $this->notifyPassenger(
            $r,
            'Quote received',
            "{$this->operator($r)} sent you a quote.",
            [
                ...$this->common($r),
                'Full payment'               => Peso::format($r->quoted_total),
                'Down payment (pay online)'  => Peso::format($r->quoted_first_payment),
                'Balance (cash on the trip)' => Peso::format($balance),
                ...(filled($r->quote_note) ? ['Note' => $r->quote_note] : []),
            ],
            $r->quote_expires_at ? 'Please answer before ' . $r->quote_expires_at->format('M d, g:i A') . '.' : null,
            $this->meta($r, 'quote_sent'),
        );
    }

    /** 3. The operator declined the request. */
    public function requestDeclined(RentalRequest $r): void
    {
        $r = $this->prepare($r);

        $this->notifyPassenger(
            $r,
            'Request declined',
            "{$this->operator($r)} declined your request.",
            [
                ...$this->common($r),
                ...(filled($r->status_reason) ? ['Reason' => $r->status_reason] : []),
            ],
            'You can send a new request for other dates or another vehicle.',
            $this->meta($r, 'request_declined'),
        );
    }

    // ------------------------------------------------------------------ payment

    /** 6. The down payment arrived and the booking is confirmed. */
    public function bookingConfirmed(RentalRequest $r, float $amount): void
    {
        $r = $this->prepare($r);

        $balance = Peso::format(max(0, (float) $r->quoted_total - $amount));
        $meta    = $this->meta($r, 'payment_received', ['amount' => $amount]);

        $this->notifyOperator(
            $r,
            'Down payment received',
            "{$this->passenger($r)} paid the down payment. The booking is confirmed.",
            [
                ...$this->common($r),
                'Down payment received'      => Peso::format($amount) . ' (credited to your card)',
                'Full payment'               => Peso::format($r->quoted_total),
                'Balance (cash on the trip)' => $balance,
            ],
            null,
            $meta,
        );

        $this->send(
            [$r->passenger_id],
            'Booking confirmed',
            $this->compose(
                'Your down payment was received. Your booking is confirmed.',
                [
                    ...$this->common($r),
                    'Operator'     => $this->operator($r),
                    'Down payment' => Peso::format($amount) . ' (paid)',
                    'Full payment' => Peso::format($r->quoted_total),
                ],
                "Please pay the balance of {$balance} in cash to the operator on the trip.",
            ),
            $meta,
        );
    }

    /** The operator marked a confirmed booking as finished. */
    public function bookingCompleted(RentalRequest $r): void
    {
        $r = $this->prepare($r);

        $this->notifyPassenger(
            $r,
            'Booking finished',
            'The operator marked your booking as finished. Thank you for renting with us.',
            [
                ...$this->common($r),
                'Operator'     => $this->operator($r),
                'Full payment' => Peso::format($r->quoted_total),
            ],
            null,
            $this->meta($r, 'booking_completed'),
        );
    }

    /** Money arrived but the booking could not be confirmed. An admin must look at it. */
    public function needsReview(RentalRequest $r, float|int|string|null $amount, string $problem): void
    {
        $r = $this->prepare($r);

        $meta = $this->meta($r, 'payment_needs_review', ['amount' => $amount, 'problem' => $problem]);

        $this->send(
            User::where('role', 'admin')->pluck('id')->all(),
            'Rental payment needs review',
            $this->compose(
                'A rental payment was received but could not be confirmed.',
                [
                    'Amount paid' => Peso::format($amount),
                    'Passenger'   => $this->passenger($r),
                    ...$this->common($r),
                    'Problem'     => $problem,
                ],
                'Please check it in PayMongo and refund it if needed.',
            ),
            $meta,
        );

        $this->send(
            [$r->passenger_id],
            'Payment received, booking not confirmed',
            $this->compose(
                'We received your payment but could not confirm the booking automatically.',
                [...$this->common($r), 'Amount paid' => Peso::format($amount)],
                'The admin will review it.',
            ),
            $meta,
        );
    }

    // ------------------------------------------------------------------ expiry

    /**
     * 7. A time limit passed. Both sides are told that the request is now Expired.
     *
     * @param  string  $stage  pending (operator did not reply) | quoted (passenger did not accept) | payment (passenger did not pay)
     */
    public function requestExpired(RentalRequest $r, string $stage): void
    {
        $r = $this->prepare($r);

        $meta   = $this->meta($r, 'request_expired', ['stage' => $stage]);
        $common = $this->common($r);
        $ref    = $this->ref($r);

        if ($stage === 'quoted') {
            $this->send([$r->passenger_id], 'Quote expired',
                $this->compose("{$ref} has expired because the quote was not accepted in time.",
                    [...$common, 'Full payment' => Peso::format($r->quoted_total)],
                    'You can send a new request.'),
                $meta);

            $this->send([$this->operatorId($r)], 'Quote expired',
                $this->compose("{$ref} has expired because {$this->passenger($r)} did not accept your quote in time.",
                    [...$common, 'Full payment' => Peso::format($r->quoted_total)]),
                $meta);

            return;
        }

        if ($stage === 'payment') {
            $down = Peso::format($r->quoted_first_payment ?? $r->down_payment_amount);

            $this->send([$this->operatorId($r)], 'Booking not paid',
                $this->compose("{$ref} has expired because the down payment was not paid on time.",
                    [
                        'Passenger' => $this->passenger($r),
                        ...$common,
                        'Down payment' => "{$down} (not received)",
                    ],
                    'The dates are free again.'),
                $meta);

            $this->send([$r->passenger_id], 'Payment time passed',
                $this->compose("{$ref} has expired because the down payment was not paid on time.",
                    [...$common, 'Down payment' => "{$down} (not received)"],
                    'The dates were released. You can send a new request.'),
                $meta);

            return;
        }

        // pending: the operator never replied
        $this->send([$r->passenger_id], 'Request expired',
            $this->compose("{$ref} has expired because {$this->operator($r)} did not reply in time.",
                $common,
                'You can send a new request.'),
            $meta);

        $this->send([$this->operatorId($r)], 'Request expired',
            $this->compose("{$ref} from {$this->passenger($r)} has expired because you did not reply in time.", $common),
            $meta);
    }

    /** Another passenger paid first, so this passenger's open request can no longer be served. */
    public function lostToAnotherBooking(RentalRequest $r): void
    {
        $r = $this->prepare($r);

        $this->send(
            [$r->passenger_id],
            'Request expired',
            $this->compose(
                "{$this->ref($r)} has expired because another passenger booked this vehicle for those dates.",
                $this->common($r),
                'You can send a new request for other dates.',
            ),
            $this->meta($r, 'lost_to_other_booking'),
        );
    }

    // ------------------------------------------------------------------ operator rental switch

    /**
     * The operator turned a vehicle's renting switch on or off. Tells every admin, right away.
     * Passengers are told later by BroadcastVehicleRentalSwitch (delayed, so quick flips do not spam).
     */
    public function rentalSwitchedForAdmins(Vehicle $v, bool $on): void
    {
        $v->loadMissing(['user', 'route_list']);
        $operator = $v->user?->name ?? 'An operator';

        $this->send(
            User::where('role', 'admin')->pluck('id')->all(),
            $on ? 'Vehicle opened for renting' : 'Vehicle closed for renting',
            $this->compose(
                $on ? "{$operator} switched a vehicle ON for renting."
                    : "{$operator} switched a vehicle OFF for renting.",
                ['Operator' => $operator, ...$this->vehicleDetails($v)],
            ),
            $this->vehicleMeta($v, $on ? 'rental_switched_on' : 'rental_switched_off', ['operator_id' => $v->user_id]),
        );
    }

    /**
     * Web app: every passenger gets the notification, right away (no queue worker needed).
     *   ON : a vehicle is available, with its details.
     *   OFF: the vehicle takes no new requests; bookings with a paid down payment continue.
     */
    public function rentalSwitchedForPassengers(Vehicle $v, bool $on): void
    {
        $v->loadMissing(['route_list', 'offeredEventRates.eventType']);
        [$lead, $closing] = $this->passengerWording($on);

        $this->send(
            $this->eligiblePassengers()->pluck('id')->all(),
            $on ? 'Vehicle available for renting' : 'Vehicle not available for renting',
            $this->compose($lead, [...$this->vehicleDetails($v), 'Services' => $this->servicesLine($v)], $closing),
            $this->vehicleMeta($v, $on ? 'vehicle_available' : 'vehicle_unavailable'),
        );
    }

    /**
     * Email: one queued mail per passenger (never CC/BCC, so addresses stay private).
     * Called from BroadcastVehicleRentalSwitch, after the debounce delay.
     */
    public function rentalSwitchedEmails(Vehicle $v, bool $on): void
    {
        $v->loadMissing(['route_list', 'offeredEventRates.eventType']);
        [$lead, $closing] = $this->passengerWording($on);

        $details  = $this->vehicleDetails($v);
        $services = $this->servicesLine($v);

        try {
            $this->eligiblePassengers()->select('id', 'name', 'email_address')
                ->chunkById(200, function ($chunk) use ($on, $lead, $closing, $details, $services) {
                    foreach ($chunk as $user) {
                        Mail::to($user->email_address)->queue(
                            new VehicleRentalAvailabilityMail($user->name, $on, $lead, $closing, $details, $services)
                        );
                    }
                });
        } catch (\Throwable $e) {
            Log::warning('Vehicle availability emails failed', ['vehicle_id' => $v->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{0: string, 1: string} lead line, closing line */
    private function passengerWording(bool $on): array
    {
        return $on
            ? ['A vehicle is now available for renting.',
               'Open Rent a Vehicle to see it and send a request.']
            : ['A vehicle is no longer accepting new rental requests.',
               'If you already paid the down payment for this vehicle, your booking continues as agreed.'];
    }

    // ------------------------------------------------------------------ passenger: web + email

    /**
     * Tells ONE passenger the same thing twice: a web notification and an email with the
     * same words. The email has no buttons, only the message.
     *
     * @param  array<string, mixed>  $details  label => value lines (empty values are skipped)
     */
    private function notifyPassenger(
        RentalRequest $r,
        string $title,
        string $lead,
        array $details,
        ?string $closing,
        array $metadata,
    ): void {
        $this->send([$r->passenger_id], $title, $this->compose($lead, $details, $closing), $metadata);

        // One email, sent right away (like the password OTP mail). A mail problem is only logged:
        // the web notification above is already saved.
        try {
            $passenger = $r->passenger;
            $email     = $passenger?->email_address;

            if (! $passenger || $passenger->isDeleted() || blank($email) || str_ends_with($email, '@deleted.local')) {
                return;
            }

            Mail::to($email)->send(new PassengerRentalMail(
                $passenger->name,
                $title,
                $lead,
                array_filter($details, fn ($value) => filled($value)),
                $closing,
            ));
        } catch (\Throwable $e) {
            Log::warning('Rental email to passenger failed', ['request_id' => $r->id, 'title' => $title, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Tells the vehicle's operator the same thing twice: a web notification and an email with
     * the same words. The email has no buttons, only the message.
     *
     * @param  array<string, mixed>  $details  label => value lines (empty values are skipped)
     */
    private function notifyOperator(
        RentalRequest $r,
        string $title,
        string $lead,
        array $details,
        ?string $closing,
        array $metadata,
    ): void {
        $this->send([$this->operatorId($r)], $title, $this->compose($lead, $details, $closing), $metadata);

        // One email, sent right away. A mail problem is only logged: the web notification is already saved.
        try {
            $operator = $r->vehicle->user;
            $email    = $operator?->email_address;

            if (! $operator || blank($email) || str_ends_with($email, '@deleted.local')) {
                return;
            }

            Mail::to($email)->send(new OperatorRentalMail(
                $operator->name,
                $title,
                $lead,
                array_filter($details, fn ($value) => filled($value)),
                $closing,
            ));
        } catch (\Throwable $e) {
            Log::warning('Rental email to operator failed', ['request_id' => $r->id, 'title' => $title, 'error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------ sending

    /** @param list<int|null> $userIds */
    public function send(array $userIds, string $title, string $message, array $metadata = []): void
    {
        $userIds = array_values(array_unique(array_filter($userIds)));

        if ($userIds === []) {
            return;
        }

        $notification = Notification::create([
            'type'     => 'Rental',
            'title'    => $title,
            'message'  => Str::limit($message, self::MESSAGE_LIMIT, '…'),
            'metadata' => $metadata,
        ]);

        foreach ($userIds as $userId) {
            UserNotification::create([
                'notification_id' => $notification->id,
                'user_id'         => $userId,
            ]);
        }

        try {
            broadcast(new NotificationEvent());
        } catch (\Throwable $e) {
            Log::warning('Rental notification saved but broadcast failed', ['error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------ wording helpers

    /**
     * Passengers are the users whose role is "commuter". Only accounts that can actually
     * receive the news: they can log in (password set), have a real email address, and
     * are neither deleted (their email is anonymised to @deleted.local) nor suspended.
     */
    private function eligiblePassengers()
    {
        return User::query()
            ->where('role', 'commuter')
            ->whereNotNull('password')
            ->whereDoesntHave('userStatus', fn ($q) => $q
                ->where('is_deleted', true)
                ->orWhere('status', 'suspended'))
            ->whereNotNull('email_address')
            ->where('email_address', 'not like', '%@deleted.local');
    }

    private function vehicleDetails(Vehicle $v): array
    {
        return [
            'Vehicle' => "{$v->plate_number} ({$v->vehicle_type})",
            'Seats'   => $v->total_seats ? (string) $v->total_seats : null,
            'Route'   => $v->route_list?->terminal ? 'Iriga → ' . $v->route_list->terminal : null,
        ];
    }

    /** "Wedding (down payment ₱1,500); Funeral (down payment ₱1,000)" */
    private function servicesLine(Vehicle $v): ?string
    {
        return $v->offeredEventRates
            ->map(fn ($rate) => $rate->eventType->name . ' (down payment ' . Peso::format($rate->down_payment_amount) . ')')
            ->implode('; ') ?: null;
    }

    private function vehicleMeta(Vehicle $v, string $event, array $extra = []): array
    {
        return array_merge([
            'event'        => $event,
            'vehicle_id'   => $v->id,
            'plate_number' => $v->plate_number,
            'vehicle_type' => $v->vehicle_type,
        ], $extra);
    }

    private function prepare(RentalRequest $r): RentalRequest
    {
        return $r->loadMissing(['vehicle.user', 'passenger']);
    }

    /**
     * The number shown in every message ("#12"). When a transaction number is added later,
     * change it here and every notification follows.
     */
    private function number(RentalRequest $r): string
    {
        return "#{$r->id}";
    }

    private function ref(RentalRequest $r): string
    {
        return 'Request ' . $this->number($r);
    }

    /** First line, detail lines, closing line. */
    private function compose(string $lead, array $details, ?string $closing = null): string
    {
        $lines = [$lead];

        foreach ($details as $label => $value) {
            if (filled($value)) {
                $lines[] = "{$label}: {$value}";
            }
        }

        if ($closing) {
            $lines[] = $closing;
        }

        return implode("\n", $lines);
    }

    /** Which request, which service, which vehicle, which route, which dates. */
    private function common(RentalRequest $r): array
    {
        $v = $r->vehicle;

        return [
            'Request' => $this->number($r),
            'Service' => $r->event_name,
            'Vehicle' => "{$v->plate_number} ({$v->vehicle_type})",
            'From'    => $this->place($r->pickup_municipality, $r->pickup_barangay, $r->pickup_details),
            'To'      => $this->place($r->destination_municipality, $r->destination_barangay, $r->destination_details),
            'Trip'    => $this->when($r),
        ];
    }

    private function notesLine(RentalRequest $r): array
    {
        return filled($r->notes) ? ['Notes' => Str::limit($r->notes, 200)] : [];
    }

    /** "Iriga City, Brgy. San Roque, in front of the church" */
    private function place(?string $municipality, ?string $barangay, ?string $details): string
    {
        return collect([$municipality, filled($barangay) ? "Brgy. {$barangay}" : null, $details])
            ->filter()
            ->implode(', ');
    }

    private function when(RentalRequest $r): string
    {
        return $r->tripLabel();
    }

    private function passenger(RentalRequest $r): string
    {
        $p = $r->passenger;

        return ($p && ! $p->isDeleted()) ? $p->name : 'A passenger';
    }

    private function operator(RentalRequest $r): string
    {
        return $r->vehicle->user?->name ?? 'The operator';
    }

    private function operatorId(RentalRequest $r): ?int
    {
        return $r->vehicle->user_id;
    }

    /** Everything the message says, in structured form (the notification page uses rental_request_id for its link). */
    private function meta(RentalRequest $r, string $event, array $extra = []): array
    {
        return array_merge([
            'event'             => $event,
            'rental_request_id' => $r->id,
            'reference'         => $this->ref($r),
            'status'            => $r->status->value,
            'vehicle_id'        => $r->vehicle_id,
            'plate_number'      => $r->vehicle->plate_number,
            'service'           => $r->event_name,
            'pickup'            => $this->place($r->pickup_municipality, $r->pickup_barangay, $r->pickup_details),
            'destination'       => $this->place($r->destination_municipality, $r->destination_barangay, $r->destination_details),
            'trip_start'        => $r->trip_start_at->toDateTimeString(),
            'trip_end'          => $r->trip_end_at->toDateTimeString(),
            'whole_day'         => (bool) $r->whole_day,
            'passenger_count'   => $r->passenger_count,
            'down_payment'      => $r->quoted_first_payment ?? $r->down_payment_amount,
            'full_payment'      => $r->quoted_total,
        ], $extra);
    }
}