<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an operator that a passenger sent a rental request for one of their vehicles.
 * Same inline-HTML format as WelcomeUserMail. Deliberately NOT queued: sent immediately.
 */
class RentalRequestReceivedMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string, string|null> $details */
    public function __construct(
        public string $name,
        public string $mailSubject,
        public string $lead,
        public array $details,
        public ?string $closing,
        public ?string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'SMART ICCT - ' . $this->mailSubject);
    }

    public function content(): Content
    {
        $name = e($this->name);
        $lead = e($this->lead);

        $rows = '';
        foreach (array_filter($this->details) as $label => $value) {
            $rows .= "<p style='margin: 0 0 10px 0;'><strong>" . e($label) . ":</strong> " . e($value) . "</p>";
        }

        $closingBlock = filled($this->closing)
            ? "<p style='margin-top: 20px;'>" . e($this->closing) . "</p>"
            : '';

        $buttonBlock = filled($this->url)
            ? "<p style='margin-top: 20px;'><a href='" . e($this->url) . "' style='background: #2563eb; color: #ffffff; padding: 10px 18px; border-radius: 6px; text-decoration: none; font-weight: bold; display: inline-block;'>Review request</a></p>"
            : '';

        return new Content(
            htmlString: "
            <div style='font-family: sans-serif; padding: 20px; color: #333;'>
                <h2>New rental request</h2>
                <p>Hi {$name},</p>
                <p>{$lead}</p>

                <div style='background: #f3f4f6; padding: 15px; border-radius: 8px; margin-top: 15px;'>
                    {$rows}
                </div>

                {$closingBlock}
                {$buttonBlock}
                <p style='margin-top: 20px;'>You can send a quote or decline the request from the Rentals page.</p>
                <p style='margin-top: 20px; color: #6b7280; font-size: 13px;'>SMART ICCT</p>
            </div>"
        );
    }
}