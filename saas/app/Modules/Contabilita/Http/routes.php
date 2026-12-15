<?php

declare(strict_types=1);

use App\Modules\Contabilita\Http\Controllers\AccountsController;
use App\Modules\Contabilita\Http\Controllers\AnnualStatementController;
use App\Modules\Contabilita\Http\Controllers\BudgetController;
use App\Modules\Contabilita\Http\Controllers\CashDuesController;
use App\Modules\Contabilita\Http\Controllers\DoubleEntryController;
use App\Modules\Contabilita\Http\Controllers\FiscalSettingsController;
use App\Modules\Contabilita\Http\Controllers\FivePerMilleController;
use App\Modules\Contabilita\Http\Controllers\FundsController;
use App\Modules\Contabilita\Http\Controllers\FundWatchController;
use App\Modules\Contabilita\Http\Controllers\L398Controller;
use App\Modules\Contabilita\Http\Controllers\LedgerAttachmentsController;
use App\Modules\Contabilita\Http\Controllers\LedgerController;
use App\Modules\Contabilita\Http\Controllers\LedgerTransferController;
use App\Modules\Contabilita\Http\Controllers\MissionReportController;
use App\Modules\Contabilita\Http\Controllers\ProvisionalController;
use App\Modules\Contabilita\Http\Controllers\ReceiptCheckController;
use App\Modules\Contabilita\Http\Controllers\ReceiptsController;
use App\Modules\Contabilita\Http\Controllers\TransparencyController;
use App\Modules\Contabilita\Http\Controllers\VatRegistersController;
use App\Modules\Contabilita\Http\Controllers\VolunteerRefundsController;
use App\Modules\Contabilita\Http\Controllers\YearsController;
use Illuminate\Support\Facades\Route;

// Bilancio preventivo e report di gestione (add-on Tesoreria): senza interruttore acceso o senza il pacchetto, 404.
// Tutto ciò che mostra entrate, uscite e saldi dell'associazione chiede «Vedere fondi e conti», come nel plugin (EmployeeRules):
// chi registra incassi e spese senza quel permesso trova in prima nota solo i moduli.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:budget', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:accounting.view')->group(function (): void {
        Route::get('/preventivo', [BudgetController::class, 'index'])->name('budgets');
        Route::get('/preventivo/{budget}', [BudgetController::class, 'index'])->whereUuid('budget')->name('budgets.show');
        Route::get('/preventivo/{budget}/esporta', [BudgetController::class, 'export'])->whereUuid('budget')->middleware(['exports.allowed', 'throttle:10,1'])->name('budgets.export');
        Route::get('/report-di-gestione/{year?}', [BudgetController::class, 'report'])->whereNumber('year')->middleware('db.long')->name('management.report');
    });
    Route::middleware('can:accounting.edit')->group(function (): void {
        Route::post('/preventivo', [BudgetController::class, 'store'])->name('budgets.store');
        Route::put('/preventivo/{budget}', [BudgetController::class, 'update'])->whereUuid('budget')->name('budgets.update');
        Route::put('/preventivo/{budget}/voci', [BudgetController::class, 'lines'])->whereUuid('budget')->name('budgets.lines');
        Route::post('/preventivo/{budget}/copia', [BudgetController::class, 'copy'])->whereUuid('budget')->name('budgets.copy');
        Route::post('/preventivo/{budget}/approva', [BudgetController::class, 'approve'])->whereUuid('budget')->name('budgets.approve');
        Route::post('/preventivo/{budget}/riapri', [BudgetController::class, 'reopen'])->whereUuid('budget')->name('budgets.reopen');
        Route::delete('/preventivo/{budget}', [BudgetController::class, 'destroy'])->whereUuid('budget')->name('budgets.destroy');
    });
});

Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:provisional_statement', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:accounting.view')->group(function (): void {
        Route::get('/rendiconto-provvisorio', [ProvisionalController::class, 'index'])->middleware('db.long')->name('provisional');
        Route::get('/rendiconto-provvisorio/esporta/{year?}', [ProvisionalController::class, 'export'])->whereNumber('year')->middleware(['exports.allowed', 'throttle:10,1'])->name('provisional.export');
    });
    Route::put('/rendiconto-provvisorio/impostazioni', [ProvisionalController::class, 'settings'])->middleware('can:org.settings')->name('provisional.settings');
});

