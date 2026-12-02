<?php

declare(strict_types=1);

use App\Modules\Sport\Http\Controllers\AffiliationsController;
use App\Modules\Sport\Http\Controllers\DisciplinesController;
use Illuminate\Support\Facades\Route;

// Add-on «sport»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:sport'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:people.view')->group(static function (): void {
        Route::get('/sport/discipline', [DisciplinesController::class, 'index'])->name('sport.disciplines');
        Route::get('/sport/affiliazioni', [AffiliationsController::class, 'affiliations'])->name('sport.affiliations');
        Route::get('/sport/tessere', [AffiliationsController::class, 'cards'])->name('sport.cards');
    });

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/sport/discipline', [DisciplinesController::class, 'add'])->name('sport.disciplines.add');
        Route::post('/sport/discipline/togli', [DisciplinesController::class, 'remove'])->name('sport.disciplines.remove');
        Route::post('/sport/discipline/base', [DisciplinesController::class, 'reset'])->name('sport.disciplines.reset');

        Route::post('/sport/affiliazioni', [AffiliationsController::class, 'storeAffiliation'])->name('sport.affiliations.store');
        Route::put('/sport/affiliazioni/{affiliation}', [AffiliationsController::class, 'updateAffiliation'])->whereUuid('affiliation')->name('sport.affiliations.update');
        Route::post('/sport/affiliazioni/{affiliation}/togli', [AffiliationsController::class, 'deleteAffiliation'])->whereUuid('affiliation')->name('sport.affiliations.delete');

        Route::post('/sport/tessere', [AffiliationsController::class, 'storeCard'])->name('sport.cards.store');
        Route::put('/sport/tessere/{card}', [AffiliationsController::class, 'updateCard'])->whereUuid('card')->name('sport.cards.update');
        Route::post('/sport/tessere/{card}/togli', [AffiliationsController::class, 'deleteCard'])->whereUuid('card')->name('sport.cards.delete');
    });
});
