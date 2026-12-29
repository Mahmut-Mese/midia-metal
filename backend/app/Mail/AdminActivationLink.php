<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use RuntimeException;

final class AdminActivationLink extends Mailable
{
    public readonly string $activationUrl;

    public function __construct(#[\SensitiveParameter] public readonly string $activationCode, public readonly bool $invitation)
    {
        $origin = rtrim((string) config('app.frontend_url'), '/');
        if (! filter_var($origin, FILTER_VALIDATE_URL) || parse_url($origin, PHP_URL_USER) !== null
            || parse_url($origin, PHP_URL_QUERY) !== null || parse_url($origin, PHP_URL_FRAGMENT) !== null
            || (! app()->environment('local', 'testing') && ! str_starts_with($origin, 'https://'))) {
            throw new RuntimeException('Configure a secure staff sign-in URL.');
        }
        $this->activationUrl = $origin.'/admin/login#'.($invitation ? 'invite' : 'activation').'='.$activationCode;
    }

    public function envelope(): Envelope
    {
        $prefix = app()->environment('qa') ? '[QA] ' : '';

        return new Envelope(subject: $prefix.($this->invitation ? 'Set up your Midia Metal staff account' : 'Activate your Midia Metal authenticator'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.admin.activation');
    }
}