// Cassa e competenza (add-on Fiscale, 4/12/2026): la scelta della gestione per cassa pura.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:accounting_views'])->prefix('gestionale')->group(function (): void {
    Route::put('/rendiconto/gestione', [YearsController::class, 'cashBasis'])->middleware('can:org.settings')->name('statement.basis');
});

// Registri e liquidazione IVA (add-on Fiscale): solo lettura dalla prima nota, liquidazioni chiuse e versamenti.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:vat_registers', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:accounting.view')->group(function (): void {
        Route::get('/registri-iva', [VatRegistersController::class, 'index'])->middleware('db.long')->name('vat');
        Route::get('/registri-iva/{year}/esporta/{what}', [VatRegistersController::class, 'export'])->whereNumber('year')
            ->whereIn('what', ['liquidazioni', 'vendite', 'corrispettivi', 'acquisti', 'reverse-charge'])->middleware(['exports.allowed', 'throttle:10,1', 'db.long'])->name('vat.export');
    });
    Route::middleware('can:accounting.edit')->group(function (): void {
        Route::put('/registri-iva/{year}', [VatRegistersController::class, 'year'])->whereNumber('year')->name('vat.year');
        Route::put('/registri-iva/{year}/pro-rata', [VatRegistersController::class, 'prorata'])->whereNumber('year')->name('vat.prorata');
        Route::post('/registri-iva/{year}/{period}/chiudi', [VatRegistersController::class, 'close'])->whereNumber('year')->where('period', '[0-9]{4}-([0-9]{2}|T[1-4])')->name('vat.close');
        Route::post('/registri-iva/{year}/{period}/riapri', [VatRegistersController::class, 'reopen'])->whereNumber('year')->where('period', '[0-9]{4}-([0-9]{2}|T[1-4])')->name('vat.reopen');
    });
});

// Regime L.398 (add-on Fiscale): prospetto dei proventi dalla prima nota, tipi di provento, scadenze dei versamenti.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:l398', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:accounting.view')->group(function (): void {
        Route::get('/legge-398', [L398Controller::class, 'index'])->middleware('db.long')->name('l398');
        Route::get('/legge-398/{year}/esporta', [L398Controller::class, 'export'])->whereNumber('year')->middleware(['exports.allowed', 'throttle:10,1', 'db.long'])->name('l398.export');
    });
    Route::put('/legge-398/opzione', [L398Controller::class, 'option'])->middleware('can:org.settings')->name('l398.option');
    Route::middleware('can:accounting.edit')->group(function (): void {
        Route::put('/legge-398/voci', [L398Controller::class, 'categories'])->name('l398.categories');
        Route::put('/legge-398/{year}/avviso', [L398Controller::class, 'dismiss'])->whereNumber('year')->name('l398.dismiss');
        Route::put('/legge-398/{year}/{quarter}/versamento', [L398Controller::class, 'paid'])->whereNumber('year')->where('quarter', '[1-4]')->name('l398.paid');
    });
});

