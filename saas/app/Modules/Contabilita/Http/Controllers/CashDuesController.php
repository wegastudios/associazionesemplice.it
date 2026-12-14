<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Ledger\DuesCollection;
use App\Modules\Core\Contracts\Input;
use App\Modules\Soci\Contracts\People;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cassa dal dovuto (dal plugin: incasso partendo dal dovuto e cassa per più persone). Si scelgono una o più persone, si
 * spuntano le loro voci dovute (con sconto e motivo) e si registra UN incasso con UNA ricevuta; chi paga è una di loro.
 */
final class CashDuesController
{
    private const MAX_PEOPLE = 10;

    public function __construct(
        private DuesCollection $dues,
        private Ledger $ledger,
        private People $people,
    ) {}

    public function show(Request $request): Response
    {
        $ids = [];
        foreach ((array) $request->query('persone', []) as $id) {
            if (is_string($id) && Str::isUuid($id) && ! in_array($id, $ids, true) && count($ids) < self::MAX_PEOPLE) {
                $ids[] = $id;
            }
        }
        $people = [];
        foreach ($ids as $id) {
            $card = $this->people->card($id);
            if ($card !== null) {
                $people[] = ['id' => $id, 'name' => trim($card['first_name'].' '.$card['last_name'])];
            }
        }
        $known = array_column($people, 'id');

        return Inertia::render('Contabilita/Cassa', [
            'people' => $people,
            'dues' => array_map(static fn (array $d): array => $d + ['amount' => Money::format($d['amount_cents'])], $this->dues->dues($known)),
            'accounts' => fn (): array => $this->accounts(),
            'methods' => fn (): array => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
            'today' => now()->toDateString(),
        ]);
    }

    public function collect(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->toDateString()],
            'account_id' => ['required', 'uuid'],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
            'payer_id' => ['nullable', 'uuid'],
            'receipt' => ['boolean'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.key' => ['required', 'string', 'max:120'],
            'items.*.amount' => ['required', 'string', 'max:20'],
            'items.*.discount' => ['nullable', 'string', 'max:20'],
            'items.*.discount_note' => ['nullable', 'string', 'max:80'],
            'submission' => ['nullable', 'uuid'],
        ]));

        $items = [];
        foreach (Input::rows($data, 'items') as $i => $row) {
            $discount = Input::optionalString($row, 'discount') === null ? 0 : self::cents(Input::raw($row, 'discount'), "items.{$i}.discount");
            $items[] = [
                'key' => Input::string($row, 'key'),
                'cents' => self::cents(Input::raw($row, 'amount'), "items.{$i}.amount", $discount > 0),
                'discount_cents' => $discount,
                'note' => Input::optionalString($row, 'discount_note') ?? '',
            ];
        }

        // Lo stesso invio due volte (doppio clic, rete lenta) registra una volta sola.
        $token = Input::optionalString($data, 'submission');
        $user = $request->user()?->getAuthIdentifier();
        $key = $token === null ? null : 'cash-dues:'.(is_string($user) || is_int($user) ? (string) $user : '').':'.$token;
        if ($key !== null && ! Cache::add($key, '', 600)) {
            return back()->with('status', 'Incasso già inviato: attendi un momento.');
        }
        try {
            $method = Input::optionalString($data, 'method');
            $result = $this->dues->collect($items, Input::string($data, 'account_id'), Input::string($data, 'date'),
                $method === null ? null : PaymentMethod::from($method), Input::optionalString($data, 'payer_id'), Input::bool($data, 'receipt', true));
        } catch (LedgerError $e) {
            if ($key !== null) {
                Cache::forget($key);
            }
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $result['receipt'] === null ? 'Incasso registrato.' : "Incasso registrato: ricevuta n. {$result['receipt']}.");
    }

    /** @return list<array{id: string, name: string, cash: bool}> i conti aperti, prima cassa e POS (cassa contanti in testa), poi gli altri */
    private function accounts(): array
    {
        $first = $this->ledger->cashAccounts();
        $out = array_map(static fn (array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'cash' => $a['kind'] === 'cash'], $first);
        $seen = array_column($first, 'id');
        foreach ($this->ledger->openAccounts() as $a) {
            if (! in_array($a['id'], $seen, true)) {
                $out[] = ['id' => $a['id'], 'name' => $a['name'], 'cash' => false];
            }
        }

        return $out;
    }

    /** @param  bool  $zero  zero ammesso (voce gratis, con lo sconto) */
    private static function cents(mixed $value, string $field, bool $zero = false): int
    {
        $cents = Money::parse(is_string($value) ? $value : null);
        if ($cents === null || $cents < 0 || ($cents === 0 && ! $zero)) {
            throw ValidationException::withMessages([$field => 'Importo non valido.']);
        }

        return $cents;
    }
}
