<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Models\Person;
use App\Modules\Sport\Services\AffiliationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Affiliazioni agli enti e tessere dei soci (add-on Sport). Dati inventati.

/** @param  array<string, list<string>>  $byOrg */
function affPackages(array $byOrg): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($byOrg) implements Entitlements
    {
        /** @param  array<string, list<string>>  $byOrg */
        public function __construct(private array $byOrg) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, array_fill_keys($this->byOrg[$orgId] ?? [], []), null, null, 'media');
        }
    });
}

beforeEach(function (): void {
    config(['saas.sport.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    affPackages([$this->alfa->id => ['sport'], $this->beta->id => ['sport']]);
    $this->person = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'founder', 'first_name' => 'Franca', 'last_name' => 'Fondatrice'])->id);
});

/** @return array<string, string> */
function affiliationForm(array $extra = []): array
{
    return $extra + ['body' => 'uisp', 'code' => 'UI-123', 'season' => '2025/26', 'expires_on' => '2099-08-31', 'cost' => '120,50', 'disciplines' => 'Yoga'];
}

it('senza pacchetto le pagine non esistono', function (): void {
    affPackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/sport/affiliazioni')->assertNotFound();
    $this->actingAs($this->anna)->get('/gestionale/sport/tessere')->assertNotFound();
});

it('registra un\'affiliazione e la mostra con lo stato', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/affiliazioni', affiliationForm())->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/affiliazioni')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sport/Affiliazioni')->has('rows', 1)->where('rows.0.body_name', 'UISP')->where('rows.0.season', '2025/2026')
        ->where('rows.0.cost_cents', 12050)->where('rows.0.status', 'valid'));
});

it('non ammette due affiliazioni allo stesso ente nella stessa stagione', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/affiliazioni', affiliationForm())->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/sport/affiliazioni', affiliationForm(['code' => 'ALTRO']))->assertSessionHasErrors('form');
});

it('modifica e toglie un\'affiliazione', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/affiliazioni', affiliationForm())->assertRedirect();
    $id = $this->orgContext()->run($this->alfa->id, fn (): string => app(AffiliationService::class)->affiliations()[0]['id']);
    $this->actingAs($this->anna)->put("/gestionale/sport/affiliazioni/{$id}", affiliationForm(['code' => 'NUOVO', 'expires_on' => '2000-01-01']))->assertRedirect();
    $row = $this->orgContext()->run($this->alfa->id, fn (): array => app(AffiliationService::class)->affiliations()[0]);
    expect($row['code'])->toBe('NUOVO')->and($row['status'])->toBe('expired');

    $this->actingAs($this->anna)->post("/gestionale/sport/affiliazioni/{$id}/togli")->assertRedirect();
    expect($this->orgContext()->run($this->alfa->id, fn (): array => app(AffiliationService::class)->affiliations()))->toBe([]);
});

it('le affiliazioni di un\'associazione non si vedono nell\'altra', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/affiliazioni', affiliationForm())->assertRedirect();
    expect($this->orgContext()->run($this->beta->id, fn (): array => app(AffiliationService::class)->affiliations()))->toBe([]);
});

it('tessera un socio attivo e non un tutore', function (): void {
    $card = ['person_id' => $this->person, 'body' => 'coni', 'season' => '2025/26', 'card_number' => 'T-1', 'expires_on' => '2099-12-31'];
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', $card)->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/tessere')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sport/Tessere')->has('rows', 1)->where('rows.0.person', 'Fondatrice Franca')->where('rows.0.card_number', 'T-1')->where('rows.0.status', 'valid'));

    // Stessa persona, stesso ente e stagione: rifiutata.
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', $card)->assertSessionHasErrors('form');

    $tutor = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'guardian', 'first_name' => 'Tina', 'last_name' => 'Tutrice'])->id);
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $tutor] + $card)->assertSessionHasErrors('form');
});

it('cambia numero e scadenza di una tessera e la toglie', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $this->person, 'body' => 'csen', 'season' => '2026'])->assertRedirect();
    $id = $this->orgContext()->run($this->alfa->id, fn (): string => app(AffiliationService::class)->cards()[0]['id']);
    $this->actingAs($this->anna)->put("/gestionale/sport/tessere/{$id}", ['card_number' => 'N-77', 'card_type' => 'Atleta', 'expires_on' => '2000-01-01'])->assertRedirect();
    $row = $this->orgContext()->run($this->alfa->id, fn (): array => app(AffiliationService::class)->cards()[0]);
    expect($row['card_number'])->toBe('N-77')->and($row['card_type'])->toBe('Atleta')->and($row['status'])->toBe('expired');

    $this->actingAs($this->anna)->post("/gestionale/sport/tessere/{$id}/togli")->assertRedirect();
    expect($this->orgContext()->run($this->alfa->id, fn (): array => app(AffiliationService::class)->cards()))->toBe([]);
});

