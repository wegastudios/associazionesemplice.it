<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * «Da invitare ad associarsi» (dal plugin, GuestInvite e GuestInviteRules): all'ingresso di un ospite non socio, se ha
 * raggiunto la soglia di ingressi dell'ente o se entra a un evento, chi registra l'ingresso vede l'avviso e la segreteria
 * lo ritrova in Home finché non lo segna come fatto. Nessuna email; ogni passaggio va nel registro.
 *
 * @phpstan-type Reason array{code: string, n?: int, who?: string, name?: string}
 */
final readonly class GuestInvites
{
    /** Soglia di ingressi di un ospite oltre cui proporre l'adesione (0 = nessuna). */
    public const LIMIT = 'attivita.guest_invite_limit';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private AuditLog $audit,
    ) {}

    public function limit(): int
    {
        return max(0, min(999, $this->settings->int(self::LIMIT, 0)));
    }

    /**
     * I motivi, nell'ordine in cui si scrivono (come GuestInviteRules::reasons del plugin): chi lo ospita da solo non basta.
     *
     * @return list<Reason>
     */
    public static function reasons(bool $isGuest, int $total, int $limit, string $host, string $event): array
    {
        $atLimit = $limit > 0 && $total >= $limit;
        $event = trim($event);
        if (! $isGuest || (! $atLimit && $event === '')) {
            return [];
        }
        $out = [];
        if ($atLimit) {
            $out[] = ['code' => 'threshold', 'n' => $total];
        }
        if (trim($host) !== '') {
            $out[] = ['code' => 'host', 'who' => trim($host)];
        }
        if ($event !== '') {
            $out[] = ['code' => 'event', 'name' => $event];
        }

        return $out;
    }

    /** All'ingresso registrato: il testo dell'avviso per chi lo registra, o null se non è un ospite da invitare. */
    public function onEntry(string $activityId, string $personId): ?string
    {
        $c = $this->connection();
        $p = $c->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->first(['type', 'first_name', 'last_name', 'host_person_id']);
        if ($p === null || ($p->type ?? null) !== 'guest') {
            return null;
        }
        $a = $c->table('app.activities')->where('id', $activityId)->first(['name', 'kind']);
        $total = $c->table('app.attendance')->where('person_id', $personId)->where('present', true)->count();
        $host = '';
        if (is_string($p->host_person_id ?? null)) {
            $h = $c->table('app.people')->where('id', $p->host_person_id)->first(['first_name', 'last_name']);
            $host = $h === null ? '' : trim(self::str($h->first_name ?? null).' '.self::str($h->last_name ?? null));
        }
        $event = $a !== null && ($a->kind ?? null) !== 'course' ? self::str($a->name ?? null) : '';
        $reasons = self::reasons(true, $total, $this->limit(), $host, $event);
        if ($reasons === []) {
            return null;
        }
        $c->table('app.guest_invites')->upsert(
            [['org_id' => $this->context->require()->id, 'person_id' => $personId, 'activity_id' => $activityId, 'reasons' => json_encode($reasons, JSON_UNESCAPED_UNICODE), 'created_at' => now()]],
            ['org_id', 'person_id'], ['activity_id', 'reasons', 'created_at'],
        );
        $this->audit->record('guest.invite_notice', 'app.people', $personId, ['activity' => $activityId, 'reasons' => array_column($reasons, 'code')]);

        return self::text(trim(self::str($p->first_name ?? null).' '.self::str($p->last_name ?? null)), $reasons);
    }

    /**
     * Gli avvisi ancora da fare, i più recenti per primi (le persone non più ospiti o tolte dall'anagrafica non contano).
     *
     * @return list<array{person_id: string, name: string, activity_id: string, activity: string, reasons: string, date: string}>
     */
    public function pending(int $limit = 200): array
    {
        $rows = $this->connection()->table('app.guest_invites as g')->join('app.people as p', 'p.id', '=', 'g.person_id')
            ->join('app.activities as a', 'a.id', '=', 'g.activity_id')->where('p.type', 'guest')->whereNull('p.deleted_at')->whereNull('p.anonymized_at')
            ->orderByDesc('g.created_at')->limit($limit)->get(['g.person_id', 'p.first_name', 'p.last_name', 'g.activity_id', 'a.name', 'g.reasons', 'g.created_at']);
        $out = [];
        foreach ($rows as $r) {
            $reasons = json_decode(self::str($r->reasons ?? null), true);
            $out[] = ['person_id' => self::str($r->person_id ?? null), 'name' => trim(self::str($r->last_name ?? null).' '.self::str($r->first_name ?? null)),
                'activity_id' => self::str($r->activity_id ?? null), 'activity' => self::str($r->name ?? null),
                'reasons' => self::short(is_array($reasons) ? array_values(array_filter($reasons, 'is_array')) : []),
                'date' => date('d/m/Y', (int) strtotime(self::str($r->created_at ?? null)))];
        }

        return $out;
    }

    public function count(): int
    {
        return count($this->pending());
    }

    /** «Fatto»: l'avviso si toglie (tornerà al prossimo ingresso se l'ospite è ancora da invitare). */
    public function done(string $personId): void
    {
        if ($this->connection()->table('app.guest_invites')->where('person_id', $personId)->delete() > 0) {
            $this->audit->record('guest.invite_done', 'app.people', $personId, []);
        }
    }

    /** @param  list<array<array-key, mixed>>  $reasons */
    public static function text(string $name, array $reasons): string
    {
        $out = [];
        foreach ($reasons as $r) {
            $out[] = match ($r['code'] ?? '') {
                'threshold' => $name.' è da invitare ad associarsi: ha già '.self::int($r['n'] ?? 0).(self::int($r['n'] ?? 0) === 1 ? ' ingresso.' : ' ingressi.'),
                'host' => $name.' è qui su invito di '.self::str($r['who'] ?? null).': puoi proporre l\'adesione.',
                'event' => $name.' è qui per «'.self::str($r['name'] ?? null).'»: puoi proporre l\'adesione.',
                default => '',
            };
        }

        return trim(implode(' ', array_filter($out)));
    }

    /** @param  list<array<array-key, mixed>>  $reasons */
    public static function short(array $reasons): string
    {
        $out = [];
        foreach ($reasons as $r) {
            $out[] = match ($r['code'] ?? '') {
                'threshold' => 'soglia raggiunta: '.self::int($r['n'] ?? 0).(self::int($r['n'] ?? 0) === 1 ? ' ingresso' : ' ingressi'),
                'host' => 'su invito di '.self::str($r['who'] ?? null),
                'event' => 'evento «'.self::str($r['name'] ?? null).'»',
                default => '',
            };
        }

        return implode('; ', array_filter($out));
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function int(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
