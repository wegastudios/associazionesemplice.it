<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\VitaAssociativa\Models\InventoryItem;
use App\Modules\VitaAssociativa\Models\InventoryLoan;
use App\Modules\VitaAssociativa\Rules\LoanRules;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Registro dei beni dell'associazione e dei prestiti a soci e volontari (dal plugin, Inventory). Non c'entra con le
 * risorse prenotabili (sale e attrezzature da prenotare). Le regole pure stanno in Rules\LoanRules.
 *
 * @phpstan-type ItemRow array{id: string, name: string, category: string, code: string, quantity: int, state: string, state_label: string, location: string, value: string, purchased_on: string, notes: string, has_image: bool, out: int, available: int}
 * @phpstan-type LoanRow array{id: string, item_id: string, item_name: string, item_code: string, person_id: string, person_name: string, quantity: int, lent_on: string, due_on: string, returned_on: string, notes_out: string, notes_in: string, status: string, status_label: string, days_late: int}
 */
final readonly class InventoryService
{
    public function __construct(private OrgContext $context, private DatabaseManager $db, private AuditLog $audit, private ImageStore $images) {}

    // ---------- Beni ----------

    /**
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function saveItem(?string $id, array $in): InventoryItem
    {
        $name = mb_substr(self::text($in, 'name'), 0, 190);
        if ($name === '') {
            throw new InvalidArgumentException('Scrivi il nome del bene.');
        }
        $q = $in['quantity'] ?? 1;
        $qty = is_numeric($q) ? (int) $q : 0;
        if ($qty < 1 || $qty > 100000) {
            throw new InvalidArgumentException('La quantità deve essere almeno 1.');
        }
        $state = self::text($in, 'state');
        $state = $state === '' ? 'good' : $state;
        if (! isset(LoanRules::itemStates()[$state])) {
            throw new InvalidArgumentException('Scegli lo stato del bene.');
        }
        $code = mb_substr(self::text($in, 'code'), 0, 60);
        $value = self::text($in, 'value');
        $cents = $value === '' ? null : Money::parse($value);
        if ($value !== '' && ($cents === null || $cents < 0)) {
            throw new InvalidArgumentException('Il valore non è valido.');
        }
        $bought = self::text($in, 'purchased_on');
        if ($bought !== '' && ! LoanRules::isDate($bought)) {
            throw new InvalidArgumentException('La data d\'acquisto non è valida.');
        }

        return $this->connection()->transaction(function () use ($id, $in, $name, $qty, $state, $code, $cents, $bought): InventoryItem {
            $old = null;
            if ($id !== null) {
                // Lo stesso blocco del prestito: la quantità non scende sotto i pezzi fuori mentre qualcuno presta.
                $this->lockItem($id);
                $old = $this->need($id);
                $out = $this->outQuantity($id);
                if ($qty < $out) {
                    throw new InvalidArgumentException('Ci sono '.$out.' pezzi in prestito: la quantità non può essere più bassa.');
                }
            }
            if ($code !== '') {
                $dup = InventoryItem::query()->whereNull('deleted_at')->where('code', $code);
                if ($id !== null) {
                    $dup->where('id', '<>', $id);
                }
                if ($dup->exists()) {
                    throw new InvalidArgumentException('Esiste già un bene con questo codice.');
                }
            }
            $d = [
                'name' => $name, 'category' => mb_substr(self::text($in, 'category'), 0, 80), 'code' => $code === '' ? null : $code, 'quantity' => $qty,
                'state' => $state, 'location' => mb_substr(self::text($in, 'location'), 0, 190), 'value_cents' => $cents,
                'purchased_on' => $bought === '' ? null : $bought, 'notes' => mb_substr(self::text($in, 'notes'), 0, 3000),
            ];
            if ($old !== null) {
                $old->update($d);
                $this->audit->record('item.updated', 'app.inventory_items', $old->id, ['state' => $state]);

                return $old;
            }
            $item = InventoryItem::query()->create($d);
            $this->audit->record('item.created', 'app.inventory_items', $item->id);

            return $item;
        });
    }

    /** @throws InvalidArgumentException */
    public function deleteItem(string $id): void
    {
        $item = $this->connection()->transaction(function () use ($id): InventoryItem {
            $this->lockItem($id);
            $item = $this->need($id);
            if ($this->outQuantity($id) > 0) {
                throw new InvalidArgumentException('Il bene è in prestito: registra prima il rientro.');
            }
            $item->update(['deleted_at' => now()]);
            $this->audit->record('item.deleted', 'app.inventory_items', $id);

            return $item;
        });
        $this->images->remove($item); // la foto non resta sul disco
    }

    public function find(string $id): ?InventoryItem
    {
        return InventoryItem::query()->whereNull('deleted_at')->find($id);
    }

    /** Pezzi di un bene fuori in prestito. */
    public function outQuantity(string $itemId): int
    {
        return (int) InventoryLoan::query()->where('item_id', $itemId)->whereNull('returned_on')->sum('quantity');
    }

    /** @return list<ItemRow> per categoria e nome */
    public function items(string $q = '', string $category = ''): array
    {
        $query = InventoryItem::query()->whereNull('deleted_at');
        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(static fn ($w) => $w->where('name', 'ilike', $like)->orWhere('code', 'ilike', $like)->orWhere('location', 'ilike', $like));
        }
        if ($category !== '') {
            $query->where('category', $category);
        }
        $items = $query->orderBy('category')->orderBy('name')->get();
        $out = [];
        foreach ($items as $i) {
            $out[$i->id] = 0;
        }
        foreach (InventoryLoan::query()->whereIn('item_id', array_keys($out))->whereNull('returned_on')->get(['item_id', 'quantity']) as $l) {
            $out[$l->item_id] = ($out[$l->item_id] ?? 0) + $l->quantity;
        }

        return array_values($items->map(static fn (InventoryItem $i): array => [
            'id' => $i->id, 'name' => $i->name, 'category' => $i->category, 'code' => (string) $i->code, 'quantity' => $i->quantity, 'state' => $i->state,
            'state_label' => LoanRules::itemStates()[$i->state] ?? $i->state, 'location' => $i->location,
            'value' => $i->value_cents === null ? '' : Money::plain($i->value_cents), 'purchased_on' => $i->purchased_on?->format('Y-m-d') ?? '', 'notes' => $i->notes, 'has_image' => $i->image_path !== null,
            'out' => $out[$i->id] ?? 0, 'available' => LoanRules::available($i->quantity, $out[$i->id] ?? 0),
        ])->all());
    }

    /** @return list<string> */
    public function categories(): array
    {
        return array_values(array_filter(InventoryItem::query()->whereNull('deleted_at')->where('category', '<>', '')->distinct()->orderBy('category')->pluck('category')->all(), is_string(...)));
    }

    // ---------- Prestiti ----------

    /** @throws InvalidArgumentException */
    public function lend(string $itemId, string $personId, int $qty, string $lentOn, string $dueOn, string $notes = '', ?string $userId = null): InventoryLoan
    {
        $err = LoanRules::checkDates($lentOn, $dueOn);
        if ($err !== null) {
            throw new InvalidArgumentException($err);
        }

        return $this->connection()->transaction(function () use ($itemId, $personId, $qty, $lentOn, $dueOn, $notes, $userId): InventoryLoan {
            $this->lockItem($itemId);
            $item = $this->need($itemId);
            if (! $this->isMember($personId)) {
                throw new InvalidArgumentException('Scegli un socio o volontario.');
            }
            $err = LoanRules::checkQuantity($qty, LoanRules::available($item->quantity, $this->outQuantity($itemId)), $item->state);
            if ($err !== null) {
                throw new InvalidArgumentException($err);
            }
            $loan = InventoryLoan::query()->create([
                'item_id' => $itemId, 'person_id' => $personId, 'quantity' => $qty, 'lent_on' => $lentOn, 'due_on' => $dueOn,
                'notes_out' => mb_substr(trim($notes), 0, 255), 'created_by' => $userId,
            ]);
            $this->audit->record('loan.created', 'app.inventory_loans', $loan->id, ['item' => $itemId, 'person' => $personId, 'qty' => $qty]);

            return $loan;
        });
    }

    /** @throws InvalidArgumentException */
    public function returnLoan(string $loanId, string $returnedOn, string $notes = '', string $newState = ''): void
    {
        $this->connection()->transaction(function () use ($loanId, $returnedOn, $notes, $newState): void {
            $loan = InventoryLoan::query()->find($loanId) ?? throw new InvalidArgumentException('Prestito non trovato.');
            $this->lockItem($loan->item_id);
            $loan->refresh();
            if ($loan->returned_on !== null) {
                throw new InvalidArgumentException('Il rientro è già registrato.');
            }
            $err = LoanRules::checkReturn($loan->lent_on->format('Y-m-d'), $returnedOn);
            if ($err !== null) {
                throw new InvalidArgumentException($err);
            }
            $loan->update(['returned_on' => $returnedOn, 'notes_in' => mb_substr(trim($notes), 0, 255)]);
            if ($newState !== '' && isset(LoanRules::itemStates()[$newState])) { // il bene può rientrare rovinato
                InventoryItem::query()->whereKey($loan->item_id)->update(['state' => $newState, 'updated_at' => now()]);
            }
            $this->audit->record('loan.returned', 'app.inventory_loans', $loan->id, ['item' => $loan->item_id]);
        });
    }

    /**
     * Storico dei prestiti, dal più recente, con nome del bene e della persona e la situazione.
     *
     * @return list<LoanRow>
     */
    public function loans(?string $itemId = null, ?string $personId = null, bool $openOnly = false): array
    {
        $q = InventoryLoan::query()->orderByDesc('lent_on')->orderByDesc('created_at');
        if ($itemId !== null) {
            $q->where('item_id', $itemId);
        }
        if ($personId !== null) {
            $q->where('person_id', $personId);
        }
        if ($openOnly) {
            $q->whereNull('returned_on');
        }
        $loans = $q->get();
        $items = InventoryItem::query()->whereIn('id', $loans->pluck('item_id')->unique()->all())->get()->keyBy('id');
        $names = $this->names(array_values(array_unique(array_map(static fn (InventoryLoan $l): string => $l->person_id, $loans->all()))));
        $today = now('Europe/Rome')->toDateString();
        $out = [];
        foreach ($loans as $l) {
            $due = $l->due_on->format('Y-m-d');
            $ret = $l->returned_on?->format('Y-m-d');
            $status = LoanRules::status($due, $ret, $today);
            $item = $items->get($l->item_id);
            $out[] = [
                'id' => $l->id, 'item_id' => $l->item_id, 'item_name' => $item instanceof InventoryItem ? $item->name : '', 'item_code' => $item instanceof InventoryItem ? (string) $item->code : '',
                'person_id' => $l->person_id, 'person_name' => $names[$l->person_id] ?? 'Persona anonimizzata', 'quantity' => $l->quantity,
                'lent_on' => $l->lent_on->format('Y-m-d'), 'due_on' => $due, 'returned_on' => $ret ?? '', 'notes_out' => $l->notes_out, 'notes_in' => $l->notes_in,
                'status' => $status, 'status_label' => LoanRules::loanLabels()[$status] ?? $status, 'days_late' => LoanRules::daysLate($due, $ret, $today),
            ];
        }

        return $out;
    }

    /**
     * Prestiti con il rientro scaduto, dal più vecchio.
     *
     * @return list<LoanRow>
     */
    public function overdue(): array
    {
        $out = array_values(array_filter($this->loans(null, null, true), static fn (array $l): bool => $l['status'] === LoanRules::OVERDUE));
        usort($out, static fn (array $a, array $b): int => strcmp($a['due_on'], $b['due_on']));

        return $out;
    }

    /**
     * Chi può prendere un bene in prestito: soci e volontari, per cognome.
     *
     * @return list<array{id: string, name: string}>
     */
    public function borrowers(): array
    {
        $types = array_values(array_map(static fn (MemberType $t): string => $t->value, array_filter(MemberType::cases(), static fn (MemberType $t): bool => $t->isMember())));
        $out = [];
        foreach ($this->connection()->table('app.people')->whereIn('type', $types)->whereNull('deleted_at')->whereNull('anonymized_at')->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name']) as $r) {
            $v = get_object_vars($r);
            if (is_string($v['id'] ?? null)) {
                $out[] = ['id' => $v['id'], 'name' => trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''))];
            }
        }

        return $out;
    }

    public function openLoansOf(string $personId): int
    {
        return InventoryLoan::query()->where('person_id', $personId)->whereNull('returned_on')->count();
    }

    // ---------- Interni ----------

    /** @throws InvalidArgumentException */
    private function need(string $id): InventoryItem
    {
        return $this->find($id) ?? throw new InvalidArgumentException('Bene non trovato.');
    }

    private function lockItem(string $id): void
    {
        $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['item:'.$id]);
    }

    /** Un socio o volontario, non anonimizzato né cancellato. */
    private function isMember(string $personId): bool
    {
        $row = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->first(['type']);
        $type = is_object($row) ? get_object_vars($row)['type'] ?? null : null;

        return is_string($type) && (MemberType::tryFrom($type)?->isMember() ?? false);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => nome; chi è anonimizzato o cancellato manca
     */
    private function names(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach ($this->connection()->table('app.people')->whereIn('id', $ids)->whereNull('anonymized_at')->whereNull('deleted_at')->get(['id', 'first_name', 'last_name']) as $r) {
            $v = get_object_vars($r);
            if (is_string($v['id'] ?? null)) {
                $out[$v['id']] = trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''));
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $in */
    private static function text(array $in, string $key): string
    {
        $v = $in[$key] ?? '';

        return is_string($v) ? trim($v) : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
