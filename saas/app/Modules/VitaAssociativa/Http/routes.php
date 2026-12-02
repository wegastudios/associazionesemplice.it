<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Http\Controllers\MinutesController;
use Illuminate\Support\Facades\Route;

// Add-on «association_life»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:association_life'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:people.view')->group(static function (): void {
        Route::get('/vita-associativa/verbali', [MinutesController::class, 'index'])->name('life.minutes');
    });

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/vita-associativa/verbali', [MinutesController::class, 'store'])->name('life.minutes.store');
        Route::put('/vita-associativa/verbali/{minute}', [MinutesController::class, 'update'])->whereUuid('minute')->name('life.minutes.update');
        Route::post('/vita-associativa/verbali/{minute}/togli', [MinutesController::class, 'destroy'])->whereUuid('minute')->name('life.minutes.delete');
    });
});
