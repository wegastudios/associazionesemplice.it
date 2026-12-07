<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Soci\Models\Person;

// Eventi a turni (piano turni 4/7). Dati di prova inventati; anni lontani per non dipendere da oggi.
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
});

function slotEvent(string $mode = 'seats'): Activity
{
    return app(ActivityService::class)->save(null, [
        'name' => 'Visite al museo', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 0, 'slot_minutes' => 30, 'slot_mode' => $mode,
    ]);
}

/** @return list<string> */
function slotTimes(string $activityId): array
{
    return array_values(ActivitySession::query()->where('activity_id', $activityId)->whereNull('cancelled_at')->orderBy('session_date')->orderBy('start_time')->get()
        ->map(fn (ActivitySession $d): string => $d->session_date->format('Y-m-d').' '.$d->start_time.'-'.$d->end_time)->all());
}

it('divide l\'orario in turni e rifiuta i casi impossibili', function (): void {
    expect(SessionRules::split(['2030-03-02'], '10:00', '11:30', null, 30))->toBe([
        ['date' => '2030-03-02', 'start' => '10:00', 'end' => '10:30'],
        ['date' => '2030-03-02', 'start' => '10:30', 'end' => '11:00'],
        ['date' => '2030-03-02', 'start' => '11:00', 'end' => '11:30'],
    ])->and(SessionRules::split(['2030-03-02'], '10:00', '11:10', null, 30))->toHaveCount(2)
        ->and(fn () => SessionRules::split(['2030-03-02'], '10:00', '10:20', null, 30))->toThrow(ActivityError::class, 'più corto di un turno')
        ->and(fn () => SessionRules::split(['2030-03-02'], null, '11:00', null, 30))->toThrow(ActivityError::class, 'ora di inizio e di fine')
        ->and(SessionRules::free(1, 1, true))->toBe(0)
        ->and(SessionRules::free(5, 1, true))->toBe(0)
        ->and(SessionRules::free(5, 0, true))->toBe(5);
});

it('aggiungendo le date un evento a turni crea un turno per ogni fascia', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $museo = slotEvent();
        $made = app(SessionService::class)->addDates($museo->id, '2030-03-02', '2030-03-09', true, '10:00', '11:00', 'Sede', 4);

        expect($made)->toBe(4)
            ->and(slotTimes($museo->id))->toBe(['2030-03-02 10:00-10:30', '2030-03-02 10:30-11:00', '2030-03-09 10:00-10:30', '2030-03-09 10:30-11:00'])
            ->and(fn () => app(SessionService::class)->addDates($museo->id, '2030-03-16', null, false, '10:00', null, null, null))->toThrow(ActivityError::class, 'ora di inizio e di fine');
    });
});

it('«un turno, una prenotazione»: il turno è di chi lo prenota e di chi prenota insieme', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $museo = slotEvent('single');
        $svc->addDates($museo->id, '2030-03-02', null, false, '10:00', '11:00', null, 3);
        $first = ActivitySession::query()->where('activity_id', $museo->id)->where('start_time', '10:00')->sole();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
        $luigi = Person::create(['first_name' => 'Luigi', 'last_name' => 'Bianchi'])->id;
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Verdi'])->id;

        $svc->book($first->id, $anna);
        $svc->book($first->id, $luigi, null, false, null, $anna);

        expect(fn () => $svc->book($first->id, $marco))->toThrow(ActivityError::class, 'Questo turno è già prenotato')
            ->and($svc->freeSeats($first))->toBe(0)
            ->and(fn () => $svc->waitlistJoin($first->id, $marco))->toThrow(ActivityError::class, 'non c\'è lista d\'attesa');
    });
});

