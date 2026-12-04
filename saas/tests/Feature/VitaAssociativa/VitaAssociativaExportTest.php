<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Export\VitaAssociativaDataExport;
use App\Modules\VitaAssociativa\Services\AssemblyService;
use App\Modules\VitaAssociativa\Services\PollService;

// Esportazione completa della vita associativa: assemblee, presenze, deleghe, votazioni. Dati inventati.

it('esporta assemblee con presenze e deleghe e votazioni: nel segreto solo chi ha votato, nel palese anche cosa', function (): void {
    $org = $this->createOrg('Circolo Alfa');
    $this->orgContext()->run($org->id, function () use ($org): void {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com']);
        $ids = [$anna->id, $bruno->id];
        app()->instance(VotingMembers::class, new readonly class($ids) implements VotingMembers
        {
            /** @param  list<string>  $ids */
            public function __construct(private array $ids) {}

            public function ids(?string $date = null): array
            {
                return $this->ids;
            }

            public function isVoter(string $personId, ?string $date = null): bool
            {
                return in_array($personId, $this->ids, true);
            }
        });

        $assemblies = app(AssemblyService::class);
        $a = $assemblies->save(null, ['title' => 'Assemblea di primavera', 'kind' => 'ordinary', 'first_call_at' => '2099-04-10T18:00', 'agenda' => '1. Rendiconto']);
        $assemblies->setAttendance($a->id, [$anna->id]);
        $assemblies->addProxy($a->id, $bruno->id, $anna->id);

        $polls = app(PollService::class);
        $window = ['opens_at' => now('Europe/Rome')->subHour()->format('Y-m-d\TH:i'), 'closes_at' => now('Europe/Rome')->addDay()->format('Y-m-d\TH:i'), 'options' => "Sì\nNo"];
        $secret = $polls->save(null, $window + ['title' => 'Segreta', 'secret' => true]);
        $open = $polls->save(null, $window + ['title' => 'Palese']);
        $polls->vote($secret->id, $anna->id, [$polls->options($secret->id)[0]['id']]);
        $polls->vote($open->id, $anna->id, [$polls->options($open->id)[1]['id']]);

        $files = app(VitaAssociativaDataExport::class)->files(new Operator('00000000-0000-7000-8000-000000000001', $org->id, $org->name, OrgRole::Admin));

        expect(array_keys($files))->toContain('vita-associativa/assemblee.csv', 'vita-associativa/presenze-e-deleghe.csv', 'vita-associativa/votazioni.csv', 'vita-associativa/votazioni-chi-ha-votato.csv', 'vita-associativa/votazioni-voti-palesi.csv')
            ->and($files['vita-associativa/presenze-e-deleghe.csv'])->toContain('Anna Verdi', 'Bruno Neri', 'Delega')
            ->and($files['vita-associativa/votazioni-chi-ha-votato.csv'])->toContain('Segreta')->toContain('Palese')
            ->and($files['vita-associativa/votazioni-voti-palesi.csv'])->toContain('Palese')->not->toContain('Segreta');
    });
});
