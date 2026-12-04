<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\DuesReceivables;
use App\Modules\Soci\Models\Person;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/** Vedi DuesReceivables. */
final readonly class DuesReceivablesService implements DuesReceivables
{
    public function __construct(
        private MembershipService $memberships,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function unpaid(array $personIds, string $label): array
    {
        if ($personIds === []) {
            return [];
        }
        $out = [];
        foreach (Person::query()->whereIn('id', $personIds)->whereNull('left_on')->whereNull('anonymized_at')->orderBy('last_name')->orderBy('first_name')->get() as $p) {
            if (! $p->type->isMember() || $p->type->isAutoRenewed() || $this->memberships->holds($p->id, $label)) {
                continue;
            }
            $out[] = ['person_id' => $p->id, 'name' => trim($p->last_name.' '.$p->first_name), 'cents' => $this->memberships->feeFor($p)];
        }

        return $out;
    }

    public function payments(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }
        $q = $this->connection()->table('app.valid_memberships')->whereNotNull('transaction_id')
            ->where(static function (Builder $w) use ($pairs): void {
                foreach ($pairs as $p) {
                    $w->orWhere(static fn (Builder $one): Builder => $one->where('person_id', $p['person'])->where('social_year', $p['label']));
                }
            });
        $out = [];
        foreach ($q->get(['person_id', 'social_year', 'transaction_id']) as $r) {
            if (is_string($r->person_id ?? null) && is_string($r->social_year ?? null) && is_string($r->transaction_id ?? null)) {
                $out[$r->person_id.'|'.$r->social_year] = $r->transaction_id;
            }
        }

        return $out;
    }

    public function names(array $personIds): array
    {
        $out = [];
        foreach ($personIds === [] ? [] : Person::query()->whereIn('id', $personIds)->get(['id', 'first_name', 'last_name']) as $p) {
            $out[$p->id] = $p->fullName();
        }

        return $out;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
