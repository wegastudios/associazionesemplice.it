<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityCancellation;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\FundYearClose;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Org\OrgFeatures;
use App\Modules\Core\Org\OrgFiscalRules;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Regola dei fondi del plugin (PR 1599) copiata nel gestionale: rimborso annullato, attività annullata,
// rimborsi oltre l'accantonato, «Porta a zero», disponibilità reale. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    config(['saas.funds.enabled' => true, 'saas.fund_rule.enabled' => true]);
    $this->org = $this->createOrg('Circolo Sigma');
});

it('con la regola spenta i fondi restano come prima: niente riapertura, niente liberazione, disponibilità dei soli fondi aperti', function (): void {
    config(['saas.fund_rule.enabled' => false]);
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        [$id] = fundPaidOut();
        app(Ledger::class)->void(DB::table('app.fund_entries')->where('fund_id', $id)->where('kind', 'payout')->value('tx_id'), 'Prova');
        expect($funds->rule())->toBeFalse()
            ->and($funds->get($id)['closed_at'])->not->toBeNull()
            ->and($funds->total())->toBe(0)
            ->and($funds->payoutExcess())->toBe([])
            ->and(fn () => $funds->bringToZero($id))->toThrow(LedgerError::class);
    });
    $this->artisan('saas:funds:reopen-voided', ['org' => $this->org->id])->assertSuccessful();
    $this->orgContext()->run($this->org->id, function (): void {
        expect(DB::table('app.funds')->whereNull('closed_at')->count())->toBe(0)
            ->and(DB::table('audit.log')->where('action', 'like', 'fund.reopen%')->count())->toBe(0);
    });
});

/** Un incasso di 50,00 € con 10,00 € nel fondo, poi il rimborso pagato: il fondo si chiude. @return array{0: string, 1: string} fondo, incasso */
function fundPaidOut(): array
{
    $funds = app(FundService::class);
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
    $tx = app(Ledger::class)->recordIncome(new Income('2026-03-10', $cash, [new IncomeLine($donation, 5000)], null, null, false))['transactions'][0];
    $id = $funds->create('Rimborso — Gita', null, null, 0, null);
    $funds->shareToFund($id, 1000, '2026-03-10', $tx, 'Parte del pagamento');
    expect($funds->settle($id, $cash, null, '2026-03-10', true, null))->toBe(1000);

    return [$id, $tx];
}

it('1A: rimborso annullato in prima nota, il fondo si riapre con la somma da rimborsare', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        [$id] = fundPaidOut();
        $payout = DB::table('app.fund_entries')->where('fund_id', $id)->where('kind', 'payout')->value('tx_id');
        expect($funds->total())->toBe(0);

        app(Ledger::class)->void($payout, 'Rimborso sbagliato');
        expect($funds->get($id)['closed_at'])->toBeNull()
            ->and($funds->balance($id))->toBe(1000)
            ->and($funds->total())->toBe(1000)
            ->and(DB::table('audit.log')->where('action', 'fund.reopened_payout_voided')->count())->toBe(1);
    });
});

it('1A: se l\'attività ha già un fondo aperto, quello chiuso resta chiuso con il saldo e il registro lo dice', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $gita = app(ActivityService::class)->save(null, ['name' => 'Gita', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1]]);
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $old = $funds->openFor($gita->id, 'Rimborso — Gita', null);
        $funds->deposit($old, 800, '2026-03-10');
        $funds->settle($old, $cash, null, '2026-03-10', true, null);
        $new = $funds->openFor($gita->id, 'Rimborso — Gita', null);
        expect($new)->not->toBe($old);

        app(Ledger::class)->void(DB::table('app.fund_entries')->where('fund_id', $old)->where('kind', 'payout')->value('tx_id'), 'Prova');
        expect($funds->get($old)['closed_at'])->not->toBeNull()
            ->and($funds->balance($old))->toBe(800)
            ->and($funds->total())->toBe(800)
            ->and(DB::table('audit.log')->where('action', 'fund.reopen_blocked')->count())->toBe(1);
    });
});

