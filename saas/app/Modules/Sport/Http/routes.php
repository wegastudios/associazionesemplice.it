<?php

declare(strict_types=1);

use App\Modules\Sport\Http\Controllers\AffiliationsController;
use App\Modules\Sport\Http\Controllers\DisciplinesController;
use App\Modules\Sport\Http\Controllers\InsuranceController;
use App\Modules\Sport\Http\Controllers\ReimbursementController;
use App\Modules\Sport\Http\Controllers\WorkController;
use Illuminate\Support\Facades\Route;

// Add-on «sport»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:sport'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:people.view')->group(static function (): void {
        Route::get('/sport/discipline', [DisciplinesController::class, 'index'])->name('sport.disciplines');
        Route::get('/sport/affiliazioni', [AffiliationsController::class, 'affiliations'])->name('sport.affiliations');
        Route::get('/sport/tessere', [AffiliationsController::class, 'cards'])->name('sport.cards');
        Route::get('/sport/assicurazioni', [InsuranceController::class, 'index'])->name('sport.insurance');
    });

    // Lettura di compensi e rimborsi: come nel plugin anche il Commercialista (sola lettura).
    Route::middleware('can:accounting.refund.view')->group(static function (): void {
        Route::get('/sport/lavoro', [WorkController::class, 'index'])->name('sport.work');
        Route::get('/sport/rimborsi', [ReimbursementController::class, 'index'])->name('sport.reimbursements');
        Route::get('/sport/lavoro/riepilogo.csv', [WorkController::class, 'csv'])->name('sport.work.csv');
    });

    // File per i portali degli enti: contiene codice fiscale, indirizzo, email e telefono (come nel plugin: anagrafica e dati riservati).
    Route::middleware('can:people.export')->group(static function (): void {
        Route::get('/sport/tessere/portali.csv', [AffiliationsController::class, 'portalCsv'])->name('sport.cards.portal');
    });

    // Lavoro sportivo e rimborsi forfettari ai volontari: come nel plugin servono i permessi «Emettere rimborsi» (compensi e rimborsi sono dati riservati).
    Route::middleware('can:accounting.refund')->group(static function (): void {
        Route::post('/sport/lavoro/rapporti', [WorkController::class, 'storeContract'])->name('sport.work.contracts.store');
        Route::post('/sport/lavoro/rapporti/{contract}/togli', [WorkController::class, 'deleteContract'])->whereUuid('contract')->name('sport.work.contracts.delete');
        Route::post('/sport/lavoro/rapporti/{contract}/comunicazione', [WorkController::class, 'communicate'])->whereUuid('contract')->name('sport.work.contracts.communicate');
        Route::post('/sport/lavoro/compensi', [WorkController::class, 'storePayment'])->name('sport.work.payments.store');
        Route::post('/sport/lavoro/compensi/{payment}/togli', [WorkController::class, 'deletePayment'])->whereUuid('payment')->name('sport.work.payments.delete');
        Route::post('/sport/lavoro/altri-compensi', [WorkController::class, 'declareOther'])->name('sport.work.other');
        Route::post('/sport/rimborsi', [ReimbursementController::class, 'store'])->name('sport.reimbursements.store');
        Route::post('/sport/rimborsi/{reimbursement}/togli', [ReimbursementController::class, 'delete'])->whereUuid('reimbursement')->name('sport.reimbursements.delete');
    });

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/sport/discipline', [DisciplinesController::class, 'add'])->name('sport.disciplines.add');
        Route::post('/sport/discipline/togli', [DisciplinesController::class, 'remove'])->name('sport.disciplines.remove');
        Route::post('/sport/discipline/base', [DisciplinesController::class, 'reset'])->name('sport.disciplines.reset');

        Route::post('/sport/promemoria', [AffiliationsController::class, 'setReminders'])->name('sport.reminders');
        Route::post('/sport/affiliazioni', [AffiliationsController::class, 'storeAffiliation'])->name('sport.affiliations.store');
        Route::put('/sport/affiliazioni/{affiliation}', [AffiliationsController::class, 'updateAffiliation'])->whereUuid('affiliation')->name('sport.affiliations.update');
        Route::post('/sport/affiliazioni/{affiliation}/togli', [AffiliationsController::class, 'deleteAffiliation'])->whereUuid('affiliation')->name('sport.affiliations.delete');

        Route::post('/sport/assicurazioni', [InsuranceController::class, 'store'])->name('sport.insurance.store');
        Route::post('/sport/assicurazioni/{policy}/togli', [InsuranceController::class, 'delete'])->whereUuid('policy')->name('sport.insurance.delete');
        Route::post('/sport/tessere/attivita', [AffiliationsController::class, 'storeCardsForActivity'])->name('sport.cards.store-activity');
        Route::post('/sport/tessere/tutti', [AffiliationsController::class, 'storeCardsForAll'])->name('sport.cards.store-all');
        Route::post('/sport/tessere', [AffiliationsController::class, 'storeCard'])->name('sport.cards.store');
        Route::put('/sport/tessere/{card}', [AffiliationsController::class, 'updateCard'])->whereUuid('card')->name('sport.cards.update');
        Route::post('/sport/tessere/{card}/togli', [AffiliationsController::class, 'deleteCard'])->whereUuid('card')->name('sport.cards.delete');
    });
});
