<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\TransactionAttachments;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\FundWatchRules;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Contabilita\Watch\Discrepancies;
use App\Modules\Contabilita\Watch\ExpenseFundService;
use App\Modules\Contabilita\Watch\FundReconciliation;
use App\Modules\Contabilita\Watch\FundWatchYearClose;
use App\Modules\Contabilita\Watch\WatchSettings;
use App\Modules\Contabilita\Watch\YearEndCheck;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Spese attribuite ai fondi e quadratura per persona (passi E9b-E9c), come le prove del plugin (smoke.php, «Spese attribuite
// ai fondi»). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    config(['saas.funds.enabled' => true, 'saas.fund_watch.enabled' => true, 'saas.ledger_attachments.enabled' => true, 'saas.volunteer_refunds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Omega');
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

function fwPerson(string $first, string $last, string $type = 'volunteer'): string
{
    return Person::create(['first_name' => $first, 'last_name' => $last, 'type' => $type, 'email' => mb_strtolower($first.'.'.$last).'@example.com'])->id;
}

function fwExpense(int $cents, ?string $person, string $description = 'Spesa attribuzioni'): string
{
    $ledger = app(Ledger::class);

    return $ledger->recordExpense(new Expense(now()->toDateString(), Account::query()->sole()->id, (string) $ledger->categoryFor(CategoryKind::GeneralCost), $cents, null, $description, $person));
}

/** Allega uno scontrino (ogni volta un file diverso: i doppioni si rifiutano). */
function fwDoc(string $tx): void
{
    app(TransactionAttachments::class)->add($tx, [UploadedFile::fake()->createWithContent('ricevuta.pdf', '%PDF-1.4 ricevuta '.Str::random(12))]);
}

/** @return array<string, int> fondo => centesimi */
function fwAlloc(string $tx): array
{
    return array_map('intval', array_column(app(ExpenseFundService::class)->allocations($tx), 'cents', 'fund_id'));
}

/** @return list<string> */
function fwUncovered(): array
{
    return array_column(app(ExpenseFundService::class)->uncoveredExpenses(), 'id');
}

/** @return array<string, int> fondo => campo */
function fwCoverage(string $field): array
{
    return array_column(app(ExpenseFundService::class)->coverage(), $field, 'id');
}

it('regole pure: divisione, ordine dei fondi, quadratura con tolleranza, finestra di fine anno', function (): void {
    expect(FundWatchRules::split(1500, ['a' => 1000, 'b' => 1000]))->toBe(['a' => 1000, 'b' => 500])
        ->and(FundWatchRules::split(300, ['a' => 0, 'b' => 100]))->toBe(['b' => 100]);
    $order = FundWatchRules::orderFunds([
        ['id' => 'b', 'activity_id' => null, 'created_at' => '2026-01-01'],
        ['id' => 'c', 'activity_id' => 'yoga', 'created_at' => '2026-02-01'],
        ['id' => 'a', 'activity_id' => null, 'created_at' => '2025-12-01'],
    ], 'yoga');
    expect(array_column($order, 'id'))->toBe(['c', 'a', 'b']);
    $rows = FundWatchRules::reconcile(['p1' => 5000, 'p2' => 1000, 'p3' => 1000], ['p2' => 1000, 'p3' => 1050, 'p4' => 300], 100);
    expect(array_column($rows, 'status', 'person_id'))->toBe(['p1' => 'uncovered', 'p4' => 'unpaid', 'p3' => 'ok', 'p2' => 'ok'])
        ->and(FundWatchRules::statusLabel('uncovered'))->toBe('rimborsato senza documenti: da regolarizzare')
        ->and(FundWatchRules::statusLabel('unpaid'))->toBe('documentato e non rimborsato: da rimborsare')
        ->and(array_column(FundWatchRules::gaps($rows, true), 'person_id'))->toBe(['p1']);
    expect(FundWatchRules::yearEndWindow('2026-11-05', '2026-01-01', '2026-12-31', 1, 3))->toBe(['start' => '2026-11-01', 'end' => '2026-12-31', 'notice_start' => '2026-08-01', 'phase' => 'fixed'])
        ->and(FundWatchRules::yearEndWindow('2026-09-01', '2026-01-01', '2026-12-31', 1, 3)['phase'])->toBe('notice')
        ->and(FundWatchRules::yearEndWindow('2026-07-31', '2026-01-01', '2026-12-31', 1, 3)['phase'])->toBe('')
        ->and(FundWatchRules::yearEndWindow('2026-09-01', '2026-01-01', '2026-12-31', 1, 0)['phase'])->toBe('');
});

it('attribuisce da sola le spese documentate, divide tra i fondi, porta il resto in credito e si annulla senza riattribuirsi', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $s = app(ExpenseFundService::class);
        $vol = fwPerson('Gina', 'Fondi');
        $f1 = $funds->create('Corso Attribuzioni A', null, $vol, 1000, '2026-03-10');
        $f2 = $funds->create('Corso Attribuzioni B', null, $vol, 1000, '2026-03-10');
        $funds->settle($f1, Account::query()->sole()->id, null, '2026-03-10', true, null); // il primo fondo è già liquidato
        $payout = (string) DB::table('app.fund_entries')->where('fund_id', $f1)->where('kind', 'payout')->value('tx_id');
        fwDoc($payout);
        expect(fwAlloc($payout))->toBe([])->and($s->isPayout($payout))->toBeTrue();
        expect(fwCoverage('accrued')[$f1])->toBe(1000)->and(fwCoverage('missing')[$f1])->toBe(1000)->and(fwCoverage('missing')[$f2])->toBe(1000);

        $e1 = fwExpense(1500, $vol);
        expect(fwAlloc($e1))->toBe([]); // senza documenti non si attribuisce
        fwDoc($e1);
        expect(fwAlloc($e1))->toBe([$f1 => 1000, $f2 => 500]); // il più vecchio (già liquidato) per primo

        $e2 = fwExpense(800, $vol);
        fwDoc($e2);
        expect(fwAlloc($e2))->toBe([$f2 => 800]) // quanto manca al fondo, il resto al fondo aperto del volontario (credito)
            ->and(array_column($s->credits(), 'credit', 'person_id')[$vol] ?? 0)->toBe(300);
        $e3 = fwExpense(200, $vol);
        fwDoc($e3);
        expect(fwAlloc($e3))->toBe([$f2 => 200])->and(array_column($s->credits(), 'credit', 'person_id')[$vol] ?? 0)->toBe(500);
        expect(array_intersect(fwUncovered(), [$e1, $e2, $e3, $payout]))->toBe([]);

        // Annullamento: la spesa non si riattribuisce da sola e torna tra le spese da rimborsare.
        expect($s->undo($e1))->toBe(2)->and(fwAlloc($e1))->toBe([]);
        fwDoc($e1);
        expect(fwAlloc($e1))->toBe([])->and(fwUncovered())->toContain($e1);
        $und = array_column($s->undocumentedFunds(), 'missing', 'id');
        expect($und[$f1] ?? 0)->toBe(1000)->and($und)->not->toHaveKey($f2)->and(array_column($s->credits(), 'person_id'))->not->toContain($vol);

        // Senza beneficiario: tra i fondi con documentazione scoperta. Spesa annullata: torna da documentare.
        $free = fwExpense(100, null, 'Materiale corso');
        fwDoc($free);
        expect(fwAlloc($free))->toBe([$f1 => 100])->and(fwCoverage('documented')[$f1])->toBe(100);
        app(Ledger::class)->void($free, 'prova');
        expect(fwCoverage('documented')[$f1])->toBe(0);

        // A mano, anche a un fondo già liquidato; poi il fondo è coperto.
        expect($s->attach($e1, $f1))->toBe(1000)
            ->and(fn () => $s->attach($e1, $f1))->toThrow(LedgerError::class, 'Il fondo «Corso Attribuzioni A» è già coperto dai documenti.');

        // Scelta nel modulo: «Nessun fondo» non si attribuisce e non compare; un fondo a mano vale anche senza documenti.
        $none = fwExpense(100, $vol);
        $s->onRecorded($none, 'none');
        fwDoc($none);
        expect(fwAlloc($none))->toBe([])->and(fwUncovered())->not->toContain($none);
        $fm = $funds->create('Fondo manuale prova', null, $vol, 1000, '2026-03-10');
        $man = fwExpense(400, $vol);
        $s->onRecorded($man, $fm);
        expect(fwAlloc($man))->toBe([$fm => 400])
            ->and($s->uncoveredCsv())->toContain('Non attribuito')->and($s->undocumentedCsv())->toContain('Da documentare');

        // Impostazione spenta: niente attribuzione automatica.
        app(WatchSettings::class)->save(['watch_auto_attribute' => 0]);
        $off = fwExpense(50, $vol);
        fwDoc($off);
        expect(fwAlloc($off))->toBe([]);
    });
});

