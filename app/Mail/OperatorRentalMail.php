<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Emails an operator the same message as their web notification (quote accepted or
 * declined, request cancelled, down payment received). Message only: no buttons or links.
 * Same inline-HTML format as WelcomeUserMail. Not queued: sent immediately.
 */
class OperatorRentalMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string, string|null> $details */
    public function __construct(
        public string $name,
        public string $title,
        public string $lead,
        public array $details,
        public ?string $closing = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'SMART ICCT - ' . $this->title);
    }

    public function content(): Content
    {
        $name  = e($this->name);
        $title = e($this->title);
        $lead  = e($this->lead);

        $rows = '';
        foreach ($this->details as $label => $value) {
            $rows .= "<p style='margin: 0 0 10px 0;'><strong>" . e($label) . ":</strong> " . e($value) . "</p>";
        }

        $detailsBlock = $rows !== ''
            ? "<div style='background: #f3f4f6; padding: 15px; border-radius: 8px; margin-top: 15px;'>{$rows}</div>"
            : '';

        $closingBlock = filled($this->closing)
            ? "<p style='margin-top: 20px;'>" . e($this->closing) . "</p>"
            : '';

        return new Content(
            htmlString: "
            <div style='font-family: sans-serif; padding: 20px; color: #333;'>
                <h2>{$title}</h2>
                <p>Hi {$name},</p>
                <p>{$lead}</p>

                {$detailsBlock}
                {$closingBlock}

                <p style='margin-top: 20px; color: #6b7280; font-size: 13px;'>SMART ICCT</p>
            </div>"
        );
    }
}