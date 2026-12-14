<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Org\OrgFiscalRules;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Models\Person;
use App\Modules\Sport\Models\Payment;
use App\Modules\Sport\Rules\SportFiscalRules;
use App\Modules\Sport\Services\WorkService;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

// Lavoro sportivo (add-on Sport). Dati inventati. Le regole di calcolo sono da far controllare ai consulenti.

/** @param  array<string, list<string>>  $byOrg */
function workPackages(array $byOrg): void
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
    workPackages([$this->alfa->id => ['sport'], $this->beta->id => ['sport']]);
    $this->coach = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'volunteer', 'first_name' => 'Carlo', 'last_name' => 'Coach'])->id);
});

/** @return array<string, string> */
function contractForm(string $person, array $extra = []): array
{
    return $extra + ['person_id' => $person, 'kind' => 'cococo', 'role' => 'coach', 'role_detail' => 'Under 14', 'starts_on' => '2026-03-01'];
}

/** Registra il rapporto e ne restituisce l'id. */
function newContract(object $t): string
{
    $t->actingAs($t->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($t->coach))->assertRedirect();

    return app(OrgContext::class)->run($t->alfa->id, fn (): string => app(WorkService::class)->contracts('2026-03-02')[0]['id']);
}

it('senza pacchetto la pagina non esiste', function (): void {
    workPackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro')->assertNotFound();
});

it('registra un rapporto e calcola la scadenza della comunicazione', function (): void {
    newContract($this);
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sport/Lavoro')->has('contracts', 1)->where('contracts.0.person', 'Coach Carlo')->where('contracts.0.due_on', '2026-04-30'));
});

it('rifiuta un rapporto con dati sbagliati', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach, ['kind' => 'boh']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach, ['ends_on' => '2026-01-01']))->assertSessionHasErrors('form');
});

it('segna la comunicazione fatta', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post("/gestionale/sport/lavoro/rapporti/{$id}/comunicazione", ['on' => '2026-03-20'])->assertRedirect();
    expect($this->orgContext()->run($this->alfa->id, fn (): string => app(WorkService::class)->contracts('2026-06-01')[0]['comm_status']))->toBe('done');
});

it('un compenso sotto i 5.000 euro è tutto esente', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '400,00'])->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->where('payments.0.gross_cents', 40_000)->where('payments.0.withholding_cents', 0)->where('summary.0.band', 'free')->where('summary.0.contribution_base_cents', 0));
});

it('con i compensi dichiarati altrove la ritenuta scatta sull\'eccedenza e si ricalcola', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '3.000,00'])->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/altri-compensi', ['person_id' => $this->coach, 'year' => 2026, 'amount' => '14000', 'signed_on' => '2026-03-15'])->assertRedirect();
    // 14.000 dichiarati + 3.000 pagati = 17.000: 2.000 oltre i 15.000, ritenuta 20% = 400 €.
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->where('payments.0.taxable_cents', 200_000)->where('payments.0.withholding_cents', 40_000)->where('payments.0.net_cents', 260_000)
        ->where('summary.0.band', 'taxable')->where('summary.0.cumulative_cents', 1_700_000)->where('summary.0.contribution_base_cents', 300_000));
    // Tolta la dichiarazione a zero, il compenso torna tutto esente.
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/altri-compensi', ['person_id' => $this->coach, 'year' => 2026, 'amount' => '0', 'signed_on' => '2026-03-16'])->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->where('payments.0.withholding_cents', 0)->where('summary.0.band', 'free'));
});

it('togliendo un compenso gli altri si ricalcolano', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '10000'])->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-04-30', 'amount' => '8000'])->assertRedirect();
    $first = $this->orgContext()->run($this->alfa->id, fn (): string => Payment::query()->where('paid_on', '2026-03-31')->firstOrFail()->id);
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->where('payments.1.withholding_cents', 60_000));
    $this->actingAs($this->anna)->post("/gestionale/sport/lavoro/compensi/{$first}/togli")->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->has('payments', 1)->where('payments.0.withholding_cents', 0));
});

it('rifiuta compensi non validi e non toglie un rapporto che ha compensi', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => 'abc'])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '0'])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-02-01', 'amount' => '100'])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '100'])->assertRedirect();
    $this->actingAs($this->anna)->post("/gestionale/sport/lavoro/rapporti/{$id}/togli")->assertSessionHasErrors('form');
});

