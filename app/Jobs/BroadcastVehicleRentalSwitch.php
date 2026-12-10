<?php

namespace App\Jobs;

use App\Enums\RentalStatus;
use App\Models\Vehicle;
use App\Services\RentalNotifier;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Emails every passenger that a vehicle was switched on or off for renting.
 *
 * The web notification is sent immediately by the page; only the emails wait here.
 * Dispatched with a short delay. When it runs, it checks the vehicle is still in the state it
 * was queued for: if the operator flipped it back in the meantime, nothing is sent.
 * ShouldBeUnique stops a second identical job while one is still waiting.
 */
class BroadcastVehicleRentalSwitch implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $vehicleId, public bool $on) {}

    public function uniqueId(): string
    {
        return $this->vehicleId . '-' . ($this->on ? 'on' : 'off');
    }

    public function handle(RentalNotifier $notifier): void
    {
        $vehicle = Vehicle::find($this->vehicleId);

        // Gone, or flipped back before we ran: nothing to announce.
        if (! $vehicle || ($vehicle->rental_status === RentalStatus::Active) !== $this->on) {
            return;
        }

        $notifier->rentalSwitchedEmails($vehicle, $this->on);
    }
}