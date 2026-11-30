<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;

// Parte per il rimborso del referente (passo E2): si accantona a ogni incasso dell'attività. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    config(['saas.funds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Pi');
    [$this->yoga, $this->anna, $this->marco] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Bianchi', 'type' => 'volunteer']);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3], 'instructor_person_id' => $marco->id, 'fund_mode' => 'percent', 'fund_value' => 2500]);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');

        return [$yoga, $anna, $marco];
    });
});

it('ogni incasso dell\'attività accantona la sua parte nel fondo del referente; lo storno la toglie', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-03-02', ['2026-03'], 4000);
        $funds = app(FundService::class);
        $fund = $funds->openId($this->yoga->id);
        expect($fund)->not->toBeNull()->and($funds->balance((string) $fund))->toBe(1000)
            ->and(DB::table('app.funds')->value('person_id'))->toBe($this->marco->id)
            ->and(DB::table('app.fund_entries')->value('note'))->toBe('Parte del pagamento');

        app(Ledger::class)->void((string) DB::table('app.fund_entries')->value('tx_id'), 'Prova');
        expect($funds->balance((string) $fund))->toBe(0);
    });
});

it('serve il referente; con il fondo non vuoto il referente non si cambia', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $base = ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(), 'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3]];
        expect(fn () => app(ActivityService::class)->save(null, $base + ['fund_mode' => 'fixed', 'fund_value' => 200]))
            ->toThrow(ActivityError::class, 'Per accantonare il rimborso indica il referente');

        app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-03-02', ['2026-03'], 4000);
        $luca = Person::create(['first_name' => 'Luca', 'last_name' => 'Neri', 'type' => 'volunteer']);
        expect(fn () => app(ActivityService::class)->save($this->yoga->id, $base + ['instructor_person_id' => $luca->id, 'fund_mode' => 'percent', 'fund_value' => 2500]))
            ->toThrow(ActivityError::class, 'Il fondo del referente ha ancora 10,00 €');
    });
});

it('con i fondi spenti non si accantona niente', function (): void {
    config(['saas.funds.enabled' => false]);
    $this->orgContext()->run($this->org->id, function (): void {
        app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-03-02', ['2026-03'], 4000);
        expect(DB::table('app.funds')->count())->toBe(0);
    });
});
