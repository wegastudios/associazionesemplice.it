<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\EnrollmentRequest;
use App\Modules\Attivita\Rules\CourseSlots;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\CourseRequestService;
use App\Modules\Attivita\Services\CourseSlotService;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\Notification;

// Corsi a turno fisso (piano turni 5/7, come il plugin 1.4.0). Dati di prova inventati; il 18/03/2026 è un mercoledì.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-18 10:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Alfa');
    [$this->anna, $this->bruno, $this->course] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com', 'card_number' => '22', 'birth_date' => '1975-05-05']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($bruno->id, $cash, 3000);
        $course = app(ActivityService::class)->save(null, slotCourseData());

        return [$anna->id, $bruno->id, $course->id];
    });
});

/** @return array<string, mixed> */
function slotCourseData(array $over = []): array
{
    return $over + ['name' => 'Ceramica', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(), 'billing' => 'monthly',
        'fee_cents' => 4000, 'weekdays' => [1, 3], 'first_month' => 'full', 'slot_minutes' => 30, 'slot_mode' => 'single',
        'schedule' => [
            ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
            ['day' => 3, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
        ]];
}

function slotCourse(string $id): Activity
{
    return app(ActivityService::class)->find($id);
}

it('divide le fasce in turni e propone quelli che valgono da un giorno', function (): void {
    $schedule = [
        ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => '2026-03-31'],
        ['day' => 1, 'start' => '17:00', 'end' => '18:00', 'from' => '2026-04-01', 'until' => null],
        ['day' => 3, 'start' => '18:00', 'end' => '18:50', 'from' => null, 'until' => null],
    ];

    expect(CourseSlots::split('18:00', '19:10', 30))->toBe([['start' => '18:00', 'end' => '18:30'], ['start' => '18:30', 'end' => '19:00']])
        ->and(CourseSlots::choices($schedule, '2026-03-18', 30))->toBe([
            ['day' => 1, 'start' => '18:00', 'end' => '18:30'], ['day' => 1, 'start' => '18:30', 'end' => '19:00'], ['day' => 3, 'start' => '18:00', 'end' => '18:30'],
        ])
        ->and(array_column(CourseSlots::choices($schedule, '2026-04-06', 30), 'start'))->toBe(['17:00', '17:30', '18:00'])
        ->and(CourseSlots::parse('3|18:30'))->toBe([3, '18:30'])
        ->and(CourseSlots::parse('8|18:30'))->toBeNull()
        ->and(CourseSlots::enrollFrom('2026-05', '2026-03-18'))->toBe('2026-05-01')
        ->and(CourseSlots::enrollFrom('2026-03', '2026-03-18'))->toBe('2026-03-18')
        ->and(fn () => CourseSlots::validate([['day' => 1, 'start' => '18:00', 'end' => '18:20']], 30))->toThrow(ActivityError::class, 'almeno un turno')
        ->and(fn () => CourseSlots::validate([], 30))->toThrow(ActivityError::class, 'orario settimanale');
});

it('il turno si sceglie all\'iscrizione: occupato non si iscrive, con i posti per turno ci stanno in più', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $acts = app(ActivityService::class);
        $slots = app(CourseSlotService::class);
        $acts->enrollWithSlot($this->course, $this->anna, null, '1|18:00');

        expect(fn () => $acts->enrollWithSlot($this->course, $this->bruno, null, '1|18:00'))->toThrow(ActivityError::class, 'già occupato')
            ->and(Enrollment::query()->where('person_id', $this->bruno)->exists())->toBeFalse()
            ->and(fn () => $acts->enrollWithSlot($this->course, $this->bruno, null, '2|18:00'))->toThrow(ActivityError::class, 'Scegli uno dei turni');

        $acts->enrollWithSlot($this->course, $this->bruno, null, '1|18:30');
        $left = array_column($slots->options(slotCourse($this->course), '2026-03-18'), 'left', 'key');
        expect($left)->toBe(['1|18:00' => 0, '1|18:30' => 0, '3|18:00' => 1, '3|18:30' => 1])
            ->and($slots->nextLabels(slotCourse($this->course), [$this->anna, $this->bruno]))->toBe([$this->anna => 'lunedì 18:00–18:30', $this->bruno => 'lunedì 18:30–19:00']);

        // Con i posti per turno (2) il turno pieno si libera per un secondo iscritto.
        $c = slotCourse($this->course);
        $c->forceFill(['slot_mode' => 'seats', 'slot_seats' => 2])->save();
        expect($slots->fixedLeft(slotCourse($this->course), 1, '18:00', '2026-03-18'))->toBe(1);
    });
});

