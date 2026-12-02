<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Risorse con fondo (passo E7, dal plugin): una parte di ogni incasso delle prenotazioni va nel fondo scelto. Dati inventati.

beforeEach(function (): void {
    config(['saas.funds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Kappa');
    resourcePackageFunds(['hourly' => ['tier' => 5, 'web' => false], 'daily' => ['tier' => 5, 'web' => false], 'seasonal' => ['tier' => 5, 'web' => false]]);
    $this->day = now('Europe/Rome')->addDays(3)->format('Y-m-d');
});

/** @param  array<string, mixed>  $resources */
function resourcePackageFunds(array $resources): void
{
    app()->instance(Entitlements::class, new class($resources) implements Entitlements
    {
        /** @param  array<string, mixed>  $resources */
        public function __construct(private array $resources) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['resources' => $this->resources, 'treasury' => [], 'fiscal' => []], null);
        }
    });
}

/** @return array<string, mixed> */
function hall(array $over = []): array
{
    return $over + ['name' => 'Sala feste', 'typology' => 'daily', 'category' => 'room', 'fee_cents' => 20000];
}

it('la risorsa sceglie il fondo o ne crea uno nuovo, con i messaggi del plugin', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(ResourceService::class);
        expect(fn () => $s->save(null, hall(['fund_mode' => 'percent', 'fund_value' => 0, 'fund_id' => 'new'])))->toThrow(ResourceError::class, 'maggiori di zero')
            ->and(fn () => $s->save(null, hall(['fund_mode' => 'percent', 'fund_value' => 10001, 'fund_id' => 'new'])))->toThrow(ResourceError::class, 'non può superare il 100%')
            ->and(fn () => $s->save(null, hall(['fund_mode' => 'fixed', 'fund_value' => 500, 'fund_id' => ''])))->toThrow(ResourceError::class, 'Scegli il fondo')
            ->and(DB::table('app.funds')->count())->toBe(0);

        $r = $s->save(null, hall(['fund_mode' => 'percent', 'fund_value' => 2500, 'fund_id' => 'new']));
        expect(DB::table('app.funds')->where('id', $r->fund_id)->value('name'))->toBe('Accantonamento «Sala feste»');

        // Senza i campi (fondi spenti) la regola resta; «nessun accantonamento» la toglie.
        $s->save($r->id, hall(['name' => 'Sala grande']));
        expect($s->find($r->id)->fund_mode)->toBe('percent');
        $s->save($r->id, hall(['fund_mode' => '', 'fund_value' => null, 'fund_id' => '']));
        expect($s->find($r->id)->fund_id)->toBeNull();
    });
});

it('all\'incasso la quota va nel fondo; stornato l\'incasso la quota sparisce; fondo chiuso: niente quota', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $fund = $funds->createNamed('Gestione bar');
        $r = app(ResourceService::class)->save(null, hall(['fund_mode' => 'percent', 'fund_value' => 2500, 'fund_id' => $fund]));
        $s = app(ReservationService::class);
        $p = Person::create(['first_name' => 'Lucia', 'last_name' => 'Neri']);
        $id = $s->book($r->id, ['person_id' => $p->id, 'date' => $this->day, 'units' => 1], null)[0];
        $cash = Account::query()->sole()->id;

        $s->collect($id, $cash, now()->toDateString(), 10000, PaymentMethod::Cash);
        expect($funds->balance($fund))->toBe(2500)
            ->and(DB::table('app.fund_entries')->where('fund_id', $fund)->value('note'))->toBe('Accantonamento di «Sala feste»');

        $tx = (string) DB::table('app.reservation_payments')->value('transaction_id');
        app(Ledger::class)->void($tx, 'Errore');
        expect($funds->balance($fund))->toBe(0);

        DB::table('app.funds')->where('id', $fund)->update(['closed_at' => now()]);
        $s->collect($id, $cash, now()->toDateString(), 10000, PaymentMethod::Cash, true);
        expect(DB::table('app.fund_entries')->where('fund_id', $fund)->where('kind', 'share')->count())->toBe(1);
    });
});

it('con i fondi spenti niente quota e la scheda non mostra il campo', function (): void {
    [$r, $fund] = $this->orgContext()->run($this->org->id, function (): array {
        $fund = app(FundService::class)->createNamed('Gestione bar');

        return [app(ResourceService::class)->save(null, hall(['fund_mode' => 'fixed', 'fund_value' => 1000, 'fund_id' => $fund])), $fund];
    });
    $owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $this->actingAs($owner)->get('/gestionale/risorse/'.$r->id)->assertInertia(fn (Assert $page) => $page->where('resource.fund_value', '10,00')->has('funds', 1));

    config(['saas.funds.enabled' => false]);
    $this->actingAs($owner)->get('/gestionale/risorse/'.$r->id)->assertInertia(fn (Assert $page) => $page->where('funds', null));
    $this->orgContext()->run($this->org->id, function () use ($r, $fund): void {
        $s = app(ReservationService::class);
        $id = $s->book($r->id, ['holder_name' => 'Ospite esterno', 'date' => $this->day, 'units' => 1], null)[0];
        $s->collect($id, Account::query()->sole()->id, now()->toDateString(), 5000, PaymentMethod::Cash);
        expect(DB::table('app.fund_entries')->where('fund_id', $fund)->count())->toBe(0);
    });
});
