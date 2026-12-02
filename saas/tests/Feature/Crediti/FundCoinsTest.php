<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\EnrollmentClosed;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Crediti\Services\CourseCoinService;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

// Moneta interna nei fondi (passo E6 = D7): la quota del referente di un mese pagato in moneta si accantona in moneta,
// si converte in euro o si accredita al volontario. Corso a 40,00 € o 10 unità al mese, quota 25%. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-18 10:00:00'));
    Notification::fake();
    config(['saas.credits.enabled' => true, 'saas.funds.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Tau');
    [$this->yoga, $this->anna, $this->marco] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Bianchi', 'type' => 'volunteer']);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($marco->id, $cash, 3000);
        app(CreditService::class)->adjust($anna->id, 25, 'Regalo', null);
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3], 'credit_price' => 10, 'instructor_person_id' => $marco->id, 'fund_mode' => 'percent', 'fund_value' => 2500]);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');

        return [$yoga, $anna, $marco];
    });
});

it('il mese pagato in moneta accantona la quota in moneta; si converte, si accredita e poi il fondo si chiude', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(CourseCoinService::class)->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null);
        $funds = app(FundService::class);
        $id = (string) $funds->openId($this->yoga->id);
        // 25% di 40,00 € = 10,00 €: 10 unità × 10,00 / 40,00 = 2,5 → 3.
        expect($funds->coins($id))->toBe(3)->and($funds->balance($id))->toBe(0)
            ->and(DB::table('app.course_coin_payments')->value('fund_coins'))->toBe(3)
            ->and(fn () => $funds->settle($id, Account::query()->sole()->id, null, '2026-03-18', true, null))->toThrow(LedgerError::class, 'Nel fondo restano 3 AssoCrediti');

        $funds->convertCoins($id, 2, 500, '2026-03-18', 'AssoCrediti');
        expect($funds->coins($id))->toBe(1)->and($funds->balance($id))->toBe(500)
            ->and(fn () => $funds->convertCoins($id, 5, 100, '2026-03-18', 'AssoCrediti'))->toThrow(LedgerError::class, 'Puoi convertire da 1 fino a 1.');

        $before = app(CreditService::class)->balance($this->marco->id);
        $funds->creditCoins($id, 1, '2026-03-18');
        expect(app(CreditService::class)->balance($this->marco->id))->toBe($before + 1)->and($funds->coins($id))->toBe(0)
            ->and($funds->settle($id, Account::query()->sole()->id, null, '2026-03-18', true, null))->toBe(500);
    });
});

it('chiudendo l\'iscrizione il mese pagato in moneta torna e la quota del referente cade', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(CourseCoinService::class)->saveRules(true, true, false);
        app(CourseCoinService::class)->pay($this->yoga->id, $this->anna->id, '2026-03', $this->anna->id, null);
        $funds = app(FundService::class);
        $id = (string) $funds->openId($this->yoga->id);
        expect($funds->coins($id))->toBe(3);

        // Iscrizione cancellata prima di marzo (come fa la cancellazione di un'iscrizione non frequentata).
        Event::dispatch(new EnrollmentClosed($this->yoga->id, $this->anna->id, '2026-02'));
        expect($funds->coins($id))->toBe(0)
            ->and(DB::table('app.fund_entries')->where('kind', 'release')->value('note'))->toBe('Annullo dell\'accantonamento: iscrizione cancellata (mese pagato in AssoCrediti)');
    });
});
