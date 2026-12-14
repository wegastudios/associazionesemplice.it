<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Receipt;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Contabilita\Receipts\ReceiptPdf;
use App\Modules\Core\Contracts\OrgRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Ricevuta sostitutiva (come il plugin): annullare una riga annulla quella sola e la ricevuta; per le righe rimaste si emette
 * una ricevuta nuova legata a quella annullata. Dati inventati.
 */

beforeEach(function (): void {
    $this->org = $this->createOrg('APS Prova');
    $this->orgContext()->enter($this->org->id);
    $this->ledger = app(Ledger::class);
    $this->cash = Account::query()->where('type', 'cash')->sole()->id;
    $this->cat = fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    $this->year = (int) now()->format('Y');
    $this->twoLines = fn (): array => $this->ledger->recordIncome(new Income(now()->toDateString(), $this->cash, [
        new IncomeLine(($this->cat)(CategoryKind::Membership), 3000, 'Quota'),
        new IncomeLine(($this->cat)(CategoryKind::ActivityFee), 2000, 'Corso'),
    ]));
});

it('annulla una riga sola: la ricevuta risulta annullata, l\'altra riga resta e riceve la sostitutiva', function (): void {
    $r = ($this->twoLines)();
    expect($this->ledger->replacementProblem($r['receipt_id']))->toContain('non è annullata')
        ->and($this->ledger->void($r['transactions'][1], 'Corso sbagliato'))->toBe(1);

    $old = Receipt::query()->findOrFail($r['receipt_id']);
    expect($old->void_reason)->toBe('Corso sbagliato')
        ->and(Transaction::query()->findOrFail($r['transactions'][0])->voided_at)->toBeNull()
        ->and($this->ledger->balances()[$this->cash])->toBe(3000)
        ->and($this->ledger->replacementProblem($r['receipt_id']))->toBe('');

    $label = $this->ledger->issueReplacementReceipt($r['receipt_id']);
    $new = Receipt::query()->where('replaces_id', $r['receipt_id'])->sole();
    expect($label)->toBe("2/{$this->year}")
        ->and($new->total_cents)->toBe(3000)
        ->and(Transaction::query()->findOrFail($r['transactions'][0])->receipt_id)->toBe($new->id)
        ->and(Transaction::query()->findOrFail($r['transactions'][1])->receipt_id)->toBe($old->id)
        ->and(Receipt::query()->findOrFail($r['receipt_id'])->voided_at)->not->toBeNull()
        ->and($this->ledger->replacementProblem($r['receipt_id']))->toContain('Esiste già la ricevuta sostitutiva n. 2/')
        ->and(fn () => $this->ledger->issueReplacementReceipt($r['receipt_id']))->toThrow(LedgerError::class, 'Esiste già')
        ->and(app(ReceiptPdf::class)->snapshot($new->id)['replaces'])->toMatchArray(['number' => "1/{$this->year}"])
        ->and(DB::table('audit.log')->where('action', 'ledger.receipt_replaced')->count())->toBe(1);

    // Annullando anche la riga rimasta si annulla la sostitutiva; il numero non torna libero.
    $this->ledger->void($r['transactions'][0], 'Rimborso');
    expect(Receipt::query()->findOrFail($new->id)->voided_at)->not->toBeNull()
        ->and($this->ledger->replacementProblem($new->id))->toContain('Non restano voci');
});

it('senza righe rimaste non c\'è sostitutiva; il database rifiuta ogni altro cambio di ricevuta', function (): void {
    $a = ($this->twoLines)();
    $b = ($this->twoLines)();
    $this->ledger->void($a['transactions'][0], 'x');
    $this->ledger->void($a['transactions'][1], 'x');
    expect($this->ledger->replacementProblem($a['receipt_id']))->toContain('Non restano voci')
        ->and(fn () => $this->ledger->issueReplacementReceipt($a['receipt_id']))->toThrow(LedgerError::class, 'Non restano voci');

    // Una riga valida non passa a una ricevuta qualsiasi, nemmeno con una query scritta a mano.
    expect(fn () => DB::transaction(fn () => DB::table('app.transactions')->where('id', $b['transactions'][0])->update(['receipt_id' => $a['receipt_id']])))
        ->toThrow(QueryException::class, 'cambia solo con la sostitutiva');
});

it('nell\'anno fiscale chiuso non si emette la sostitutiva', function (): void {
    $r = ($this->twoLines)();
    $this->ledger->void($r['transactions'][1], 'x');
    app(FiscalYearService::class)->close($this->year);

    expect($this->ledger->replacementProblem($r['receipt_id']))->toContain("anno fiscale {$this->year} è chiuso")
        ->and(fn () => $this->ledger->issueReplacementReceipt($r['receipt_id']))->toThrow(LedgerError::class, 'chiuso')
        ->and(Receipt::query()->count())->toBe(1);
});

it('dalla prima nota: offerta sulla riga rimasta, emessa da chi registra gli incassi', function (): void {
    $r = ($this->twoLines)();
    $this->ledger->void($r['transactions'][1], 'x');
    $this->orgContext()->leave();
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);

    $this->actingAs($op)->get('/gestionale/prima-nota')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('rows', fn ($rows): bool => collect($rows)->where('receipt_replaceable', true)->count() === 1));
    $this->actingAs($op)->post("/gestionale/ricevute/{$r['receipt_id']}/sostitutiva")->assertSessionHas('success', "Ricevuta sostitutiva n. 2/{$this->year} emessa.");
    $this->actingAs($op)->post("/gestionale/ricevute/{$r['receipt_id']}/sostitutiva")->assertSessionHasErrors('ledger');
});
