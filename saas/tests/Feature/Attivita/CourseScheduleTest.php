<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Attivita\Rules\CourseSchedule;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

// Orario settimanale dei corsi (piano turni 1/6): dati di prova inventati.

it('mette in ordine le fasce e salta le righe vuote', function (): void {
    $out = CourseSchedule::normalize([
        ['day' => 4, 'start' => '18:00', 'end' => '19:00'],
        ['day' => 1, 'start' => '20:00', 'end' => '21:00'],
        ['day' => 1, 'start' => '', 'end' => ''],
        ['day' => 1, 'start' => '18:00', 'end' => '19:30'],
    ], [1, 4]);

    expect($out)->toBe([
        ['day' => 1, 'start' => '18:00', 'end' => '19:30', 'from' => null, 'until' => null],
        ['day' => 1, 'start' => '20:00', 'end' => '21:00', 'from' => null, 'until' => null],
        ['day' => 4, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
    ])->and(CourseSchedule::label($out, '2027-01-04'))->toBe('lunedì 18:00–19:30, lunedì 20:00–21:00, giovedì 18:00–19:00')
        ->and(CourseSchedule::forDate($out, '2027-01-04'))->toBe([['start' => '18:00', 'end' => '19:30'], ['start' => '20:00', 'end' => '21:00']])
        ->and(CourseSchedule::forDate($out, '2027-01-05'))->toBe([]);
});

it('rifiuta giorni fuori dalle lezioni, orari rovesciati e sovrapposizioni', function (array $rows, string $message): void {
    expect(fn () => CourseSchedule::normalize($rows, [1, 4]))->toThrow(ActivityError::class, $message);
})->with([
    'giorno non scelto' => [[['day' => 2, 'start' => '18:00', 'end' => '19:00']], 'il martedì non è tra i giorni delle lezioni'],
    'fine prima dell\'inizio' => [[['day' => 1, 'start' => '19:00', 'end' => '18:00']], 'Orario del lunedì'],
    'solo inizio' => [[['day' => 1, 'start' => '19:00', 'end' => '']], 'Orario del lunedì'],
    'sovrapposte' => [[['day' => 1, 'start' => '18:00', 'end' => '19:00'], ['day' => 1, 'start' => '18:30', 'end' => '20:00']], 'due fasce si sovrappongono'],
]);

it('fasce di periodi diversi possono avere lo stesso orario, e la data di partenza compare nell\'etichetta', function (): void {
    $out = CourseSchedule::normalize([
        ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'until' => '2027-01-31'],
        ['day' => 1, 'start' => '18:30', 'end' => '19:30', 'from' => '2027-02-01'],
    ], [1]);

    expect(CourseSchedule::forDate($out, '2027-01-25'))->toBe([['start' => '18:00', 'end' => '19:00']])
        ->and(CourseSchedule::forDate($out, '2027-02-01'))->toBe([['start' => '18:30', 'end' => '19:30']])
        ->and(CourseSchedule::label($out, '2027-01-10'))->toBe('lunedì 18:00–19:00, lunedì 18:30–19:30 (dal 01/02/2027)')
        ->and(CourseSchedule::label($out, '2027-03-01'))->toBe('lunedì 18:30–19:30');
});

it('salva l\'orario dalla scheda solo con la funzione accesa', function (): void {
    $org = $this->createOrg('Polisportiva Alfa');
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($org, $op, OrgRole::Operator);
    $year = now()->format('Y');
    $payload = ['name' => 'Yoga', 'kind' => 'course', 'social_year' => $year, 'billing' => 'monthly', 'fee' => '30,00', 'weekdays' => [1, 4], 'resource' => 'none',
        'schedule' => [['day' => 1, 'start' => '18:00', 'end' => '19:00'], ['day' => 4, 'start' => '18:00', 'end' => '19:00']]];

    // Spenta: l'orario inviato si ignora e la scheda non mostra l'editor.
    $this->actingAs($op)->post('/gestionale/attivita', $payload)->assertRedirect()->assertSessionHasNoErrors();
    $id = $this->orgContext()->run($org->id, fn () => Activity::query()->sole()->id);
    expect($this->orgContext()->run($org->id, fn () => Activity::query()->findOrFail($id)->schedule))->toBe([]);
    $this->get("/gestionale/attivita/{$id}")->assertInertia(fn (Assert $page) => $page->where('shifts', false));

    // Accesa: si salva in ordine e la scheda mostra l'orario in breve.
    app(Features::class)->set($org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->put("/gestionale/attivita/{$id}", $payload)->assertRedirect()->assertSessionHasNoErrors();
    $this->get("/gestionale/attivita/{$id}")->assertInertia(fn (Assert $page) => $page->where('shifts', true)
        ->where('activity.schedule.0.day', 1)->where('activity.schedule.1.day', 4)
        ->where('activity.schedule_label', 'lunedì 18:00–19:00, giovedì 18:00–19:00'));

    // Un giorno non tra quelli delle lezioni torna come errore del campo.
    $this->put("/gestionale/attivita/{$id}", ['weekdays' => [1]] + $payload)->assertSessionHasErrors('schedule');
});

it('il calendario mostra le lezioni con l\'orario, e la lezione spostata con il suo orario nuovo', function (): void {
    $org = $this->createOrg('Polisportiva Alfa');
    $this->orgContext()->run($org->id, function (): void {
        $yoga = app(ActivityService::class)->save(null, [
            'name' => 'Yoga', 'kind' => 'course', 'social_year' => '2030', 'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [1, 4],
            'starts_on' => '2030-01-07', 'ends_on' => '2030-01-31',
            'schedule' => [['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null]],
        ]);
        LessonException::create(['activity_id' => $yoga->id, 'lesson_date' => '2030-01-14', 'action' => 'move', 'new_date' => '2030-01-15', 'new_start' => '20:00', 'new_end' => '21:00']);
        $items = array_map(static fn (array $x): string => $x['date'].' '.($x['start'] ?? '-').' '.($x['end'] ?? '-'), app(AttendanceService::class)->calendar('2030-01-07', '2030-01-17'));

        // Il giovedì non ha fasce: la lezione resta senza orario, come prima.
        expect($items)->toBe(['2030-01-07 18:00 19:00', '2030-01-10 - -', '2030-01-15 20:00 21:00', '2030-01-17 - -']);
    });
});
