<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\MemberLevel;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\Age;

/** Chi ha diritto di voto a una data: i soci in regola ({@see MembershipService}) con le regole del diritto di voto (stesse di {@see RuntsCounts}). */
final readonly class VotingMembersService implements VotingMembers
{
    public function __construct(private MembershipService $memberships) {}

    public function ids(?string $date = null): array
    {
        $day = $date ?? now()->toDateString();

        return $this->voters($this->memberships->activeIds($day), $day);
    }

    public function isVoter(string $personId, ?string $date = null): bool
    {
        $day = $date ?? now()->toDateString();

        return $this->voters($this->memberships->activeAmong([$personId], $day), $day) !== [];
    }

    /**
     * @param  list<string>  $activeIds
     * @return list<string>
     */
    private function voters(array $activeIds, string $day): array
    {
        if ($activeIds === []) {
            return [];
        }
        $noVote = MemberLevel::query()->where('votes', false)->pluck('id')->all();
        $out = [];
        foreach (array_chunk($activeIds, 1000) as $chunk) {
            foreach (Person::query()->whereIn('id', $chunk)->get() as $p) {
                if (! $p->type->hasVotingRights() || ($p->level_id !== null && in_array($p->level_id, $noVote, true))) {
                    continue;
                }
                if (! $p->is_entity && Age::isMinor($p->birth_date?->format('Y-m-d'), $day)) {
                    continue;
                }
                $out[] = $p->id;
            }
        }

        return $out;
    }
}
