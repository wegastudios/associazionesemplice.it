<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Services\CoinMail;
use App\Modules\Crediti\Services\CourseCoinService;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Mese di un corso pagato in moneta interna (AssoCrediti, passo D5, dal plugin CourseCoins). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-18 10:00:00'));
    Notification::fake();
    config(['saas.credits.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Zeta');
    [$this->anna, $this->bruno, $this->yoga] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($bruno->id, $cash, 3000);
        app(CreditService::class)->adjust($anna->id, 25, 'Regalo', null);
        app(CreditService::class)->adjust($bruno->id, 25, 'Regalo', null);
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3], 'credit_price' => 10]);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');
        app(ActivityService::class)->enroll($yoga->id, $bruno->id, '2026-03');

        return [$anna, $bruno, $yoga];
    });
});

it('il mese si paga per intero in moneta: risulta pagato, non è più un dovuto e in prima nota non si scrive nulla', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        $mine = $svc->payable([$this->anna->id], $this->anna->id);
        expect($mine)->toHaveCount(1)->and($mine[0]['month'])->toBe('2026-03')->and($mine[0]['credits'])->toBe(10);

        $tx = DB::table('app.transactions')->count();
        expect($svc->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null))->toBe(10)
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(15)
            ->and(DB::table('app.transactions')->count())->toBe($tx)
            ->and(collect(app(ActivityDues::class)->dues([$this->anna->id]))->pluck('key')->all())->not->toContain('m:'.$this->yoga->id.':'.$this->anna->id.':2026-03')
            ->and($svc->payable([$this->anna->id], $this->anna->id))->toBe([]);
        $status = collect(app(ActivityService::class)->status($this->yoga))->firstWhere('person_id', $this->anna->id);
        expect(collect($status['summary']['months'])->firstWhere('month', '2026-03')['missing'])->toBe(0);

        expect(fn () => $svc->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null))->toThrow(CreditError::class, 'Questo mese è già pagato in AssoCrediti.')
            ->and(fn () => app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-03-18', ['2026-03'], 4000))
            ->toThrow(ActivityError::class, 'risulta già pagato');
    });
});

it('niente misto con gli euro, niente pagamento per altri soci, e con la scelta (a) spenta si paga in euro', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        app(ActivityService::class)->collect($this->yoga->id, $this->bruno->id, Account::query()->sole()->id, '2026-03-18', ['2026-03'], 1000);
        expect(fn () => $svc->pay($this->yoga->id, $this->bruno->id, '2026-03', $this->bruno->id, null))->toThrow(CreditError::class, 'già pagato in parte in euro')
            ->and(fn () => $svc->pay($this->yoga->id, $this->anna->id, '2026-03', $this->bruno->id, null))->toThrow(CreditError::class, 'Si paga in AssoCrediti per sé');

        $svc->saveRules(false, true, true);
        expect(fn () => $svc->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null))->toThrow(CreditError::class, 'non accetta più il pagamento dei mesi')
            ->and($svc->payable([$this->anna->id], $this->anna->id))->toBe([])
            ->and($svc->rulesDraft())->toContain('4. Corsi. I mesi dei corsi si pagano in euro');
    });
});

it('il costo è in proporzione al dovuto del mese e mai sotto 1', function (): void {
    expect(CourseCoinService::price(10, 4000, 4000))->toBe(10)
        ->and(CourseCoinService::price(10, 1333, 4000))->toBe(3)
        ->and(CourseCoinService::price(10, 100, 4000))->toBe(1)
        ->and(CourseCoinService::price(10, 0, 4000))->toBe(0);
});

it('un pagamento online arrivato dopo quello in moneta si registra e chi paga riceve l\'email «Mese già pagato»', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(CourseCoinService::class)->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null);
        app(ActivityDues::class)->settle('m:'.$this->yoga->id.':'.$this->anna->id.':2026-03', 4000, Account::query()->sole()->id, '2026-03-18', 'stripe', true);
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $to): bool => $to->routes['mail'] === 'anna@example.com'
            && $n->subject === 'Mese già pagato: Yoga' && str_contains($n->lines[0], 'era già pagato in AssoCrediti'));
    });
});

