<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Advanced\DoubleEntryAddOnData;
use App\Modules\Contabilita\Advanced\ManualEntries;
use App\Modules\Contabilita\Advanced\StoredEntries;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\EntryTemplates;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

// Partita doppia, fase F2: scritture da modello e libere, storno a inizio anno, assestamento guidato. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-12-20 10:00:00'));
    config(['saas.double_entry.enabled' => true]);
    $this->org = $this->createOrg('Circolo Prova');
});

/** Quota di 100 € incassata a dicembre per gennaio dell'anno dopo; assicurazione di 30 € pagata a dicembre (la parte dell'anno dopo si rinvia a mano). */
function meLedger(): void
{
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $cat = static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    $ledger = app(Ledger::class);
    $ledger->recordIncome(new Income('2027-12-01', $cash, [new IncomeLine($cat(CategoryKind::Membership), 10000, 'Quota 2028', '2028-01')], receipt: false));
    $ledger->recordExpense(new Expense('2027-12-05', $cash, $cat(CategoryKind::GeneralCost), 3000, description: 'Assicurazione'));
}

/** @return array<string, array{0: int, 1: int}> */
function meTotals(array $trial): array
{
    $out = [];
    foreach ($trial['rows'] as $r) {
        $out[$r['code']] = [$r['debit'], $r['credit']];
    }

    return $out;
}

it('modelli: due righe con il conto fisso dalla parte giusta', function (): void {
    expect(EntryTemplates::lines('invoice_to_receive', 'RG.A.C2', 500))->toBe([['code' => 'RG.A.C2', 'debit' => 500, 'credit' => 0], ['code' => 'SP.DB.7', 'debit' => 0, 'credit' => 500]])
        ->and(EntryTemplates::lines('deferred_income', 'RG.A.R1', 500))->toBe([['code' => 'RG.A.R1', 'debit' => 500, 'credit' => 0], ['code' => 'SP.E', 'debit' => 0, 'credit' => 500]])
        ->and(EntryTemplates::lines('prepaid_expense', 'RG.E.C2', 500))->toBe([['code' => 'SP.D', 'debit' => 500, 'credit' => 0], ['code' => 'RG.E.C2', 'debit' => 0, 'credit' => 500]])
        ->and(EntryTemplates::lines('nessuno', 'RG.A.R1', 500))->toBe([]);
});

