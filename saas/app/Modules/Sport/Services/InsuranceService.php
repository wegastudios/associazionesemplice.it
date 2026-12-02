<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Sport\Models\Policy;
use App\Modules\Sport\Rules\Expiry;
use App\Modules\Sport\Rules\InsuranceRules;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Polizze assicurative dei volontari e registro con lo stato di copertura (dal plugin: Insurance).
 *
 * @phpstan-type RegisterRow array{person_id: string, name: string, policy: array{id: string, company: string, policy_no: string, valid_from: string, valid_to: string, notes: string}|null, status: string}
 */
final readonly class InsuranceService
{
    public function __construct(private OrgContext $context, private DatabaseManager $db) {}

    /** @throws InvalidArgumentException */
    public function add(string $personId, string $company, string $policyNo, string $from, string $to, string $notes = ''): Policy
    {
        $type = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->value('type');
        $member = is_string($type) ? MemberType::tryFrom($type) : null;
        if ($member === null || ! $member->isMember()) {
            throw new InvalidArgumentException('La polizza si registra per un socio.');
        }
        $company = mb_substr(trim(strip_tags($company)), 0, 120);
        if ($company === '') {
            throw new InvalidArgumentException('Indica la compagnia assicurativa.');
        }
        if (! Expiry::isDate($from) || ! Expiry::isDate($to)) {
            throw new InvalidArgumentException('Indica le date di inizio e di fine della copertura.');
        }
        if ($to < $from) {
            throw new InvalidArgumentException('La copertura non può finire prima di iniziare.');
        }

        return Policy::query()->create([
            'person_id' => $personId, 'company' => $company, 'policy_no' => mb_substr(trim(strip_tags($policyNo)), 0, 80),
            'valid_from' => $from, 'valid_to' => $to, 'notes' => mb_substr(trim(strip_tags($notes)), 0, 255),
        ]);
    }

    /** @throws InvalidArgumentException */
    public function delete(string $id): void
    {
        $p = Policy::query()->find($id);
        if ($p === null) {
            throw new InvalidArgumentException('Polizza non trovata.');
        }
        $p->delete();
    }

    /**
     * Registro dei volontari: i volontari non usciti, con la polizza che copre di più (già iniziata) e il suo stato.
     *
     * @return list<RegisterRow>
     */
    public function register(?string $today = null): array
    {
        $today ??= AffiliationService::today();
        $people = $this->connection()->table('app.people')->where('type', MemberType::Volunteer->value)->whereNull('deleted_at')
            ->whereNull('anonymized_at')->whereNull('left_on')->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name']);
        $ids = [];
        foreach ($people as $p) {
            if (is_string($p->id ?? null)) {
                $ids[] = $p->id;
            }
        }
        $best = [];
        if ($ids !== []) {
            foreach (Policy::query()->whereIn('person_id', $ids)->where('valid_from', '<=', $today)->orderByDesc('valid_to')->get() as $pol) {
                $best[$pol->person_id] ??= $pol;
            }
        }
        $out = [];
        foreach ($people as $p) {
            if (! is_string($p->id ?? null)) {
                continue;
            }
            $pol = $best[$p->id] ?? null;
            $out[] = [
                'person_id' => $p->id,
                'name' => trim((is_string($p->last_name ?? null) ? $p->last_name : '').' '.(is_string($p->first_name ?? null) ? $p->first_name : '')),
                'policy' => $pol === null ? null : ['id' => $pol->id, 'company' => $pol->company, 'policy_no' => $pol->policy_no, 'valid_from' => $pol->valid_from, 'valid_to' => $pol->valid_to, 'notes' => $pol->notes],
                'status' => InsuranceRules::statusOf($pol === null ? null : ['valid_from' => $pol->valid_from, 'valid_to' => $pol->valid_to], $today),
            ];
        }

        return $out;
    }

    /**
     * Tutte le polizze registrate con il nome della persona (per l'esportazione completa), le più recenti per prime.
     *
     * @return list<array{person: string, company: string, policy_no: string, valid_from: string, valid_to: string, notes: string}>
     */
    public function policies(): array
    {
        $rows = Policy::query()->orderByDesc('valid_to')->get();
        $names = [];
        $ids = array_values(array_unique(array_map(static fn (Policy $p): string => $p->person_id, $rows->all())));
        if ($ids !== []) {
            foreach ($this->connection()->table('app.people')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name']) as $p) {
                if (is_string($p->id ?? null)) {
                    $names[$p->id] = trim((is_string($p->last_name ?? null) ? $p->last_name : '').' '.(is_string($p->first_name ?? null) ? $p->first_name : ''));
                }
            }
        }

        return array_values($rows->map(static fn (Policy $p): array => ['person' => $names[$p->person_id] ?? '', 'company' => $p->company, 'policy_no' => $p->policy_no,
            'valid_from' => $p->valid_from, 'valid_to' => $p->valid_to, 'notes' => $p->notes])->all());
    }

    /**
     * Quanti volontari per stato (per gli avvisi in bacheca).
     *
     * @return array<string, int>
     */
    public function counts(?string $today = null): array
    {
        $c = [InsuranceRules::VALID => 0, InsuranceRules::EXPIRING => 0, InsuranceRules::EXPIRED => 0, InsuranceRules::NONE => 0];
        foreach ($this->register($today) as $r) {
            $c[$r['status']]++;
        }

        return $c;
    }

    /** Persona eliminata (resa anonima): le sue polizze si cancellano. */
    public function onPersonDeleted(PersonDeleted $event): void
    {
        Policy::query()->where('person_id', $event->personId)->delete();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
