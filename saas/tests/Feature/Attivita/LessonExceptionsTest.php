<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Attivita\Services\TrialService;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Annullare e spostare le lezioni di un corso (passo C2, dal plugin LessonExceptions). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Circolo Eta');
    $this->yoga = $this->orgContext()->run($this->org->id, function (): Activity {
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3]]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');

        return $yoga;
    });
});

it('una lezione annullata esce dal calendario, una spostata compare alla nuova data, «Ripristina» la rimette', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(LessonExceptionService::class);
        expect($svc->cancel($this->yoga->id, '2026-03-04', false, 'Maltempo', true, null))->toBe(['cancelled' => 1, 'notified' => 1]);
        $svc->move($this->yoga->id, '2026-03-09', '2026-03-10', '18:30', null, null, false, null);

        $dates = app(AttendanceService::class)->lessonDates($this->yoga->fresh(), '2026-03-01', '2026-03-12');
        expect($dates)->toBe(['2026-03-02', '2026-03-10', '2026-03-11'])
            ->and(TrialService::courseDates($this->yoga->fresh(), '2026-03-01', '2026-03-12'))->toBe(['2026-03-02', '2026-03-10', '2026-03-11']);
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject === 'Cambio lezione: Yoga'
            && $n->lines[0] === 'La lezione di Yoga del 04/03/2026 è annullata (Maltempo).');

        $svc->restore($this->yoga->id, (string) LessonException::query()->where('lesson_date', '2026-03-04')->value('id'));
        expect(app(AttendanceService::class)->lessonDates($this->yoga->fresh(), '2026-03-04', '2026-03-04'))->toBe(['2026-03-04']);
    });
});

it('«annulla questa e le successive» tocca solo lo stesso giorno della settimana, da quella data in poi', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $r = app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-09', true, null, false, null);
        expect($r['cancelled'])->toBeGreaterThan(3)
            ->and(app(AttendanceService::class)->lessonDates($this->yoga->fresh(), '2026-03-01', '2026-03-31'))->toBe(['2026-03-02', '2026-03-04', '2026-03-11', '2026-03-18', '2026-03-25']);
    });
});

it('controlli: solo date di lezione, nuova data diversa, orari validi, anno fiscale chiuso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(LessonExceptionService::class);
        expect(fn () => $svc->cancel($this->yoga->id, '2026-03-03', false, null, false, null))->toThrow(ActivityError::class, 'Data della lezione non valida.')
            ->and(fn () => $svc->move($this->yoga->id, '2026-03-04', '2026-03-04', null, null, null, false, null))->toThrow(ActivityError::class, 'La nuova data è uguale a quella di prima.')
            ->and(fn () => $svc->move($this->yoga->id, '2026-03-04', '2026-03-05', '25:00', null, null, false, null))->toThrow(ActivityError::class, 'Orario non valido');

        DB::table('app.fiscal_years')->where('starts_on', '<=', '2026-03-04')->where('ends_on', '>=', '2026-03-04')->update(['status' => 'closed', 'closed_at' => now()]);
        expect(fn () => $svc->cancel($this->yoga->id, '2026-03-04', false, null, false, null))->toThrow(ActivityError::class, 'è chiuso: le lezioni di quel periodo non si cambiano più');
    });
});

it('un corso che salta i giorni festivi non ha la lezione di Pasquetta; «Tieni la lezione» la rimette', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $a = app(ActivityService::class)->save($this->yoga->id, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3], 'red_days' => true]);
        expect(app(AttendanceService::class)->lessonDates($a->fresh(), '2026-04-06', '2026-04-08'))->toBe(['2026-04-08'])
            ->and(app(LessonExceptionService::class)->card($a->fresh())['red'])->toContain(['date' => '2026-04-06', 'reason' => 'Lunedì dell\'Angelo']);

        app(LessonExceptionService::class)->keep($a->id, '2026-04-06', null);
        expect(app(AttendanceService::class)->lessonDates($a->fresh(), '2026-04-06', '2026-04-08'))->toBe(['2026-04-06', '2026-04-08'])
            ->and(fn () => app(LessonExceptionService::class)->keep($a->id, '2026-04-08', null))->toThrow(ActivityError::class, 'In quel giorno non c\'è una lezione saltata');
    });
});
