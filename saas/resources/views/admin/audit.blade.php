@extends('admin.layout')
@section('title', 'Registro')
@section('content')
    <h1>Registro delle azioni</h1>
    <div class="card scroll">
        <table>
            <thead><tr><th>Quando</th><th>Chi</th><th>Azione</th><th>Oggetto</th><th>Indirizzo IP</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($row->created_at)->timezone('Europe/Rome')->format('d/m/Y H:i') }}</td>
                    <td>{{ $row->email ?? '—' }}</td>
                    @php
                        // Interruttori per associazione: funzione, prima e dopo; «anche fuori piano» in rosso.
                        $change = $row->action === 'org_features.changed' && is_string($row->details ?? null) ? json_decode($row->details, true) : null;
                        $red = is_array($change) && in_array('on_any_plan', [$change['before'] ?? null, $change['after'] ?? null], true);
                    @endphp
                    <td>{{ $row->action }}@if (is_array($change))<br><span class="{{ $red ? 'error' : 'muted' }} small">{{ $change['feature'] ?? '' }}: {{ $change['before'] ?? '' }} → {{ $change['after'] ?? '' }}</span>@endif</td>
                    <td>{{ $row->subject ?? '—' }}</td>
                    <td>{{ $row->ip ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">Ancora nessuna azione.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
