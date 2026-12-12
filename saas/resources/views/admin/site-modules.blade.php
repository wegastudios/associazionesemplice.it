@extends('admin.layout')
@section('title', 'Script dei siti')
@section('content')
    <h1>Script dei siti</h1>
    <p><a href="{{ route('platform.sites') }}">Torna a Moderazione siti</a></p>
    <p class="muted">Gli script che le associazioni vogliono mettere sul loro sito. Vanno online solo se approvati. Controlla cosa fa il codice, quali siti contatta e se la tipologia è giusta: statistiche e marketing partono solo col consenso di chi visita, «funzionale» parte subito.</p>

    @if (session('status'))<p class="card" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<p class="card error" role="alert">{{ $errors->first() }}</p>@endif

    @forelse ($requests as $r)
        <div class="card">
            <h2>{{ $r['name'] }} · {{ $r['category'] }}</h2>
            <p><a href="{{ route('platform.orgs.show', ['org' => $r['org_id']]) }}">{{ $r['org_name'] }}</a>@if ($r['subdomain'] !== null) · sito {{ $r['subdomain'] }}@else · sito non ancora pubblicato@endif · inviato il {{ \Illuminate\Support\Carbon::parse($r['submitted_at'])->timezone('Europe/Rome')->format('d/m/Y H:i') }}</p>
            <p>Script esterni: {{ $r['sources'] === [] ? 'nessuno' : implode(', ', $r['sources']) }}<br>Siti contattati: {{ $r['hosts'] === [] ? 'nessuno' : implode(', ', $r['hosts']) }}</p>
            @if ($r['code'] !== '')<pre class="scroll">{{ $r['code'] }}</pre>@endif
            @if ($r['previous'] !== null)
                <details>
                    <summary>Modifica di uno script approvato: la versione ora sul sito</summary>
                    <p>Tipologia: {{ $r['previous']['category'] }}<br>Script esterni: {{ $r['previous']['sources'] === [] ? 'nessuno' : implode(', ', $r['previous']['sources']) }}<br>Siti contattati: {{ $r['previous']['hosts'] === [] ? 'nessuno' : implode(', ', $r['previous']['hosts']) }}</p>
                    @if ($r['previous']['code'] !== '')<pre class="scroll">{{ $r['previous']['code'] }}</pre>@endif
                </details>
            @endif
            @if ($canWrite)
                <form method="post" action="{{ route('platform.sites.modules.approve', ['module' => $r['id']]) }}">
                    @csrf
                    <button type="submit" class="primary">Approva</button>
                </form>
                <form method="post" action="{{ route('platform.sites.modules.reject', ['module' => $r['id']]) }}">
                    @csrf
                    <label for="reason-{{ $r['id'] }}">Motivo del rifiuto</label>
                    <input id="reason-{{ $r['id'] }}" name="reason" maxlength="500" required>
                    <button type="submit" class="primary">Rifiuta</button>
                </form>
            @endif
        </div>
    @empty
        <p class="card muted">Nessuno script in attesa.</p>
    @endforelse
    @unless ($canWrite)<p class="muted">Il tuo ruolo è di sola lettura.</p>@endunless
@endsection
