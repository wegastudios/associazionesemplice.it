@extends('admin.layout')
@section('title', 'Associazioni')
@section('content')
    <h1>Associazioni</h1>
    <p class="muted">Le associazioni del gestionale. Nella scheda di ognuna, la sezione «Funzioni» accende o spegne le funzioni solo per lei.</p>

    <div class="card">
        <form method="get" class="grid">
            <div><label for="q">Cerca (nome, indirizzo o riferimento)</label><input id="q" name="q" value="{{ $search }}"></div>
            <div><button class="primary" type="submit">Cerca</button></div>
        </form>
        <p><a href="{{ route('platform.orgs.export') }}">Scarica l'elenco associazione → funzioni (CSV)</a></p>
    </div>

    <div class="card scroll">
        <table>
            <thead><tr><th style="min-width:240px">Associazione</th><th>Stato</th><th>Funzioni diverse dal globale</th></tr></thead>
            <tbody>
            @forelse ($orgs as $o)
                <tr>
                    <td><a href="{{ route('platform.orgs.show', ['org' => $o['id']]) }}">{{ $o['name'] }}</a><br><span class="muted">{{ $o['slug'] }}@if ($o['ref'] !== '') · {{ $o['ref'] }}@endif</span></td>
                    <td>{{ $o['status'] }}</td>
                    <td>
                        @forelse ($o['custom'] as $c)
                            <span class="tag"@if ($c['red']) style="color:var(--danger);border-color:var(--danger)"@endif>{{ $c['label'] }}: {{ $c['value'] }}</span>
                        @empty
                            <span class="muted">—</span>
                        @endforelse
                    </td>
                </tr>
            @empty
                <tr><td colspan="3" class="muted">Nessuna associazione.</td></tr>
            @endforelse
            </tbody>
        </table>
        <p class="muted">{{ $total }} {{ $total === 1 ? 'associazione' : 'associazioni' }} · pagina {{ $page }} di {{ $pages }}
            @if ($page > 1) · <a href="?{{ http_build_query(array_filter(['q' => $search, 'pagina' => $page - 1])) }}">Precedente</a>@endif
            @if ($page < $pages) · <a href="?{{ http_build_query(array_filter(['q' => $search, 'pagina' => $page + 1])) }}">Successiva</a>@endif
        </p>
    </div>
@endsection
