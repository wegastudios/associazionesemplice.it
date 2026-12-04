<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\Credits;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** «Fondi per i rimborsi» (passo E3, dal plugin, pagina Conti e cassa → Fondi). Spento con SAAS_FUNDS. */
final readonly class FundsController
{
    private const KINDS = ['share' => 'Accantonato', 'release' => 'Liberato', 'payout' => 'Liquidato', 'expire' => 'Scaduti', 'revive' => 'Riattivati'];

    public function __construct(
        private FundService $funds,
        private Ledger $ledger,
        private OrgSettings $settings,
        private AddOns $features,
    ) {}

    public function index(Request $request): Response
    {
        $this->enabled();
        $balances = array_sum($this->ledger->balances());
        $total = $this->funds->total();

        return Inertia::render('Contabilita/Fondi', [
            'funds' => array_map(fn (array $f): array => [
                'id' => $f['id'], 'name' => $this->funds->label($f), 'amount' => Money::format($f['cents']), 'cents' => $f['cents'], 'coins' => $f['coins'],
                'has_person' => $f['person_id'] !== null, 'activity_id' => $f['activity_id'],
                'entries' => array_map(fn (array $e): array => ['kind' => self::KINDS[$e['kind']] ?? $e['kind'],
                    'date' => date('d/m/Y', (int) strtotime($e['date'])),
                    // Le voci di sola moneta (mesi pagati in moneta, scadenze, riattivazioni) mostrano la moneta, non «0,00 €».
                    'amount' => (in_array($e['kind'], ['share', 'revive'], true) ? '' : '− ').($e['cents'] === 0 && $e['coins'] > 0 ? $e['coins'].' '.$this->coinName() : Money::format($e['cents'])),
                    'coins' => $e['coins'], 'note' => $e['note'].($e['voided'] ? ' (incasso annullato)' : ''), 'voided' => $e['voided']], $this->funds->entries($f['id'])),
            ], $this->funds->all()),
            // Moneta dei fondi scaduta a fine anno sociale, da riattivare (anche di fondi già liquidati).
            'expired' => $this->funds->expiredCoins(),
            // Regola dei fondi del plugin: i fondi sotto zero (da portare a zero) e quelli chiusi con un saldo rimasto
            // (un rimborso annullato quando l'attività aveva già un fondo nuovo).
            'unbalanced' => ! $this->funds->rule() ? [] : array_values(array_map(fn (array $f): array => ['id' => $f['id'], 'name' => $this->funds->label($f), 'amount' => Money::format($f['cents']),
                'below_zero' => $f['cents'] < 0, 'closed' => $f['closed_at'] !== null],
                array_filter($this->funds->all(true), static fn (array $f): bool => $f['cents'] < 0 || ($f['closed_at'] !== null && $f['cents'] > 0)))),
            'available' => ['balances' => Money::format($balances), 'funds' => Money::format($total), 'real' => Money::format($balances - $total)],
            'accounts' => $this->ledger->openAccounts(),
            'methods' => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
            'today' => now('Europe/Rome')->toDateString(),
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'canSettle' => Gate::allows('accounting.refund') && Gate::allows('accounting.expense'),
            'canSettings' => $request->user()?->can('org.settings') ?? false,
            'selfSettle' => $this->settings->get(FundService::SELF_SETTLE) === true,
            'coinName' => $this->coinName(),
            // Spese ai fondi e quadratura (E9b-E9c): il collegamento alla pagina solo con l'interruttore acceso.
            'fundWatch' => $this->features->enabled(Feature::FundWatch),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['name' => ['required', 'string', 'max:200'], 'initial' => ['nullable', 'string', 'max:20'], 'person_id' => ['nullable', 'uuid']]));
        $initial = trim(Input::optionalString($data, 'initial') ?? '');
        $cents = $initial === '' ? 0 : (Money::parse($initial) ?? throw ValidationException::withMessages(['initial' => 'Importo non valido.']));

        return $this->attempt(fn () => $this->funds->create(Input::string($data, 'name'), null, Input::optionalString($data, 'person_id'), $cents, null), 'Fondo creato.');
    }

    public function deposit(Request $request, string $fund): RedirectResponse
    {
        $this->enabled();
        [$cents, $date] = $this->amount($request);

        return $this->attempt(fn () => $this->funds->deposit($fund, $cents, $date), 'Somma accantonata nel fondo.');
    }

    public function release(Request $request, string $fund): RedirectResponse
    {
        $this->enabled();
        [$cents, $date] = $this->amount($request, 'Indica l\'importo da liberare.');

        return $this->attempt(fn () => $this->funds->release($fund, $cents, $date), 'Somma liberata: è tornata nella disponibilità reale.');
    }

    /** «Porta a zero» un fondo sotto zero (regola dei fondi del plugin): accantonamento pari al negativo, alla data scelta. */
    public function bringToZero(Request $request, string $fund): RedirectResponse
    {
        $this->enabled();
        abort_unless($this->funds->rule(), 404);
        $data = Input::of($request->validate(['date' => ['required', 'date_format:Y-m-d']]));

        return $this->attempt(fn () => $this->funds->bringToZero($fund, Input::string($data, 'date')), 'Fondo portato a zero.');
    }

    public function settle(Request $request, string $fund): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['account_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'method' => ['nullable', Rule::in(array_map(static fn (PaymentMethod $m): string => $m->value, PaymentMethod::cases()))], 'confirm' => ['boolean']]));
        $method = Input::optionalString($data, 'method');
        $email = $request->user()?->getAttribute('email');
        try {
            $paid = $this->funds->settle($fund, Input::string($data, 'account_id'), $method === null ? null : PaymentMethod::from($method), Input::string($data, 'date'),
                $request->boolean('confirm'), is_string($email) ? $email : null);
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $paid > 0 ? 'Rimborso registrato in prima nota e fondo chiuso.' : 'Fondo a zero: chiuso.');
    }

    public function convertCoins(Request $request, string $fund): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['coins' => ['required', 'integer', 'min:1', 'max:100000000'], 'amount' => ['nullable', 'string', 'max:20']]));
        $cents = Money::parse(trim(Input::optionalString($data, 'amount') ?? '')) ?? 0;
        $coins = is_numeric($data['coins'] ?? null) ? (int) $data['coins'] : 0;
        $name = $this->coinName();

        return $this->attempt(fn () => $this->funds->convertCoins($fund, $coins, $cents, now('Europe/Rome')->toDateString(), $name),
            $coins.' '.$name.' convertiti in '.Money::format($cents).': ora si liquida in euro come sempre.');
    }

    public function creditCoins(Request $request, string $fund): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['coins' => ['required', 'integer', 'min:1', 'max:100000000']]));
        $coins = is_numeric($data['coins'] ?? null) ? (int) $data['coins'] : 0;

        return $this->attempt(fn () => $this->funds->creditCoins($fund, $coins, now('Europe/Rome')->toDateString()), $coins.' '.$this->coinName().' accreditati al volontario.');
    }

    /** «Riattiva» la moneta scaduta di un fondo: tutta o in parte, con il motivo, una volta sola; niente prima nota. */
    public function revive(Request $request, string $entry): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['coins' => ['required', 'integer', 'min:1', 'max:100000000'], 'reason' => ['required', 'string', 'max:120']]));
        $coins = is_numeric($data['coins'] ?? null) ? (int) $data['coins'] : 0;

        return $this->attempt(fn () => $this->funds->reviveCoins($entry, $coins, Input::string($data, 'reason'), now('Europe/Rome')->toDateString()),
            'Riattivati '.$coins.' '.$this->coinName().' nel fondo, senza incasso.');
    }

    private function coinName(): string
    {
        return app(Credits::class)->coinName()->plural;
    }

    public function selfSettle(Request $request): RedirectResponse
    {
        $this->enabled();
        $this->settings->set(FundService::SELF_SETTLE, $request->boolean('on'));

        return back()->with('status', 'Impostazione salvata.');
    }

    /** @return array{0: int, 1: string} */
    private function amount(Request $request, string $missing = 'Indica un importo maggiore di zero.'): array
    {
        $data = Input::of($request->validate(['amount' => ['nullable', 'string', 'max:20'], 'date' => ['nullable', 'date_format:Y-m-d']]));
        $text = trim(Input::optionalString($data, 'amount') ?? '');
        $cents = $text === '' ? null : Money::parse($text);
        if ($cents === null) {
            throw ValidationException::withMessages(['ledger' => $missing]);
        }

        return [$cents, Input::optionalString($data, 'date') ?? now('Europe/Rome')->toDateString()];
    }

    /**
     * @param  Closure(): mixed  $action
     */
    private function attempt(Closure $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }

    private function enabled(): void
    {
        abort_unless($this->funds->enabled(), 404);
    }
}
