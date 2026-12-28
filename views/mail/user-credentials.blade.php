@php
    // delinkify() already escapes, so the name is printed raw, inside <p> where Markdown is not read.
    $recipient = \Fleetbase\Support\Utils::delinkify($user?->name) ?: 'there';
@endphp
<x-mail-layout>
# Your sign-in details

<p>Hi {!! $recipient !!},</p>

<p>Use these details to sign in to {{ config('app.name') }}:</p>

<p>
Email: <strong>{{ $user->email }}</strong><br />
Password: <strong>{{ $plaintextPassword }}</strong>
</p>

<x-mail::button :url="\Fleetbase\Support\Utils::consoleUrl('auth/login')">
Sign in
</x-mail::button>

<p style="color: #6b7280; font-size: 13px;">Change this password after you sign in.</p>
</x-mail-layout>
