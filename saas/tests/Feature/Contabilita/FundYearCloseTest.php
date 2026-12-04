<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;

// Fondi e anno fiscale (passo E4): rendiconto, blocco della chiusura, fotografia. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    config(['saas.funds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Sigma');
});

it('nel rendiconto la quota è un\'uscita dell\'anno in cui si accantona; il rimborso pagato non si conta due volte', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Bianchi', 'type' => 'volunteer']);
        $id = $funds->create('Gita', null, $marco->id, 3000, '2026-03-10');
        $funds->release($id, 500, '2026-03-10');
        $year = app(FiscalYearService::class)->yearFor('2026-03-10');
        $line = fn (): array => collect(app(StatementService::class)->forYear($year)['expense'])->firstWhere('category', 'Accantonamenti per rimborsi (fondi)') ?? [];
        expect($line()['cents'] ?? null)->toBe(2500);

        $funds->settle($id, Account::query()->sole()->id, null, '2026-03-10', true, null);
        $s = app(StatementService::class)->forYear($year);
        expect($line()['cents'] ?? null)->toBe(2500)->and($s['totals']['expense'])->toBe(2500)->and($s['funds'] ?? null)->toBe(['accrued' => 3000, 'released' => 500, 'excess' => 0]);
    });
});

it('l\'anno non si chiude con fondi da rimborsare; dopo la liquidazione si chiude e i fondi si fotografano', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $id = $funds->create('Gita', null, null, 1200, '2026-03-10');
        $year = app(FiscalYearService::class)->yearFor('2026-03-10');
        $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));

        expect(fn () => DB::transaction(fn () => app(FiscalYearService::class)->close($year)))->toThrow(LedgerError::class, 'Ci sono fondi accantonati non ancora rimborsati (12,00 €)');
        $funds->settle($id, Account::query()->sole()->id, null, '2027-02-10', true, null);
        app(FiscalYearService::class)->close($year);
        $snap = DB::table('app.fund_snapshots')->where('fiscal_year', $year)->first();
        $rows = json_decode((string) $snap->rows, true);
        expect($rows)->toHaveCount(1)->and($rows[0]['accrued'])->toBe(1200)->and($rows[0]['settled'])->toBe(1200)->and($rows[0]['unsettled'])->toBe(0);

        app(FiscalYearService::class)->reopen($year, 'Correzione');
        expect(DB::table('app.fund_snapshots')->whereNull('superseded_at')->count())->toBe(0);
    });
});
