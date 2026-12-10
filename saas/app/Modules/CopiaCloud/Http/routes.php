<?php

declare(strict_types=1);

use App\Modules\CopiaCloud\Http\Controllers\CloudConnectionController;
use Illuminate\Support\Facades\Route;

// Copia dei documenti nel cloud dell'associazione (docs/COPIA_CLOUD.md): titolare e amministratore. Collegare e scollegare
// chiedono la password, come per i pagamenti.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:cloud_copy', 'can:org.settings'])->prefix('gestionale/copia-nel-cloud')->group(static function (): void {
    Route::get('/', [CloudConnectionController::class, 'index'])->name('cloud.copy');
    Route::post('/collega', [CloudConnectionController::class, 'connect'])->middleware('password.confirm')->name('cloud.copy.connect');
    Route::get('/ritorno/{provider}', [CloudConnectionController::class, 'callback'])->where('provider', '[a-z_]{2,20}')->name('cloud.copy.callback');
    Route::delete('/', [CloudConnectionController::class, 'disconnect'])->middleware('password.confirm')->name('cloud.copy.disconnect');
});