it('la durata dei turni non cambia con turni prenotati da oggi in poi', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $acts = app(ActivityService::class);
        // L'anno delle attività di oggi (quello proposto quando non si indica) e una data da oggi in poi.
        $museo = $acts->save(null, ['name' => 'Visite', 'kind' => 'recurring', 'fee_cents' => 0, 'slot_minutes' => 30, 'slot_mode' => 'seats']);
        $year = $museo->social_year;
        $day = now('Europe/Rome')->toDateString();
        $svc->addDates($museo->id, $day, null, false, '10:00', '11:00', null, null);

        // Senza prenotazioni si può ancora cambiare.
        $acts->save($museo->id, ['name' => 'Visite', 'kind' => 'recurring', 'social_year' => (string) $year, 'fee_cents' => 0, 'slot_minutes' => 20, 'slot_mode' => 'seats']);
        $slot = ActivitySession::query()->where('activity_id', $museo->id)->orderBy('start_time')->firstOrFail();
        $svc->book($slot->id, Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id);

        expect(fn () => $acts->save($museo->id, ['name' => 'Visite', 'kind' => 'recurring', 'social_year' => (string) $year, 'fee_cents' => 0, 'slot_minutes' => 60, 'slot_mode' => 'seats']))
            ->toThrow(ActivityError::class, 'Ci sono turni prenotati da oggi in poi')
            ->and($acts->save($museo->id, ['name' => 'Visite guidate', 'kind' => 'recurring', 'social_year' => (string) $year, 'fee_cents' => 0, 'slot_minutes' => 20, 'slot_mode' => 'seats'])->name)->toBe('Visite guidate');
    });
});

it('i turni valgono solo per gli eventi con prenotazione delle date', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $a = app(ActivityService::class)->save(null, ['name' => 'Cena', 'kind' => 'event', 'social_year' => '2030', 'fee_cents' => 0, 'starts_on' => '2030-03-02', 'slot_minutes' => 30, 'slot_mode' => 'single']);

        expect($a->slot_minutes)->toBe(0)->and($a->slot_mode)->toBeNull();
    });
});

it('il cambio orario di un evento a turni tiene, toglie e aggiunge i turni', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $museo = slotEvent();
        $svc->addDates($museo->id, '2030-03-02', '2030-03-09', true, '10:00', '11:00', null, 4);
        $booked = ActivitySession::query()->where('activity_id', $museo->id)->where('session_date', '2030-03-09')->where('start_time', '10:00')->sole();
        $svc->book($booked->id, Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id);

        // Togliere il turno prenotato delle 10:00 del 9 marzo non si può.
        expect(fn () => $svc->changeTimes($museo->id, '2030-03-01', 0, null, '10:30', '12:00'))->toThrow(ActivityError::class, 'Rossi Anna');

        $r = $svc->changeTimes($museo->id, '2030-03-01', 0, null, '10:00', '12:00');

        expect($r['changed'])->toBe(4)
            ->and(slotTimes($museo->id))->toBe([
                '2030-03-02 10:00-10:30', '2030-03-02 10:30-11:00', '2030-03-02 11:00-11:30', '2030-03-02 11:30-12:00',
                '2030-03-09 10:00-10:30', '2030-03-09 10:30-11:00', '2030-03-09 11:00-11:30', '2030-03-09 11:30-12:00',
            ]);

        // Si accorcia (i due giorni sono sabati): restano i turni dentro il nuovo orario, quello prenotato compreso.
        $svc->changeTimes($museo->id, '2030-03-01', 6, null, '10:00', '11:00');
        expect(slotTimes($museo->id))->toBe([
            '2030-03-02 10:00-10:30', '2030-03-02 10:30-11:00', '2030-03-09 10:00-10:30', '2030-03-09 10:30-11:00',
        ])->and(fn () => $svc->changeTimes($museo->id, '2030-03-01', 0, null, '10:00', null))->toThrow(ActivityError::class, 'ora di fine');
    });
});

it('le date intere create prima dei turni cambiano solo l\'orario e i prenotati si elencano da avvisare (plugin 1.4.2)', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $mostra = app(ActivityService::class)->save(null, ['name' => 'Mostra', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 0]);
        // Due giovedì 10:00–18:30 creati senza turni; poi l'evento si divide in turni da 30 minuti.
        $svc->addDates($mostra->id, '2030-03-07', '2030-03-14', true, '10:00', '18:30', 'Sala', 10);
        $first = ActivitySession::query()->where('activity_id', $mostra->id)->where('session_date', '2030-03-07')->sole();
        $svc->book($first->id, Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id);
        Activity::query()->whereKey($mostra->id)->update(['slot_minutes' => 30, 'slot_mode' => 'seats']);

        $r = $svc->changeTimes($mostra->id, '2030-03-01', 4, null, '10:00', '12:00');

        expect($r['changed'])->toBe(2)
            ->and($r['booked'])->toBe([['date' => '2030-03-07', 'start' => '10:00', 'names' => ['Rossi Anna']]])
            ->and(slotTimes($mostra->id))->toBe(['2030-03-07 10:00-12:00', '2030-03-14 10:00-12:00'])
            ->and(ActivitySession::query()->whereKey($first->id)->value('id'))->toBe($first->id);
    });
});
