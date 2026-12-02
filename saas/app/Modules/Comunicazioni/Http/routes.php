<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Http\Controllers\BroadcastsController;
use Illuminate\Support\Facades\Route;

// Add-on «communications»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:communications'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:people.view')->group(static function (): void {
        Route::get('/comunicazioni', [BroadcastsController::class, 'index'])->name('comunicazioni.index');
        Route::get('/comunicazioni/{broadcast}', [BroadcastsController::class, 'show'])->whereUuid('broadcast')->name('comunicazioni.show');
    });

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/comunicazioni', [BroadcastsController::class, 'store'])->name('comunicazioni.store');
        Route::post('/comunicazioni/prova', [BroadcastsController::class, 'test'])->name('comunicazioni.test');
        Route::post('/comunicazioni/{broadcast}/riprova', [BroadcastsController::class, 'retry'])->whereUuid('broadcast')->name('comunicazioni.retry');
    });
});
