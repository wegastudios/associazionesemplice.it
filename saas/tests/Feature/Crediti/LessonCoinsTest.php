<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Crediti\Services\CoinMail;
use App\Modules\Crediti\Services\CourseCoinService;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Corso a lezioni pagato nella moneta interna (passo C7). Lunedì e mercoledì, 10,00 € e 2 unità a lezione; marzo 2026 ha
// 9 lezioni: 90,00 €, 18 unità. Dati inventati.

beforeEach(function (): void {
    // Iscrizione dal 1° marzo: marzo intero (nessuna proporzione del primo mese).
    $this->travelTo(new DateTimeImmutable('2026-03-01 10:00:00'));
    Notification::fake();
    config(['saas.credits.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Lambda');
    [$this->anna, $this->yoga] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(CreditService::class)->adjust($anna->id, 25, 'Regalo', null);
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3], 'credit_price' => 2]);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');

        return [$anna, $yoga];
    });
});

function annaCoinMonth(object $test, string $month): array
{
    $s = collect(app(ActivityService::class)->status($test->yoga->fresh()))->firstWhere('person_id', $test->anna->id);

    return collect($s['summary']['months'])->firstWhere('month', $month) ?? [];
}

it('il mese a lezioni si paga in moneta; la lezione annullata riaccredita la sua quota e non nasce un importo in euro', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        $svc->saveRules(true, true, false);
        $mine = $svc->payable([$this->anna->id], $this->anna->id);
        expect($mine)->toHaveCount(1)->and($mine[0]['due'])->toBe(9000)->and($mine[0]['credits'])->toBe(18)
            ->and($svc->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null))->toBe(18);

        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-25', false, null, false, null);
        $m = annaCoinMonth($this, '2026-03');
        $credit = app(LessonCreditService::class)->credits($this->yoga->id)[0];
        expect(app(CreditService::class)->balance($this->anna->id))->toBe(9)
            ->and($m['due'])->toBe(8000)->and($m['missing'])->toBe(0)
            ->and($credit['refunded_cents'])->toBe(1000)->and($credit['closed'])->toBeTrue()
            ->and(app(LessonCreditService::class)->available($this->yoga->fresh(), $credit))->toBe(0)
            ->and(DB::table('app.course_coin_payments')->value('credits'))->toBe(16)
            ->and(fn () => app(LessonExceptionService::class)->restore($this->yoga->id, (string) DB::table('app.lesson_exceptions')->value('id')))->toThrow(ActivityError::class);
        Notification::assertSentOnDemand(CoinMail::class, fn (CoinMail $n): bool => $n->subject === 'Lezione annullata: Yoga' && str_contains($n->lines[0], 'ti tornano 2 '));
    });
});

it('con la restituzione in moneta spenta la quota resta a favore in euro', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        $svc->saveRules(true, false, false);
        $svc->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null);

        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-25', false, null, false, null);
        $credit = app(LessonCreditService::class)->credits($this->yoga->id)[0];
        expect(app(CreditService::class)->balance($this->anna->id))->toBe(7)
            ->and($credit['closed'])->toBeFalse()
            ->and(app(LessonCreditService::class)->available($this->yoga->fresh(), $credit))->toBe(1000)
            ->and(DB::table('app.course_coin_payments')->value('credits'))->toBe(18);
    });
});
