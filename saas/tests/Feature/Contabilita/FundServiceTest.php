<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Motore dei fondi (passo E1, dal plugin FundService). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    config(['saas.funds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Omicron');
});

it('saldo: accantonato meno liberato; la quota di un incasso stornato non conta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        $tx = app(Ledger::class)->recordIncome(new Income('2026-03-10', $cash, [new IncomeLine($donation, 5000)], null, null, false))['transactions'][0];

        $id = $funds->create('Rimborso — Gita', null, null, 1000, '2026-03-10');
        $funds->shareToFund($id, 500, '2026-03-10', $tx, 'Parte del pagamento');
        expect($funds->balance($id))->toBe(1500)->and($funds->total())->toBe(1500);

        app(Ledger::class)->void($tx, 'Prova');
        expect($funds->balance($id))->toBe(1000);

        expect($funds->takeBack($id, 4000, '2026-03-10', 'Annullo dell\'accantonamento: prova'))->toBe(1000)
            ->and($funds->balance($id))->toBe(0)
            ->and($funds->takeBack($id, 100, '2026-03-10', 'Annullo dell\'accantonamento: prova'))->toBe(0)
            ->and(fn () => $funds->release($id, 1, '2026-03-10'))->toThrow(LedgerError::class, 'Puoi liberare da zero fino a 0,00 €.');
    });
});

it('un solo fondo aperto per attività; con i fondi spenti la disponibilità non cambia', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1]]);
        $funds = app(FundService::class);
        $a = $funds->openFor($yoga->id, 'Rimborso — Yoga', null);
        expect($funds->openFor($yoga->id, 'Rimborso — Yoga', null))->toBe($a)
            ->and(DB::table('app.funds')->count())->toBe(1);
        $funds->deposit($a, 300, '2026-03-10');
        config(['saas.funds.enabled' => false]);
        expect($funds->total())->toBe(0)->and($funds->balance($a))->toBe(300);
    });
});

it('in un anno fiscale chiuso non si scrive, e le voci non si modificano', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $id = $funds->create('Rimborso — Gita', null, null, 0, null);
        $funds->deposit($id, 700, '2026-03-10');
        $funds->release($id, 700, '2026-03-10'); // con fondi da rimborsare l'anno non si chiude (E4)
        $year = app(FiscalYearService::class)->yearFor('2026-03-10');
        $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
        app(FiscalYearService::class)->close($year);

        expect(fn () => $funds->deposit($id, 100, '2026-03-11'))->toThrow(LedgerError::class, 'è chiuso')
            ->and(fn () => DB::transaction(fn () => DB::table('app.fund_entries')->update(['note' => 'cambiata'])))->toThrow(QueryException::class);
        $funds->deposit($id, 100, '2027-02-10');
        expect($funds->unsettledUntilYear($year))->toBe(0)
            ->and(DB::table('app.fund_entries')->count())->toBe(3);
    });
});
