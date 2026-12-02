<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\AudienceGroup;
use App\Modules\Soci\Contracts\Audiences;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\ExpiryRules;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Vedi Audiences. I gruppi si scelgono con una query sola (id), poi le schede si leggono con il modello: così il
 * cellulare si decifra con la chiave dell'associazione, come nel resto del modulo.
 *
 * @phpstan-import-type Recipient from Audiences
 */
final readonly class AudienceService implements Audiences
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
    ) {}

    public function group(AudienceGroup $group): array
    {
        $today = now()->toDateString();
        $query = Person::query()->whereNull('anonymized_at');
        $valid = fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('1')->from('app.valid_memberships as m')->whereColumn('m.person_id', 'app.people.id')
            ->where('m.valid_from', '<=', $today)->where('m.valid_to', '>=', $today);

        match ($group) {
            AudienceGroup::All => $query->whereNull('left_on'),
            AudienceGroup::Active => $query->whereNull('left_on')->whereNull('suspended_at')->where(fn (Builder $q) => $q
                ->where('type', MemberType::Founder->value)
                ->orWhere(fn (Builder $q) => $q->whereIn('type', [MemberType::Ordinary->value, MemberType::Volunteer->value])->whereExists($valid))),
            AudienceGroup::Expiring => $query->whereNull('left_on')->whereNull('suspended_at')
                ->whereIn('type', [MemberType::Ordinary->value, MemberType::Volunteer->value])->whereExists($valid)
                ->whereRaw('(SELECT max(m.valid_to) FROM app.valid_memberships m WHERE m.person_id = app.people.id) <= ?::date + ?::int', [$today, $this->warnDays()]),
            AudienceGroup::Expired => $query->whereIn('type', [MemberType::Ordinary->value, MemberType::Volunteer->value])->whereNotExists($valid)
                ->whereExists(fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('1')->from('app.valid_memberships as m')->whereColumn('m.person_id', 'app.people.id')),
            AudienceGroup::Volunteers => $query->whereNull('left_on')->where('type', MemberType::Volunteer->value),
            AudienceGroup::Guests => $query->whereNull('left_on')->where('type', MemberType::Guest->value),
            AudienceGroup::WithoutRules => $query->whereNull('left_on')->whereNotExists(fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('1')->from('app.current_consents as c')
                ->whereColumn('c.person_id', 'app.people.id')->where('c.channel', ConsentChannel::Rules->value)->where('c.granted', true)),
        };

        return $this->rows(array_values(array_filter($query->orderBy('last_name')->orderBy('first_name')->pluck('id')->all(), is_string(...))));
    }

    public function people(array $personIds): array
    {
        return $this->rows($personIds);
    }

    public function withConsent(ConsentChannel $channel, array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($personIds)), 1000) as $chunk) {
            foreach ($this->connection()->table('app.current_consents')->whereIn('person_id', $chunk)->where('channel', $channel->value)
                ->where('granted', true)->pluck('person_id') as $id) {
                if (is_string($id)) {
                    $out[] = $id;
                }
            }
        }

        return $out;
    }

    public function consenting(ConsentChannel $channel): array
    {
        return array_values(array_filter($this->connection()->table('app.current_consents as c')
            ->join('app.people as p', 'p.id', '=', 'c.person_id')
            ->whereNull('p.deleted_at')->whereNull('p.anonymized_at')
            ->where('c.channel', $channel->value)->where('c.granted', true)
            ->pluck('c.person_id')->all(), is_string(...)));
    }

    /**
     * @param  list<string>  $ids
     * @return list<Recipient>
     */
    private function rows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $until = [];
        $people = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            foreach ($this->connection()->table('app.valid_memberships')->whereIn('person_id', $chunk)
                ->groupBy('person_id')->selectRaw('person_id, max(valid_to)::text AS until')->get() as $r) {
                if (is_string($r->person_id ?? null) && is_string($r->until ?? null)) {
                    $until[$r->person_id] = $r->until;
                }
            }
            foreach (Person::query()->whereIn('id', $chunk)->get() as $p) {
                $people[$p->id] = $p;
            }
        }
        $hostIds = [];
        foreach ($people as $p) {
            if (($p->email === null || $p->email === '') && $p->host_person_id !== null) {
                $hostIds[] = $p->host_person_id;
            }
        }
        $hostEmails = $hostIds === [] ? [] : Person::query()->whereIn('id', array_values(array_unique($hostIds)))->pluck('email', 'id')->all();

        $out = [];
        // Nell'ordine chiesto (i gruppi arrivano già ordinati per cognome e nome).
        foreach ($ids as $id) {
            $p = $people[$id] ?? null;
            if ($p === null) {
                continue;
            }
            $email = $p->email !== null && $p->email !== '' ? $p->email : null;
            $viaHost = false;
            if ($email === null && $p->host_person_id !== null) {
                $host = $hostEmails[$p->host_person_id] ?? null;
                $email = is_string($host) && $host !== '' ? $host : null;
                $viaHost = $email !== null;
            }
            $phone = $p->phone;
            $out[] = [
                'id' => $p->id,
                'first_name' => $p->first_name,
                'last_name' => $p->last_name,
                'type' => $p->type->value,
                'email' => $email,
                'phone' => is_string($phone) && $phone !== '' ? $phone : null,
                'active_until' => $p->type->isAutoRenewed() ? null : ($until[$p->id] ?? null),
                'suspended' => $p->suspended_at !== null,
                'anonymized' => $p->anonymized_at !== null,
                'via_host' => $viaHost,
            ];
        }

        return $out;
    }

    private function warnDays(): int
    {
        return ExpiryRules::warnDays($this->settings->get(ReminderService::DAYS, ExpiryRules::DEFAULT_WARN));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
