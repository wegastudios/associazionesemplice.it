<?php

declare(strict_types=1);

use App\Modules\Contabilita\Models\Account;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Risorse\Models\Reservation;
use App\Modules\Risorse\Payments\ReservationDues;
use App\Modules\Risorse\Services\MemberResourcesService;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;

// Risorse pagate in moneta interna (AssoCrediti, passo D3, dal plugin Resources::pay_with_credits). Dati inventati.

beforeEach(function (): void {
    config(['saas.credits.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'resources' => ['hourly' => ['tier' => 2, 'web' => true]]], null);
        }
    });
    $this->org = $this->createOrg('Circolo Delta');
    [$this->anna, $this->court] = $this->orgContext()->run($this->org->id, function (): array {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, Account::query()->sole()->id, 3000);
        app(CreditService::class)->adjust($anna->id, 10, 'Regalo', null);
        $court = app(ResourceService::class)->save(null, ['name' => 'Campo 1', 'category' => 'court', 'typology' => 'hourly', 'open_time' => '08:00', 'close_time' => '22:00',
            'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 3, 'fee_cents' => 1000, 'credit_cost' => 4]);

        return [$anna, $court];
    });
});

function bookCourt(object $test, int $units): string
{
    return app(ReservationService::class)->book($test->court->id, ['person_id' => $test->anna->id, 'date' => now()->addDays(2)->toDateString(), 'start' => '10:00', 'units' => $units, 'guests' => []], null, true)[0];
}

it('paga la prenotazione in moneta: costo per fascia × fasce, non è più un dovuto in euro; annullando le unità tornano', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $id = bookCourt($this, 2);
        expect(app(MemberResourcesService::class)->payNewWithCredits($id, $this->anna->id))->toBe(8)
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(2)
            ->and(Reservation::query()->whereKey($id)->value('credits_paid'))->toBe(8)
            ->and(app(ReservationDues::class)->dues([$this->anna->id]))->toBe([])
            ->and(fn () => app(ReservationService::class)->payWithCredits($id, $this->anna->id))->toThrow(ResourceError::class, 'già stata pagata in AssoCrediti');

        app(ReservationService::class)->cancel($id);
        expect(app(CreditService::class)->balance($this->anna->id))->toBe(10)
            ->and(Reservation::query()->whereKey($id)->value('credits_paid'))->toBe(0)
            ->and(DB::table('app.credit_entries')->where('kind', 'refund')->value('label'))->toStartWith('Annullata la prenotazione del ');
    });
});

it('saldo insufficiente: la prenotazione appena fatta si annulla', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $id = bookCourt($this, 3);
        expect(fn () => app(MemberResourcesService::class)->payNewWithCredits($id, $this->anna->id))->toThrow(ResourceError::class, 'Saldo insufficiente: 10 AssoCrediti, ne servono 12.');
        expect(Reservation::query()->whereKey($id)->value('status'))->toBe('cancelled')
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(10);
    });
});

it('con la funzione spenta la risorsa non si paga in moneta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $id = bookCourt($this, 1);
        config(['saas.credits.enabled' => false]);
        expect(fn () => app(ReservationService::class)->payWithCredits($id, $this->anna->id))->toThrow(ResourceError::class, 'Questa risorsa non si paga in AssoCrediti.');
    });
});
