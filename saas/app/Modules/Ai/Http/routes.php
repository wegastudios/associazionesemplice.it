<?php

declare(strict_types=1);

use App\Modules\Ai\Http\Controllers\AiKeysController;
use Illuminate\Support\Facades\Route;

// AI con la propria chiave (pacchetto gratuito «ai_byok»): fornitore, modello e chiave per tutte le funzioni AI.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:ai_byok', 'can:org.settings'])->prefix('gestionale')->group(static function (): void {
    Route::get('/ai', [AiKeysController::class, 'index'])->name('ai.keys');
    Route::put('/ai', [AiKeysController::class, 'save'])->name('ai.keys.save');
    Route::post('/ai/prova', [AiKeysController::class, 'check'])->name('ai.keys.check');
    Route::delete('/ai', [AiKeysController::class, 'clear'])->name('ai.keys.clear');
});
