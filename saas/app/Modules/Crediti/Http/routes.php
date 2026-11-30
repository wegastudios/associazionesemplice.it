<?php

declare(strict_types=1);

use App\Modules\Crediti\Http\Controllers\CreditsController;
use Illuminate\Support\Facades\Route;

// Moneta interna (AssoCrediti): con il pacchetto area soci e l'interruttore della piattaforma (il controller risponde 404 se spento).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'package:member_area'])->prefix('gestionale')->group(function (): void {
    Route::get('/crediti', [CreditsController::class, 'index'])->middleware('can:people.view')->name('credits');
    Route::put('/crediti/nome', [CreditsController::class, 'saveName'])->middleware('can:org.settings')->name('credits.name');
    Route::put('/crediti/pacchetti', [CreditsController::class, 'savePacks'])->middleware('can:org.settings')->name('credits.packs');
    Route::post('/crediti/vendita', [CreditsController::class, 'sell'])->middleware('can:accounting.income')->name('credits.sell');
    Route::post('/crediti/rettifica', [CreditsController::class, 'adjust'])->middleware('can:people.edit')->name('credits.adjust');
});
