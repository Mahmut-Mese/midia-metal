<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AdminPasswordReset extends Mailable
{
    use Queueable, SerializesModels;

    public $resetUrl;

    public function __construct(public $user, public string $token)
    {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        if (! filter_var($frontendUrl, FILTER_VALIDATE_URL)
            || (! app()->environment('testing', 'local') && ! str_starts_with($frontendUrl, 'https://'))) {
            throw new \RuntimeException('Configure the admin frontend URL before sending reset links.');
        }
        $this->resetUrl = $frontendUrl.'/admin/reset-password#token='.$token.'&email='.urlencode($user->email);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Admin Password Reset Notification',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.admin.password-reset',
            with: [
                'resetUrl' => $this->resetUrl,
            ],
        );
    }
}