// Trasparenza dei contributi pubblici, L. 124/2017 (add-on Fiscale): voci dei contributi, totale dell'anno, pubblicazione.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:transparency', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:accounting.view')->group(function (): void {
        Route::get('/trasparenza', [TransparencyController::class, 'index'])->name('transparency');
        Route::get('/trasparenza/{year}/esporta', [TransparencyController::class, 'export'])->whereNumber('year')->middleware(['exports.allowed', 'throttle:10,1'])->name('transparency.export');
    });
    Route::middleware('can:accounting.edit')->group(function (): void {
        Route::put('/trasparenza/voci', [TransparencyController::class, 'categories'])->name('transparency.categories');
        Route::put('/trasparenza/{year}/pubblicazione', [TransparencyController::class, 'published'])->whereNumber('year')->name('transparency.published');
    });
});

Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:five_per_mille', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::get('/cinque-per-mille', [FivePerMilleController::class, 'index'])->middleware('can:accounting.view')->name('five-per-mille');
    Route::put('/cinque-per-mille/messaggio', [FivePerMilleController::class, 'text'])->middleware('can:org.settings')->name('five-per-mille.text');
    Route::put('/cinque-per-mille/promemoria', [FivePerMilleController::class, 'reminders'])->middleware('can:org.settings')->name('five-per-mille.reminders');
    Route::middleware('can:accounting.edit')->group(function (): void {
        Route::post('/cinque-per-mille', [FivePerMilleController::class, 'store'])->name('five-per-mille.store');
        Route::post('/cinque-per-mille/{contribution}/rendiconto', [FivePerMilleController::class, 'report'])->whereUuid('contribution')->name('five-per-mille.report');
        Route::post('/cinque-per-mille/{contribution}/{what}', [FivePerMilleController::class, 'mark'])->whereUuid('contribution')->whereIn('what', ['trasmesso', 'pubblicato'])->name('five-per-mille.mark');
        Route::delete('/cinque-per-mille/{contribution}', [FivePerMilleController::class, 'destroy'])->whereUuid('contribution')->name('five-per-mille.destroy');
    });
});