it('il comando una tantum riapre i casi di prima e non si ripete', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$id] = fundPaidOut();
        $payout = DB::table('app.fund_entries')->where('fund_id', $id)->where('kind', 'payout')->value('tx_id');
        // Un annullo fatto prima della regola: il movimento è annullato ma il fondo è rimasto chiuso.
        app(Ledger::class)->void($payout, 'Prova');
        DB::table('app.funds')->where('id', $id)->update(['closed_at' => now()]);
        expect(app(FundService::class)->get($id)['closed_at'])->not->toBeNull();
    });
    $this->artisan('saas:funds:reopen-voided', ['org' => $this->org->id])->assertSuccessful();
    $this->artisan('saas:funds:reopen-voided', ['org' => $this->org->id])->assertSuccessful();
    $this->orgContext()->run($this->org->id, function (): void {
        expect(DB::table('app.funds')->whereNull('closed_at')->count())->toBe(1)
            ->and(DB::table('audit.log')->where('action', 'fund.reopened_payout_voided_past')->count())->toBe(1);
    });
});

it('2A: attività annullata, il residuo del fondo si libera e il fondo si chiude', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $gita = app(ActivityService::class)->save(null, ['name' => 'Gita', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1]]);
        $id = $funds->openFor($gita->id, 'Rimborso — Gita', null);
        $funds->deposit($id, 1200, '2026-03-10');

        $sum = app(ActivityCancellation::class)->cancel($gita->id, ActivityCancellation::VOID, false, false);
        expect($sum['fund_released'])->toBe(1200)
            ->and($funds->balance($id))->toBe(0)
            ->and($funds->get($id)['closed_at'])->not->toBeNull()
            ->and(DB::table('app.fund_entries')->where('fund_id', $id)->where('kind', 'release')->value('note'))->toBe('Liberato: attività annullata (Gita)')
            ->and(DB::table('app.fund_entries')->where('fund_id', $id)->where('kind', 'share')->sum('cents'))->toEqual(1200);
    });
});

it('2B: un rimborso pagato oltre l\'accantonato è un\'uscita del rendiconto; «Porta a zero» la annulla', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        [$id, $income] = fundPaidOut();
        // Annullato l'incasso, la parte nel fondo non conta più: il rimborso è stato pagato senza accantonato.
        app(Ledger::class)->void($income, 'Incasso sbagliato');
        expect($funds->balance($id))->toBe(-1000)
            ->and($funds->total())->toBe(0)
            ->and($funds->get($id)['closed_at'])->not->toBeNull();

        $year = app(FiscalYearService::class)->yearFor('2026-03-10');
        $line = fn (): ?array => collect(app(StatementService::class)->forYear($year)['expense'])->firstWhere('category', 'Rimborsi pagati oltre l\'accantonato (fondi)');
        expect($line()['cents'] ?? null)->toBe(1000);

        expect(app(FundService::class)->bringToZero($id))->toBe(1000)
            ->and($funds->balance($id))->toBe(0)
            ->and($line())->toBeNull()
            ->and(DB::table('audit.log')->where('action', 'fund.brought_to_zero')->count())->toBe(1)
            ->and(fn () => $funds->bringToZero($id))->toThrow(LedgerError::class, 'non è sotto zero');
    });
});

it('la pagina mostra i fondi da sistemare e «Porta a zero» si fa dalla pagina', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $id = $this->orgContext()->run($this->org->id, function (): string {
        [$id, $income] = fundPaidOut();
        app(Ledger::class)->void($income, 'Prova');

        return $id;
    });
    $this->actingAs($op)->get('/gestionale/fondi')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('unbalanced.0.id', $id)->where('unbalanced.0.below_zero', true)->where('unbalanced.0.closed', true));
    $this->actingAs($op)->post('/gestionale/fondi/'.$id.'/porta-a-zero')->assertSessionHasNoErrors();
    $this->actingAs($op)->get('/gestionale/fondi')->assertInertia(fn (Assert $page) => $page->where('unbalanced', []));
});

