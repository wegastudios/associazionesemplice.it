<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Sport\Models\Reimbursement;
use App\Modules\Sport\Rules\Expiry;
use App\Modules\Sport\Rules\SportFiscalRules;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Registro dei rimborsi forfettari ai volontari sportivi: data, evento, delibera, importo. Il tetto mensile è una regola
 * fiscale dell'ente (SportFiscalRules::VOLUNTEER_FLAT): se il mese lo supera, si avvisa e basta, non si blocca niente. I rimborsi
 * NON entrano nei calcoli del lavoro sportivo (soglie, ritenuta) finché i consulenti non dicono se concorrono ai 15.000 €.
 * DA FAR CONTROLLARE AI CONSULENTI.
 *
 * @phpstan-type Row array{id: string, person_id: string, person: string, paid_on: string, event_name: string, resolution: string, amount_cents: int, notes: string, month_cents: int, cap_cents: int, over_cap: bool}
 */
final readonly class ReimbursementService
{
    public function __construct(private OrgContext $context, private DatabaseManager $db, private FiscalRules $rules) {}

    /** @throws InvalidArgumentException */
    public function add(string $personId, string $paidOn, string $event, string $resolution, int $cents, string $notes): Reimbursement
    {
        $exists = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->exists();
        if (! $exists) {
            throw new InvalidArgumentException('Persona non trovata.');
        }
        if (! Expiry::isDate($paidOn)) {
            throw new InvalidArgumentException('La data del rimborso non è valida.');
        }
        $event = self::text($event, 120);
        if ($event === '') {
            throw new InvalidArgumentException('Indica l\'evento per cui è il rimborso.');
        }
        if ($cents <= 0) {
            throw new InvalidArgumentException('L\'importo deve essere maggiore di zero.');
        }

        return Reimbursement::query()->create(['person_id' => $personId, 'paid_on' => $paidOn, 'event_name' => $event,
            'resolution' => self::text($resolution, 120), 'amount_cents' => $cents, 'notes' => self::text($notes, 255)]);
    }

    /** @throws InvalidArgumentException */
    public function delete(string $id): void
    {
        $row = Reimbursement::query()->find($id);
        if ($row === null) {
            throw new InvalidArgumentException('Rimborso non trovato.');
        }
        $row->delete();
    }

    /**
     * I rimborsi dell'anno (o di tutti gli anni se $year è null), con il totale del mese per la stessa persona e il tetto in vigore.
     *
     * @return list<Row>
     */
    public function rows(?int $year = null): array
    {
        $query = Reimbursement::query()->orderBy('paid_on')->orderBy('created_at');
        if ($year !== null) {
            $query->whereBetween('paid_on', ["{$year}-01-01", "{$year}-12-31"]);
        }
        $items = $query->get();
        $names = $this->names(array_map(static fn (Reimbursement $r): string => $r->person_id, $items->all()));
        /** @var array<string, int> $month */
        $month = [];
        foreach ($items as $r) {
            $k = $r->person_id.'|'.substr($r->paid_on, 0, 7);
            $month[$k] = ($month[$k] ?? 0) + $r->amount_cents;
        }
        $out = [];
        foreach ($items as $r) {
            $total = $month[$r->person_id.'|'.substr($r->paid_on, 0, 7)];
            $cap = $this->rules->int(SportFiscalRules::VOLUNTEER_FLAT, substr($r->paid_on, 0, 10));
            $out[] = ['id' => $r->id, 'person_id' => $r->person_id, 'person' => $names[$r->person_id] ?? '', 'paid_on' => substr($r->paid_on, 0, 10), 'event_name' => $r->event_name,
                'resolution' => $r->resolution, 'amount_cents' => $r->amount_cents, 'notes' => $r->notes, 'month_cents' => $total, 'cap_cents' => $cap, 'over_cap' => $total > $cap];
        }

        return $out;
    }

    /** Persona eliminata (resa anonima): i suoi rimborsi si cancellano con lei. */
    public function onPersonDeleted(PersonDeleted $event): void
    {
        Reimbursement::query()->where('person_id', $event->personId)->delete();
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        $names = [];
        if ($ids === []) {
            return $names;
        }
        foreach ($this->connection()->table('app.people')->whereIn('id', array_values(array_unique($ids)))->get(['id', 'first_name', 'last_name']) as $p) {
            if (is_string($p->id ?? null)) {
                $names[$p->id] = trim((is_string($p->last_name ?? null) ? $p->last_name : '').' '.(is_string($p->first_name ?? null) ? $p->first_name : ''));
            }
        }

        return $names;
    }

    private static function text(string $value, int $max): string
    {
        return mb_substr(trim(strip_tags($value)), 0, $max);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
