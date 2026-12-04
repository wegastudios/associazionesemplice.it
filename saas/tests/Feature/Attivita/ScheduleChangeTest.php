<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Rules\CourseSchedule;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;

// Cambio d'orario da un giorno in poi (piano turni 3/7). Dati di prova inventati; anni lontani per non dipendere da oggi.
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
});

function scheduledCourse(): Activity
{
    return app(ActivityService::class)->save(null, [
        'name' => 'Yoga', 'kind' => 'course', 'social_year' => '2030', 'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [1, 4],
        'starts_on' => '2030-01-07', 'ends_on' => '2030-06-27',
        'schedule' => [
            ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
            ['day' => 4, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
        ],
    ]);
}

it('un corso cambia orario da un giorno: fino al giorno prima resta quello di prima', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(ActivityService::class);
        $yoga = scheduledCourse();

        $a = $s->changeCourseTime($yoga->id, 0, '2030-03-04', '18:30', '19:30');

        expect(CourseSchedule::forDate($a->schedule, '2030-02-25'))->toBe([['start' => '18:00', 'end' => '19:00']])
            ->and(CourseSchedule::forDate($a->schedule, '2030-03-04'))->toBe([['start' => '18:30', 'end' => '19:30']])
            ->and(CourseSchedule::forDate($a->schedule, '2030-03-07'))->toBe([['start' => '18:00', 'end' => '19:00']])
            ->and(count(Activity::query()->findOrFail($yoga->id)->schedule))->toBe(3);

        // Dal primo giorno del corso cambia solo l'orario, senza spezzare la fascia (il giovedì è l'ultima dopo l'ordinamento).
        $b = $s->changeCourseTime($yoga->id, 2, '2030-01-01', '17:00', '18:00');
        expect(count($b->schedule))->toBe(3)->and(CourseSchedule::forDate($b->schedule, '2030-01-10'))->toBe([['start' => '17:00', 'end' => '18:00']]);
    });
});

it('il cambio d\'orario del corso rifiuta i giorni oltre l\'anno e le fasce già finite', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(ActivityService::class);
        $yoga = scheduledCourse();
        $s->changeCourseTime($yoga->id, 0, '2030-03-04', '18:30', '19:30');

        expect(fn () => $s->changeCourseTime($yoga->id, 0, '2031-01-06', '19:00', '20:00'))->toThrow(ActivityError::class, '«Riproponi»')
            ->and(fn () => $s->changeCourseTime($yoga->id, 0, '2030-04-01', '19:00', '20:00'))->toThrow(ActivityError::class, 'finisce prima del giorno scelto')
            ->and(fn () => $s->changeCourseTime($yoga->id, 9, '2030-04-01', '19:00', '20:00'))->toThrow(ActivityError::class, 'Scegli la fascia');
    });
});

it('un evento con prenotazioni cambia orario dal giorno scelto e dice chi avvisare', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $cene = app(ActivityService::class)->save(null, ['name' => 'Cene', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 1500]);
        $svc->addDates($cene->id, '2030-03-02', '2030-03-16', true, '20:00', '23:00', 'Sede', 40);
        $second = ActivitySession::query()->where('activity_id', $cene->id)->where('session_date', '2030-03-09')->sole();
        $svc->book($second->id, Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id);

        $r = $svc->changeTimes($cene->id, '2030-03-09', 0, null, '19:00', '22:00');

        $times = ActivitySession::query()->where('activity_id', $cene->id)->orderBy('session_date')->get()
            ->map(fn (ActivitySession $d): string => $d->session_date->format('Y-m-d').' '.$d->start_time.'-'.$d->end_time)->all();
        expect($r['changed'])->toBe(2)
            ->and($r['booked'])->toBe([['date' => '2030-03-09', 'start' => '20:00', 'names' => ['Rossi Anna']]])
            ->and($times)->toBe(['2030-03-02 20:00-23:00', '2030-03-09 19:00-22:00', '2030-03-16 19:00-22:00'])
            ->and(fn () => $svc->changeTimes($cene->id, '2030-03-09', 1, null, '19:00', '22:00'))->toThrow(ActivityError::class, 'Nessuna data da cambiare')
            ->and(fn () => $svc->changeTimes($cene->id, '2031-01-04', 0, null, '19:00', '22:00'))->toThrow(ActivityError::class, '«Riproponi»')
            ->and(fn () => $svc->changeTimes($cene->id, '2030-03-09', 0, null, '22:00', '19:00'))->toThrow(ActivityError::class, 'dopo quella di inizio');
    });
});

it('le rotte del cambio d\'orario ci sono solo con la funzione accesa', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $id = $this->orgContext()->run($this->org->id, fn () => scheduledCourse()->id);

    $this->actingAs($op)->post("/gestionale/attivita/{$id}/orario/cambia", ['index' => 0, 'from' => '2030-03-04', 'start' => '18:30', 'end' => '19:30'])->assertNotFound();
    $this->post("/gestionale/attivita/{$id}/date/orario", ['from' => '2030-03-04', 'start' => '18:30'])->assertNotFound();

    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->post("/gestionale/attivita/{$id}/orario/cambia", ['index' => 0, 'from' => '2030-03-04', 'start' => '18:30', 'end' => '19:30'])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $s): bool => str_starts_with($s, 'Orario cambiato dal 04/03/2030.'));
});
