<x-mail-layout>
<h2 style="font-size: 18px; font-weight: 600;">
@php
    // Blade only treats `@` as a directive when the preceding character is NOT a word
    // character — the rule that keeps `foo@bar.com` from compiling. `Good Morning@if(...)`
    // therefore stayed literal text while its `@endif` still compiled, leaving an
    // unmatched endif that broke the enclosing if/elseif/else. The whole view failed to
    // parse, so every mail using it threw instead of sending.
    //
    // Build the greeting in one expression instead, so no directive ever sits against a
    // word. delinkify() returns '' for a null or empty name, which is what makes the
    // no-name case fall through to the bare greeting.
    $greeting  = $currentHour < 12 ? 'Good Morning' : ($currentHour < 18 ? 'Good Afternoon' : 'Good Evening');
    $recipient = \Fleetbase\Support\Utils::delinkify($user?->name);
@endphp
{{ $recipient === '' ? $greeting : $greeting . ', ' . $recipient }}!
</h2>

@if($content)
{!! $content !!}
@elseif($type === 'email_verification')
{{-- The first email a new account gets, so it is also the welcome. --}}
Welcome to {{ $appName }}. Type this code to confirm your email. It works for one hour.
<br />
<br />
<span style="display: inline-block; font-size: 28px; font-weight: 700; letter-spacing: 0.12em;">{{ $code }}</span>
<br />
<br />
@else
Use the code below to confirm it is you.
<br />
<br />
Your verification code: <code>{{ $code }}</code>
<br />
@endif

@if($type === 'email_verification')
@component('mail::button', ['url' => \Fleetbase\Support\Utils::consoleUrl('onboard', ['step' => 'verify-email', 'session' => base64_encode($user->uuid), 'code' => $code ])])
Confirm my email
@endcomponent

<span style="color: #6b7280; font-size: 13px;">Not you? Ignore this email and nothing happens.</span>
@endif

</x-mail-layout>