it('il turno si cambia da un giorno in poi e nelle lezioni spostate resta lo stesso per posizione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $acts = app(ActivityService::class);
        $slots = app(CourseSlotService::class);
        $acts->enrollWithSlot($this->course, $this->anna, null, '1|18:00');
        $acts->enrollWithSlot($this->course, $this->bruno, null, '1|18:30');
        $slots->assign(slotCourse($this->course), $this->anna, 3, '18:00', '2026-04-01');

        $c = slotCourse($this->course);
        expect($slots->personSlot($c, $this->anna, '2026-03-30'))->toBe(['start' => '18:00', 'end' => '18:30'])
            ->and($slots->personSlot($c, $this->anna, '2026-04-01'))->toBe(['start' => '18:00', 'end' => '18:30'])
            ->and($slots->personSlot($c, $this->anna, '2026-04-06'))->toBeNull();

        // Il lunedì 23/03 si sposta a martedì 24/03 dalle 10:00: il secondo turno resta il secondo.
        app(LessonExceptionService::class)->move($this->course, '2026-03-23', '2026-03-24', '10:00', '11:00', null, false, null);
        expect($slots->personSlot($c, $this->bruno, '2026-03-24'))->toBe(['start' => '10:30', 'end' => '11:00'])
            ->and($slots->personSlot($c, $this->bruno, '2026-03-23'))->toBeNull();

        // Nelle presenze in ordine di turno.
        $roster = app(AttendanceService::class)->roster($c, '2026-03-30');
        expect(array_column($roster, 'slot', 'name'))->toBe(['Rossi Anna' => '18:00–18:30', 'Neri Bruno' => '18:30–19:00']);
    });
});

it('turni assegnati: durata bloccata, cambio d\'orario bloccato se lascia fuori qualcuno, turno libero dopo l\'ultimo mese', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $acts = app(ActivityService::class);
        $slots = app(CourseSlotService::class);
        $acts->enrollWithSlot($this->course, $this->bruno, null, '1|18:30');

        expect(fn () => $acts->save($this->course, slotCourseData(['slot_minutes' => 60])))->toThrow(ActivityError::class, 'Ci sono turni assegnati')
            ->and(fn () => $acts->changeCourseTime($this->course, 0, '2026-04-06', '18:00', '18:30'))->toThrow(ActivityError::class, 'Neri Bruno')
            ->and(fn () => $acts->changeCourseTime($this->course, 0, '2026-04-06', '18:00', null))->toThrow(ActivityError::class, 'ora di fine');

        $acts->changeCourseTime($this->course, 0, '2026-04-06', '18:00', '19:30');
        $acts->unenroll($this->course, $this->bruno, '2026-04');

        expect($slots->fixedOf($this->course, $this->bruno, '2026-04-27'))->not->toBeNull()
            ->and($slots->fixedOf($this->course, $this->bruno, '2026-05-04'))->toBeNull();
    });
});

it('dall\'area soci si chiede il turno e la segreteria lo assegna all\'approvazione se è ancora libero', function (): void {
    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseRequestService::class);
        $course = collect($svc->courses($this->anna))->firstWhere('id', $this->course);
        expect(array_column($course['slots'], 'key'))->toBe(['1|18:00', '1|18:30', '3|18:00', '3|18:30']);

        $svc->request($this->course, $this->anna, ['me' => true, 'people' => [], 'new_guests' => [], 'others' => []], '10.0.1.1', '3|18:30');
        $svc->request($this->course, $this->bruno, ['me' => true, 'people' => [], 'new_guests' => [], 'others' => []], '10.0.1.2', '3|18:30');
        app(ActivityService::class)->enrollWithSlot($this->course, Person::create(['first_name' => 'Carla', 'last_name' => 'Bianchi'])->id, null, '3|18:30');

        // Nel frattempo il turno è stato preso: l'iscrizione si fa, il turno si sceglie dalla scheda.
        $anna = EnrollmentRequest::query()->where('person_id', $this->anna)->sole();
        expect($anna->slot)->toBe('3|18:30')
            ->and($svc->approve($this->course, $anna->id, null))->toContain('non è più libero')
            ->and(app(CourseSlotService::class)->fixedNext($this->course, $this->anna))->toBeNull();

        expect(fn () => $svc->request($this->course, $this->bruno, ['me' => true, 'people' => [], 'new_guests' => [], 'others' => []], '10.0.1.2', '3|18:30'))
            ->toThrow(ActivityError::class);
    });
});

it('la rotta del turno c\'è solo con la funzione accesa', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $this->orgContext()->run($this->org->id, fn () => app(ActivityService::class)->enroll($this->course, $this->anna));

    $this->actingAs($op)->post("/gestionale/attivita/{$this->course}/iscrizioni/{$this->anna}/turno", ['slot' => '1|18:00', 'from' => '2026-03-23'])->assertNotFound();

    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->post("/gestionale/attivita/{$this->course}/iscrizioni/{$this->anna}/turno", ['slot' => '1|18:00', 'from' => '2026-03-23'])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'Turno assegnato dal 23/03/2026.');
});
