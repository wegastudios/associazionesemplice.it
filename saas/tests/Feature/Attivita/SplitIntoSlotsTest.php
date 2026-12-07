<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Soci\Models\Person;

// «Dividi in turni le date future» (decisione del 7/12/2026). Dati di prova inventati; il 4/3/2030 è un lunedì.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2030-03-04 10:00:00'));
    $this->org = $this->createOrg('Polisportiva Epsilon');
});

it('divide in turni le date future intere senza prenotazioni; oggi e le date prenotate restano', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $mostra = app(ActivityService::class)->save(null, ['name' => 'Mostra', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 0]);
        $svc->addDates($mostra->id, '2030-03-04', '2030-03-18', true, '10:00', '12:00', 'Sala', 5);

        expect(fn () => $svc->splitFutureIntoSlots($mostra->id))->toThrow(ActivityError::class, 'durata dei turni');

        // I turni accesi dopo: le date già fatte non si dividono da sole.
        Activity::query()->whereKey($mostra->id)->update(['slot_minutes' => 30, 'slot_mode' => 'seats']);
        $booked = ActivitySession::query()->where('activity_id', $mostra->id)->where('session_date', '2030-03-11')->sole();
        $svc->book($booked->id, Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id);
        $first = ActivitySession::query()->where('activity_id', $mostra->id)->where('session_date', '2030-03-18')->sole();

        expect($svc->splitFutureIntoSlots($mostra->id))->toBe(['split' => 1, 'kept' => 1])
            ->and(slotPlan($mostra->id))->toBe([
                '2030-03-04 10:00-12:00',
                '2030-03-11 10:00-12:00',
                '2030-03-18 10:00-10:30', '2030-03-18 10:30-11:00', '2030-03-18 11:00-11:30', '2030-03-18 11:30-12:00',
            ])
            ->and(ActivitySession::query()->findOrFail($first->id)->end_time)->toStartWith('10:30')
            ->and(ActivitySession::query()->where('activity_id', $mostra->id)->where('session_date', '2030-03-18')->pluck('capacity')->unique()->all())->toBe([5])
            ->and($svc->splitFutureIntoSlots($mostra->id))->toBe(['split' => 0, 'kept' => 1]);
    });
});

/** @return list<string> */
function slotPlan(string $activityId): array
{
    return array_values(ActivitySession::query()->where('activity_id', $activityId)->whereNull('cancelled_at')->orderBy('session_date')->orderBy('start_time')->get()
        ->map(fn (ActivitySession $d): string => $d->session_date->format('Y-m-d').' '.substr((string) $d->start_time, 0, 5).'-'.substr((string) $d->end_time, 0, 5))->all());
}
