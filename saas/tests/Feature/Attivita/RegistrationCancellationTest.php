<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\MemberActivitiesService;
use App\Modules\Attivita\Services\RegistrationCancellation;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Cancellare una singola iscrizione (passo R2, dal plugin ActivityReset). Corso mensile lunedì e mercoledì, 40,00 € al mese;
// oggi domenica 1 marzo 2026: febbraio è già frequentato, marzo no (prima lezione lunedì 2). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-02-02 09:00:00', new DateTimeZone('Europe/Rome')));
    Notification::fake();
    config(['saas.refunds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Nu');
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

it('l\'anteprima separa il mese già frequentato da quello da restituire', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $p = app(RegistrationCancellation::class)->preview($this->yoga->id, $this->anna->id);
        expect($p['open'])->toHaveCount(1)->and($p['open_cents'])->toBe(4000)->and($p['kept_count'])->toBe(1)->and($p['kept_cents'])->toBe(4000)
            ->and($p['can_void'])->toBeTrue()->and($p['blockers'])->toBe([])
            ->and(RegistrationCancellation::keptText($p['kept_count'], $p['kept_cents'], $p['debt_cents'], $p['credit_cents']))
            ->toBe('Gli incassi del periodo già frequentato (40,00 €) restano in prima nota: non vengono restituiti né annullati.');
    });
});

it('restituisci: storno sulla voce dell\'incasso a cui punta, iscrizione tolta, email', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $april = DB::table('app.transactions')->where('competence_month', '2026-03')->first(['id', 'category_id']);
        $sum = app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, true, null);
        $refund = DB::table('app.transactions')->where('type', 'expense')->first(['amount_cents', 'refund_of', 'category_id', 'reversal', 'description']);
        expect($sum['refunds'])->toBe(1)->and($sum['refund_cents'])->toBe(4000)
            ->and($refund->amount_cents)->toBe(4000)->and($refund->refund_of)->toBe($april->id)->and($refund->category_id)->toBe($april->category_id)
            ->and($refund->reversal)->toBeTrue()->and($refund->description)->toStartWith('Storno: ')
            ->and(DB::table('app.categories')->where('name', 'Restituzione quote')->exists())->toBeFalse()
            ->and(DB::table('app.enrollments')->where('person_id', $this->anna->id)->whereNotNull('cancelled_at')->exists())->toBeTrue()
            ->and(fn () => app(RegistrationCancellation::class)->preview($this->yoga->id, $this->anna->id))->toThrow(ActivityError::class);
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject === 'Iscrizione annullata: Yoga'
            && str_contains($n->lines[0], 'Il contributo che avevi versato ti verrà restituito'));
    });
});

it('annulla: l\'incasso non fruito si annulla, quello frequentato resta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $sum = app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::VOID, false, null);
        expect($sum['voided'])->toBe(1)
            ->and(DB::table('app.transactions')->where('competence_month', '2026-03')->whereNotNull('voided_at')->exists())->toBeTrue()
            ->and(DB::table('app.transactions')->where('competence_month', '2026-02')->whereNull('voided_at')->exists())->toBeTrue()
            ->and(DB::table('app.transactions')->where('type', 'expense')->exists())->toBeFalse();
        Notification::assertSentOnDemandTimes(GroupBookingNotification::class, 0);
    });
});

it('con la ricevuta che comprende anche il mese frequentato si può solo restituire', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri']);
        $cash = Account::query()->sole()->id;
        app(MembershipService::class)->renewWithPayment($bruno->id, $cash, 3000);
        app(ActivityService::class)->enroll($this->yoga->id, $bruno->id, '2026-02');
        // Una sola ricevuta per febbraio (già frequentato) e marzo: quanto manca per i due mesi, in un incasso.
        $months = collect(collect(app(ActivityService::class)->status($this->yoga->fresh()))->firstWhere('person_id', $bruno->id)['summary']['months']);
        $missing = (int) $months->whereIn('month', ['2026-02', '2026-03'])->sum('missing');
        app(ActivityService::class)->collect($this->yoga->id, $bruno->id, $cash, '2026-03-01', ['2026-02', '2026-03'], $missing);
        $p = app(RegistrationCancellation::class)->preview($this->yoga->id, $bruno->id);
        expect($p['open_cents'])->toBeGreaterThan(0)->and($p['can_void'])->toBeFalse()
            ->and(fn () => app(RegistrationCancellation::class)->cancel($this->yoga->id, $bruno->id, null, RegistrationCancellation::VOID, false, null))->toThrow(ActivityError::class, 'scegli la restituzione');
    });
});

it('spento, le pagine non ci sono', function (): void {
    config(['saas.refunds.enabled' => false]);
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->actingAs($op)->get("/gestionale/attivita/{$this->yoga->id}/iscrizioni/{$this->anna->id}/cancella")->assertNotFound();
});

it('l\'iscrizione cancellata sparisce da dovuti, elenchi, area soci e presenze, resta nell\'esportazione e si può rifare', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);
        $yoga = $this->yoga->fresh();
        $row = collect(app(ActivityService::class)->forYear($yoga->social_year))->firstWhere('id', $yoga->id);
        expect(app(ActivityService::class)->status($yoga))->toBe([])
            ->and(app(MemberActivitiesService::class)->enrollments([$this->anna->id]))->toBe([])
            ->and(app(AttendanceService::class)->roster($yoga, '2026-03-02'))->toBe([])
            ->and(collect(app(ActivityDues::class)->dues([$this->anna->id]))->filter(fn (array $d): bool => str_contains($d['key'], $yoga->id))->all())->toBe([]);
        expect($row['participants'] ?? 0)->toBe(0);

        app(ActivityService::class)->enroll($yoga->id, $this->anna->id, '2026-03');
        expect(app(ActivityService::class)->status($yoga->fresh()))->toHaveCount(1)
            ->and(DB::table('app.enrollments')->where('person_id', $this->anna->id)->count())->toBe(1)
            ->and(DB::table('app.enrollments')->where('person_id', $this->anna->id)->value('cancelled_at'))->toBeNull();
    });
});