it('iscrizione chiusa: i mesi pagati in moneta dopo l\'ultimo mese dovuto tornano sul saldo, una volta sola', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        $svc->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null);
        $this->travelTo(new DateTimeImmutable('2026-04-10 10:00:00'));
        $svc->pay($this->yoga->id, $this->anna->id, '2026-04', $this->anna->id, null);
        expect(app(CreditService::class)->balance($this->anna->id))->toBe(5);

        app(ActivityService::class)->unenroll($this->yoga->id, $this->anna->id, '2026-03');
        expect(app(CreditService::class)->balance($this->anna->id))->toBe(15)
            ->and(DB::table('app.course_coin_payments')->where('month', '2026-04')->value('status'))->toBe('refunded')
            ->and(DB::table('app.course_coin_payments')->where('month', '2026-03')->value('status'))->toBe('paid');
        Notification::assertSentOnDemand(CoinMail::class, fn (CoinMail $n): bool => $n->subject === 'Iscrizione cancellata: Yoga' && str_contains($n->lines[0], 'ti tornano 10 AssoCrediti'));
    });
});

it('con la restituzione in moneta spenta la moneta non torna e la segreteria restituisce in euro dalla pagina', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        $svc->saveRules(true, false, true);
        $this->travelTo(new DateTimeImmutable('2026-04-10 10:00:00'));
        $svc->pay($this->yoga->id, $this->anna->id, '2026-04', $this->anna->id, null);
        app(ActivityService::class)->unenroll($this->yoga->id, $this->anna->id, '2026-03');
        expect(app(CreditService::class)->balance($this->anna->id))->toBe(15)
            ->and($svc->euroToReturn())->toHaveCount(1);

        $id = $svc->euroToReturn()[0]['id'];
        expect($svc->returnEuro($id, Account::query()->sole()->id, '2026-03-20', null))->toBe(4000)
            ->and($svc->euroToReturn())->toBe([])
            ->and(DB::table('app.transactions')->where('type', 'expense')->where('amount_cents', 4000)->value('description'))->toContain('Storno: mese 04/2026 di Yoga pagato in AssoCrediti')
            ->and(fn () => $svc->returnEuro($id, Account::query()->sole()->id, '2026-03-20', null))->toThrow(CreditError::class, 'non resta niente da restituire');
    });
});

it('se il riaccredito non riesce il mese resta pagato e la restituzione va in Bacheca finché la segreteria non la sistema', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        $this->travelTo(new DateTimeImmutable('2026-04-10 10:00:00'));
        $svc->pay($this->yoga->id, $this->anna->id, '2026-04', $this->anna->id, null);
        DB::table('app.people')->where('id', $this->anna->id)->update(['type' => 'guest', 'host_person_id' => $this->bruno->id]);
        app(ActivityService::class)->unenroll($this->yoga->id, $this->anna->id, '2026-03');

        expect(DB::table('app.course_coin_payments')->where('month', '2026-04')->value('status'))->toBe('paid')
            ->and($svc->failedRefunds())->toHaveCount(1);
        $svc->failedRefundHandled($svc->failedRefunds()[0]['id']);
        expect($svc->failedRefunds())->toBe([]);
    });
});

it('la restituzione in euro è uno storno: senza incassi in euro del corso va su «Contributo attività / corso», come nel plugin', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseCoinService::class);
        $svc->saveRules(true, false, true);
        $this->travelTo(new DateTimeImmutable('2026-04-10 10:00:00'));
        $svc->pay($this->yoga->id, $this->anna->id, '2026-04', $this->anna->id, null);
        app(ActivityService::class)->unenroll($this->yoga->id, $this->anna->id, '2026-03');
        $svc->returnEuro($svc->euroToReturn()[0]['id'], Account::query()->sole()->id, '2026-03-20', null);
        $category = DB::table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')->where('t.type', 'expense')->first(['c.kind', 't.reversal']);
        expect($category->kind)->toBe('activity_fee')->and($category->reversal)->toBeTrue()
            ->and(DB::table('app.categories')->where('name', 'Restituzione quote')->exists())->toBeFalse();
    });
});
