<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Jobs\SendActivityReminder;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Rules\Ics;
use App\Modules\Attivita\Services\ActivityReminders;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseSlotService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Promemoria «domani» e calendario della persona (piano turni 7/7). Dati di prova inventati; il 22/03/2026 è una domenica.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-22 16:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Gamma');
    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    [$this->anna, $this->luca, $this->course, $this->event] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $year = app(MembershipService::class)->socialYearLabel();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01']);
        $luca = Person::create(['first_name' => 'Luca', 'last_name' => 'Verdi', 'card_number' => '33', 'birth_date' => '1985-02-02']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($luca->id, $cash, 3000);
        $acts = app(ActivityService::class);
        $course = $acts->save(null, ['name' => 'Ceramica', 'kind' => 'course', 'social_year' => $year, 'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3],
            'first_month' => 'full', 'slot_minutes' => 30, 'slot_mode' => 'single', 'slot_book' => 'weekly', 'location' => 'Sala 2',
            'schedule' => [['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null], ['day' => 3, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null]]]);
        $acts->enroll($course->id, $anna->id);
        $event = $acts->save(null, ['name' => 'Visite al museo', 'kind' => 'recurring', 'social_year' => $year, 'fee_cents' => 0, 'slot_minutes' => 30, 'slot_mode' => 'seats']);
        app(SessionService::class)->addDates($event->id, '2026-03-23', null, false, '10:00', '11:00', 'Museo civico', 4);
        app(OrgSettings::class)->set(ActivityReminders::ENABLED, true);

        return [$anna->id, $luca->id, $course->id, $event->id];
    });
});

function remSession(string $activityId, string $start): string
{
    return ActivitySession::query()->where('activity_id', $activityId)->where('start_time', $start)->sole()->id;
}

it('il giorno prima manda un promemoria per la data prenotata (col turno) e per il turno della lezione, una volta sola', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        app(SessionService::class)->book(remSession($this->event, '10:30'), $this->anna);
        app(CourseSlotService::class)->book(app(ActivityService::class)->find($this->course), $this->anna, '2026-03-23', '18:30');
        $reminders = app(ActivityReminders::class);

        expect($reminders->enabled())->toBeTrue()
            ->and($reminders->run('2026-03-22', false))->toBe(['event' => 1, 'lesson' => 1])
            ->and($reminders->run('2026-03-22'))->toBe(['event' => 1, 'lesson' => 1])
            ->and($reminders->run('2026-03-22'))->toBe(['event' => 0, 'lesson' => 0]);
    });
    Queue::assertPushed(SendActivityReminder::class, 2);

    $this->orgContext()->run($this->org->id, function (): void {
        $reminders = app(ActivityReminders::class);
        $reminders->sendQueued($this->anna, 'event', remSession($this->event, '10:30'), '2026-03-22');
        $reminders->sendQueued($this->anna, 'lesson', $this->course.'|2026-03-23', '2026-03-22');
    });
    foreach ([
        'Domani: Visite al museo / ti ricordiamo la prenotazione per «Visite al museo» di domani, 23/03/2026 nel tuo turno dalle 10:30 alle 11:00, Museo civico. Se non puoi venire, annulla dall\'area soci, se l\'evento lo permette.',
        'Domani: Ceramica / ti ricordiamo il turno del corso «Ceramica» di domani, 23/03/2026, dalle 18:30 alle 19:00, Sala 2. Se non puoi venire, togli il turno dall\'area soci.',
    ] as $text) {
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject.' / '.$n->lines[0] === $text);
    }
});

it('niente promemoria senza la spunta, senza email o per una prenotazione tolta', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        app(SessionService::class)->book(remSession($this->event, '10:00'), $this->luca);
        $reminders = app(ActivityReminders::class);
        expect($reminders->run('2026-03-22', false))->toBe(['event' => 0, 'lesson' => 0]);

        app(CourseSlotService::class)->book(app(ActivityService::class)->find($this->course), $this->anna, '2026-03-23', '18:00');
        app(CourseSlotService::class)->unbook($this->course, $this->anna, '2026-03-23');
        expect($reminders->run('2026-03-22', false))->toBe(['event' => 0, 'lesson' => 0]);

        app(OrgSettings::class)->set(ActivityReminders::ENABLED, false);
        expect($reminders->enabled())->toBeFalse();
    });
    Queue::assertNothingPushed();
});

it('il calendario della persona ha le date prenotate e le lezioni con il suo turno', function (): void {
    $ics = $this->orgContext()->run($this->org->id, function (): string {
        app(SessionService::class)->book(remSession($this->event, '10:30'), $this->anna);
        app(CourseSlotService::class)->book(app(ActivityService::class)->find($this->course), $this->anna, '2026-03-25', '18:00');

        return app(MemberActivities::class)->calendar($this->anna);
    });

    expect($ics)->toStartWith("BEGIN:VCALENDAR\r\n")
        ->and($ics)->toContain("X-WR-CALNAME:Polisportiva Gamma — Prenotazioni e turni\r\n")
        ->and(substr_count($ics, 'BEGIN:VEVENT'))->toBe(2)
        // 23/03 10:30 a Roma = 09:30 UTC; 25/03 18:00 = 17:00 UTC.
        ->and($ics)->toContain("DTSTART:20260323T093000Z\r\nDTEND:20260323T100000Z\r\nSUMMARY:Visite al museo\r\nLOCATION:Museo civico\r\nDESCRIPTION:Il tuo turno: 10:30–11:00\r\n")
        ->and($ics)->toContain("DTSTART:20260325T170000Z\r\nDTEND:20260325T173000Z\r\nSUMMARY:Ceramica\r\nLOCATION:Sala 2\r\n")
        ->and($ics)->toEndWith("END:VCALENDAR\r\n");
});

it('il file .ics segue le regole del plugin: escape, righe piegate, 120 minuti senza fine, giornata intera senza orario', function (): void {
    expect(Ics::escape("a,b;c\\d\ne"))->toBe('a\,b\;c\\\\d\ne')
        ->and(Ics::fold(str_repeat('à', 50)))->toBe(str_repeat('à', 37)."\r\n ".str_repeat('à', 13));

    $e = Ics::event(['uid' => 'x@y', 'summary' => 'Cena', 'date' => '2026-07-10', 'start' => '20:00', 'end' => null], 'Europe/Rome', '20260101T000000Z');
    expect($e)->toContain("DTSTART:20260710T180000Z\r\nDTEND:20260710T200000Z\r\n");

    $d = Ics::event(['uid' => 'x@y', 'summary' => 'Fiera', 'date' => '2026-07-10', 'end_date' => '2026-07-12'], 'Europe/Rome', '20260101T000000Z');
    expect($d)->toContain("DTSTART;VALUE=DATE:20260710\r\nDTEND;VALUE=DATE:20260713\r\n");
});
