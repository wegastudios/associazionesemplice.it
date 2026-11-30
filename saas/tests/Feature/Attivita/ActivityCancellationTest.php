<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\ActivityCancellation;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// «Annulla l'attività» (passo R3, dal plugin ActivityReset). Corso mensile lunedì e mercoledì, 40,00 € al mese; Anna ha
// pagato febbraio e marzo. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-02-02 09:00:00', new DateTimeZone('Europe/Rome')));
    Notification::fake();
    config(['saas.refunds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Xi');
    [$this->yoga, $this->anna] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3]]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-02');
        app(ActivityService::class)->collect($yoga->id, $anna->id, $cash, '2026-02-02', ['2026-02'], 4000);
        $this->travelTo(new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('Europe/Rome')));
        app(ActivityService::class)->collect($yoga->id, $anna->id, $cash, '2026-03-01', ['2026-03'], 4000);

        return [$yoga, $anna];
    });
});

it('a metà mese si restituisce la quota delle lezioni non tenute; l\'attività si archivia e l\'iscrizione si chiude', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-11 18:00:00', new DateTimeZone('Europe/Rome')));
    $this->orgContext()->run($this->org->id, function (): void {
        // Marzo: 9 lezioni, svolte 2, 4 e 9 (quella di oggi senza orario non conta): si rendono 6/9 di 40,00 €.
        $p = app(ActivityCancellation::class)->preview($this->yoga->id);
        expect($p['refund_cents'])->toBe(2667)->and($p['partial_count'])->toBe(1)->and($p['void_count'])->toBe(0)->and($p['kept_count'])->toBe(2);

        $march = DB::table('app.transactions')->where('competence_month', '2026-03')->value('id');
        $sum = app(ActivityCancellation::class)->cancel($this->yoga->id, ActivityCancellation::REFUND, false, true);
        expect($sum['refunds'])->toBe(1)->and($sum['refund_cents'])->toBe(2667)->and($sum['notified'])->toBe(1)
            ->and(DB::table('app.transactions')->where('type', 'expense')->value('refund_of'))->toBe($march)
            ->and($this->yoga->fresh()->archived_at)->not->toBeNull()
            ->and(DB::table('app.enrollments')->where('person_id', $this->anna->id)->value('end_month'))->toBe('2026-03')
            ->and(fn () => app(ActivityCancellation::class)->preview($this->yoga->id))->toThrow(ActivityError::class, 'già archiviata');
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject === 'Corso annullato: Yoga' && str_contains($n->lines[0], 'il corso «Yoga» è stato annullato')
            && str_contains($n->lines[0], 'ti verrà restituito'));
    });
});

it('prima che il mese cominci l\'incasso si può annullare; il mese svolto resta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $p = app(ActivityCancellation::class)->preview($this->yoga->id);
        expect($p['void_count'])->toBe(1)->and($p['void_cents'])->toBe(4000)->and($p['can_void'])->toBeTrue();

        $sum = app(ActivityCancellation::class)->cancel($this->yoga->id, ActivityCancellation::VOID, false, false);
        expect($sum['voided'])->toBe(1)
            ->and(DB::table('app.transactions')->where('competence_month', '2026-03')->whereNotNull('voided_at')->exists())->toBeTrue()
            ->and(DB::table('app.transactions')->where('competence_month', '2026-02')->whereNull('voided_at')->exists())->toBeTrue()
            ->and(DB::table('app.enrollments')->where('person_id', $this->anna->id)->value('end_month'))->toBe('2026-02');
        Notification::assertSentOnDemandTimes(GroupBookingNotification::class, 0);
    });
});