it('assestamento guidato e scritture: risconti, fattura da ricevere, controlli, storno l\'anno dopo, anno chiuso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        meLedger();
        $me = app(ManualEntries::class);
        $de = app(DoubleEntry::class);

        $p = $me->proposals(2027);
        expect(array_column($p, 'key'))->toBe(['deferred_income:RG.A.R1'])
            ->and(array_column($p, 'cents'))->toBe([10000])
            ->and($me->acceptProposals(2027, ['deferred_income:RG.A.R1', 'altro']))->toBe(1)
            ->and($me->acceptProposals(2027, ['deferred_income:RG.A.R1']))->toBe(0)
            ->and(array_column($me->proposals(2027), 'done'))->toBe([true]);
        $me->addFromTemplate(2027, '2027-12-31', 'Assicurazione: parte del 2028', 'prepaid_expense', 'RG.E.C2', 3000);

        $invoice = $me->addFromTemplate(2027, '2027-12-31', '', 'invoice_to_receive', 'RG.A.C2', 5000);
        $me->addFree(2027, '2027-12-31', 'Giroconto di prova', [
            ['code' => 'SP.C.II.12', 'debit' => 700, 'credit' => 0, 'detail' => ''], ['code' => 'SP.DB.12', 'debit' => 0, 'credit' => 700, 'detail' => 'prestito'],
        ], false);
        expect(fn () => $me->addFromTemplate(2027, '2027-12-31', '', 'invoice_to_receive', 'RG.A.R1', 5000))->toThrow(LedgerError::class, 'costo')
            ->and(fn () => $me->addFromTemplate(2027, '2028-01-02', '', 'invoice_to_receive', 'RG.A.C2', 5000))->toThrow(LedgerError::class, 'anno fiscale')
            ->and(fn () => $me->addFree(2027, '2027-12-31', 'Sbilanciata', [['code' => 'SP.D', 'debit' => 100, 'credit' => 0, 'detail' => ''], ['code' => 'SP.E', 'debit' => 0, 'credit' => 90, 'detail' => '']], false))
            ->toThrow(LedgerError::class, 'non coincidono');

        $trial = $de->trialBalance(2027);
        $t = meTotals($trial);
        expect($trial['balanced'])->toBeTrue()
            ->and($t['RG.A.R1'])->toBe([10000, 10000])
            ->and($t['RG.E.C2'])->toBe([3000, 3000])
            ->and($t['SP.E'])->toBe([0, 10000])
            ->and($t['SP.D'])->toBe([3000, 0])
            ->and($t['SP.DB.7'])->toBe([0, 5000])
            ->and($trial['result'])->toBe(-5000);

        app(FiscalYearService::class)->yearFor('2028-01-10');
        $me->void($invoice);
        $reversals = array_values(array_filter($de->journal(2028), static fn (array $e): bool => $e['source'] === StoredEntries::REVERSAL));
        expect(count($reversals))->toBe(2)->and(array_unique(array_column($reversals, 'date')))->toBe(['2028-01-01']);
        $t = meTotals($de->trialBalance(2028));
        expect($t['SP.E'])->toBe([10000, 10000])->and($t['RG.A.R1'])->toBe([0, 10000])->and($t['RG.E.C2'])->toBe([3000, 0]);

        app(FiscalYearService::class)->close(2027, true);
        expect(fn () => $me->addFromTemplate(2027, '2027-12-31', '', 'invoice_to_receive', 'RG.A.C2', 5000))->toThrow(LedgerError::class, 'chiuso')
            ->and(fn () => $me->void($me->list(2027)[0]['id']))->toThrow(LedgerError::class, 'chiuso');

        $data = app(DoubleEntryAddOnData::class);
        expect($data->count())->toBe(5)->and($data->purge())->toBe(5)->and($me->list(2027))->toBe([]);
    });
});

it('la pagina: proposte, scrittura da modello, scrittura libera sbagliata, assestamento, annullamento', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, static fn () => meLedger());

    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/PartitaDoppia')
        ->where('yearOpen', true)->where('yearEnd', '2027-12-31')->has('proposals', 1)->where('proposals.0.amount', '100,00 €')->has('templates', 7)->has('manual', 0));

    $this->actingAs($op)->post('/gestionale/partita-doppia/2027/scritture', ['template' => 'invoice_to_receive', 'date' => '2027-12-31', 'code' => 'RG.A.C2', 'amount' => '50,00'])
        ->assertSessionHas('success', 'Scrittura registrata.');
    $this->actingAs($op)->post('/gestionale/partita-doppia/2027/scritture', ['template' => 'free', 'date' => '2027-12-31', 'description' => 'Prova',
        'lines' => [['code' => 'SP.D', 'debit' => '1,00', 'credit' => ''], ['code' => 'SP.E', 'debit' => '', 'credit' => '2,00']]])->assertSessionHas('error', 'Dare e avere non coincidono.');
    $this->actingAs($op)->post('/gestionale/partita-doppia/2027/assestamento', ['keys' => ['deferred_income:RG.A.R1']])->assertSessionHas('success', 'Registrato un risconto.');

    $id = $this->orgContext()->run($this->org->id, static fn (): string => app(ManualEntries::class)->list(2027)[0]['id']);
    $this->actingAs($op)->put('/gestionale/partita-doppia/scritture/'.$id.'/annulla')->assertSessionHas('success', 'Scrittura annullata.');
    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027')->assertInertia(fn (Assert $page) => $page->has('manual', 2)->where('manual.0.voided', true)->where('proposals.0.done', true));
});
