<?php

declare(strict_types=1);

use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\RuntsCounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Chi vota in assemblea (contratto per Vita associativa): stessa regola del conteggio RUNTS. Dati inventati.
 */

function votingMembership(string $orgId, string $personId): void
{
    DB::table('app.memberships')->insert([
        'org_id' => $orgId, 'id' => Str::uuid7()->toString(), 'person_id' => $personId, 'social_year' => now()->format('Y'),
        'valid_from' => now()->subMonth()->toDateString(), 'valid_to' => now()->addMonths(6)->toDateString(), 'source' => 'manual', 'created_at' => now(),
    ]);
}

it('vota chi è in regola, maggiorenne e di un tipo che vota, come nel conteggio RUNTS', function (): void {
    $org = $this->createOrg('Polisportiva Alfa');

    $this->orgContext()->run($org->id, function () use ($org): void {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'type' => 'ordinary', 'birth_date' => '1980-05-01']);
        $minore = Person::create(['first_name' => 'Luca', 'last_name' => 'Rossi', 'type' => 'ordinary', 'birth_date' => now()->subYears(12)->toDateString()]);
        $senzaTessera = Person::create(['first_name' => 'Carla', 'last_name' => 'Bianchi', 'type' => 'ordinary', 'birth_date' => '1975-02-03']);
        votingMembership($org->id, $anna->id);
        votingMembership($org->id, $minore->id);

        $voters = app(VotingMembers::class);
        expect($voters->ids())->toBe([$anna->id])
            ->and($voters->isVoter($anna->id))->toBeTrue()
            ->and($voters->isVoter($minore->id))->toBeFalse()
            ->and($voters->isVoter($senzaTessera->id))->toBeFalse()
            ->and(count($voters->ids()))->toBe(app(RuntsCounts::class)->at(now()->toDateString())['persons']);
    });
});
