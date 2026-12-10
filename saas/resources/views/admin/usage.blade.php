@extends('admin.layout')
@section('title', 'Conteggi d\'uso')
@section('content')
    <h1>Conteggi d'uso del gestionale</h1>
    <p class="muted">Solo numeri aggregati, senza persone né associazioni: accessi, passi della configurazione, configurazioni terminate, add-on accesi. In demo non si conta.</p>
    @unless ($enabled)
        <p class="error">I conteggi sono spenti (SAAS_PRODUCT_COUNTERS): si accendono dopo il sì del titolare sulla riga dell'informativa.</p>
    @endunless
    <form method="get" class="card">
        <label>Raggruppa per
            <select name="periodo">
                @foreach ($periods as $p)
                    <option value="{{ $p }}" @selected($p === $period)>{{ $p }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit">Mostra</button>
        <a href="{{ route('platform.usage.csv', ['periodo' => $period]) }}">Scarica CSV</a>
    </form>
    <div class="card scroll">
        <table>
            <thead><tr><th>Periodo</th><th>Evento</th><th>Dettaglio</th><th>Conteggio</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($row['period'])->format('d/m/Y') }}</td>
                    <td>{{ $labels[$row['event']] ?? $row['event'] }}</td>
                    <td>{{ $row['detail'] !== '' ? $row['detail'] : '—' }}</td>
                    <td>{{ $row['count'] }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Ancora nessun conteggio.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card">
        <h2>Archivio</h2>
        <p class="muted">I conteggi restano qui 24 mesi, poi altri 24 in un CSV al mese, poi si cancellano.</p>
        @forelse ($archive as $month)
            <a href="{{ route('platform.usage.archived', ['month' => $month]) }}">{{ $month }}</a>
        @empty
            <p class="muted">Ancora nessun mese in archivio.</p>
        @endforelse
    </div>
@endsection