it('il volontario resta sui suoi fondi: il resto va a un fondo nuovo «spese anticipate»; chi non è volontario va ai fondi scoperti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $fra = fwPerson('Francesco', 'Scoperto');
        $luca = fwPerson('Luca', 'Consigliere', 'ordinary');
        $other = fwPerson('Anna', 'Altra');
        $ff = $funds->create('Corso Francesco', null, $fra, 500, '2026-03-10');
        $funds->settle($ff, Account::query()->sole()->id, null, '2026-03-10', true, null);
        $fo = $funds->create('Corso Anna', null, $other, 2000, '2026-03-10');

        $e = fwExpense(800, $fra);
        fwDoc($e);
        $new = (string) DB::table('app.funds')->where('name', 'Rimborso Francesco Scoperto — spese anticipate')->value('id');
        expect($new)->not->toBe('')->and(fwAlloc($e))->toBe([$ff => 500, $new => 300])
            ->and(DB::table('app.funds')->where('id', $new)->value('person_id'))->toBe($fra);

        $c = fwExpense(300, $luca);
        fwDoc($c);
        expect(fwAlloc($c))->toBe([$fo => 300]); // non volontario e senza fondi suoi: ai fondi scoperti

        // Il pagamento di un rimborso con il file è una spesa documentata: va ai fondi del volontario.
        $refunds = app(VolunteerRefundService::class);
        $r = $refunds->request($other, RefundRules::DOCUMENTED, '2026-03-05', 'Cancelleria', '4,00', null, UploadedFile::fake()->createWithContent('scontrino.pdf', '%PDF-1.4 cancelleria'));
        $refunds->approve($r['id'], 'segreteria@example.com');
        $tx = $refunds->pay($r['id'], Account::query()->sole()->id, '2026-03-10', 'segreteria@example.com');
        expect(app(ExpenseFundService::class)->documented($tx))->toBeTrue()->and(fwAlloc($tx))->toBe([$fo => 400]);
    });
});

