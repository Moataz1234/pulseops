<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class IncidentAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * Create a new message instance.
     *
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public array $payload,
        public string $incidentUrl
    ) {
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $severity = strtoupper((string) ($this->payload['severity'] ?? 'INFO'));
        $eventLabel = match ($this->payload['event_type'] ?? '') {
            'incident_opened' => 'Opened',
            'incident_reopened' => 'Reopened',
            'incident_resolved' => 'Resolved',
            default => 'Alert',
        };
        $title = (string) ($this->payload['incident_title'] ?? 'Incident');

        return new Envelope(
            subject: "[PulseOps][{$severity}] Incident {$eventLabel}: {$title}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.incident-alert',
            with: [
                'payload' => $this->payload,
                'incidentUrl' => $this->incidentUrl,
            ],
        );
    }
}
