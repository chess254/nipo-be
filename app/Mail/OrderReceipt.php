<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderReceipt extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Order $order) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Your Nipo receipt — {$this->order->order_code}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.order-receipt',
            with: [
                'order' => $this->order->loadMissing(['event', 'tier', 'session', 'user']),
            ],
        );
    }
}
