<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceReport;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;
use Inertia\Testing\AssertableInertia as Assert;

// Occupazione delle risorse in un periodo (come Resources::occupancy del plugin). Dati inventati.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-04 09:00:00'));
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['resources' => ['hourly' => ['tier' => 2, 'web' => false], 'seasonal' => ['tier' => 5, 'web' => false]]], null);
        }
    });
    $this->org = $this->createOrg('Circolo Xi');
});

it('conta ore aperte, prenotate e bloccate, la percentuale e chi ha le stagionali', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $court = app(ResourceService::class)->save(null, ['name' => 'Campo 1', 'category' => 'court', 'typology' => 'hourly', 'open_time' => '08:00', 'close_time' => '18:00',
            'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 2, 'fee_cents' => 1000]);
        $berth = app(ResourceService::class)->save(null, ['name' => 'Posto barca 1', 'typology' => 'seasonal', 'category' => 'berth', 'fee_cents' => 90000]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        $s = app(ReservationService::class);
        $s->book($court->id, ['person_id' => $anna->id, 'date' => '2026-05-05', 'start' => '10:00', 'units' => 2], null);
        $s->block($court->id, '2026-05-06 08:00:00', '2026-05-06 13:00:00', 'Manutenzione', null);
        $s->book($berth->id, ['person_id' => $anna->id, 'date' => '2026-05-01', 'to' => '2026-09-30'], null);

        $rows = collect(app(ResourceReport::class)->occupancy('2026-05-05', '2026-05-06'))->keyBy('name');
        expect($rows['Campo 1'])->toMatchArray(['available' => 1200, 'booked' => 120, 'blocked' => 300, 'bookings' => 1, 'occupancy' => 10])
            ->and($rows['Posto barca 1']['holders'])->toBe(1);
    });
});

it('la pagina si apre con il periodo scelto, al massimo un anno', function (): void {
    $user = $this->createUser('operatore-xi@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Operator);
    $this->actingAs($user)->get('/gestionale/risorse/occupazione?dal=2026-05-31&al=2026-05-01')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Risorse/Occupazione')->where('from', '2026-05-01')->where('to', '2026-05-31')->where('money', true));
    $this->get('/gestionale/risorse/occupazione?dal=2026-01-01&al=2027-12-31')->assertInertia(fn (Assert $page) => $page->where('to', '2026-12-31'));
});
