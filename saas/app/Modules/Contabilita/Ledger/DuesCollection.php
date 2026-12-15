<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\PayableDues;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Cassa della segreteria dal dovuto (come il plugin: incasso partendo dal dovuto della persona e cassa per più persone):
 * le voci scelte fra quelle dovute (PayableDues) diventano UN incasso con UNA ricevuta, una riga per voce con la sua
 * persona, attività, mese e sconto. Ogni modulo controlla la sua voce (line) e la collega al movimento (attach), tutto in
 * una transazione: se una voce non va, non si registra niente.
 */
final readonly class DuesCollection
{
    public function __construct(
        private Ledger $ledger,
        private Container $app,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    /**
     * @param  list<array{key: string, cents: int, discount_cents?: int, note?: string}>  $items
     * @param  string|null  $payerId  chi paga (anche per gli altri)
     * @return array{receipt_id: string|null, receipt: string|null, transactions: list<string>}
     *
     * @throws LedgerError
     */
    public function collect(array $items, string $accountId, string $date, ?PaymentMethod $method, ?string $payerId, bool $receipt = true): array
    {
        if ($items === []) {
            throw new LedgerError('Scegli almeno una voce da incassare.');
        }
        $keys = array_column($items, 'key');
        if (count($keys) !== count(array_unique($keys))) {
            throw new LedgerError('La stessa voce è stata scelta due volte.');
        }

        /** @var array{receipt_id: string|null, receipt: string|null, transactions: list<string>} $result */
        $result = $this->db->connection($this->context->require()->connection)->transaction(function () use ($items, $accountId, $date, $method, $payerId, $receipt): array {
            $lines = [];
            $owners = [];
            foreach ($items as $n => $item) {
                $owner = $this->owner($item['key']);
                $discount = $item['discount_cents'] ?? 0;
                $note = $item['note'] ?? '';
                try {
                    $l = $owner->line($item['key'], $item['cents'], $discount, $note, $date);
                } catch (InvalidArgumentException $e) {
                    throw new LedgerError('Voce '.($n + 1).': '.$e->getMessage(), 0, $e);
                }
                $lines[] = new IncomeLine($l['category_id'], $item['cents'], $l['description'], $l['competence_month'], $l['vat_rate'] ?? null, $discount, $note, $l['person_id'], $l['activity_id']);
                $owners[] = $owner;
            }
            $result = $this->ledger->recordIncome(new Income($date, $accountId, $lines, $method, $payerId, $receipt));
            foreach ($items as $n => $item) {
                try {
                    $owners[$n]->attach($item['key'], $result['transactions'][$n], $date);
                } catch (InvalidArgumentException $e) {
                    throw new LedgerError('Voce '.($n + 1).': '.$e->getMessage(), 0, $e);
                }
            }

            return $result;
        });

        return $result;
    }

    /**
     * Le voci dovute ora da queste persone, da tutti i moduli (le donazioni no: non sono mai dovute), con quanto resta.
     *
     * @param  list<string>  $personIds
     * @return list<array{key: string, person_id: string, group: string, label: string, amount_cents: int}>
     */
    public function dues(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->app->tagged(PayableDues::TAG) as $m) {
            if (! $m instanceof PayableDues) {
                continue;
            }
            foreach ($m->dues($personIds) as $d) {
                if (($d['donation'] ?? false) || $d['amount_cents'] <= 0) {
                    continue;
                }
                $out[] = ['key' => $d['key'], 'person_id' => $d['person_id'], 'group' => $d['group'], 'label' => $d['label'], 'amount_cents' => $d['amount_cents']];
            }
        }

        return $out;
    }

    private function owner(string $key): PayableDues
    {
        foreach ($this->app->tagged(PayableDues::TAG) as $m) {
            if ($m instanceof PayableDues && $m->owns($key)) {
                return $m;
            }
        }

        throw new LedgerError('Voce non riconosciuta.');
    }
}