it('il riepilogo si scarica in CSV', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '400'])->assertRedirect();
    $r = $this->actingAs($this->anna)->get('/gestionale/sport/lavoro/riepilogo.csv?anno=2026')->assertOk();
    expect($r->getContent())->toContain('Coach Carlo')->toContain('400,00');
});

it('i dati di un\'associazione non si vedono nell\'altra', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '400'])->assertRedirect();
    $this->orgContext()->run($this->beta->id, function (): void {
        expect(app(WorkService::class)->contracts('2026-06-01'))->toBe([])->and(app(WorkService::class)->summary(2026))->toBe([]);
    });
});

it('quando una persona è eliminata i suoi compensi si cancellano', function (): void {
    $id = newContract($this);
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/compensi', ['contract_id' => $id, 'paid_on' => '2026-03-31', 'amount' => '400'])->assertRedirect();
    $this->orgContext()->run($this->alfa->id, function (): void {
        Event::dispatch(new PersonDeleted($this->coach, 'Carlo Coach'));
        expect(app(WorkService::class)->contracts('2026-06-01'))->toBe([])->and(app(WorkService::class)->allPayments())->toBe([]);
    });
});

it('i tipi di rapporto e le figure spenti dall\'ente non si possono più scegliere', function (): void {
    $default = app(FiscalRules::class);
    app()->instance(FiscalRules::class, new class($default) implements FiscalRules
    {
        public function __construct(private FiscalRules $inner) {}

        public function all(): array
        {
            return $this->inner->all();
        }

        public function int(string $key, ?string $date = null): int
        {
            return $this->inner->int($key, $date);
        }

        public function bool(string $key, ?string $date = null): bool
        {
            return ! in_array($key, [SportFiscalRules::kindKey('employee'), SportFiscalRules::roleKey('athlete')], true) && $this->inner->bool($key, $date);
        }

        public function choice(string $key, ?string $date = null): string
        {
            return $this->inner->choice($key, $date);
        }

        public function items(string $key, ?string $date = null): array
        {
            return $this->inner->items($key, $date);
        }

        public function itemLabels(string $key): array
        {
            return $this->inner->itemLabels($key);
        }
    });

    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach, ['kind' => 'employee']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach, ['role' => 'athlete']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach))->assertSessionDoesntHaveErrors();
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->missing('kinds.employee')->has('kinds.cococo')->missing('roles.athlete')->has('roles.coach'));
});

it('la dichiarazione dei compensi altrove vuole la data della firma e la conserva', function (): void {
    $url = '/gestionale/sport/lavoro/altri-compensi';
    $base = ['person_id' => $this->coach, 'year' => 2026, 'amount' => '1.000,00'];
    $this->actingAs($this->anna)->post($url, $base)->assertSessionHasErrors('signed_on');
    $this->actingAs($this->anna)->post($url, $base + ['signed_on' => '2999-01-01'])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post($url, $base + ['signed_on' => '2026-02-10'])->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->where('summary.0.other_cents', 100_000)->where('summary.0.signed_on', '2026-02-10'));
});

it('l\'ente aggiunge una figura con un nome suo, si tratta come le altre e si può spegnere', function (): void {
    config(['saas.fiscal_rules.enabled' => true]);
    $rules = fn (): OrgFiscalRules => app(OrgFiscalRules::class);
    $this->orgContext()->run($this->alfa->id, fn () => $rules()->setItems(SportFiscalRules::FIGURES, [['key' => '', 'label' => 'Massaggiatore', 'active' => true]], '2026-01-01'));
    $key = $this->orgContext()->run($this->alfa->id, fn (): string => array_key_first(app(FiscalRules::class)->itemLabels(SportFiscalRules::FIGURES)));

    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page->where("roles.{$key}", 'Massaggiatore')->has('roles.coach'));
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach, ['role' => $key]))->assertSessionDoesntHaveErrors();
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->where('contracts.0.role', $key)->where("roleLabels.{$key}", 'Massaggiatore'));
    // Una figura inventata non si può scegliere.
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach, ['role' => 'ente_inventata']))->assertSessionHasErrors('form');

    // Spenta: non si sceglie più per i nuovi rapporti, ma quello registrato mantiene il nome.
    $this->orgContext()->run($this->alfa->id, fn () => $rules()->setItems(SportFiscalRules::FIGURES, [['key' => $key, 'label' => 'Massaggiatore', 'active' => false]], '2026-06-01'));
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', contractForm($this->coach, ['role' => $key]))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->missing("roles.{$key}")->where("roleLabels.{$key}", 'Massaggiatore')->has('contracts', 1));
});
