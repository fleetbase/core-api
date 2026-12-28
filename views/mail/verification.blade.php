@php
    // delinkify() already escapes, so names are printed raw. They sit inside <p>, where
    // Markdown is not read, so a name cannot add a link or formatting of its own.
    $recipient = \Fleetbase\Support\Utils::delinkify($user?->name) ?: 'there';
@endphp
<x-mail-layout>
@if($type === 'email_verification' && !$content)
# Confirm your email
@endif

<p>Hi {!! $recipient !!},</p>

@if($content)
{!! $content !!}
@else
@if($type === 'email_verification')
{{-- The first email a new account gets, so it is also the welcome. --}}
<p>Welcome to {{ $appName }}. Enter this code to confirm your email address:</p>
@else
<p>Enter this code to confirm it is you:</p>
@endif

<p style="font-size: 30px; font-weight: 700; letter-spacing: 6px; line-height: 1.3; color: #18181b;">{{ $code }}</p>

@if($expiresIn)
<p>The code works for {{ $expiresIn }}.</p>
@endif
@endif

@if($type === 'email_verification')
<x-mail::button :url="\Fleetbase\Support\Utils::consoleUrl('onboard', ['step' => 'verify-email', 'session' => base64_encode($user->uuid), 'code' => $code])">
Confirm my email
</x-mail::button>

<p style="color: #6b7280; font-size: 13px;">Not you? Ignore this email and nothing happens.</p>
@elseif(!$content)
<p style="color: #6b7280; font-size: 13px;">Not you? Do not share this code with anyone, and change your password.</p>
@endif
</x-mail-layout>
