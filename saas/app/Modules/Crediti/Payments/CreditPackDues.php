<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Payments;

use App\Modules\Core\Contracts\PayableChoices;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Services\CreditService;
use InvalidArgumentException;

/**
 * Pacchetti della moneta interna comprati online (dal plugin, PaymentItems::CREDITS e Credits::granted_online), chiave
 * c:{persona}:{quantità}. Non sono un dovuto ma una scelta: si propongono ai soci con la tessera, solo a funzione accesa.
 * All'incasso prima l'entrata in prima nota («Altre entrate», con l'IVA dei pacchetti scelta dall'associazione, di partenza senza), poi le unità sul saldo.
 */
final readonly class CreditPackDues implements PayableChoices, PayableDues
{
    public function __construct(private CreditService $credits) {}

    public function choices(array $personIds): array
    {
        if (! $this->credits->enabled()) {
            return [];
        }
        $packs = $this->credits->packs();
        $members = $this->credits->members($personIds);
        if ($packs === [] || $members === []) {
            return [];
        }
        $name = $this->credits->coinName();
        $out = [];
        foreach ($members as $id => $who) {
            foreach ($packs as $p) {
                $out[] = ['key' => 'c:'.$id.':'.$p['credits'], 'person_id' => $id, 'group' => 'Ricarica '.$name->plural,
                    'label' => $name->n($p['credits']).(count($members) > 1 ? ' · '.$who : ''), 'amount_cents' => $p['price_cents']];
            }
        }

        return $out;
    }

    public function dues(array $personIds): array
    {
        return [];
    }

    public function owns(string $key): bool
    {
        return str_starts_with($key, 'c:');
    }

    /** Provvisorio: l'incasso dalla cassa della segreteria arriva con la PR del Gestionale (14/12/2026). */
    public function line(string $key, int $cents, int $discountCents, string $note, string $date): array
    {
        throw new InvalidArgumentException('Incasso di questa voce dalla cassa non ancora disponibile.');
    }

    public function attach(string $key, string $transactionId, string $date): void
    {
        throw new InvalidArgumentException('Incasso di questa voce dalla cassa non ancora disponibile.');
    }

    public function notEnrolled(string $key): ?string
    {
        return null;
    }

    public function settle(string $key, int $cents, string $accountId, string $date, string $method, bool $anyway = false): ?string
    {
        if (preg_match('/^c:([0-9a-f-]{36}):(\d{1,6})$/', $key, $m) !== 1 || $cents <= 0) {
            throw new InvalidArgumentException('Voce non valida.');
        }
        try {
            // I soldi sono arrivati: le unità si danno anche se nel frattempo il listino è cambiato.
            return $this->credits->sell($m[1], (int) $m[2], $cents, $accountId, $date, $method, null, 'payment');
        } catch (CreditError $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }
}
