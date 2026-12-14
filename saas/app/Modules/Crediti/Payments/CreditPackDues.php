<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Payments;

use App\Modules\Core\Contracts\PayableChoices;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Services\CreditService;
use Illuminate\Contracts\Auth\Factory as Auth;
use InvalidArgumentException;

/**
 * Pacchetti della moneta interna comprati online (dal plugin, PaymentItems::CREDITS e Credits::granted_online), chiave
 * c:{persona}:{quantità}. Non sono un dovuto ma una scelta: si propongono ai soci con la tessera, solo a funzione accesa.
 * All'incasso prima l'entrata in prima nota («Altre entrate», con l'IVA dei pacchetti scelta dall'associazione, di partenza senza), poi le unità sul saldo.
 */
final readonly class CreditPackDues implements PayableChoices, PayableDues
{
    public function __construct(private CreditService $credits, private Auth $auth) {}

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

    /** Riga d'incasso per la cassa della segreteria: come la vendita del pacchetto in segreteria (CreditService::sell()). */
    public function line(string $key, int $cents, int $discountCents, string $note, string $date): array
    {
        [$personId, $credits] = self::parse($key);
        try {
            return $this->credits->packLine($personId, $credits, $cents, $discountCents);
        } catch (CreditError $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    /** Le unità sul saldo del socio, legate al movimento, come la vendita in segreteria. */
    public function attach(string $key, string $transactionId, string $date): void
    {
        [$personId, $credits] = self::parse($key);
        $user = $this->auth->guard()->id();
        try {
            $this->credits->attachSale($personId, $credits, $transactionId, is_string($user) ? $user : null);
        } catch (CreditError $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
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

    /** @return array{0: string, 1: int} persona e quantità del pacchetto */
    private static function parse(string $key): array
    {
        if (preg_match('/^c:([0-9a-f-]{36}):(\d{1,6})$/', $key, $m) !== 1) {
            throw new InvalidArgumentException('Voce non valida.');
        }

        return [$m[1], (int) $m[2]];
    }
}
