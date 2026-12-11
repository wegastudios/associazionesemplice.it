<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Sport\Models\Contract;
use App\Modules\Sport\Models\OtherIncome;
use App\Modules\Sport\Models\Payment;
use App\Modules\Sport\Rules\Expiry;
use App\Modules\Sport\Rules\SportFiscalRules;
use App\Modules\Sport\Rules\SportWorkRules;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Lavoro sportivo: rapporti, compensi pagati e riepilogo annuale per percipiente. Regole in SportWorkRules (DA FAR CONTROLLARE
 * AI CONSULENTI). Il cumulo dell'anno = compensi dichiarati dalla persona per altri incarichi + compensi pagati da noi, in
 * ordine di data: a ogni modifica la divisione di tutti i compensi di quella persona nell'anno si ricalcola.
 *
 * @phpstan-type SummaryRow array{person_id: string, name: string, other_cents: int, signed_on: string|null, gross_cents: int, cumulative_cents: int, taxable_cents: int, exempt_cents: int, contribution_base_cents: int, withholding_cents: int, net_cents: int, band: string}
 */
final readonly class WorkService
{
    public function __construct(private OrgContext $context, private DatabaseManager $db, private FiscalRules $rules) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws InvalidArgumentException
     */
    public function addContract(string $personId, array $input): Contract
    {
        $this->requirePerson($personId);
        $clean = SportWorkRules::cleanContract($input, array_keys($this->roleLabels()));
        if (! isset($this->activeKinds()[$clean['kind']])) {
            throw new InvalidArgumentException('Questo tipo di rapporto non è attivo per la vostra associazione.');
        }
        if (! isset($this->activeRoles()[$clean['role']])) {
            throw new InvalidArgumentException('Questa figura non è attiva per la vostra associazione.');
        }

        return Contract::query()->create(['person_id' => $personId] + $clean);
    }

    /**
     * I tipi di rapporto che l'ente ha attivi oggi.
     *
     * @return array<string, string>
     */
    public function activeKinds(): array
    {
        $on = AffiliationService::today();

        return array_filter(SportWorkRules::kinds(), fn (string $k): bool => $this->rules->bool(SportFiscalRules::kindKey($k), $on), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Le figure che l'ente ha attive oggi: quelle di legge accese e quelle aggiunte dall'ente e non spente.
     *
     * @return array<string, string>
     */
    public function activeRoles(): array
    {
        $on = AffiliationService::today();
        $roles = array_filter(SportWorkRules::roles(), fn (string $k): bool => $this->rules->bool(SportFiscalRules::roleKey($k), $on), ARRAY_FILTER_USE_KEY);
        foreach ($this->rules->items(SportFiscalRules::FIGURES, $on) as $item) {
            if ($item['active']) {
                $roles[$item['key']] = $item['label'];
            }
        }

        return $roles;
    }

    /**
     * Il nome di ogni figura, anche spenta: di legge e aggiunte dall'ente (per mostrare ed esportare i rapporti già registrati).
     *
     * @return array<string, string>
     */
    public function roleLabels(): array
    {
        return SportWorkRules::roles() + $this->rules->itemLabels(SportFiscalRules::FIGURES);
    }

    /** @throws InvalidArgumentException */
    public function deleteContract(string $id): void
    {
        $c = Contract::query()->find($id);
        if ($c === null) {
            throw new InvalidArgumentException('Rapporto non trovato.');
        }
        if (Payment::query()->where('contract_id', $id)->exists()) {
            throw new InvalidArgumentException('Il rapporto ha compensi registrati: togli prima quelli.');
        }
        $c->delete();
    }

    /**
     * Segna la comunicazione fatta (o la toglie, con null).
     *
     * @throws InvalidArgumentException
     */
    public function markCommunicated(string $id, ?string $on): void
    {
        $c = Contract::query()->find($id);
        if ($c === null) {
            throw new InvalidArgumentException('Rapporto non trovato.');
        }
        if ($on !== null && ! Expiry::isDate($on)) {
            throw new InvalidArgumentException('La data della comunicazione non è valida.');
        }
        $c->update(['communicated_on' => $on]);
    }

    /** @throws InvalidArgumentException */
    public function addPayment(string $contractId, string $paidOn, int $grossCents, string $notes = ''): Payment
    {
        $c = Contract::query()->find($contractId);
        if ($c === null) {
            throw new InvalidArgumentException('Rapporto non trovato.');
        }
        if (! Expiry::isDate($paidOn)) {
            throw new InvalidArgumentException('Indica la data del pagamento.');
        }
        if ($paidOn < $c->starts_on) {
            throw new InvalidArgumentException('Il pagamento non può essere prima dell\'inizio del rapporto.');
        }
        if ($grossCents <= 0) {
            throw new InvalidArgumentException('L\'importo deve essere maggiore di zero.');
        }
        $p = Payment::query()->create(['contract_id' => $contractId, 'person_id' => $c->person_id, 'paid_on' => $paidOn, 'gross_cents' => $grossCents,
            'notes' => mb_substr(trim(strip_tags($notes)), 0, 255)]);
        $this->recompute($c->person_id, (int) substr($paidOn, 0, 4));

        return $p;
    }

    /** @throws InvalidArgumentException */
    public function deletePayment(string $id): void
    {
        $p = Payment::query()->find($id);
        if ($p === null) {
            throw new InvalidArgumentException('Compenso non trovato.');
        }
        $p->delete();
        $this->recompute($p->person_id, (int) substr($p->paid_on, 0, 4));
    }

    /**
     * La persona dichiara quanto ha percepito nell'anno da altri soggetti sportivi.
     *
     * @throws InvalidArgumentException
     */
    public function declareOther(string $personId, int $year, int $cents, string $today, string $signedOn): void
    {
        $this->requirePerson($personId);
        if ($year < 2000 || $year > 2100) {
            throw new InvalidArgumentException('L\'anno non è valido.');
        }
        if ($cents < 0) {
            throw new InvalidArgumentException('L\'importo non può essere negativo.');
        }
        if (! Expiry::isDate($signedOn) || $signedOn > $today) {
            throw new InvalidArgumentException('Indica la data in cui il collaboratore ha firmato l\'autodichiarazione (non nel futuro).');
        }
        $row = OtherIncome::query()->where('person_id', $personId)->where('year', $year)->first();
        if ($row === null) {
            OtherIncome::query()->create(['person_id' => $personId, 'year' => $year, 'other_cents' => $cents, 'declared_on' => $today, 'signed_on' => $signedOn]);
        } else {
            $row->update(['other_cents' => $cents, 'declared_on' => $today, 'signed_on' => $signedOn]);
        }
        $this->recompute($personId, $year);
    }

    /**
     * Rapporti, i più recenti per primi, con la scadenza della comunicazione.
     *
     * @return list<array{id: string, person_id: string, person: string, kind: string, role: string, role_detail: string, starts_on: string, ends_on: string|null, fee_note: string, communicated_on: string|null, due_on: string, comm_status: string}>
     */
    public function contracts(string $today): array
    {
        $rows = Contract::query()->orderByDesc('starts_on')->get();
        $names = $this->names(array_map(static fn (Contract $c): string => $c->person_id, $rows->all()));
        $out = [];
        foreach ($rows as $c) {
            $due = SportWorkRules::communicationDue($c->starts_on, $this->rules->int(SportFiscalRules::RASD_DAY, $c->starts_on));
            $status = $c->communicated_on !== null ? 'done' : ($due < $today ? 'overdue' : 'pending');
            $out[] = ['id' => $c->id, 'person_id' => $c->person_id, 'person' => $names[$c->person_id] ?? '', 'kind' => $c->kind, 'role' => $c->role,
                'role_detail' => $c->role_detail, 'starts_on' => $c->starts_on, 'ends_on' => $c->ends_on, 'fee_note' => $c->fee_note,
                'communicated_on' => $c->communicated_on, 'due_on' => $due, 'comm_status' => $status];
        }

        return $out;
    }

    /**
     * Compensi dell'anno, in ordine di data.
     *
     * @return list<array{id: string, person: string, contract_id: string, role: string, paid_on: string, gross_cents: int, taxable_cents: int, withholding_cents: int, net_cents: int, notes: string}>
     */
    public function payments(int $year): array
    {
        $rows = Payment::query()->whereBetween('paid_on', ["{$year}-01-01", "{$year}-12-31"])->orderBy('paid_on')->orderBy('created_at')->get();
        $names = $this->names(array_map(static fn (Payment $p): string => $p->person_id, $rows->all()));
        $roles = [];
        $labels = $this->roleLabels();
        foreach (Contract::query()->whereIn('id', array_map(static fn (Payment $p): string => $p->contract_id, $rows->all()))->get() as $c) {
            $roles[$c->id] = $labels[$c->role] ?? $c->role;
        }
        $out = [];
        foreach ($rows as $p) {
            $out[] = ['id' => $p->id, 'person' => $names[$p->person_id] ?? '', 'contract_id' => $p->contract_id, 'role' => $roles[$p->contract_id] ?? '',
                'paid_on' => $p->paid_on, 'gross_cents' => $p->gross_cents, 'taxable_cents' => $p->taxable_cents, 'withholding_cents' => $p->withholding_cents,
                'net_cents' => $p->net_cents, 'notes' => $p->notes];
        }

        return $out;
    }

    /**
     * Tutti i compensi di tutti gli anni, per l'esportazione completa.
     *
     * @return list<array{person: string, paid_on: string, gross_cents: int, exempt_cents: int, taxable_cents: int, contribution_base_cents: int, withholding_cents: int, net_cents: int, notes: string}>
     */
    public function allPayments(): array
    {
        $rows = Payment::query()->orderBy('paid_on')->orderBy('created_at')->get();
        $names = $this->names(array_map(static fn (Payment $p): string => $p->person_id, $rows->all()));

        return array_values($rows->map(fn (Payment $p): array => ['person' => $names[$p->person_id] ?? '', 'paid_on' => $p->paid_on, 'gross_cents' => $p->gross_cents,
            'exempt_cents' => $p->exempt_cents, 'taxable_cents' => $p->taxable_cents, 'contribution_base_cents' => $p->contribution_base_cents,
            'withholding_cents' => $p->withholding_cents, 'net_cents' => $p->net_cents, 'notes' => $p->notes])->all());
    }

    /**
     * Riepilogo dell'anno per percipiente (per il 730 e la CU, che restano del consulente).
     *
     * @return list<SummaryRow>
     */
    public function summary(int $year): array
    {
        $zero = ['gross' => 0, 'taxable' => 0, 'exempt' => 0, 'base' => 0, 'wh' => 0, 'net' => 0];
        /** @var array<string, array{gross: int, taxable: int, exempt: int, base: int, wh: int, net: int}> $by */
        $by = [];
        foreach (Payment::query()->whereBetween('paid_on', ["{$year}-01-01", "{$year}-12-31"])->get() as $p) {
            $r = $by[$p->person_id] ?? $zero;
            $by[$p->person_id] = ['gross' => $r['gross'] + $p->gross_cents, 'taxable' => $r['taxable'] + $p->taxable_cents, 'exempt' => $r['exempt'] + $p->exempt_cents,
                'base' => $r['base'] + $p->contribution_base_cents, 'wh' => $r['wh'] + $p->withholding_cents, 'net' => $r['net'] + $p->net_cents];
        }
        /** @var array<string, string|null> $signed */
        $signed = [];
        /** @var array<string, int> $others */
        $others = [];
        foreach (OtherIncome::query()->where('year', $year)->get() as $o) {
            $others[$o->person_id] = $o->other_cents;
            $signed[$o->person_id] = $o->signed_on;
        }
        $ids = array_values(array_unique([...array_map('strval', array_keys($by)), ...array_map('strval', array_keys($others))]));
        $names = $this->names($ids);
        $out = [];
        foreach ($ids as $personId) {
            $r = $by[$personId] ?? $zero;
            $other = $others[$personId] ?? 0;
            $out[] = ['person_id' => $personId, 'name' => $names[$personId] ?? '', 'other_cents' => $other, 'signed_on' => $signed[$personId] ?? null, 'gross_cents' => $r['gross'],
                'cumulative_cents' => $other + $r['gross'], 'taxable_cents' => $r['taxable'], 'exempt_cents' => $r['exempt'],
                'contribution_base_cents' => $r['base'], 'withholding_cents' => $r['wh'], 'net_cents' => $r['net'], 'band' => SportWorkRules::band($other + $r['gross'], $this->rules->int(SportFiscalRules::CONTRIBUTION_THRESHOLD, "{$year}-12-31"), $this->rules->int(SportFiscalRules::TAX_THRESHOLD, "{$year}-12-31"))];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $out;
    }

    /** Persona eliminata (resa anonima): rapporti, compensi e dichiarazioni si cancellano con lei. */
    public function onPersonDeleted(PersonDeleted $event): void
    {
        Payment::query()->where('person_id', $event->personId)->delete();
        Contract::query()->where('person_id', $event->personId)->delete();
        OtherIncome::query()->where('person_id', $event->personId)->delete();
    }

    /** Ricalcola la divisione di tutti i compensi di una persona nell'anno, in ordine di data. */
    private function recompute(string $personId, int $year): void
    {
        $running = OtherIncome::query()->where('person_id', $personId)->where('year', $year)->value('other_cents');
        $running = is_int($running) ? $running : 0;
        $rows = Payment::query()->where('person_id', $personId)->whereBetween('paid_on', ["{$year}-01-01", "{$year}-12-31"])
            ->orderBy('paid_on')->orderBy('created_at')->orderBy('id')->get();
        foreach ($rows as $p) {
            $on = substr($p->paid_on, 0, 10);
            $s = SportWorkRules::split($running, $p->gross_cents, $this->rules->int(SportFiscalRules::CONTRIBUTION_THRESHOLD, $on), $this->rules->int(SportFiscalRules::TAX_THRESHOLD, $on), $this->rules->int(SportFiscalRules::WITHHOLDING, $on));
            $p->update(['prior_cents' => $running, 'taxable_cents' => $s['taxable'], 'exempt_cents' => $s['exemptTax'],
                'contribution_base_cents' => $s['contributionBase'], 'withholding_cents' => $s['withholding'], 'net_cents' => $s['net']]);
            $running += $p->gross_cents;
        }
    }

    /** @throws InvalidArgumentException */
    private function requirePerson(string $personId): void
    {
        $exists = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->exists();
        if (! $exists) {
            throw new InvalidArgumentException('Persona non trovata.');
        }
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

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
