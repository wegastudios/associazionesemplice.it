<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Services\ActivityCopy;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Inertia\Testing\AssertableInertia as Assert;

// «Riproponi» e blocco oltre l'anno delle attività (piano turni 2/6). Dati di prova inventati; anni lontani per non dipendere da oggi.
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
});

it('ripropone un corso nell\'anno dopo: stessi dati e orario spostati di settimane intere, senza iscritti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(ActivityService::class);
        $yoga = $s->save(null, [
            'name' => 'Yoga', 'kind' => 'course', 'social_year' => '2030', 'billing' => 'monthly', 'fee_cents' => 3000, 'guest_fee_cents' => 4000,
            'weekdays' => [1], 'starts_on' => '2030-01-07', 'ends_on' => '2030-06-24', 'location' => 'Palestra', 'notes' => 'Portare il tappetino',
            'schedule' => [
                ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => '2030-03-31'],
                ['day' => 1, 'start' => '18:30', 'end' => '19:30', 'from' => '2030-04-01', 'until' => null],
            ],
        ]);
        $s->enroll($yoga->id, Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id, '2030-01');

        $new = app(ActivityCopy::class)->duplicate($yoga->id, ['social_year' => '2031']);

        expect($new->id)->not->toBe($yoga->id)
            ->and($new->social_year)->toBe('2031')
            ->and($new->name)->toBe('Yoga')
            ->and($new->fee_cents)->toBe(3000)->and($new->guest_fee_cents)->toBe(4000)
            ->and($new->location)->toBe('Palestra')->and($new->notes)->toBe('Portare il tappetino')
            ->and($new->weekdays)->toBe([1])
            ->and($new->starts_on?->format('Y-m-d'))->toBe('2031-01-06')
            ->and($new->ends_on?->format('Y-m-d'))->toBe('2031-06-23')
            ->and(Activity::query()->findOrFail($new->id)->schedule)->toEqual([
                ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => '2031-03-30'],
                ['day' => 1, 'start' => '18:30', 'end' => '19:30', 'from' => '2031-03-31', 'until' => null],
            ])
            ->and(Enrollment::query()->where('activity_id', $new->id)->count())->toBe(0)
            ->and(Enrollment::query()->where('activity_id', $yoga->id)->count())->toBe(1);
    });
});

it('ripropone un evento e un evento con prenotazioni in una nuova data, senza prenotazioni', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(ActivityService::class);
        $copy = app(ActivityCopy::class);
        $festa = $s->save(null, ['name' => 'Festa', 'kind' => 'event', 'social_year' => '2030', 'fee_cents' => 1000, 'starts_on' => '2030-05-10']);
        $nuova = $copy->duplicate($festa->id, ['date' => '2031-05-09', 'name' => 'Festa d\'estate']);
        expect($nuova->name)->toBe('Festa d\'estate')->and($nuova->social_year)->toBe('2031')->and($nuova->starts_on?->format('Y-m-d'))->toBe('2031-05-09');

        $cene = $s->save(null, ['name' => 'Cene', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 1500]);
        app(SessionService::class)->addDates($cene->id, '2030-03-02', null, false, '20:00', '23:00', 'Sede', 40);
        app(SessionService::class)->addDates($cene->id, '2030-03-09', null, false, '20:00', '23:00', 'Sede', 40);
        $altre = $copy->duplicate($cene->id, ['date' => '2031-03-01']);
        $dates = ActivitySession::query()->where('activity_id', $altre->id)->orderBy('session_date')->get();
        expect($altre->social_year)->toBe('2031')
            ->and($dates->map(fn (ActivitySession $d): string => $d->session_date->format('Y-m-d').' '.$d->start_time.'-'.$d->end_time.' '.$d->capacity)->all())
            ->toBe(['2031-03-01 20:00-23:00 40', '2031-03-08 20:00-23:00 40'])
            ->and(fn () => $copy->duplicate($cene->id, ['date' => '2031-12-27']))->toThrow(ActivityError::class, 'fuori dall\'anno delle attività 2031')
            ->and(fn () => $copy->duplicate($cene->id, []))->toThrow(ActivityError::class, 'Scegli la data');
    });
});

it('blocca orario e date oltre la fine dell\'anno delle attività e rimanda a «Riproponi»', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(ActivityService::class);
        expect(fn () => $s->save(null, [
            'name' => 'Yoga', 'kind' => 'course', 'social_year' => '2030', 'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [1],
            'schedule' => [['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => '2031-01-06', 'until' => null]],
        ]))->toThrow(ActivityError::class, '«Riproponi»');

        $cene = $s->save(null, ['name' => 'Cene', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 1500]);
        expect(fn () => app(SessionService::class)->addDates($cene->id, '2030-12-28', '2031-01-31', true, null, null, null, null))
            ->toThrow(ActivityError::class, 'che finisce il 31/12/2030: usa l\'attività dell\'anno dopo (se non c\'è ancora, creala con «Riproponi»)');
    });
});

it('dalla scheda «Riproponi» c\'è solo con la funzione accesa', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $id = $this->orgContext()->run($this->org->id, fn () => app(ActivityService::class)->save(null, [
        'name' => 'Yoga', 'kind' => 'course', 'social_year' => '2030', 'billing' => 'monthly', 'fee_cents' => 3000,
    ])->id);

    $this->actingAs($op)->get("/gestionale/attivita/{$id}")->assertInertia(fn (Assert $page) => $page->where('copy', null));
    $this->post("/gestionale/attivita/{$id}/riproponi", ['social_year' => '2031'])->assertNotFound();

    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->get("/gestionale/attivita/{$id}")->assertInertia(fn (Assert $page) => $page->where('copy.year', '2031')->where('copy.years', ['2030', '2031', '2032']));
    $this->post("/gestionale/attivita/{$id}/riproponi", ['social_year' => '2031'])->assertRedirect()->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->org->id, fn () => Activity::query()->where('social_year', '2031')->count()))->toBe(1);
});

it('propone per gli eventi la stessa data dell\'anno dopo, o la prima utile', function (): void {
    expect(ActivityCopy::suggestDate('2030-05-10', '2030-06-01'))->toBe('2031-05-09')
        ->and(ActivityCopy::suggestDate('2028-05-10', '2030-06-01'))->toBe('2030-06-12')
        ->and(ActivityCopy::weeks('2030-01-01', '2031-01-01'))->toBe(364)
        ->and(ActivityCopy::days('2030-03-30', '2030-03-31'))->toBe(1);
});