it('quando una persona è eliminata le sue tessere si cancellano', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $this->person, 'body' => 'csen', 'season' => '2026'])->assertRedirect();
    $this->orgContext()->run($this->alfa->id, function (): void {
        Event::dispatch(new PersonDeleted($this->person, 'Franca Fondatrice'));
        expect(app(AffiliationService::class)->cards())->toBe([]);
    });
});

it('il file per i portali degli enti ha una riga per tessera', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $this->person, 'body' => 'coni', 'season' => '2025/26', 'card_number' => 'T-1', 'card_type' => 'Socio ordinario', 'expires_on' => '2099-12-31'])->assertRedirect();
    $csv = $this->actingAs($this->anna)->get('/gestionale/sport/tessere/portali.csv')->assertOk()->getContent();
    expect($csv)->toContain('Codice fiscale')->toContain('Franca')->toContain('Fondatrice')->toContain('Socio ordinario');
});

it('tessera tutti i soci attivi e salta chi ha già la tessera', function (): void {
    $this->orgContext()->run($this->alfa->id, fn () => Person::create(['type' => 'founder', 'first_name' => 'Gino', 'last_name' => 'Garante']));
    $this->orgContext()->run($this->alfa->id, fn () => Person::create(['type' => 'guardian', 'first_name' => 'Tina', 'last_name' => 'Tutrice']));
    $card = ['body' => 'coni', 'season' => '2025/26', 'card_type' => 'Socio', 'expires_on' => '2099-12-31'];
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $this->person, 'card_number' => 'T-1'] + $card)->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere/tutti', $card)->assertRedirect()->assertSessionHas('status', 'Tessere create: 1 (1 avevano già la tessera).');
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere/tutti', $card)->assertSessionHas('status', 'Tessere create: 0 (2 avevano già la tessera).');
    $this->actingAs($this->anna)->get('/gestionale/sport/tessere')->assertInertia(fn (Assert $page) => $page->has('rows', 2));
});

it('tessera gli iscritti a una singola attività che sono soci attivi', function (): void {
    $gino = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'founder', 'first_name' => 'Gino', 'last_name' => 'Garante'])->id);
    $tutor = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'guardian', 'first_name' => 'Tina', 'last_name' => 'Tutrice'])->id);
    $activity = (string) Str::uuid7();
    $this->orgContext()->run($this->alfa->id, function () use ($activity, $gino, $tutor): void {
        $org = $this->alfa->id;
        DB::table('app.activities')->insert(['org_id' => $org, 'id' => $activity, 'kind' => 'course', 'name' => 'Yoga', 'social_year' => now()->format('Y'), 'created_at' => now(), 'updated_at' => now()]);
        $rows = [];
        foreach ([$this->person, $gino, $tutor] as $p) {
            $rows[] = ['org_id' => $org, 'id' => (string) Str::uuid7(), 'activity_id' => $activity, 'person_id' => $p, 'start_month' => now()->format('Y-m'), 'end_month' => null, 'cancelled_at' => null];
        }
        DB::table('app.enrollments')->insert($rows);
    });
    $card = ['body' => 'coni', 'season' => '2025/26', 'card_type' => 'Socio', 'expires_on' => '2099-12-31'];
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $gino, 'card_number' => 'T-9'] + $card)->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/tessere')->assertInertia(fn (Assert $page) => $page->where('activities.0.name', 'Yoga')->where('activities.0.count', 3));
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere/attivita', ['activity_id' => $activity] + $card)->assertRedirect()
        ->assertSessionHas('status', 'Tessere create: 1 (2 saltati: avevano già la tessera o non sono soci attivi).');
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere/attivita', ['activity_id' => (string) Str::uuid7()] + $card)->assertSessionHasErrors('form');
});

it('sport e disciplina dell\'attività finiscono nel file per gli enti', function (): void {
    $year = now()->format('Y');
    $this->actingAs($this->anna)->post('/gestionale/attivita', ['name' => 'Scuola nuoto', 'kind' => 'course', 'social_year' => $year, 'billing' => 'monthly', 'fee' => '30,00', 'weekdays' => [2], 'resource' => 'none', 'sport' => 'Nuoto', 'discipline' => '  Stile   libero '])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->orgContext()->run($this->alfa->id, function (): void {
        $activity = DB::table('app.activities')->where('name', 'Scuola nuoto')->first(['id', 'sport', 'discipline']);
        expect($activity?->sport)->toBe('Nuoto')->and($activity?->discipline)->toBe('Stile libero');
        DB::table('app.enrollments')->insert(['org_id' => $this->alfa->id, 'id' => (string) Str::uuid7(), 'activity_id' => $activity?->id, 'person_id' => $this->person, 'start_month' => now()->format('Y-m'), 'end_month' => null, 'cancelled_at' => null]);
    });
    $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $this->person, 'body' => 'coni', 'season' => '2025/26', 'expires_on' => '2099-12-31'])->assertRedirect();
    $csv = $this->actingAs($this->anna)->get('/gestionale/sport/tessere/portali.csv')->assertOk()->getContent();
    expect($csv)->toContain('Nuoto')->toContain('Stile libero');
});