it('P3: il rimborso oltre l\'accantonato è un costo dell\'anno degli accantonamenti; se è chiuso, rettifica nel primo anno aperto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        $income = fn (string $date): string => app(Ledger::class)->recordIncome(new Income($date, $cash, [new IncomeLine($donation, 5000)], null, null, false))['transactions'][0];
        $id = $funds->create('Rimborso — Corso', null, null, 0, null);
        $funds->shareToFund($id, 1000, '2026-03-10', $income('2026-03-10'), 'Parte del pagamento');
        $late = $income('2026-06-01');
        $funds->shareToFund($id, 500, '2026-06-01', $late, 'Parte del pagamento');
        $y2026 = app(FiscalYearService::class)->yearFor('2026-06-01');
        $y2027 = app(FiscalYearService::class)->yearFor('2027-01-15');
        expect($funds->settle($id, $cash, null, '2027-01-15', true, null))->toBe(1500);
        app(Ledger::class)->void($late, 'Incasso sbagliato');

        $tx = (string) DB::table('app.fund_entries')->where('fund_id', $id)->where('kind', 'payout')->value('tx_id');
        expect($funds->payoutExcess()[$tx])->toBe(['cents' => 500, 'paid' => '2027-01-15', 'date' => '2026-12-31', 'competence' => 2026, 'rettifica' => false]);
        $lines = fn (int $year): array => collect(app(StatementService::class)->forYear($year)['expense'])->where('group', 'Accantonamenti')->pluck('cents', 'category')->all();
        expect($lines($y2026)['Rimborsi pagati oltre l\'accantonato (fondi)'] ?? null)->toBe(500)
            ->and(array_key_exists('Rimborsi pagati oltre l\'accantonato (fondi)', $lines($y2027)))->toBeFalse();

        // Anno 2026 chiuso: la parte in più va al primo giorno del 2027, come rettifica con l'anno di competenza.
        DB::table('app.fiscal_years')->where('year', $y2026)->update(['status' => 'closed', 'closed_at' => now()]);
        expect($funds->payoutExcess()[$tx])->toBe(['cents' => 500, 'paid' => '2027-01-15', 'date' => '2027-01-01', 'competence' => 2026, 'rettifica' => true])
            ->and($funds->payoutExcessAdjustmentsIn('2027-01-01', '2027-12-31'))->toBe([2026 => 500])
            ->and($lines($y2027))->toHaveKey('Rettifica di competenza dell\'anno 2026: rimborsi oltre l\'accantonato (fondi)')
            ->and(app(StatementService::class)->forYear($y2027)['year'])->toBe($y2027)
            ->and(array_key_exists('Rimborsi pagati oltre l\'accantonato (fondi)', $lines($y2027)))->toBeFalse();

        // «Porta a zero»: nell'anno di competenza del fondo, qui come rettifica nel 2027.
        $this->travelTo(new DateTimeImmutable('2027-02-01 10:00:00'));
        expect($funds->bringToZero($id))->toBe(500);
        $zero = DB::table('app.fund_entries')->where('fund_id', $id)->where('kind', 'share')->whereNull('tx_id')->first(['entry_date', 'note']);
        expect(substr((string) $zero?->entry_date, 0, 10))->toBe('2027-01-01')
            ->and($zero?->note)->toBe('Portato a zero: rimborsi o liberazioni oltre l\'accantonato (rettifica di competenza dell\'anno 2026)');
    });
});

it('C2/QA-4: con la regola il saldo del fondo passa all\'anno dopo, la chiusura non si ferma e il rendiconto mostra il vincolato', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $year = $this->orgContext()->run($this->org->id, function (): int {
        $funds = app(FundService::class);
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        $tx = app(Ledger::class)->recordIncome(new Income('2026-03-10', $cash, [new IncomeLine($donation, 5000)], null, null, false))['transactions'][0];
        $id = $funds->create('Rimborso — Corso', null, null, 0, null);
        $funds->shareToFund($id, 1200, '2026-03-10', $tx, 'Parte del pagamento');
        $year = app(FiscalYearService::class)->yearFor('2026-03-10');
        expect(app(FundYearClose::class)->blocker($year))->toBeNull()
            ->and(app(StatementService::class)->forYear($year)['funds']['bound'] ?? null)->toBe(1200)
            ->and($funds->boundAt('2025-12-31'))->toBe(0);

        config(['saas.fund_rule.enabled' => false]);
        expect(app(FundYearClose::class)->blocker($year))->toContain('fondi accantonati non ancora rimborsati')
            ->and(app(StatementService::class)->forYear($year)['funds'])->not->toHaveKey('bound');
        config(['saas.fund_rule.enabled' => true]);

        return $year;
    });
    $this->actingAs($op)->get('/gestionale/rendiconto/'.$year)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('fundsBound.closing', '12,00 €')->where('fundsBound.opening', '0,00 €'));
});

