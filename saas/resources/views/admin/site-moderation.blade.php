@extends('admin.layout')
@section('title', 'Moderazione siti')
@section('content')
    @php
        $date = static fn (?string $iso): string => $iso === null || $iso === '' ? '—' : \Illuminate\Support\Carbon::parse($iso)->timezone('Europe/Rome')->format('d/m/Y H:i');
    @endphp
    <h1>Moderazione siti</h1>
    <p class="muted">I siti pubblicati dalle associazioni e i contenuti segnalati, per esempio per il copyright. Un sito sospeso mostra «sito sospeso» al posto delle pagine pubbliche; il gestionale e i dati non cambiano. Sospendere e riattivare chiede sempre il motivo: va nel registro e il titolare lo riceve per email.</p>
    <p><a href="{{ route('platform.sites.modules') }}">Script dei siti in attesa di approvazione</a></p>

    @if (session('status'))<p class="card" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<p class="card error" role="alert">{{ $errors->first() }}</p>@endif

    <div class="card scroll">
        <h2>Contenuti segnalati</h2>
        <table>
            <thead><tr><th>Segnalato il</th><th>Associazione</th><th>Contenuto</th><th>Nota</th>@if ($canWrite)<th>Azione</th>@endif</tr></thead>
            <tbody>
            @php $names = array_column($sites, 'org_name', 'org_id'); @endphp
            @forelse ($reports as $r)
                <tr>
                    <td>{{ $date($r['reported_at']) }}</td>
                    <td>{{ $names[$r['org_id']] ?? '—' }}</td>
                    <td><a href="{{ $r['url'] }}" rel="noopener noreferrer" target="_blank">{{ $r['title'] !== '' ? $r['title'] : $r['url'] }}</a></td>
                    <td>{{ $r['note'] }}</td>
                    @if ($canWrite)
                        <td>
                            <form method="post" action="{{ route('platform.sites.report.handled', ['report' => $r['id']]) }}">
                                @csrf
                                <label for="handled-{{ $r['id'] }}">Come l'hai gestita</label>
                                <input id="handled-{{ $r['id'] }}" name="reason" maxlength="500" required>
                                <button type="submit" class="primary">Segna gestita</button>
                            </form>
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canWrite ? 5 : 4 }}" class="muted">Nessun contenuto segnalato.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="card scroll">
        <h2>Siti pubblicati</h2>
        <table>
            <thead><tr><th>Associazione</th><th>Sito</th><th>Pubblicato il</th><th>Segnalazioni</th><th>Stato</th>@if ($canWrite)<th>Azione</th>@endif</tr></thead>
            <tbody>
            @forelse ($sites as $s)
                <tr>
                    <td><a href="{{ route('platform.orgs.show', ['org' => $s['org_id']]) }}">{{ $s['org_name'] }}</a></td>
                    <td><a href="{{ $s['url'] }}" rel="noopener noreferrer" target="_blank">{{ $s['subdomain'] }}</a></td>
                    <td>{{ $date($s['published_at']) }}</td>
                    <td>{{ $s['reports'] }}</td>
                    <td>
                        @if ($s['suspended'])
                            <span class="tag" style="color:var(--danger);border-color:var(--danger)">Sospeso dal {{ $date($s['suspended_at']) }}</span>
                            @if ($s['reason'] !== null)<br><span class="muted small">{{ $s['reason'] }}</span>@endif
                        @else
                            <span class="tag">Online</span>
                        @endif
                    </td>
                    @if ($canWrite)
                        <td>
                            <form method="post" action="{{ route($s['suspended'] ? 'platform.sites.resume' : 'platform.sites.suspend', ['org' => $s['org_id'], 'site' => $s['site_id']]) }}">
                                @csrf
                                <label for="reason-{{ $s['site_id'] }}">Motivo</label>
                                <input id="reason-{{ $s['site_id'] }}" name="reason" maxlength="500" required>
                                <button type="submit" class="primary">{{ $s['suspended'] ? 'Riattiva' : 'Sospendi' }}</button>
                            </form>
                            @if (($scripts[$s['site_id']] ?? 0) > 0)
                                <form method="post" action="{{ route('platform.sites.modules.disable', ['org' => $s['org_id'], 'site' => $s['site_id']]) }}">
                                    @csrf
                                    <label for="scripts-{{ $s['site_id'] }}">Script accesi: {{ $scripts[$s['site_id']] }}. Motivo</label>
                                    <input id="scripts-{{ $s['site_id'] }}" name="reason" maxlength="500" required>
                                    <button type="submit" class="primary">Spegni gli script</button>
                                </form>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $canWrite ? 6 : 5 }}" class="muted">Nessun sito pubblicato.</td></tr>
            @endforelse
            </tbody>
        </table>
        @unless ($canWrite)<p class="muted">Il tuo ruolo è di sola lettura.</p>@endunless
    </div>
@endsection
