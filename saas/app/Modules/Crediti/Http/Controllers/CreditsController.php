<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Http\Controllers;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Rules\CreditRules;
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
    private const KINDS = ['buy' => 'Acquisto', 'spend' => 'Spesa', 'refund' => 'Rimborso', 'adjust' => 'Rettifica'];

    public function __construct(
        private CreditService $credits,
        private OrgSettings $settings,
        private Ledger $ledger,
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
