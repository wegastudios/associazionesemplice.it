Ciao,

{!! $testi['apri'] !!}

{{ $link }}

{!! $testi['codice'] !!}

{!! $testi['scadenza'] !!}

—
{{ $orgName }}
@if ($contactEmail && $contactPhone)
Segreteria: {{ $contactEmail }} · tel. {{ $contactPhone }}
@endif
