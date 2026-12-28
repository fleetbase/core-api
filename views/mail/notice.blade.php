{{-- A MailMessage in the Fleetbase mail layout: ->markdown('fleetbase::mail.notice'). --}}
<x-mail-layout>
@isset($greeting)
<p>{{ $greeting }}</p>
@endisset

@foreach ($introLines as $line)
<p>{{ $line }}</p>
@endforeach

@isset($actionText)
<x-mail::button :url="$actionUrl">
{{ $actionText }}
</x-mail::button>
@endisset

@foreach ($outroLines as $line)
<p>{{ $line }}</p>
@endforeach
</x-mail-layout>
