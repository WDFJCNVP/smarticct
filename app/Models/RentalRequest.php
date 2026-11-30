<?php

namespace App\Models;

use App\Enums\RentalRequestStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Carbon;

class RentalRequest extends Model
{
    protected $fillable = [
        'passenger_id',
        'vehicle_id',
        'vehicle_event_rate_id',
        'event_name',
        'down_payment_amount',
        'quoted_first_payment',
        'pickup_municipality',
        'pickup_barangay',
        'pickup_details',
        'destination_municipality',
        'destination_barangay',
        'destination_details',
        'trip_start_at',
        'trip_end_at',
        'whole_day',
        'passenger_count',
        'notes',
        'status',
        'status_reason',
        'respond_by',
        'quoted_total',
        'quote_note',
        'quoted_at',
        'quote_expires_at',
        'quote_accepted_at',
        'hold_expires_at',
        'confirmed_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => RentalRequestStatus::class,
            'down_payment_amount' => 'decimal:2',
            'quoted_first_payment' => 'decimal:2',
            'quoted_total' => 'decimal:2',
            'passenger_count' => 'integer',
            'trip_start_at' => 'datetime',
            'trip_end_at' => 'datetime',
            'whole_day' => 'boolean',
            'respond_by' => 'datetime',
            'quoted_at' => 'datetime',
            'quote_expires_at' => 'datetime',
            'quote_accepted_at' => 'datetime',
            'hold_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * One readable line for the trip, used by every page and notification:
     *   whole day  -> "Dec 05 · Whole day"  /  "Dec 05 – Dec 07 · Whole day"
     *   with times -> "Dec 05, 8:00 AM – 5:00 PM"  /  "Dec 05, 8:00 AM – Dec 07, 5:00 PM"
     */
    public function tripLabel(): string
    {
        $start = $this->trip_start_at;
        $end   = $this->trip_end_at;

        if ($this->whole_day) {
            $day = fn (Carbon $d) => $d->format($d->isCurrentYear() ? 'M d' : 'M d, Y');

            return ($start->isSameDay($end) ? $day($start) : $day($start) . ' – ' . $day($end)) . ' · Whole day';
        }

        $full = fn (Carbon $d) => $d->format($d->isCurrentYear() ? 'M d, g:i A' : 'M d, Y g:i A');

        return $start->isSameDay($end)
            ? $full($start) . ' – ' . $end->format('g:i A')
            : $full($start) . ' – ' . $full($end);
    }

    /**
     * Past its deadline (or its trip start) but not yet marked Expired by the clean-up job.
     * Pages use this so a lapsed request already reads "Expired" on both sides.
     */
    public function isLapsed(): bool
    {
        $deadline = match ($this->status) {
            RentalRequestStatus::Pending         => $this->respond_by,
            RentalRequestStatus::Quoted          => $this->quote_expires_at,
            RentalRequestStatus::AwaitingPayment => $this->hold_expires_at,
            default                              => false,
        };

        if ($deadline === false) {
            return false;
        }

        return ($deadline && $deadline->isPast()) || $this->trip_start_at->isPast();
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function eventRate(): BelongsTo
    {
        return $this->belongsTo(VehicleEventRate::class, 'vehicle_event_rate_id');
    }

    /** Checkout attempts for the first payment (a request can have several). */
    public function payments(): HasMany
    {
        return $this->hasMany(RentalPayment::class);
    }

    /** The operator who owns the requested vehicle. */
    public function operator(): HasOneThrough
    {
        return $this->hasOneThrough(
            User::class,     // related
            Vehicle::class,  // through
            'id',            // vehicles.id        (through key)
            'id',            // users.id           (related key)
            'vehicle_id',    // rental_requests.vehicle_id (local key)
            'user_id'        // vehicles.user_id   (through local key)
        );
    }

    public function scopeForPassenger(Builder $query, User|int $user): Builder
    {
        return $query->where('passenger_id', $user instanceof User ? $user->id : $user);
    }

    /**
     * Requests that currently reserve dates: confirmed bookings, plus holds that
     * are still inside their payment window. An expired hold stops blocking the
     * moment hold_expires_at passes, even before the scheduled job updates its status.
     */
    public function scopeBlockingDates(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('status', RentalRequestStatus::Confirmed->value)
                ->orWhere(function (Builder $q) {
                    $q->where('status', RentalRequestStatus::AwaitingPayment->value)
                        ->where('hold_expires_at', '>', now());
                });
        });
    }

    /** Requests overlapping the given window. */
    public function scopeOverlapping(Builder $query, $from, $to): Builder
    {
        return $query->where('trip_start_at', '<', $to)
            ->where('trip_end_at', '>', $from);
    }
}