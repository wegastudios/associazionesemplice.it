<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Services\PollService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Risultati di una votazione in PDF e CSV, e voto segreto nascosto finché è aperto. Dati inventati.

beforeEach(function (): void {
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    app()->instance(VotingMembers::class, new class implements VotingMembers
    {
        public function ids(?string $date = null): array
        {
            return Person::query()->pluck('id')->filter(static fn (mixed $id): bool => is_string($id))->values()->all();
        }

        public function isVoter(string $personId, ?string $date = null): bool
        {
            return true;
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->anna, OrgRole::Owner);
    [$this->secret, $this->open] = $this->orgContext()->run($this->org->id, function (): array {
        $voter = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com']);
        $polls = app(PollService::class);
        $window = ['kind' => 'vote', 'opens_at' => now('Europe/Rome')->subHour()->format('Y-m-d\TH:i'), 'closes_at' => now('Europe/Rome')->addDay()->format('Y-m-d\TH:i'), 'options' => "Favorevole\nContrario"];
        $secret = $polls->save(null, $window + ['title' => 'Segreta', 'secret' => true]);
        $open = $polls->save(null, $window + ['title' => 'Palese']);
        $polls->vote($secret->id, $voter->id, [$polls->options($secret->id)[0]['id']]);
        $polls->vote($open->id, $voter->id, [$polls->options($open->id)[0]['id']]);

        return [$secret->id, $open->id];
    });
});

it('scarica il verbale dei risultati in PDF e CSV', function (): void {
    $pdf = $this->actingAs($this->anna)->get("/gestionale/vita-associativa/votazioni/{$this->open}/risultati.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-1.4')->toContain('Favorevole: 1 voti')->toContain('Bruno Neri')->toContain('provvisori');

    $csv = $this->actingAs($this->anna)->get("/gestionale/vita-associativa/votazioni/{$this->open}/risultati.csv")->assertOk();
    expect($csv->getContent())->toContain('Favorevole')->toContain('100%')->toContain('Bruno Neri');
});

it('nel voto segreto ancora aperto non si vedono né si scaricano i risultati', function (): void {
    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/votazioni/{$this->secret}/risultati.pdf")->assertNotFound();
    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/votazioni/{$this->secret}/risultati.csv")->assertNotFound();
    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/votazioni/{$this->secret}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('hidden', true)->where('results.options', [])->where('voters', []));
});

it('a voto chiuso anche il segreto si scarica, senza dire chi ha scelto cosa', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        DB::table('app.polls')->where('id', $this->secret)->update(['opens_at' => now()->subDays(2), 'closes_at' => now()->subDay()]);
    });

    $csv = $this->actingAs($this->anna)->get("/gestionale/vita-associativa/votazioni/{$this->secret}/risultati.csv")->assertOk();
    expect($csv->getContent())->toContain('Favorevole')->toContain('non registrato')->not->toContain('Bruno');
});
