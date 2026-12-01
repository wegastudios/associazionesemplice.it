<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Http\Controllers;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Rules\CreditRules;
use App\Modules\Crediti\Services\CoinExpiryService;
use App\Modules\Crediti\Services\CourseCoinService;
use App\Modules\Crediti\Services\CreditService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Pagina della moneta interna nel gestionale (dal plugin, CreditsPage): nome, pacchetti, rettifica a mano, ultimi movimenti. */
final readonly class CreditsController
{
    private const KINDS = ['buy' => 'Acquisto', 'spend' => 'Spesa', 'refund' => 'Rimborso', 'adjust' => 'Rettifica', 'expire' => 'Scaduti', 'revive' => 'Riattivati'];

    public function __construct(
        private CreditService $credits,
        private OrgSettings $settings,
        private Ledger $ledger,
        private CourseCoinService $courseCoins,
        private OrgFiscal $fiscal,
        private CoinExpiryService $expiry,
    ) {}

    public function index(Request $request): Response
    {
        $this->assertEnabled();
        $name = $this->credits->coinName();

        return Inertia::render('Crediti/Pagina', [
            'coin' => ['singular' => $name->singular, 'plural' => $name->plural],
            'saved_name' => ['singular' => $this->setting(CreditService::NAME_SINGULAR), 'plural' => $this->setting(CreditService::NAME_PLURAL)],
            'outstanding' => $name->n($this->credits->outstanding()),
            'packs_text' => CreditRules::packsText($this->credits->packs()),
            'movements' => array_map(static fn (array $m): array => $m + [
                'day' => date('d/m/Y', (int) strtotime($m['date'])),
                'kind_label' => self::KINDS[$m['kind']] ?? $m['kind'],
                'delta_label' => ($m['delta'] > 0 ? '+' : '').$m['delta'],
            ], $this->credits->movements()),
            'canAdmin' => $request->user()?->can('org.settings') ?? false,
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            // Vendita in segreteria: i pacchetti con il prezzo, i conti aperti e i metodi di pagamento.
            'canSell' => $request->user()?->can('accounting.income') ?? false,
            // Le tre scelte dell'associazione sui corsi e la bozza del regolamento.
            'rules' => ['months' => $this->courseCoins->on(CourseCoinService::MONTHS), 'refund_in_coins' => $this->courseCoins->on(CourseCoinService::REFUND_IN_COINS),
                'for_minors' => $this->courseCoins->on(CourseCoinService::FOR_MINORS), 'year_end' => $this->expiry->on() ? 'expire' : 'keep'],
            // Scadenza a fine anno sociale: la prossima (con la scelta accesa) e le scadenze dei soci da riattivare.
            'expiry' => $this->expirySummary(),
            'revivable' => array_map(static fn (array $e): array => $e + ['day_label' => date('d/m/Y', (int) strtotime($e['day']))], $this->credits->revivable()),
            'rules_draft' => $this->courseCoins->rulesDraft(),
            // IVA dei pacchetti: di partenza senza; con IVA l'aliquota dall'elenco di Aspetto fiscale (lo 0 è «IVA esente»).
            'packs_vat' => ['rate' => $this->credits->packsVat(), 'has_vat' => $this->fiscal->hasVat(),
                'rates' => array_map(static fn (int $r): array => ['value' => $r, 'label' => OrgFiscal::label($r)], [...$this->fiscal->rates(), ...($this->fiscal->hasVat() ? [0] : [])])],
            'euro_to_return' => ($request->user()?->can('accounting.refund') ?? false) ? $this->courseCoins->euroToReturn() : [],
            'failed_refunds' => ($request->user()?->can('accounting.refund') ?? false) ? $this->courseCoins->failedRefunds() : [],
            'packs' => array_map(static fn (array $p): array => $p + ['label' => $name->n($p['credits']).' — '.Money::format($p['price_cents'])], $this->credits->packs()),
            'accounts' => $this->ledger->openAccounts(),
            'methods' => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
        ]);
    }

    public function saveName(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate(['singular' => ['nullable', 'string', 'max:100'], 'plural' => ['nullable', 'string', 'max:100']]));

        return $this->attempt(function () use ($data): RedirectResponse {
            $warning = $this->credits->saveName(Input::string($data, 'singular'), Input::string($data, 'plural'));
            $name = $this->credits->coinName();

            return back()->with('status', 'Nome salvato: '.$name->singular.' / '.$name->plural.'.'.($warning !== '' ? ' '.$warning : ''));
        });
    }

    public function savePacks(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate(['packs' => ['nullable', 'string', 'max:2000']]));

        return $this->attempt(function () use ($data): RedirectResponse {
            $this->credits->savePacks(Input::string($data, 'packs'));

            return back()->with('status', 'Pacchetti salvati.');
        });
    }

    /** Vendita di un pacchetto in segreteria: l'incasso in prima nota e le unità subito sul saldo del socio. */
    public function sell(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate([
            'person_id' => ['required', 'uuid'],
            'credits' => ['required', 'integer', 'between:1,100000'],
            'account_id' => ['required', 'uuid'],
            'method' => ['nullable', Rule::in(array_map(static fn (PaymentMethod $m): string => $m->value, PaymentMethod::cases()))],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($data, $user): RedirectResponse {
            $credits = is_numeric($c = Input::raw($data, 'credits')) ? (int) $c : 0;
            $pack = null;
            foreach ($this->credits->packs() as $p) {
                if ($p['credits'] === $credits) {
                    $pack = $p;
                }
            }
            if ($pack === null) {
                throw new CreditError('Scegli uno dei pacchetti in vendita.');
            }
            $method = Input::optionalString($data, 'method') ?? '';
            $receipt = $this->credits->sell(Input::string($data, 'person_id'), $credits, $pack['price_cents'], Input::string($data, 'account_id'),
                now('Europe/Rome')->toDateString(), $method !== '' ? $method : null, is_string($user) ? $user : null, 'desk');

            return back()->with('status', 'Pacchetto venduto: '.$this->credits->coinName()->plural.' già sul conto del socio.'.($receipt !== null ? ' Ricevuta '.$receipt.'.' : ''));
        });
    }

    public function saveRules(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate(['months' => ['boolean'], 'refund_in_coins' => ['boolean'], 'for_minors' => ['boolean'], 'year_end' => ['nullable', Rule::in(['keep', 'expire'])]]));
        $this->courseCoins->saveRules(Input::bool($data, 'months', false), Input::bool($data, 'refund_in_coins', false), Input::bool($data, 'for_minors', false));
        $yearEnd = Input::optionalString($data, 'year_end');
        if ($yearEnd !== null) {
            $this->expiry->set($yearEnd === 'expire');
        }

        return back()->with('status', 'Regole salvate: valgono da adesso, quanto è già stato pagato non cambia.');
    }

    /** IVA dei pacchetti: senza (di partenza) o con l'aliquota scelta; vale dagli acquisti successivi. */
    public function savePacksVat(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate(['with_vat' => ['boolean'], 'rate' => ['nullable', 'required_if_accepted:with_vat', 'integer', 'between:0,30']]));

        return $this->attempt(function () use ($data): RedirectResponse {
            $r = Input::raw($data, 'rate');
            $rate = Input::bool($data, 'with_vat', false) && is_numeric($r) ? (int) $r : null;
            $this->credits->savePacksVat($rate);

            return back()->with('status', ($rate === null ? 'Pacchetti senza IVA' : 'Pacchetti con '.OrgFiscal::label($rate)).': vale dagli acquisti successivi, quelli già registrati non cambiano.');
        });
    }

    /** Dalla scheda del corso: la segreteria paga un mese in moneta per il socio (dal saldo di chi paga quel mese). */
    public function payMonth(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate([
            'activity_id' => ['required', 'uuid'], 'person_id' => ['required', 'uuid'], 'payer_id' => ['required', 'uuid'],
            'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        try {
            $n = $this->courseCoins->pay(Input::string($data, 'activity_id'), Input::string($data, 'person_id'), Input::string($data, 'month'), Input::string($data, 'payer_id'), is_string($user) ? $user : null);
        } catch (CreditError $e) {
            // La scheda del corso mostra gli errori come quelli degli incassi.
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Mese pagato con '.$this->credits->coinName()->n($n).'.');
    }

    /** «Da restituire in euro»: la restituzione entra in prima nota sul conto e alla data scelti. */
    public function returnEuro(Request $request, string $refund): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate([
            'account_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'method' => ['nullable', Rule::in(array_map(static fn (PaymentMethod $m): string => $m->value, PaymentMethod::cases()))],
        ]));

        return $this->attempt(function () use ($refund, $data): RedirectResponse {
            $cents = $this->courseCoins->returnEuro($refund, Input::string($data, 'account_id'), Input::string($data, 'date'), Input::optionalString($data, 'method'));

            return back()->with('status', 'Restituzione di '.Money::format($cents).' registrata in prima nota.');
        });
    }

    public function refundHandled(string $refund): RedirectResponse
    {
        $this->assertEnabled();
        $this->courseCoins->failedRefundHandled($refund);

        return back()->with('status', 'Segnata come sistemata.');
    }

    public function adjust(Request $request): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate([
            'person_id' => ['required', 'uuid'],
            'delta' => ['required', 'integer', 'between:-100000,100000'],
            'note' => ['nullable', 'string', 'max:190'],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($data, $user): RedirectResponse {
            $this->credits->adjust(Input::string($data, 'person_id'), (is_numeric($d = Input::raw($data, 'delta')) ? (int) $d : 0), Input::string($data, 'note'), is_string($user) ? $user : null);

            return back()->with('status', 'Rettifica registrata.');
        });
    }

    /** «Riattiva» la moneta scaduta di un socio: torna nel saldo come nuova, senza incasso; motivo obbligatorio, una volta sola. */
    public function revive(Request $request, string $entry): RedirectResponse
    {
        $this->assertEnabled();
        $data = Input::of($request->validate(['credits' => ['required', 'integer', 'between:1,100000'], 'reason' => ['nullable', 'string', 'max:120']]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($entry, $data, $user): RedirectResponse {
            $n = is_numeric($c = Input::raw($data, 'credits')) ? (int) $c : 0;
            $this->credits->revive($entry, $n, Input::optionalString($data, 'reason') ?? '', is_string($user) ? $user : null);

            return back()->with('status', 'Riattivati '.$this->credits->coinName()->n($n).': tornano nel saldo come nuovi, senza incasso.');
        });
    }

    /** @return array{end: string, people: int, coins: string, notice: string}|null */
    private function expirySummary(): ?array
    {
        $s = $this->expiry->summary(now('Europe/Rome')->toDateString());

        return $s === null ? null : ['end' => date('d/m/Y', (int) strtotime($s['end'])), 'people' => $s['people'], 'coins' => $this->credits->coinName()->n($s['coins']),
            'notice' => date('d/m/Y', (int) strtotime($s['notice']))];
    }

    private function assertEnabled(): void
    {
        if (! $this->credits->enabled()) {
            abort(404);
        }
    }

    private function setting(string $key): string
    {
        $v = $this->settings->get($key);

        return is_string($v) ? $v : '';
    }

    /** @param  Closure(): RedirectResponse  $action */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (CreditError $e) {
            throw ValidationException::withMessages(['credits' => $e->getMessage()]);
        }
    }
}
