<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Services\PollService;

// La parte della vita associativa nel fascicolo dei dati di una persona (art. 15 GDPR). Dati inventati.

it('nel fascicolo ci sono le sue votazioni e le scelte palesi, mai quella del voto segreto', function (): void {
    app()->instance(VotingMembers::class, new class implements VotingMembers
    {
        public function ids(?string $date = null): array
        {
            return [];
        }

        public function isVoter(string $personId, ?string $date = null): bool
        {
            return true;
        }
    });
    $org = $this->createOrg('Circolo Alfa');
    $user = $this->createUser('admin@example.com', twoFactor: true);
    $this->addOperator($org, $user, OrgRole::Admin);
    $anna = $this->orgContext()->run($org->id, function (): string {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        $polls = app(PollService::class);
        $window = ['kind' => 'vote', 'opens_at' => now('Europe/Rome')->subHour()->format('Y-m-d\TH:i'), 'closes_at' => now('Europe/Rome')->addDay()->format('Y-m-d\TH:i')];
        $secret = $polls->save(null, $window + ['title' => 'Segreta', 'secret' => true, 'options' => "Scelta riservata\nAltra"]);
        $open = $polls->save(null, $window + ['title' => 'Palese', 'options' => "Favorevole\nContrario"]);
        $polls->vote($secret->id, $anna->id, [$polls->options($secret->id)[0]['id']]);
        $polls->vote($open->id, $anna->id, [$polls->options($open->id)[0]['id']]);

        return $anna->id;
    });

    $res = $this->actingAs($user)->get("/gestionale/soci/{$anna}/dati-personali.json")->assertOk();
    $data = json_decode((string) $res->getContent(), true);

    expect(array_column($data['votazioni_a_cui_ha_partecipato'], 'votazione'))->toEqualCanonicalizing(['Segreta', 'Palese'])
        ->and($data['scelte_nelle_votazioni_palesi'])->toBe([['votazione' => 'Palese', 'scelta' => 'Favorevole']])
        ->and($data['prestiti_di_beni'])->toBe([])
        ->and($data['carica_nel_direttivo'])->toBeNull()
        ->and((string) $res->getContent())->not->toContain('Scelta riservata');
});
