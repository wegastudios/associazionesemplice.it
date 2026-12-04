<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\VitaAssociativa\Models\Minute;
use App\Modules\VitaAssociativa\Services\MinuteService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Libro dei verbali numerato (add-on Vita associativa). Dati inventati.

/** @param  array<string, list<string>>  $byOrg */
function lifePackages(array $byOrg): void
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
    config(['saas.association_life.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    lifePackages([$this->alfa->id => ['association_life'], $this->beta->id => ['association_life']]);
});

/** @return array<string, string> */
function minuteForm(array $extra = []): array
{
    return $extra + ['kind' => 'assembly', 'meeting_date' => '2099-04-10', 'title' => 'Approvazione del rendiconto', 'body' => 'Si approva.', 'place' => 'Sede'];
}

it('senza pacchetto la pagina non esiste', function (): void {
    lifePackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/verbali')->assertNotFound();
});

it('numera i verbali per tipo e anno senza mai riusare un numero', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm())->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['title' => 'Secondo']))->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['kind' => 'board', 'title' => 'Consiglio']))->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['meeting_date' => '2098-01-05', 'title' => 'Altro anno']))->assertRedirect();

    $numbers = fn (): array => $this->orgContext()->run($this->alfa->id, fn (): array => array_column(app(MinuteService::class)->all(), 'number', 'title'));
    expect($numbers())->toEqual(['Approvazione del rendiconto' => '1/2099', 'Secondo' => '2/2099', 'Consiglio' => '1/2099', 'Altro anno' => '1/2098']);

    $second = $this->orgContext()->run($this->alfa->id, fn (): string => Minute::query()->where('title', 'Secondo')->sole()->id);
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/verbali/{$second}/togli")->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['title' => 'Terzo']))->assertRedirect();
    expect($numbers()['Terzo'])->toBe('3/2099')->and($numbers())->not->toHaveKey('Secondo');
});

it('modificare un verbale non cambia il suo numero, nemmeno se la data passa a un altro anno', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm())->assertRedirect();
    $id = $this->orgContext()->run($this->alfa->id, fn (): string => Minute::query()->sole()->id);
    $this->actingAs($this->anna)->put("/gestionale/vita-associativa/verbali/{$id}", minuteForm(['meeting_date' => '2098-12-31', 'body' => 'Corretto']))->assertRedirect();

    $row = $this->orgContext()->run($this->alfa->id, fn (): array => app(MinuteService::class)->all()[0]);
    expect($row['number'])->toBe('1/2099')->and($row['meeting_date'])->toBe('2098-12-31')->and($row['body'])->toBe('Corretto');
});

it('rifiuta un verbale incompleto', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['body' => '']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['kind' => 'altro']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['meeting_date' => '2099-02-30']))->assertSessionHasErrors('form');
});

it('un anno fiscale chiuso è chiuso: il verbale non si crea, non si modifica e non si toglie', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm())->assertRedirect();
    $id = $this->orgContext()->run($this->alfa->id, function (): string {
        DB::table('app.fiscal_years')->where('year', 2099)->exists() || DB::table('app.fiscal_years')->insert([
            'org_id' => app(OrgContext::class)->require()->id, 'year' => 2099, 'starts_on' => '2099-01-01', 'ends_on' => '2099-12-31', 'status' => 'open',
        ]);
        DB::table('app.fiscal_years')->where('year', 2099)->update(['status' => 'closed', 'closed_at' => now()]);

        return Minute::query()->sole()->id;
    });

    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm(['title' => 'Nuovo']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->put("/gestionale/vita-associativa/verbali/{$id}", minuteForm(['body' => 'Cambiato']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/verbali/{$id}/togli")->assertSessionHasErrors('form');
    expect($this->orgContext()->run($this->alfa->id, fn (): int => Minute::query()->whereNull('deleted_at')->count()))->toBe(1);
});

it('ogni associazione vede solo il proprio libro', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/verbali', minuteForm())->assertRedirect();
    expect($this->orgContext()->run($this->beta->id, fn (): array => app(MinuteService::class)->all()))->toBe([]);

    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/verbali')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('VitaAssociativa/Verbali')->has('rows', 1)->where('rows.0.number', '1/2099')->where('rows.0.kind_label', 'Assemblea dei soci'));
});
