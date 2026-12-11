@extends('admin.layout')
@section('title', 'Copia esterna')
@section('content')
    <h1>Copia esterna dei backup</h1>
    @if (session('status'))<p class="card" role="status">{{ session('status') }}</p>@endif
    @if ($problem ?? session('problem'))<p class="card error" role="alert">{{ $problem ?? session('problem') }}</p>@endif

    <div class="card">
        <h2>Stato</h2>
        <ul>
            <li>Destinazione: {{ $status['configured'] ? 'impostata' : 'non impostata (servono server e impronta)' }}</li>
            <li>Copia esterna: <strong>{{ $status['active'] ? 'attiva' : 'non attiva' }}</strong>
                @if ($status['active'] && ! $status['enabled'])
                    · l'invio sul server è ancora spento (interruttore del file d'ambiente): non parte nulla
                @endif
            </li>
            <li>Ultima prova:
                @if ($status['last_test'])
                    {{ $status['last_test']['ok'] ? 'riuscita' : 'non riuscita' }} il {{ \Illuminate\Support\Carbon::parse($status['last_test']['at'])->timezone('Europe/Rome')->format('d/m/Y H:i') }}
                @else
                    mai fatta
                @endif
            </li>
            <li>Ultimo invio dei dump:
                @if ($status['sync']['error_since'])
                    <strong>non riuscito</strong> dal {{ $status['sync']['error_since'] }} ({{ $status['sync']['reason'] }})
                @elseif ($status['sync']['ok_at'])
                    riuscito il {{ \Illuminate\Support\Carbon::parse($status['sync']['ok_at'])->timezone('Europe/Rome')->format('d/m/Y H:i') }}
                @else
                    nessuno
                @endif
                <span class="muted">(ogni ora; i dump si cancellano dopo 30 giorni, gli archivi dei conteggi quando hanno 48 mesi)</span>
            </li>
            <li>Ultima copia di recupero delle chiavi:
                {{ $status['recovery_at'] ? \Illuminate\Support\Carbon::parse($status['recovery_at'])->timezone('Europe/Rome')->format('d/m/Y') : 'nessuna registrata' }}
                <span class="muted">(le chiavi non vanno in questa copia: restano nella copia di recupero offline, in due posti)</span>
            </li>
        </ul>
        <p class="muted">Vanno fuori i dump dei database e gli archivi mensili dei conteggi d'uso (solo numeri, senza persone né associazioni), cifrati con la chiave pubblica dei backup: chi ha accesso alla destinazione non li può aprire. I file delle associazioni non sono in questa copia: la loro conservazione è a carico dell'associazione. La copia sul server e quella oraria sul PC restano come sono.</p>
        @if ($canEdit)
            <div class="row-actions">
                <form method="post" action="{{ route('platform.settings.external.test') }}">@csrf<button type="submit" @disabled(! $status['configured']) @if (! $status['configured']) aria-describedby="external-hint" @endif>Prova il collegamento</button></form>
                @if ($status['active'])
                    <form method="post" action="{{ route('platform.settings.external.activate') }}">@csrf<input type="hidden" name="on" value="0"><button type="submit">Disattiva</button></form>
                @else
                    <form method="post" action="{{ route('platform.settings.external.activate') }}">@csrf<input type="hidden" name="on" value="1"><button class="primary" type="submit" @disabled(! $status['can_activate']) @if (! $status['can_activate']) aria-describedby="external-hint" @endif>Attiva</button></form>
                @endif
                @if ($status['last_test'])
                    <span class="tag {{ $status['last_test']['ok'] ? 'ok' : 'error' }}" style="margin:0">Ultima prova {{ $status['last_test']['ok'] ? 'riuscita' : 'non riuscita' }} · {{ \Illuminate\Support\Carbon::parse($status['last_test']['at'])->timezone('Europe/Rome')->format('d/m/Y H:i') }}</span>
                @endif
            </div>
            @if (! $status['configured'])
                <p id="external-hint" class="muted small">Imposta prima server e impronta (qui sotto, «Destinazione SFTP»): poi si può provare il collegamento.</p>
            @elseif (! $status['can_activate'] && ! $status['active'])
                <p id="external-hint" class="muted small">«Attiva» si sblocca dopo una prova del collegamento riuscita.</p>
            @endif
        @endif
    </div>

    <form method="post" action="{{ route('platform.settings.external.save') }}" class="card">
        @csrf
        <h2>Destinazione SFTP</h2>
        <p class="muted">Un server SFTP nell'Unione europea, con un utente che può scrivere e cancellare solo nella sua cartella. L'impronta del server è obbligatoria: senza, ci si collegherebbe a chiunque risponda a quel nome. Le credenziali si salvano cifrate e non si rivedono. Cambiare la destinazione disattiva la copia finché una nuova prova non riesce.</p>
        @foreach ($fields as $key => $field)
            @php $name = 'settings['.str_replace('.', '_', $key).']'; $id = 's-'.str_replace('.', '-', $key); @endphp
            @if ($key === 'external.in_eu')
                <label><input type="checkbox" name="{{ $name }}" value="1" @checked($field['value'] === '1') @disabled(! $canEdit)> {{ $field['label'] }}</label>
            @elseif ($key === 'external.private_key')
                <label for="{{ $id }}">{{ $field['label'] }} @if ($field['set'])<span class="muted">· impostata</span>@endif</label>
                <textarea id="{{ $id }}" name="{{ $name }}" rows="4" autocomplete="off" @disabled(! $canEdit)></textarea>
            @else
                <label for="{{ $id }}">{{ $field['label'] }} @if ($field['secret'] && $field['set'])<span class="muted">· impostata</span>@endif</label>
                <input id="{{ $id }}" name="{{ $name }}" value="{{ $field['value'] }}" @if ($field['secret']) type="password" autocomplete="new-password" @endif @disabled(! $canEdit)>
            @endif
            @if ($field['secret'] && $field['set'] && $canEdit)
                <label class="small"><input type="checkbox" name="clear[]" value="{{ $key }}"> togli</label>
            @endif
        @endforeach
        @if ($canEdit)
            <button class="primary" type="submit">Salva</button>
        @else
            <p class="muted">Solo l'amministratore può cambiare la copia esterna (sola lettura).</p>
        @endif
    </form>
@endsection