it('quadratura per persona: rimborsato contro documentato con la tolleranza, CSV e PDF', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $funds = app(FundService::class);
        $cash = Account::query()->sole()->id;
        $a = fwPerson('Aldo', 'Scoperto');
        $b = fwPerson('Bea', 'Pari');
        $fa = $funds->create('Corso Aldo', null, $a, 5000, '2026-03-10');
        $funds->settle($fa, $cash, null, '2026-03-10', true, null);
        $fb = $funds->create('Corso Bea', null, $b, 1000, '2026-03-10');
        $eb = fwExpense(1050, $b);
        fwDoc($eb);
        expect(fwAlloc($eb))->toBe([$fb => 1050]); // 1000 del fondo + 50 di credito sullo stesso fondo aperto
        $funds->settle($fb, $cash, null, '2026-03-10', true, null);

        $rec = app(FundReconciliation::class);
        $year = app(FiscalYearService::class)->yearFor('2026-03-10');
        $rows = array_column($rec->rows($year), null, 'person_id');
        expect($rows[$a]['reimbursed'])->toBe(5000)->and($rows[$a]['documented'])->toBe(0)->and($rows[$a]['status'])->toBe('uncovered')
            ->and($rows[$b]['reimbursed'])->toBe(1000)->and($rows[$b]['documented'])->toBe(1050)->and($rows[$b]['status'])->toBe('ok');
        app(WatchSettings::class)->save(['watch_recon_tolerance_cents' => 0]);
        expect(array_column($rec->rows($year), 'status', 'person_id')[$b])->toBe('unpaid')
            ->and($rec->csv($year))->toContain('rimborsato senza documenti: da regolarizzare')->toContain('Aldo Scoperto')
            ->and(substr($rec->pdf($year, 'Circolo Omega'), 0, 5))->toBe('%PDF-');
    });
});

