<x-mail::message>
# {{ $invitation ? 'Welcome to Midia Metal' : 'Set up your authenticator' }}

@if ($invitation)
A Super Admin invited you to Midia Metal Admin. Open the link below to choose your password and connect your authenticator app.
@else
Sign in with your existing email and password to connect your authenticator app.
@endif

<x-mail::button :url="$activationUrl">
{{ $invitation ? 'Accept invitation' : 'Continue to sign in' }}
</x-mail::button>

@unless ($invitation)
If you already have the activation screen open, enter this code there instead.

**{{ $activationCode }}**
@endunless

This link works once and expires in 15 minutes. Use only the most recent email. Keep it private.

If you did not expect this email, contact a Super Admin before continuing.
</x-mail::message>