Route::middleware(['web', 'auth', 'two-factor', 'operator'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:accounting.view')->group(function (): void {
        Route::get('/prima-nota', [LedgerController::class, 'index'])->name('ledger');
        Route::get('/prima-nota/esporta', [LedgerTransferController::class, 'export'])->middleware(['can:accounting.funds', 'exports.allowed', 'throttle:10,1', 'db.long'])->name('ledger.export');
        // Allegati dei movimenti (E9a): per aprirli basta vedere la contabilità; ogni apertura va nel registro delle azioni.
        Route::get('/prima-nota/allegati/{attachment}', [LedgerAttachmentsController::class, 'download'])->whereUuid('attachment')->name('ledger.attachments.download');
        Route::get('/conti', [AccountsController::class, 'index'])->middleware('can:accounting.funds')->name('accounts');
        Route::get('/fondi', [FundsController::class, 'index'])->middleware('can:accounting.funds')->name('funds');
        // Spese ai fondi e quadratura per persona (E9b-E9c): spente con SAAS_FUND_WATCH.
        Route::get('/fondi/spese', [FundWatchController::class, 'index'])->middleware('can:accounting.funds')->name('funds.watch');
        Route::get('/fondi/spese/esporta/{what}', [FundWatchController::class, 'export'])->whereIn('what', ['spese', 'fondi', 'quadratura', 'quadratura-pdf'])
            ->middleware(['can:accounting.funds', 'exports.allowed', 'throttle:10,1'])->name('funds.watch.export');
        // Rimborsi ai volontari (E8a): vedere basta la contabilità; esportare chiede di vedere i rimborsi, deciderli e pagarli di emetterli.
        Route::get('/rimborsi', [VolunteerRefundsController::class, 'index'])->name('refunds');
        Route::get('/rimborsi/esporta', [VolunteerRefundsController::class, 'export'])->middleware(['can:accounting.refund.view', 'exports.allowed', 'throttle:10,1'])->name('refunds.export');
        Route::get('/rimborsi/{refund}', [VolunteerRefundsController::class, 'show'])->whereUuid('refund')->name('refunds.show');
        Route::get('/rimborsi/{refund}/file', [VolunteerRefundsController::class, 'file'])->whereUuid('refund')->name('refunds.file');
        Route::get('/ricevute/{receipt}.pdf', [ReceiptsController::class, 'pdf'])->whereUuid('receipt')->name('receipts.pdf');
        Route::get('/persone/{person}/attestazione/{year}.pdf', [AnnualStatementController::class, 'pdf'])->whereUuid('person')->whereNumber('year')->middleware('throttle:30,1')->name('receipts.annual');
        Route::get('/rendiconto/{year?}', [YearsController::class, 'statement'])->whereNumber('year')->middleware(['can:accounting.funds', 'db.long'])->name('statement');
    });

    Route::middleware('can:accounting.edit')->group(function (): void {
        // Come nel plugin (EmployeeRules): importare, spostare soldi, annullare e sostituire una ricevuta chiedono «Vedere fondi e conti».
        Route::middleware('can:accounting.funds')->group(function (): void {
            Route::get('/prima-nota/importa', [LedgerTransferController::class, 'form'])->name('ledger.import');
            Route::post('/prima-nota/importa', [LedgerTransferController::class, 'import'])->middleware('db.long')->name('ledger.import.run');
            Route::post('/prima-nota/importa/{import}/annulla', [LedgerTransferController::class, 'cancel'])->whereUuid('import')->name('ledger.import.cancel');
            Route::post('/prima-nota/importa/{import}/riprendi', [LedgerTransferController::class, 'resume'])->whereUuid('import')->name('ledger.import.resume');
            Route::post('/prima-nota/giroconti', [LedgerController::class, 'transfer'])->name('ledger.transfer');
            Route::post('/prima-nota/{transaction}/storno', [LedgerController::class, 'void'])->whereUuid('transaction')->name('ledger.void');
            Route::post('/conti', [AccountsController::class, 'store'])->name('accounts.store');
            Route::post('/conti/{account}/verifica', [AccountsController::class, 'count'])->whereUuid('account')->name('accounts.count');
            Route::post('/conti/{account}/commissione', [AccountsController::class, 'fee'])->whereUuid('account')->name('accounts.fee');
            Route::post('/conti/{account}/chiudi', [AccountsController::class, 'close'])->whereUuid('account')->name('accounts.close');
            Route::post('/conti/{account}/riapri', [AccountsController::class, 'reopen'])->whereUuid('account')->name('accounts.reopen');
        });
        // Cassa dal dovuto (dal plugin): voci dovute di una o più persone, un incasso e una ricevuta.
        Route::get('/prima-nota/cassa', [CashDuesController::class, 'show'])->middleware('can:accounting.income')->name('ledger.cash');
        Route::post('/prima-nota/cassa', [CashDuesController::class, 'collect'])->middleware('can:accounting.income')->name('ledger.cash.collect');
        Route::post('/prima-nota/incassi', [LedgerController::class, 'income'])->middleware('can:accounting.income')->name('ledger.income');
        Route::post('/prima-nota/spese', [LedgerController::class, 'expense'])->middleware('can:accounting.expense')->name('ledger.expense');
        Route::post('/ricevute/{receipt}/sostitutiva', [ReceiptsController::class, 'replace'])->whereUuid('receipt')->middleware(['can:accounting.income', 'can:accounting.funds'])->name('receipts.replace');
        Route::post('/ricevute/{receipt}/invia', [ReceiptsController::class, 'send'])->whereUuid('receipt')->middleware('throttle:20,1')->name('receipts.send');
        Route::post('/prima-nota/{transaction}/attivita', [LedgerController::class, 'activity'])->whereUuid('transaction')->name('ledger.activity');
        Route::post('/prima-nota/{transaction}/allegati', [LedgerAttachmentsController::class, 'store'])->whereUuid('transaction')->middleware('throttle:30,1')->name('ledger.attachments.store');
        Route::post('/prima-nota/allegati/{attachment}/togli', [LedgerAttachmentsController::class, 'remove'])->whereUuid('attachment')->name('ledger.attachments.remove');
        // Fondi per i rimborsi (E3): accantona, libera, nuovo fondo; liquidare chiede anche rimborsi e spese.
        Route::middleware('can:accounting.funds')->group(function (): void {
            Route::post('/fondi', [FundsController::class, 'store'])->name('funds.store');
            Route::post('/fondi/{fund}/accantona', [FundsController::class, 'deposit'])->whereUuid('fund')->name('funds.deposit');
            Route::post('/fondi/{fund}/libera', [FundsController::class, 'release'])->whereUuid('fund')->name('funds.release');
            Route::post('/fondi/{fund}/porta-a-zero', [FundsController::class, 'bringToZero'])->whereUuid('fund')->name('funds.zero');
            Route::post('/fondi/{fund}/converti', [FundsController::class, 'convertCoins'])->whereUuid('fund')->name('funds.coins.convert');
            Route::post('/fondi/{fund}/accredita', [FundsController::class, 'creditCoins'])->whereUuid('fund')->name('funds.coins.credit');
            // Moneta scaduta a fine anno sociale: «Riattiva», con il motivo (AssoCrediti, scadenza scelta dall'associazione).
            Route::post('/fondi/scaduti/{entry}/riattiva', [FundsController::class, 'revive'])->whereUuid('entry')->name('funds.coins.revive');
            Route::post('/fondi/{fund}/liquida', [FundsController::class, 'settle'])->whereUuid('fund')->middleware(['can:accounting.refund', 'can:accounting.expense'])->name('funds.settle');
            // Spese ai fondi (E9b-E9c): attribuzione a mano, annullamento, discrepanze approvate.
            Route::post('/fondi/spese/attribuisci', [FundWatchController::class, 'attach'])->name('funds.watch.attach');
            Route::post('/fondi/spese/{transaction}/annulla', [FundWatchController::class, 'undo'])->whereUuid('transaction')->name('funds.watch.undo');
            Route::post('/fondi/spese/approvazioni', [FundWatchController::class, 'approve'])->name('funds.watch.approve');
            Route::post('/fondi/spese/approvazioni/{approval}/togli', [FundWatchController::class, 'revoke'])->whereUuid('approval')->name('funds.watch.revoke');
        });
        Route::middleware('can:accounting.refund')->group(function (): void {
            Route::post('/rimborsi', [VolunteerRefundsController::class, 'store'])->name('refunds.store');
            Route::post('/rimborsi/impostazioni', [VolunteerRefundsController::class, 'settings'])->name('refunds.settings');
            Route::post('/rimborsi/{refund}/approva', [VolunteerRefundsController::class, 'approve'])->whereUuid('refund')->name('refunds.approve');
            Route::post('/rimborsi/{refund}/rifiuta', [VolunteerRefundsController::class, 'reject'])->whereUuid('refund')->name('refunds.reject');
            Route::post('/rimborsi/{refund}/annulla', [VolunteerRefundsController::class, 'cancel'])->whereUuid('refund')->name('refunds.cancel');
            Route::post('/rimborsi/{refund}/paga', [VolunteerRefundsController::class, 'pay'])->whereUuid('refund')->middleware('can:accounting.expense')->name('refunds.pay');
        });
    });

    Route::middleware('can:org.settings')->group(function (): void {
        Route::post('/fondi/impostazioni', [FundsController::class, 'selfSettle'])->name('funds.settings');
        Route::post('/fondi/spese/impostazioni', [FundWatchController::class, 'settings'])->name('funds.watch.settings');
        Route::get('/aspetto-fiscale', [FiscalSettingsController::class, 'show'])->name('fiscal.settings');
        Route::put('/aspetto-fiscale', [FiscalSettingsController::class, 'update'])->name('fiscal.settings.update');
        Route::put('/aspetto-fiscale/erogazioni-liberali', [FiscalSettingsController::class, 'donations'])->name('fiscal.settings.donations');
        Route::get('/verifica-ricevute', [ReceiptCheckController::class, 'show'])->middleware('db.long')->name('receipts.check');
        Route::post('/verifica-ricevute/fissa', [ReceiptCheckController::class, 'fix'])->middleware('db.long')->name('receipts.check.fix');
        Route::post('/verifica-ricevute/{receipt}/rifai', [ReceiptCheckController::class, 'rebuild'])->whereUuid('receipt')->middleware('db.long')->name('receipts.check.rebuild');
    });

    Route::middleware('can:accounting.close')->group(function (): void {
        Route::post('/esercizi/{year}/chiudi', [YearsController::class, 'close'])->whereNumber('year')->middleware('db.long')->name('years.close');
        Route::post('/esercizi/{year}/riapri', [YearsController::class, 'reopen'])->whereNumber('year')->name('years.reopen');
    });
});

