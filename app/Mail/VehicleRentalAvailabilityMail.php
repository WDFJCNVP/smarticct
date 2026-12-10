<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells a passenger that a vehicle was switched on or off for renting.
 * Same inline-HTML format as WelcomeUserMail. Queued, because it goes to many passengers.
 * Takes plain values (not the Vehicle model) so nothing is re-queried for each passenger.
 */
class VehicleRentalAvailabilityMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param array<string, string|null> $details */
    public function __construct(
        public string $name,
        public bool $available,
        public string $lead,
        public string $closing,
        public array $details,
        public ?string $services,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->available
                ? 'SMART ICCT - A Vehicle Is Now Available for Renting'
                : 'SMART ICCT - A Vehicle Is No Longer Accepting Rental Requests',
        );
    }

    public function content(): Content
    {
        $name    = e($this->name);
        $lead    = e($this->lead);
        $closing = e($this->closing);
        $title   = $this->available ? 'Vehicle available for renting' : 'Vehicle not available for renting';

        $rows = '';
        foreach (array_filter([...$this->details, 'Services' => $this->services]) as $label => $value) {
            $rows .= "<p style='margin: 0 0 10px 0;'><strong>" . e($label) . ":</strong> " . e($value) . "</p>";
        }

        return new Content(
            htmlString: "
            <div style='font-family: sans-serif; padding: 20px; color: #333;'>
                <h2>{$title}</h2>
                <p>Hi {$name},</p>
                <p>{$lead}</p>

                <div style='background: #f3f4f6; padding: 15px; border-radius: 8px; margin-top: 15px;'>
                    {$rows}
                </div>

                <p style='margin-top: 20px;'>{$closing}</p>
                <p style='margin-top: 20px; color: #6b7280; font-size: 13px;'>SMART ICCT</p>
            </div>"
        );
    }
}