it('chiusura dell\'anno: blocca, chiede conferma, avvisa o non controlla; le discrepanze approvate valgono solo per quell\'importo', function (): void {
    $year = $this->orgContext()->run($this->org->id, function (): int {
        $funds = app(FundService::class);
        $a = fwPerson('Aldo', 'Scoperto');
        $fa = $funds->create('Corso Aldo', null, $a, 5000, '2026-03-10');
        $funds->settle($fa, Account::query()->sole()->id, null, '2026-03-10', true, null);

        return app(FiscalYearService::class)->yearFor('2026-03-10');
    });
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));

    $this->orgContext()->run($this->org->id, function () use ($year): void {
        $years = app(FiscalYearService::class);
        $close = app(FundWatchYearClose::class);
        $settings = app(WatchSettings::class);
        expect($settings->get('watch_close_mode'))->toBe(3)
            ->and($close->blockers($year)[0] ?? '')->toContain('Aldo Scoperto: rimborsati 50,00 €, documentati 0,00 € (scoperto 50,00 €)')
            ->and(fn () => DB::transaction(fn () => $years->close($year)))->toThrow(LedgerError::class, 'Chi ha avuto rimborsi non ha le spese documentate a copertura');

        $settings->save(['watch_close_mode' => 2]);
        expect($close->blockers($year))->toBe([])->and($close->confirmations($year))->toHaveCount(1)
            ->and(fn () => DB::transaction(fn () => $years->close($year)))->toThrow(LedgerError::class, 'si chiude solo con la tua conferma');
        $years->close($year, true);
        $years->reopen($year, 'Prova');

        $settings->save(['watch_close_mode' => 1]);
        expect($close->notes($year, '', ''))->toHaveCount(1)->and($close->confirmations($year))->toBe([]);
        $years->close($year);
        $years->reopen($year, 'Prova');

        $settings->save(['watch_close_mode' => 0]);
        expect($close->notes($year, '', ''))->toBe([])->and($close->blockers($year))->toBe([]);
        $years->close($year);
        $years->reopen($year, 'Prova');

        // Con «blocca», l'approvazione toglie il blocco solo per quell'importo.
        $settings->save(['watch_close_mode' => 3]);
        $d = app(Discrepancies::class);
        $item = collect($d->all($year))->firstWhere('kind', 'recon_uncovered');
        expect($item['cents'] ?? null)->toBe(5000)
            ->and(fn () => $d->approve('recon_uncovered', (string) $item['ref'], 4000, 'Nota', $year))->toThrow(LedgerError::class, 'La discrepanza è cambiata');
        $d->approve('recon_uncovered', (string) $item['ref'], 5000, 'Documenti in arrivo', $year);
        expect($close->blockers($year))->toBe([])
            ->and(collect($d->all($year))->firstWhere('kind', 'recon_uncovered')['approved'] ?? null)->toBeTrue();
        // Arriva un documento per una parte: lo scoperto cambia e l'approvazione non vale più.
        $ledger = app(Ledger::class);
        $doc = $ledger->recordExpense(new Expense('2026-12-31', Account::query()->sole()->id, (string) $ledger->categoryFor(CategoryKind::GeneralCost), 1000, null, 'Scontrino Aldo',
            (string) DB::table('app.funds')->where('name', 'Corso Aldo')->value('person_id')));
        app(ExpenseFundService::class)->attach($doc, (string) DB::table('app.funds')->where('name', 'Corso Aldo')->value('id'));
        expect($close->blockers($year)[0] ?? '')->toContain('scoperto 40,00 €');
    });
});

