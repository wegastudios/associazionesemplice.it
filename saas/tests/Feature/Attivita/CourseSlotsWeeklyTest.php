<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\CourseRequestService;
use App\Modules\Attivita\Services\CourseSlotService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Corsi con il turno da prenotare a ogni lezione (piano turni 6/7). Dati di prova inventati; il 18/03/2026 è un mercoledì.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-18 10:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Beta');
    [$this->anna, $this->bruno, $this->course] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com', 'card_number' => '22', 'birth_date' => '1975-05-05']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($bruno->id, $cash, 3000);
        $course = app(ActivityService::class)->save(null, weeklyCourseData());
        app(ActivityService::class)->enroll($course->id, $anna->id);
        app(ActivityService::class)->enroll($course->id, $bruno->id);

        return [$anna->id, $bruno->id, $course->id];
    });
});

/** @return array<string, mixed> */
function weeklyCourseData(array $over = []): array
{
    return $over + ['name' => 'Tornio', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(), 'billing' => 'monthly',
        'fee_cents' => 4000, 'weekdays' => [1, 3], 'first_month' => 'full', 'slot_minutes' => 30, 'slot_mode' => 'single', 'slot_book' => 'weekly',
        'schedule' => [
            ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
            ['day' => 3, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
        ]];
}

function weeklyCourse(string $id): Activity
{
    return app(ActivityService::class)->find($id);
}

it('il turno si prenota lezione per lezione: occupato, cambio, lezione passata o senza quel turno, tolto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $slots = app(CourseSlotService::class);
        $c = weeklyCourse($this->course);
        expect($c->slot_book)->toBe('weekly')
            ->and(CourseSlotService::mode($c))->toBe('weekly');

        $slots->book($c, $this->anna, '2026-03-23', '18:00');
        expect(fn () => $slots->book($c, $this->bruno, '2026-03-23', '18:00'))->toThrow(ActivityError::class, 'già occupato');
        $slots->book($c, $this->bruno, '2026-03-23', '18:30');
        expect(fn () => $slots->book($c, $this->anna, '2026-03-23', '18:30'))->toThrow(ActivityError::class, 'già occupato')
            ->and(fn () => $slots->book($c, $this->anna, '2026-03-24', '18:00'))->toThrow(ActivityError::class, 'non ha questo turno')
            ->and(fn () => $slots->book($c, $this->anna, '2026-03-16', '18:00'))->toThrow(ActivityError::class, 'già passata')
            ->and($slots->dayLeft($c, '2026-03-23', '18:00'))->toBe(0)
            ->and($slots->personSlot($c, $this->anna, '2026-03-23'))->toBe(['start' => '18:00', 'end' => '18:30'])
            ->and($slots->personSlot($c, $this->anna, '2026-03-25'))->toBeNull();

        // Le prossime lezioni, con il turno della persona e i posti liberi.
        $next = $slots->upcoming($c, $this->anna, 3);
        expect(array_column($next, 'date'))->toBe(['2026-03-18', '2026-03-23', '2026-03-25'])
            ->and($next[1]['label'])->toBe('lunedì 23/03')
            ->and($next[1]['mine'])->toBe('18:00')
            ->and(array_column($next[1]['slots'], 'left', 'start'))->toBe(['18:00' => 0, '18:30' => 0]);

        // Prenotare un altro turno della stessa lezione cambia quello di prima.
        $slots->book($c, $this->anna, '2026-03-25', '18:00');
        $slots->book($c, $this->anna, '2026-03-25', '18:30');
        expect($slots->dayLeft($c, '2026-03-25', '18:00'))->toBe(1)
            ->and(array_column($slots->bookings($this->course, ['2026-03-23', '2026-03-25'])['2026-03-23'], 'name'))->toBe(['Rossi Anna', 'Neri Bruno']);

        $slots->unbook($this->course, $this->anna, '2026-03-23');
        expect($slots->dayLeft($c, '2026-03-23', '18:00'))->toBe(1)
            ->and(fn () => $slots->unbook($this->course, $this->anna, '2026-03-23'))->toThrow(ActivityError::class, 'non c\'è un turno');
    });
});

