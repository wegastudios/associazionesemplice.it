<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityCancellation;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Attivita\Services\RegistrationCancellation;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Quota del referente e lezioni annullate o cancellazioni (passo E5). Corso a lezioni lunedì e mercoledì, 10,00 € a
// lezione, quota 20%; Anna paga marzo (9 lezioni, 90,00 €: 18,00 € nel fondo). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    Notification::fake();
    config(['saas.funds.enabled' => true, 'saas.refunds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Ypsilon');
    [$this->yoga, $this->anna] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Bianchi', 'type' => 'volunteer']);
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3], 'instructor_person_id' => $marco->id, 'fund_mode' => 'percent', 'fund_value' => 2000]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');
        app(ActivityService::class)->collect($yoga->id, $anna->id, $cash, '2026-03-02', ['2026-03'], 9000);

        return [$yoga, $anna];
    });
});

it('la lezione annullata riprende la sua quota dal fondo; il recupero la rimette, tolto la riprende', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $fund = (string) $funds->openId($this->yoga->id);
        expect($funds->balance($fund))->toBe(1800);

        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        // 18,00 € × 10,00 / 90,00 = 2,00 €.
        expect($funds->balance($fund))->toBe(1600)
            ->and(DB::table('app.fund_entries')->where('kind', 'release')->value('note'))->toBe('Annullo dell\'accantonamento: lezione annullata');

        $credit = app(LessonCreditService::class)->credits($this->yoga->id)[0]['id'];
        app(LessonCreditService::class)->setMakeup($this->yoga->id, $credit, '2026-03-16');
        expect($funds->balance($fund))->toBe(1800);
        app(LessonCreditService::class)->clearMakeup($this->yoga->id, $credit);
        expect($funds->balance($fund))->toBe(1600);
    });
});

it('con il fondo già liquidato la quota non si riprende e la scheda lo dice', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $fund = (string) $funds->openId($this->yoga->id);
        $funds->settle($fund, Account::query()->sole()->id, null, '2026-03-02', true, null);

        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        $row = DB::table('app.lesson_credits')->first(['fund_base', 'fund_released']);
        expect($row->fund_base)->toBe(200)->and($row->fund_released)->toBe(0);
    });
});

it('cancellando l\'iscrizione con la restituzione cade la quota dell\'incasso restituito', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-01 10:00:00'));
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $fund = (string) $funds->openId($this->yoga->id);
        app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);
        expect($funds->balance($fund))->toBe(0);
    });
});

it('annullando l\'attività la lezione già annullata non si restituisce due volte', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-11 18:00:00'));
    $this->orgContext()->run($this->org->id, function (): void {
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-16', false, null, false, null);
        $p = app(ActivityCancellation::class)->preview($this->yoga->id);
        // Marzo: 9 lezioni fissate, il 16 annullato (10,00 € a favore, a parte); svolte 2, 4 e 9: restano 5 lezioni = 50,00 €.
        expect($p['refund_cents'])->toBe(5000)->and($p['favor_cents'])->toBe(1000);
    });
});

it('l\'anteprima della cancellazione non chiede di restituire a mano quanto è già a favore', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-11 18:00:00'));
    $this->orgContext()->run($this->org->id, function (): void {
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-09', false, null, false, null);
        $p = app(RegistrationCancellation::class)->preview($this->yoga->id, $this->anna->id);
        expect($p['favor_cents'])->toBe(1000)->and($p['credit_cents'])->toBe(0);
    });
});

it('a mese non ancora iniziato la lezione annullata non si restituisce due volte', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-01 10:00:00'));
    $this->orgContext()->run($this->org->id, function (): void {
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        // Pagate 9 lezioni (90,00 €), l'11 annullata con 10,00 € a favore: dall'incasso si restituiscono 80,00 €, in tutto 90,00 €
        // (giro sulla demo, 1/12/2026: si restituivano 90,00 € più i 10,00 € a favore).
        expect(app(RegistrationCancellation::class)->preview($this->yoga->id, $this->anna->id)['open_cents'])->toBe(8000);
        $done = app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);
        expect($done['refund_cents'] + $done['favor_cents'])->toBe(9000);
    });
});

it('annullando l\'attività a mese non iniziato la lezione annullata non si restituisce due volte', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-01 10:00:00'));
    $this->orgContext()->run($this->org->id, function (): void {
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        $p = app(ActivityCancellation::class)->preview($this->yoga->id);
        expect($p['refund_cents'])->toBe(8000)->and($p['favor_cents'])->toBe(1000);
    });
});
