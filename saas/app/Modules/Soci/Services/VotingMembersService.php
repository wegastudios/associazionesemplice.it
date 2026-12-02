<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Soci\Contracts\VotingMembers;

/** Vedi VotingMembers: la regola è quella del conteggio RUNTS (RuntsCounts::voterIds). */
final readonly class VotingMembersService implements VotingMembers
{
    public function __construct(private RuntsCounts $runts) {}

    public function ids(?string $date = null): array
    {
        return $this->runts->voterIds($date ?? now()->toDateString());
    }

    public function isVoter(string $personId, ?string $date = null): bool
    {
        return in_array($personId, $this->ids($date), true);
    }
}