it('serve l\'iscrizione nel mese, con i posti per turno ci stanno in più', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $slots = app(CourseSlotService::class);
        $carla = Person::create(['first_name' => 'Carla', 'last_name' => 'Bianchi'])->id;
        expect(fn () => $slots->book(weeklyCourse($this->course), $carla, '2026-03-23', '18:00'))->toThrow(ActivityError::class, 'iscrizione');

        weeklyCourse($this->course)->forceFill(['slot_mode' => 'seats', 'slot_seats' => 2])->save();
        $c = weeklyCourse($this->course);
        $slots->book($c, $this->anna, '2026-03-23', '18:00');
        $slots->book($c, $this->bruno, '2026-03-23', '18:00');
        expect($slots->dayLeft($c, '2026-03-23', '18:00'))->toBe(0);
    });
});

it('con turni prenotati: durata bloccata, cambio d\'orario bloccato se lascia fuori qualcuno, presenze in ordine di turno', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $acts = app(ActivityService::class);
        $slots = app(CourseSlotService::class);
        $slots->book(weeklyCourse($this->course), $this->bruno, '2026-03-25', '18:30');
        $slots->book(weeklyCourse($this->course), $this->anna, '2026-03-23', '18:30');

        expect(fn () => $acts->save($this->course, weeklyCourseData(['slot_minutes' => 60])))->toThrow(ActivityError::class, 'Ci sono turni assegnati')
            ->and(fn () => $acts->save($this->course, weeklyCourseData(['slot_book' => 'fixed'])))->toThrow(ActivityError::class, 'Ci sono turni assegnati')
            ->and(fn () => $acts->changeCourseTime($this->course, 1, '2026-03-25', '18:00', '18:30'))->toThrow(ActivityError::class, '25/03 18:30: Neri Bruno');

        $roster = app(AttendanceService::class)->roster(weeklyCourse($this->course), '2026-03-23');
        expect(array_column($roster, 'slot', 'name'))->toBe(['Rossi Anna' => '18:30–19:00', 'Neri Bruno' => null]);

        // Chi esce dal corso perde le prenotazioni dei mesi dopo l'ultimo.
        $slots->book(weeklyCourse($this->course), $this->bruno, '2026-04-01', '18:00');
        $acts->unenroll($this->course, $this->bruno, '2026-03');
        expect($slots->personSlot(weeklyCourse($this->course), $this->bruno, '2026-04-01'))->toBeNull()
            ->and($slots->personSlot(weeklyCourse($this->course), $this->bruno, '2026-03-25'))->toBe(['start' => '18:30', 'end' => '19:00']);
    });
});

it('dall\'area soci si prenota per sé e per le proprie persone, non per altri', function (): void {
    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseRequestService::class);
        expect($svc->bookSlot($this->course, $this->anna, $this->anna, '2026-03-23', '18:30'))->toBe('Turno del 23/03/2026 prenotato alle 18:30.')
            ->and(fn () => $svc->bookSlot($this->course, $this->anna, $this->bruno, '2026-03-23', '18:00'))->toThrow(ActivityError::class, 'solo per te');

        $course = collect($svc->courses($this->anna))->firstWhere('id', $this->course);
        $me = collect($course['people'])->firstWhere('me', true);
        expect($course['weekly'])->toBeTrue()
            ->and($course['slots'])->toBeNull()
            ->and($me['lessons'][1]['mine'])->toBe('18:30');

        expect($svc->bookSlot($this->course, $this->anna, $this->anna, '2026-03-23', null))->toBe('Turno del 23/03/2026 tolto.');
    });
});

it('le rotte della prenotazione ci sono solo con la funzione accesa', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $url = "/gestionale/attivita/{$this->course}/iscrizioni/{$this->anna}/turno/lezione";

    $this->actingAs($op)->post($url, ['date' => '2026-03-23', 'start' => '18:00'])->assertNotFound();

    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->post($url, ['date' => '2026-03-23', 'start' => '18:00'])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'Turno del 23/03/2026 prenotato alle 18:00.');
    $this->post($url, ['date' => '2026-03-23', 'start' => ''])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'Turno del 23/03/2026 tolto.');
    $this->get("/gestionale/attivita/{$this->course}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('weekly.1.date', '2026-03-23')->where('slots', null));
});
