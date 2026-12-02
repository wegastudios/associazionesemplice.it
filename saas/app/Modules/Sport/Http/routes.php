<?php

declare(strict_types=1);

use App\Modules\Sport\Http\Controllers\DisciplinesController;
use Illuminate\Support\Facades\Route;

// Add-on «sport»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:sport'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:people.view')->get('/sport/discipline', [DisciplinesController::class, 'index'])->name('sport.disciplines');

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/sport/discipline', [DisciplinesController::class, 'add'])->name('sport.disciplines.add');
        Route::post('/sport/discipline/togli', [DisciplinesController::class, 'remove'])->name('sport.disciplines.remove');
        Route::post('/sport/discipline/base', [DisciplinesController::class, 'reset'])->name('sport.disciplines.reset');
    });
});
