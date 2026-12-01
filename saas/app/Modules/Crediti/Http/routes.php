<?php

declare(strict_types=1);

use App\Modules\Crediti\Http\Controllers\ChargesController;
use App\Modules\Crediti\Http\Controllers\CreditsController;
use Illuminate\Support\Facades\Route;

// Moneta interna (AssoCrediti): con il pacchetto area soci e l'interruttore della piattaforma (il controller risponde 404 se spento).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'package:member_area'])->prefix('gestionale')->group(function (): void {
    Route::get('/crediti', [CreditsController::class, 'index'])->middleware('can:people.view')->name('credits');
    Route::put('/crediti/nome', [CreditsController::class, 'saveName'])->middleware('can:org.settings')->name('credits.name');
    Route::put('/crediti/pacchetti', [CreditsController::class, 'savePacks'])->middleware('can:org.settings')->name('credits.packs');
    Route::post('/crediti/vendita', [CreditsController::class, 'sell'])->middleware('can:accounting.income')->name('credits.sell');
    // Incasso dal vivo con il QR: segreteria, tesoreria e chi registra gli incassi.
    Route::middleware('can:accounting.income')->group(function (): void {
        Route::get('/crediti/incasso', [ChargesController::class, 'index'])->name('credits.charge');
        Route::post('/crediti/incasso', [ChargesController::class, 'store'])->middleware('throttle:30,1')->name('credits.charge.create');
        Route::get('/crediti/incasso/{charge}/stato', [ChargesController::class, 'status'])->whereUuid('charge')->name('credits.charge.status');
        Route::post('/crediti/incasso/{charge}/annulla', [ChargesController::class, 'cancel'])->whereUuid('charge')->name('credits.charge.cancel');
    });
    Route::put('/crediti/regole', [CreditsController::class, 'saveRules'])->middleware('can:org.settings')->name('credits.rules');
    Route::put('/crediti/iva-pacchetti', [CreditsController::class, 'savePacksVat'])->middleware('can:org.settings')->name('credits.packs_vat');
    Route::post('/crediti/mese', [CreditsController::class, 'payMonth'])->middleware('can:accounting.income')->name('credits.month');
    Route::post('/crediti/restituzioni/{refund}', [CreditsController::class, 'returnEuro'])->whereUuid('refund')->middleware('can:accounting.refund')->name('credits.return');
    Route::post('/crediti/restituzioni/{refund}/sistemata', [CreditsController::class, 'refundHandled'])->whereUuid('refund')->middleware('can:accounting.refund')->name('credits.refund.handled');
    Route::post('/crediti/rettifica', [CreditsController::class, 'adjust'])->middleware('can:people.edit')->name('credits.adjust');
    // Moneta scaduta a fine anno sociale: «Riattiva», con il motivo, come la rettifica a mano.
    Route::post('/crediti/scaduti/{entry}/riattiva', [CreditsController::class, 'revive'])->whereUuid('entry')->middleware('can:people.edit')->name('credits.revive');
});