it('accantona nel mese di competenza solo con la regola accesa e per un mese dopo quello dell\'incasso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        expect($funds->shareDate('2026-12-20', '2027-01'))->toBe('2027-01-01')
            ->and($funds->shareDate('2026-12-20', '2026-12'))->toBe('2026-12-20')
            ->and($funds->shareDate('2026-12-20', '2026-11'))->toBe('2026-12-20')
            ->and($funds->shareDate('2026-12-20', null))->toBe('2026-12-20');
        // D32 (9/12/2026): l'ente sceglie la cassa da un giorno; prima resta la competenza.
        config(['saas.fiscal_rules.enabled' => true]);
        app(OrgFiscalRules::class)->set(ContabilitaFiscalRules::FUND_SHARE_DATE, 'cassa', '2026-12-15');
        expect($funds->shareDate('2026-12-20', '2027-01'))->toBe('2026-12-20')
            ->and($funds->shareDate('2026-12-10', '2027-01'))->toBe('2027-01-01');
        config(['saas.fiscal_rules.enabled' => false]);
        config(['saas.fund_rule.enabled' => false]);
        app(OrgFeatures::class)->flush();
        expect($funds->shareDate('2026-12-20', '2027-01'))->toBe('2026-12-20');
    });
});

it('D23: il conto dei fondi lo sceglie l\'ente; il saldo si sposta a inizio anno, l\'anno chiuso resta com\'era', function (): void {
    config(['saas.double_entry.enabled' => true, 'saas.fiscal_rules.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        $tx = app(Ledger::class)->recordIncome(new Income('2026-03-10', $cash, [new IncomeLine($donation, 5000)], null, null, false))['transactions'][0];
        $id = $funds->create('Rimborso — Corso', null, null, 0, null);
        $funds->shareToFund($id, 1200, '2026-03-10', $tx, 'Parte del pagamento');
        app(FiscalYearService::class)->yearFor('2027-01-15');
        $de = app(DoubleEntry::class);
        $rules = app(OrgFiscalRules::class);
        // Avere meno dare di un conto a fine anno.
        $net = static fn (int $year, string $code): int => -($de->closing($year)[$code] ?? 0);
        $balanced = static fn (int $year): bool => $de->trialBalance($year)['balanced'];
        $result = $de->trialBalance(2026)['result'];

        // Senza scelta: B.3, e nessuna scrittura in più.
        expect($net(2026, ChartRules::FUNDS))->toBe(1200)->and($net(2027, ChartRules::FUNDS))->toBe(1200)
            ->and(array_column($de->journal(2027), 'id'))->not->toContain('fondi-conto-2027');

        // Debito dal 2027: il 2026 resta in B.3, il saldo passa al conto nuovo il primo giorno.
        $rules->set(ContabilitaFiscalRules::FUND_ACCOUNT, 'debito', '2027-01-01');
        $moved = collect($de->journal(2027))->firstWhere('id', 'fondi-conto-2027');
        expect($net(2026, ChartRules::FUNDS))->toBe(1200)
            ->and($moved['date'] ?? null)->toBe('2027-01-01')
            ->and($net(2027, ChartRules::FUNDS))->toBe(0)->and($net(2027, ChartRules::OTHER_DEBTS))->toBe(1200)
            ->and($balanced(2027))->toBeTrue();

        // Il rimborso pagato nel 2027 chiude il conto nuovo.
        $this->travelTo(new DateTimeImmutable('2027-01-15 10:00:00'));
        expect($funds->settle($id, $cash, null, '2027-01-15', true, null))->toBe(1200)
            ->and($net(2027, ChartRules::OTHER_DEBTS))->toBe(0)->and($net(2027, ChartRules::FUNDS))->toBe(0)->and($balanced(2027))->toBeTrue();

        // Risconto già per il 2026: cambia il conto, non il risultato.
        $rules->set(ContabilitaFiscalRules::FUND_ACCOUNT, 'risconto', '2026-06-01');
        expect($net(2026, ChartRules::DEFERRED_INCOME))->toBe(1200)->and($net(2026, ChartRules::FUNDS))->toBe(0)
            ->and($de->trialBalance(2026)['result'])->toBe($result);

        // Chiuso il 2026, una scelta all'indietro non lo cambia, e il 2027 sposta il saldo da dove è rimasto.
        app(FiscalYearService::class)->close(2026, true);
        $rules->set(ContabilitaFiscalRules::FUND_ACCOUNT, 'fondo', '2026-06-01');
        expect($net(2026, ChartRules::DEFERRED_INCOME))->toBe(1200)
            ->and(collect($de->journal(2027))->firstWhere('id', 'fondi-conto-2027')['lines'][0]['code'] ?? null)->toBe(ChartRules::DEFERRED_INCOME)
            ->and($net(2027, ChartRules::DEFERRED_INCOME))->toBe(0)->and($net(2027, ChartRules::OTHER_DEBTS))->toBe(0)->and($balanced(2027))->toBeTrue();
    });
});

