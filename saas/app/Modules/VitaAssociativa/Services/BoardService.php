<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Cariche del consiglio direttivo (dal plugin, BoardRole e PeopleService::set_board_role): un presidente, un
 * vicepresidente e un numero impostabile di consiglieri. Solo soci fondatori e ordinari in regola.
 *
 * @phpstan-type BoardRow array{person_id: string, name: string, role: string, role_label: string, in_good_standing: bool}
 */
final readonly class BoardService
{
    public const ROLES = ['president' => 'Presidente', 'vice_president' => 'Vicepresidente', 'councillor' => 'Consigliere'];

    public const SETTING = 'vita.board_councillors';

    public const DEFAULT_COUNCILLORS = 7;

    public const MAX_COUNCILLORS = 30;

    public function __construct(private OrgContext $context, private DatabaseManager $db, private OrgSettings $settings, private Members $members, private AuditLog $audit) {}

    /** @return list<BoardRow> presidente, vicepresidente, poi i consiglieri per cognome */
    public function roster(): array
    {
        $rows = $this->connection()->table('app.board_roles as b')->join('app.people as p', function (JoinClause $join): void {
            $join->on('p.id', '=', 'b.person_id')->on('p.org_id', '=', 'b.org_id');
        })->whereNull('p.deleted_at')->whereNull('p.anonymized_at')->orderBy('p.last_name')->orderBy('p.first_name')->get(['b.person_id', 'b.role', 'p.first_name', 'p.last_name']);

        $order = array_flip(array_keys(self::ROLES));
        $out = [];
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (! is_string($v['person_id'] ?? null) || ! is_string($v['role'] ?? null)) {
                continue;
            }
            $name = trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''));
            $out[] = ['person_id' => $v['person_id'], 'name' => $name, 'role' => $v['role'], 'role_label' => self::ROLES[$v['role']] ?? $v['role'], 'in_good_standing' => $this->members->isActive($v['person_id'])];
        }
        usort($out, static fn (array $a, array $b): int => ($order[$a['role']] ?? 9) <=> ($order[$b['role']] ?? 9));

        return $out;
    }

    public function councillors(): int
    {
        return max(0, min(self::MAX_COUNCILLORS, $this->settings->int(self::SETTING, self::DEFAULT_COUNCILLORS)));
    }

    /** @throws InvalidArgumentException */
    public function setCouncillors(int $n): void
    {
        if ($n < 0 || $n > self::MAX_COUNCILLORS) {
            throw new InvalidArgumentException('I consiglieri possono essere da 0 a '.self::MAX_COUNCILLORS.'.');
        }
        $this->settings->set(self::SETTING, $n);
        $this->audit->record('board.seats', 'app.settings', null, ['councillors' => $n]);
    }

    /** Assegna o cambia la carica di una persona. @throws InvalidArgumentException */
    public function assign(string $personId, string $role): void
    {
        if (! isset(self::ROLES[$role])) {
            throw new InvalidArgumentException('Scegli la carica.');
        }
        $this->connection()->transaction(function () use ($personId, $role): void {
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['board:'.$this->context->require()->id]);
            $type = Str::isUuid($personId)
                ? $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->value('type')
                : null;
            if (! is_string($type)) {
                throw new InvalidArgumentException('Scegli la persona.');
            }
            if (! in_array($type, [MemberType::Founder->value, MemberType::Ordinary->value], true)) {
                throw new InvalidArgumentException('Una carica può averla solo un socio fondatore o ordinario.');
            }
            if (! $this->members->isActive($personId)) {
                throw new InvalidArgumentException('Per avere una carica il socio deve essere in regola con la tessera.');
            }
            $current = $this->connection()->table('app.board_roles')->where('person_id', $personId)->value('role');
            if ($current === $role) {
                return;
            }
            $seats = $role === 'councillor' ? $this->councillors() : 1;
            // Chi è anonimizzato o cancellato non occupa un posto.
            $taken = count(array_filter($this->roster(), static fn (array $r): bool => $r['role'] === $role));
            if ($taken >= $seats) {
                throw new InvalidArgumentException('Posti già coperti per questa carica ('.$seats.'): togli prima la carica a qualcun altro.');
            }
            $org = $this->context->require()->id;
            if ($role !== 'councillor') { // un posto rimasto a una persona non più presente si libera
                $this->connection()->table('app.board_roles')->where('role', $role)->delete();
            }
            $this->connection()->table('app.board_roles')->upsert(
                [['org_id' => $org, 'person_id' => $personId, 'role' => $role, 'updated_at' => now()]],
                ['org_id', 'person_id'],
                ['role', 'updated_at'],
            );
            $this->audit->record('board.role', 'app.people', $personId, ['role' => $role]);
        });
    }

    public function remove(string $personId): void
    {
        if (Str::isUuid($personId) && $this->connection()->table('app.board_roles')->where('person_id', $personId)->delete() > 0) {
            $this->audit->record('board.role', 'app.people', $personId, ['role' => null]);
        }
    }

    public function onPersonDeleted(PersonDeleted $event): void
    {
        $this->remove($event->personId);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
