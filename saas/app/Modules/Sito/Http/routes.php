<?php

declare(strict_types=1);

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
    Route::put('/sito/{site}/questionario', [SitesController::class, 'setBrief'])->whereUuid('site')->name('site.brief');
    Route::post('/sito/{site}/rigenera', [SitesController::class, 'regenerate'])->whereUuid('site')->name('site.regenerate');
    Route::put('/sito/{site}/pubblica', [SitesController::class, 'publish'])->whereUuid('site')->name('site.publish');
    Route::put('/sito/{site}/ritira', [SitesController::class, 'unpublish'])->whereUuid('site')->name('site.unpublish');
    Route::put('/sito/{site}/versioni/{version}/ripristina', [SitesController::class, 'restore'])->whereUuid(['site', 'version'])->name('site.restore');
});
