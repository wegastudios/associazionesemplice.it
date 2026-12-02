<?php

declare(strict_types=1);

use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\MemberLevel;
use App\Modules\Soci\Models\Person;

// Chi ha diritto di voto: soci in regola, maggiorenni, di un livello che vota. Dati di prova inventati.

beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
});

it('elenca solo i soci in regola, maggiorenni e con diritto di voto', function (): void {
    [$ids, $expected, $others] = $this->orgContext()->run($this->org->id, function (): array {
        $senzaVoto = MemberLevel::create(['name' => 'Sostenitore', 'base_type' => 'ordinary', 'votes' => false]);
        $franco = Person::create(['type' => 'founder', 'first_name' => 'Franco', 'last_name' => 'Fondatore', 'joined_on' => '2015-03-01', 'birth_date' => '1970-01-01']);
        $ente = Person::create(['type' => 'founder', 'is_entity' => true, 'first_name' => '', 'last_name' => 'Pro Loco Beta', 'joined_on' => '2018-01-01']);
        $altri = [
            Person::create(['type' => 'founder', 'first_name' => 'Mino', 'last_name' => 'Renne', 'joined_on' => '2020-01-10', 'birth_date' => now()->subYears(15)->toDateString()]),
            Person::create(['type' => 'founder', 'first_name' => 'Sara', 'last_name' => 'Sostenitrice', 'joined_on' => '2016-03-01', 'level_id' => $senzaVoto->id]),
            Person::create(['type' => 'ordinary', 'first_name' => 'Tardi', 'last_name' => 'Senzatessera', 'joined_on' => '2026-02-01']),
            Person::create(['type' => 'guest', 'first_name' => 'Ospite', 'last_name' => 'Esterno', 'host_person_id' => $franco->id]),
            Person::create(['type' => 'founder', 'first_name' => 'Sospeso', 'last_name' => 'Sospeso', 'joined_on' => '2016-03-01', 'suspended_at' => now()]),
        ];

        return [app(VotingMembers::class)->ids(), [$franco->id, $ente->id], array_map(static fn (Person $p): string => $p->id, $altri)];
    });

    expect($ids)->toEqualCanonicalizing($expected)->and(array_intersect($ids, $others))->toBe([]);
});

it('verifica una persona sola e non vede i soci di un\'altra associazione', function (): void {
    $other = $this->createOrg('Circolo Beta');
    $franco = $this->orgContext()->run($this->org->id, fn () => Person::create(['type' => 'founder', 'first_name' => 'Franco', 'last_name' => 'Fondatore', 'joined_on' => '2015-03-01']));

    $this->orgContext()->run($this->org->id, function () use ($franco): void {
        expect(app(VotingMembers::class)->isVoter($franco->id))->toBeTrue();
    });
    $this->orgContext()->run($other->id, function () use ($franco): void {
        expect(app(VotingMembers::class)->isVoter($franco->id))->toBeFalse()->and(app(VotingMembers::class)->ids())->toBe([]);
    });
});