// Partita doppia e competenza (add-on Contabilità avanzata): scritture ricavate dalla prima nota (F1), scritture di assestamento e libere (F2), cespiti (F3), apertura, chiusura e Mod. A e B (F4).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:double_entry', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:accounting.view')->group(function (): void {
        Route::get('/partita-doppia', [DoubleEntryController::class, 'index'])->middleware('db.long')->name('double-entry');
        Route::get('/partita-doppia/{year}/esporta/{what}', [DoubleEntryController::class, 'export'])->whereNumber('year')->whereIn('what', ['giornale', 'verifica', 'mastrino', 'stato-patrimoniale', 'rendiconto-gestionale'])
            ->middleware(['exports.allowed', 'throttle:10,1', 'db.long'])->name('double-entry.export');
    });
    Route::middleware('can:accounting.edit')->group(function (): void {
        Route::put('/partita-doppia/conti', [DoubleEntryController::class, 'categories'])->name('double-entry.categories');
        Route::put('/partita-doppia/apertura', [DoubleEntryController::class, 'saveStart'])->name('double-entry.start');
        Route::post('/partita-doppia/sottoconti', [DoubleEntryController::class, 'addSubaccount'])->name('double-entry.subaccounts.add');
        Route::delete('/partita-doppia/sottoconti/{code}', [DoubleEntryController::class, 'removeSubaccount'])->where('code', '[A-Z0-9.]{4,24}')->name('double-entry.subaccounts.remove');
        Route::post('/partita-doppia/{year}/scritture', [DoubleEntryController::class, 'addEntry'])->whereNumber('year')->name('double-entry.entries.add');
        Route::put('/partita-doppia/scritture/{entry}/annulla', [DoubleEntryController::class, 'voidEntry'])->whereUuid('entry')->name('double-entry.entries.void');
        Route::post('/partita-doppia/{year}/assestamento', [DoubleEntryController::class, 'adjust'])->whereNumber('year')->name('double-entry.adjust');
        Route::post('/partita-doppia/{year}/quote-da-incassare', [DoubleEntryController::class, 'dues'])->whereNumber('year')->name('double-entry.dues');
        Route::post('/partita-doppia/cespiti', [DoubleEntryController::class, 'addAsset'])->name('double-entry.assets.add');
        Route::put('/partita-doppia/cespiti/soglia', [DoubleEntryController::class, 'smallThreshold'])->name('double-entry.assets.threshold');
        Route::put('/partita-doppia/cespiti/{asset}/dismissione', [DoubleEntryController::class, 'disposeAsset'])->whereUuid('asset')->name('double-entry.assets.dispose');
        Route::delete('/partita-doppia/cespiti/{asset}', [DoubleEntryController::class, 'removeAsset'])->whereUuid('asset')->name('double-entry.assets.remove');
    });
});

// Relazione di missione (Mod. C, titolare 9/12/2026): modello da compilare per anno, con la Contabilità avanzata.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:mission_report', 'can:accounting.funds'])->prefix('gestionale')->group(function (): void {
    Route::get('/relazione-di-missione', [MissionReportController::class, 'index'])->middleware('can:accounting.view')->name('mission-report');
    Route::put('/relazione-di-missione/{year}', [MissionReportController::class, 'save'])->whereNumber('year')->middleware(['can:accounting.edit', 'throttle:30,1'])->name('mission-report.save');
});