it('D23: costo e parte liberata dei fondi li sceglie l\'ente; il risultato e il fondo non cambiano', function (): void {
    config(['saas.double_entry.enabled' => true, 'saas.fiscal_rules.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $category = static fn (CategoryKind $kind): string => Category::query()->where('kind', $kind)->firstOrFail()->id;
        $income = static fn (CategoryKind $kind, int $cents): string => app(Ledger::class)
            ->recordIncome(new Income('2026-03-10', $cash, [new IncomeLine($category($kind), $cents)], null, null, false))['transactions'][0];
        $id = $funds->create('Rimborso — Corso', null, null, 0, null);
        $funds->shareToFund($id, 1200, '2026-03-10', $income(CategoryKind::Donation, 5000), 'Parte del pagamento');
        $funds->shareToFund($id, 600, '2026-03-10', $income(CategoryKind::OtherIncome, 3000), 'Parte del pagamento');
        $funds->deposit($id, 300, '2026-03-10');
        $funds->release($id, 900, '2026-03-10');

        $de = app(DoubleEntry::class);
        $rules = app(OrgFiscalRules::class);
        // Dare meno avere di A.6, erogazioni liberali (A.4) e altri ricavi (A.10); fondo, risultato e quadratura sempre uguali.
        $read = static function () use ($de): array {
            $t = $de->trialBalance(2026);
            $net = collect($t['rows'])->mapWithKeys(static fn (array $r): array => [$r['code'] => $r['debit'] - $r['credit']]);
            expect($t['balanced'])->toBeTrue()->and($t['result'])->toBe(6800)->and($net[ChartRules::FUNDS])->toBe(-1200);

            return [$net[ChartRules::ACCRUALS] ?? 0, $net['RG.A.R4'], $net['RG.A.R10']];
        };

        expect($read())->toBe([1200, -5000, -3000])
            ->and(collect($de->journal(2026))->firstWhere('id', 'fondi-2026')['lines'])->toHaveCount(2);

        // Liberato tra gli altri ricavi: in A.6 resta tutto l'accantonato.
        $rules->set(ContabilitaFiscalRules::FUND_RELEASE, 'ricavi', '2026-01-01');
        expect($read())->toBe([2100, -5000, -3900]);

        // Anche il costo in meno dai proventi: in A.6 solo la somma messa da parte a mano.
        $rules->set(ContabilitaFiscalRules::FUND_COST, 'proventi', '2026-01-01');
        expect($read())->toBe([300, -3800, -3300]);

        // Liberato in meno dalla stessa voce: 600 (900 meno i 300 a mano) tornano ai due proventi in proporzione.
        $rules->set(ContabilitaFiscalRules::FUND_RELEASE, 'riduzione', '2026-01-01');
        expect($read())->toBe([0, -4200, -2600]);

        // L'anno chiuso resta com'era; una scelta che parte dopo la fine dell'anno non lo tocca.
        app(FiscalYearService::class)->close(2026, true);
        $rules->set(ContabilitaFiscalRules::FUND_COST, 'accantonamento', '2026-01-01');
        expect($read())->toBe([0, -4200, -2600]);
    });
});

it('D23: una scelta valida dall\'anno dopo non cambia le voci dell\'anno', function (): void {
    config(['saas.double_entry.enabled' => true, 'saas.fiscal_rules.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $funds->deposit($funds->create('Rimborso — Corso', null, null, 0, null), 500, '2026-03-10');
        $before = app(DoubleEntry::class)->journal(2026);
        app(OrgFiscalRules::class)->set(ContabilitaFiscalRules::FUND_COST, 'proventi', '2027-01-01');
        app(OrgFiscalRules::class)->set(ContabilitaFiscalRules::FUND_RELEASE, 'ricavi', '2027-01-01');
        expect($before)->not->toBe([])->and(app(DoubleEntry::class)->journal(2026))->toBe($before);
    });
});
