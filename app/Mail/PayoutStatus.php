<?php

namespace App\Mail;

use App\Models\Payout;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PayoutStatus extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Payout $payout) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Payout #{$this->payout->id} {$this->payout->status}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.payout-status',
            with: ['payout' => $this->payout->loadMissing(['event', 'user'])],
        );
    }
}
