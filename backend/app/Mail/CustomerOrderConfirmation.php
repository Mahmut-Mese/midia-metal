<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\SiteSetting;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CustomerOrderConfirmation extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Order Confirmation - '.$this->order->order_number,
        );
    }

    public function content(): Content
    {
        $contact = null;
        if ($this->order->payment_status === 'pending' && $this->order->isBankTransfer()
            && ($this->order->bank_transfer_details['provider'] ?? null) === 'manual') {
            $settings = SiteSetting::whereIn('key', ['contact_email', 'contact_phone', 'contact_mobile'])->pluck('value', 'key');
            $phone = trim((string) $settings->get('contact_phone')) ?: trim((string) $settings->get('contact_mobile'));
            $contact = [
                'email' => filter_var(trim((string) $settings->get('contact_email')), FILTER_VALIDATE_EMAIL),
                'phone' => $phone,
                'telephone' => preg_replace('/[^0-9+]/', '', $phone),
            ];
        }

        return new Content(
            view: 'emails.customer-order-confirmation',
            with: ['bankTransferContact' => $contact],
        );
    }
}