it('pagina, azioni, esportazioni e modulo della spesa; conferma della chiusura dal rendiconto', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    [$vol, $fund, $tx] = $this->orgContext()->run($this->org->id, function (): array {
        $vol = fwPerson('Gina', 'Fondi');
        $fund = app(FundService::class)->create('Corso Gina', null, $vol, 1000, '2026-03-10');
        $tx = fwExpense(600, $vol);
        fwDoc($tx);

        return [$vol, $fund, $tx];
    });

    $this->actingAs($op)->get('/gestionale/fondi/spese')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/SpeseFondi')
        ->where('recent.0.tx_id', $tx)->has('settings', 9)->where('values.watch_close_mode', 3)->etc());
    $this->actingAs($op)->post("/gestionale/fondi/spese/{$tx}/annulla")->assertSessionHasNoErrors();
    $this->actingAs($op)->post('/gestionale/fondi/spese/attribuisci', ['tx_id' => $tx, 'fund_id' => $fund])->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Spesa attribuita al fondo per 6,00 €.');
    expect($this->actingAs($op)->get('/gestionale/fondi/spese/esporta/fondi')->assertOk()->getContent())->toContain('Corso Gina')
        ->and($this->actingAs($op)->get('/gestionale/fondi/spese/esporta/quadratura-pdf')->assertOk()->headers->get('Content-Type'))->toBe('application/pdf');
    $values = array_map(static fn (array $d): int => $d['default'], WatchSettings::DEFS);
    $this->actingAs($op)->post('/gestionale/fondi/spese/impostazioni', ['watch_close_mode' => 2, 'watch_lookback_months' => 500] + $values)->assertSessionHasErrors('watch_lookback_months');
    $this->actingAs($op)->post('/gestionale/fondi/spese/impostazioni', ['watch_close_mode' => 2] + $values)->assertSessionHasNoErrors();

    // Modulo della spesa: «Nessun fondo» con un documento non si attribuisce; un fondo scelto a mano sì.
    [$cash, $cat] = $this->orgContext()->run($this->org->id, fn (): array => [Account::query()->sole()->id, (string) app(Ledger::class)->categoryFor(CategoryKind::GeneralCost)]);
    $base = ['date' => '2026-03-10', 'account_id' => $cash, 'category_id' => $cat, 'amount' => '3,00', 'fund_auto' => false, 'person_id' => $vol];
    $this->actingAs($op)->post('/gestionale/prima-nota/spese', $base + ['fund_choice' => 'none', 'description' => 'Nessun fondo',
        'files' => [UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 nessun fondo')]])->assertSessionHasNoErrors();
    $this->actingAs($op)->post('/gestionale/prima-nota/spese', $base + ['fund_choice' => $fund, 'description' => 'Fondo a mano'])->assertSessionHasNoErrors()
        ->assertSessionHas('status', fn (string $s): bool => str_contains($s, 'Attribuita al fondo: Corso Gina (3,00 €)'));
    $this->orgContext()->run($this->org->id, function () use ($vol): void {
        $none = (string) DB::table('app.transactions')->where('description', 'Nessun fondo')->value('id');
        $manual = (string) DB::table('app.transactions')->where('description', 'Fondo a mano')->value('id');
        expect(fwAlloc($none))->toBe([])->and(DB::table('app.expense_funds')->where('tx_id', $none)->whereNull('fund_id')->count())->toBe(1)
            ->and(array_values(fwAlloc($manual)))->toBe([300])
            ->and(DB::table('app.transactions')->where('id', $manual)->value('person_id'))->toBe($vol);
        // Rimborso pagato senza documenti per la chiusura: modalità 2.
        $f = app(FundService::class)->create('Corso Gina due', null, $vol, 2000, '2026-03-10');
        foreach ([$f, (string) DB::table('app.funds')->where('name', 'Corso Gina')->value('id')] as $id) {
            app(FundService::class)->settle($id, Account::query()->sole()->id, null, '2026-03-10', true, null);
        }
    });
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $year = $this->orgContext()->run($this->org->id, fn (): int => app(FiscalYearService::class)->yearFor('2026-03-10'));
    // Undici mesi dopo la sessione di prima è scaduta: se ne apre una nuova.
    $this->flushSession();
    $this->app['auth']->forgetGuards();
    $this->actingAs($op)->get("/gestionale/rendiconto/{$year}")->assertOk()->assertInertia(fn (Assert $page) => $page->has('closeConfirms', 1)
        ->where('closeConfirms.0.label', 'Chiudo anche se qualcuno ha rimborsi non documentati.')->etc());
    $this->actingAs($op)->post("/gestionale/esercizi/{$year}/chiudi")->assertSessionHasErrors('ledger');
    $this->actingAs($op)->post("/gestionale/esercizi/{$year}/chiudi", ['confirm_gaps' => true])->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->org->id, fn () => DB::table('app.fiscal_years')->where('year', $year)->value('status')))->toBe('closed');
});

