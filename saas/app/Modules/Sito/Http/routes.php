<?php

declare(strict_types=1);

use App\Modules\Sito\Http\Controllers\AiController;
use App\Modules\Sito\Http\Controllers\SitesController;
use Illuminate\Support\Facades\Route;

// Add-on «site»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:site', 'can:org.settings'])->prefix('gestionale')->group(static function (): void {
    Route::get('/sito', [SitesController::class, 'index'])->name('site.index');
    Route::post('/sito', [SitesController::class, 'store'])->name('site.store');
    Route::get('/sito/{site}', [SitesController::class, 'show'])->whereUuid('site')->name('site.show');
    Route::get('/sito/{site}/anteprima', [SitesController::class, 'preview'])->whereUuid('site')->name('site.preview');
    Route::put('/sito/{site}/testo', [SitesController::class, 'setText'])->whereUuid('site')->name('site.text');
    Route::put('/sito/{site}/blocco', [SitesController::class, 'setLocked'])->whereUuid('site')->name('site.lock');
});

// AI con la propria chiave (add-on gratuito «site_byok», fuori dal prezzo del Sito).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:site_byok', 'can:org.settings'])->prefix('gestionale')->group(static function (): void {
    Route::get('/sito/ai', [AiController::class, 'index'])->name('site.ai');
    Route::put('/sito/ai', [AiController::class, 'save'])->name('site.ai.save');
    Route::post('/sito/ai/prova', [AiController::class, 'check'])->name('site.ai.check');
    Route::delete('/sito/ai', [AiController::class, 'clear'])->name('site.ai.clear');
});
