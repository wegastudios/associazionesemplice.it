@extends('admin.layout')
@section('title', $org['name'])
@section('content')
    <p><a href="{{ route('platform.orgs') }}">← Associazioni</a></p>
    <h1>{{ $org['name'] }}</h1>
    <p class="muted">{{ $org['slug'] }} · stato {{ $org['status'] }} · piano {{ $org['plan'] }}@if ($org['ref'] !== '') · {{ $org['ref'] }}@endif</p>

    @if (session('status'))<p class="card" role="status">{{ session('status') }}</p>@endif
    @foreach ((array) session('warnings', []) as $warning)
        <p class="card error" role="alert">{{ $warning }}</p>
    @endforeach
    @if ($errors->any())<p class="card error" role="alert">{{ $errors->first() }}</p>@endif

    <div class="card scroll">
        <h2>Funzioni</h2>
        <p class="muted">Ogni funzione segue il valore globale, oppure si accende o si spegne solo per questa associazione. Il piano decide comunque se la funzione spetta; «Accesa anche fuori piano» salta il piano (solo per l'associazione di prova interna, solo il super amministratore). Spenta, una funzione non manda email automatiche e non lavora; i dati restano, e riaccesa riprende.</p>
        <form method="post" action="{{ route('platform.orgs.features', ['org' => $org['id']]) }}">
            @csrf
            <table>
                <thead><tr><th>Funzione</th><th>Scelta</th><th>Ora</th><th>Dati</th></tr></thead>
                <tbody>
                @foreach ($features as $f)
                    <tr>
                        <td>{{ $f['label'] }}@if ($f['requires'] !== [])<br><span class="muted small">Serve anche: {{ implode(', ', $f['requires']) }}</span>@endif</td>
                        <td>
                            <label class="sr-only" for="f-{{ $f['key'] }}">{{ $f['label'] }}</label>
                            <select id="f-{{ $f['key'] }}" name="features[{{ $f['key'] }}]" @disabled(! $canWrite)@if ($f['red']) style="color:var(--danger);border-color:var(--danger)"@endif>
                                @foreach ($settings as $value => $label)
                                    @if ($value !== 'on_any_plan' || $super || $f['setting'] === 'on_any_plan')
                                        <option value="{{ $value }}" @selected($f['setting'] === $value)>{{ $value === 'global' ? $label.' (ora: '.($f['global'] ? 'accesa' : 'spenta').')' : $label }}</option>
                                    @endif
                                @endforeach
                            </select>
                            @if ($f['red'])<p class="error small">Accesa anche fuori piano.</p>@endif
                        </td>
                        <td>{{ $f['on'] ? 'Accesa' : 'Spenta' }}</td>
                        <td>
                            @if ($f['count'] === null)
                                <span class="muted">—</span>
                            @else
                                {{ $f['count'] }}
                                @if ($f['count'] > 0 && $f['on'])<br><span class="muted small">Se la spegni: {{ \App\Modules\Piattaforma\Http\Controllers\AdminOrgsController::warning($f['count']) }}</span>@endif
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if ($canWrite)
                <button class="primary" type="submit">Salva le funzioni</button>
            @else
                <p class="muted">Il tuo ruolo è di sola lettura.</p>
            @endif
        </form>
    </div>
@endsection
