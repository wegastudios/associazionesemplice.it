<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Importo a favore dei corsi a lezioni (passo C5, dal plugin CourseCredits). Lunedì e mercoledì, 10,00 € a lezione. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Circolo Iota');
    [$this->yoga, $this->anna] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3]]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');
        app(ActivityService::class)->collect($yoga->id, $anna->id, $cash, '2026-03-02', ['2026-03'], 9000);

        return [$yoga, $anna];
    });
});

function annaMonth(object $test, string $month): array
{
    $s = collect(app(ActivityService::class)->status($test->yoga->fresh()))->firstWhere('person_id', $test->anna->id);

    return collect($s['summary']['months'])->firstWhere('month', $month) ?? [];
}

it('una lezione annullata in un mese fissato esce dal dovuto: chi aveva pagato ha l\'importo a favore e un\'email', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        $m = annaMonth($this, '2026-03');
        expect($m['due'])->toBe(8000)->and($m['paid'])->toBe(9000);
        $c = app(LessonCreditService::class)->credits($this->yoga->id)[0];
        expect($c['cents'])->toBe(1000)->and(app(LessonCreditService::class)->available($this->yoga->fresh(), $c))->toBe(1000)
            ->and($c['expires_on'])->toBe('2027-01-31');
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject === 'Lezione annullata: Yoga'
            && str_contains($n->lines[0], '10,00 € restano a tuo favore') && str_contains($n->lines[0], 'fino al 31/01/2027'));
    });
});

it('l\'importo a favore si scala dal rinnovo: si incassa solo la differenza', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        $this->travelTo(new DateTimeImmutable('2026-04-01 09:00:00'));
        $april = annaMonth($this, '2026-04')['due'];
        app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-04-01', ['2026-04'], $april - 1000);
        expect(annaMonth($this, '2026-04')['missing'])->toBe(0)->and(annaMonth($this, '2026-03')['missing'])->toBe(0)
            ->and(DB::table('app.lesson_credit_uses')->sum('cents'))->toBe(1000)
            ->and(DB::table('app.transactions')->where('competence_month', '2026-04')->value('amount_cents'))->toBe($april - 1000);
    });
});

it('recupero: la lezione resta dovuta; restituzione: storno sulla voce dell\'incasso del mese e niente più a favore', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(LessonCreditService::class);
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        $id = $svc->credits($this->yoga->id)[0]['id'];

        expect(fn () => $svc->setMakeup($this->yoga->id, $id, '2026-03-12'))->toThrow(ActivityError::class, 'Il recupero va in un giorno in cui il corso ha lezione.');
        $svc->setMakeup($this->yoga->id, $id, '2026-03-16');
        expect(annaMonth($this, '2026-03')['due'])->toBe(9000);
        $svc->clearMakeup($this->yoga->id, $id);

        expect($svc->refund($this->yoga->id, $id, Account::query()->sole()->id, '2026-03-12', null))->toBe(1000)
            ->and(fn () => $svc->refund($this->yoga->id, $id, Account::query()->sole()->id, '2026-03-12', null))->toThrow(ActivityError::class, 'Non resta niente a favore')
            ->and(DB::table('app.transactions')->where('type', 'expense')->value('category_id'))->toBe(DB::table('app.transactions')->where('competence_month', '2026-03')->value('category_id'))
            ->and(DB::table('app.transactions')->where('type', 'expense')->value('reversal'))->toBeTrue()
            ->and(DB::table('app.transactions')->where('type', 'expense')->value('description'))->toStartWith('Storno: lezione annullata del 11/03/2026 di Yoga')
            ->and(fn () => app(LessonExceptionService::class)->restore($this->yoga->id, (string) DB::table('app.lesson_exceptions')->value('id')))->toThrow(ActivityError::class, 'già stato scalato');
    });
});

it('chi ha il dovuto fotografato dopo l\'annullo non paga la lezione annullata; ripristinata, torna dovuta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $bea = Person::create(['first_name' => 'Bea', 'last_name' => 'Neri', 'email' => 'bea@example.com']);
        app(MembershipService::class)->renewWithPayment($bea->id, Account::query()->sole()->id, 3000);
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        DB::table('app.course_month_dues')->where('person_id', $bea->id)->delete();
        app(ActivityService::class)->enroll($this->yoga->id, $bea->id, '2026-03');
        $bm = fn (): array => collect(collect(app(ActivityService::class)->status($this->yoga->fresh()))->firstWhere('person_id', $bea->id)['summary']['months'])->firstWhere('month', '2026-03');
        // Giro sulla demo, 1/12/2026: Bea pagava 9 lezioni (90,00 €) invece di 8.
        expect($bm()['due'])->toBe(8000)
            ->and(DB::table('app.lesson_credits')->where('person_id', $bea->id)->value('lesson_date'))->toStartWith('2026-03-11');

        app(LessonExceptionService::class)->restore($this->yoga->id, (string) DB::table('app.lesson_exceptions')->value('id'));
        expect($bm()['due'])->toBe(9000);
    });
});
