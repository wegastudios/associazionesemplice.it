<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Models\Assembly;
use App\Modules\VitaAssociativa\Models\Minute;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Pagine e azioni della segreteria sulle assemblee (add-on Vita associativa). Dati inventati.

beforeEach(function (): void {
    Notification::fake();
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    $this->orgContext()->run($this->alfa->id, function (): void {
        $ids = [];
        foreach ([['Anna', 'Verdi'], ['Bruno', 'Neri'], ['Carla', 'Gialli']] as [$f, $l]) {
            $ids[] = Person::create(['first_name' => $f, 'last_name' => $l, 'email' => strtolower($f).'@example.com'])->id;
        }
        $this->ids = $ids;
    });
    $ids = $this->ids;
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
});

/** @return array<string, string> */
function assemblyPageForm(array $extra = []): array
{
    return $extra + ['kind' => 'ordinary', 'title' => 'Assemblea dei soci', 'first_call_at' => '2099-04-10T10:00', 'second_call_at' => '2099-04-11T10:00', 'place' => 'Sede', 'agenda' => '1. Rendiconto'];
}

it('senza pacchetto le pagine delle assemblee non esistono', function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null, null, 'media');
        }
    });
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/assemblee')->assertNotFound();
});

it('crea, convoca, registra presenze e deleghe, chiude e crea il verbale dalle pagine', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/assemblee', assemblyPageForm())->assertRedirect();
    $id = $this->orgContext()->run($this->alfa->id, fn (): string => Assembly::query()->sole()->id);
    $base = "/gestionale/vita-associativa/assemblee/{$id}";

    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/assemblee')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('VitaAssociativa/Assemblee')->has('rows', 1));
    $this->actingAs($this->anna)->get($base)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('VitaAssociativa/Assemblea')->where('assembly.status', 'draft')->has('people', 3)->where('tally.eligible', 3));

    $this->actingAs($this->anna)->post("{$base}/convoca", ['send' => true])->assertRedirect();
    Notification::assertCount(3);

    [$a, $b, $c] = $this->ids;
    $this->actingAs($this->anna)->post("{$base}/presenze", ['present' => [$a, $b]])->assertRedirect();
    $this->actingAs($this->anna)->post("{$base}/deleghe", ['delegator_id' => $c, 'delegate_id' => $a])->assertRedirect();
    $this->actingAs($this->anna)->get($base)->assertInertia(fn (Assert $p) => $p->where('tally.present', 2)->where('tally.proxies', 1)->has('proxies', 1));

    $this->actingAs($this->anna)->get("{$base}/foglio-presenze.csv")->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

    $this->actingAs($this->anna)->post("{$base}/chiudi", ['call' => 1])->assertRedirect();
    $this->actingAs($this->anna)->post("{$base}/verbale")->assertRedirect('/gestionale/vita-associativa/verbali');
    expect($this->orgContext()->run($this->alfa->id, fn (): int => Minute::query()->count()))->toBe(1);
});

it('un errore di regola torna sul modulo e non cambia nulla', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/assemblee', assemblyPageForm(['title' => '']))->assertSessionHasErrors('form');
    expect($this->orgContext()->run($this->alfa->id, fn (): int => Assembly::query()->count()))->toBe(0);
});
