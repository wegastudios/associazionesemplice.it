@extends('admin.layout')
@section('title', 'Copie per i titolari')
@section('content')
    @php
        $date = static fn (?string $iso): string => $iso === null || $iso === '' ? '—' : \Illuminate\Support\Carbon::parse($iso)->timezone('Europe/Rome')->format('d/m/Y H:i');
    @endphp
    <h1>Copie per i titolari</h1>
    <p class="muted">Le copie complete dei dati preparate per il titolare di un'associazione: soci, movimenti, ricevute, rendiconti, documenti e certificati medici. La scarica solo il titolare, dal gestionale, con la sua password, fino alla scadenza; riceve un'email quando è pronta. Una sola associazione si prepara dalla sua scheda.</p>

    @if (session('status'))<p class="card" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<p class="card error" role="alert">{{ $errors->first() }}</p>@endif

    @if ($canPrepareAll)
        <div class="card">
            <h2>Copia completa per tutte le associazioni</h2>
            <p class="muted">Da usare solo se chiudiamo il servizio. Prepara la copia di ogni associazione attiva, una dopo l'altra in coda: la pagina risponde subito e l'elenco qui sotto si aggiorna man mano. Ogni titolare riceve un'email. Resta nel registro.</p>
            <form method="post" action="{{ route('platform.owner-exports.all') }}" onsubmit="return confirm('Preparare la copia completa per tutte le associazioni attive? Ogni titolare riceverà un\'email.')">
                @csrf
                <label for="days">Scaricabile per (giorni)</label>
                <input id="days" name="days" type="number" min="1" max="{{ $maxDays }}" value="30" required>
                <label><input type="checkbox" name="confirm" value="1" required> Confermo: preparare la copia per tutte le associazioni attive</label>
                <button class="primary" type="submit">Prepara le copie per tutte</button>
            </form>
        </div>
    @endif

    <div class="card scroll">
        <h2>Richieste per tutte le associazioni</h2>
        <table>
            <thead><tr><th>Chiesta il</th><th>Da</th><th>Giorni</th><th>Stato</th><th>Associazioni</th><th>In coda</th><th>Non preparate</th></tr></thead>
            <tbody>
            @forelse ($batches as $b)
                <tr>
                    <td><a href="?richiesta={{ $b['id'] }}">{{ $date($b['created_at']) }}</a></td>
                    <td>{{ $b['staff'] ?? '—' }}</td>
                    <td>{{ $b['days'] }}</td>
                    <td>{{ ['queued' => 'In coda', 'running' => 'In corso', 'done' => 'Finita', 'failed' => 'Interrotta'][$b['status']] ?? $b['status'] }}</td>
                    <td>{{ $b['status'] === 'done' ? $b['orgs'] : '—' }}</td>
                    <td>{{ $b['status'] === 'done' ? $b['queued'] : '—' }}</td>
                    <td>{{ $b['status'] === 'done' ? $b['not_prepared'] : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">Nessuna richiesta.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="card scroll">
        <h2>Copie @if ($batch !== null)della richiesta scelta · <a href="{{ route('platform.owner-exports') }}">tutte</a>@endif</h2>
        <table>
            <thead><tr><th>Associazione</th><th>Chiesta il</th><th>Da</th><th>Stato</th><th>Pronta il</th><th>Scade il</th></tr></thead>
            <tbody>
            @forelse ($copies as $c)
                <tr>
                    <td><a href="{{ route('platform.orgs.show', ['org' => $c['org_id']]) }}">{{ $c['org_name'] }}</a></td>
                    <td>{{ $date($c['created_at']) }}</td>
                    <td>{{ $c['staff'] ?? ($c['batch_id'] === null ? 'comando' : '—') }}</td>
                    <td>
                        <span class="tag"@if (in_array($c['status'], ['failed', 'not_prepared'], true)) style="color:var(--danger);border-color:var(--danger)"@endif>{{ $labels[$c['status']] ?? $c['status'] }}</span>
                        @if ($c['reason'] !== null)<br><span class="muted small">{{ $c['reason'] }}</span>@endif
                    </td>
                    <td>{{ $c['status'] === 'ready' || $c['status'] === 'expired' ? $date($c['finished_at']) : '—' }}</td>
                    <td>{{ $date($c['expires_at']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Nessuna copia.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