it('avvisi in Bacheca e promemoria email di fine anno, spento di partenza', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $a = fwPerson('Aldo', 'Scoperto');
        $fa = app(FundService::class)->create('Corso Aldo', null, $a, 5000, '2026-03-10');
        app(FundService::class)->settle($fa, Account::query()->sole()->id, null, '2026-03-10', true, null);
        app(OrgSettings::class)->set('ente.email', 'segreteria@omega.example');
    });
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->actingAs($op)->get('/gestionale')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps('cruscotto', fn (Assert $reload) => $reload
            ->where('todo', fn ($todo) => collect($todo)->pluck('title')->contains('Rimborsi e spese non coincidono per 1 persona (1 con rimborsi senza documenti)'))));

    $this->orgContext()->run($this->org->id, function (): void {
        $check = app(YearEndCheck::class);
        $end = (string) DB::table('app.fiscal_years')->where('starts_on', '<=', '2026-03-10')->where('ends_on', '>=', '2026-03-10')->value('ends_on');
        $fixed = (new DateTimeImmutable(substr($end, 0, 7).'-01'))->modify('-1 month')->format('Y-m-d');
        expect($check->notice($fixed)['phase'] ?? null)->toBe('fixed')
            ->and($check->mailJob($fixed))->toBe(0); // spento di partenza
        app(WatchSettings::class)->save(['watch_yearend_email' => 1]);
        expect($check->mailJob($fixed))->toBe(1)->and($check->mailJob($fixed))->toBe(0); // una sola volta per fase
    });
});

it('con l\'interruttore spento non fa nulla: niente attribuzioni, pagine, blocchi né avvisi', function (): void {
    config(['saas.fund_watch.enabled' => false]);
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $year = $this->orgContext()->run($this->org->id, function (): int {
        $vol = fwPerson('Gina', 'Fondi');
        $f = app(FundService::class)->create('Corso Gina', null, $vol, 1000, '2026-03-10');
        $tx = fwExpense(600, $vol);
        fwDoc($tx);
        app(ExpenseFundService::class)->onRecorded($tx, $f);
        expect(DB::table('app.expense_funds')->count())->toBe(0)->and(app(FundReconciliation::class)->mode())->toBe(0);
        app(FundService::class)->settle($f, Account::query()->sole()->id, null, '2026-03-10', true, null);

        return app(FiscalYearService::class)->yearFor('2026-03-10');
    });
    $this->actingAs($op)->get('/gestionale/fondi/spese')->assertNotFound();
    $this->actingAs($op)->post('/gestionale/fondi/spese/attribuisci', ['tx_id' => (string) Str::uuid(), 'fund_id' => (string) Str::uuid()])->assertNotFound();
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $this->orgContext()->run($this->org->id, fn () => app(FiscalYearService::class)->close($year));
    expect($this->orgContext()->run($this->org->id, fn () => DB::table('app.fiscal_years')->where('year', $year)->value('status')))->toBe('closed');
});

it('la spesa documentata senza beneficiario compare tra le spese senza attribuzione, finché non si sceglie «Nessun fondo»', function (): void {
    $tx = $this->orgContext()->run($this->org->id, function (): string {
        $tx = fwExpense(3000, null, 'Bolletta luce');
        fwDoc($tx);

        return $tx;
    });
    $this->orgContext()->run($this->org->id, function () use ($tx): void {
        $list = app(ExpenseFundService::class)->unassignedExpenses();
        expect(array_column($list, 'id'))->toBe([$tx])->and($list[0]['reason'])->toStartWith('Senza beneficiario')
            ->and(fwUncovered())->not->toContain($tx);
    });

    $owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $this->actingAs($owner)->post('/gestionale/fondi/spese/attribuisci', ['tx_id' => $tx, 'fund_id' => 'none'])->assertSessionHas('status', 'Spesa segnata: nessun fondo.');
    $this->orgContext()->run($this->org->id, fn () => expect(app(ExpenseFundService::class)->unassignedExpenses())->toBe([]));
});
