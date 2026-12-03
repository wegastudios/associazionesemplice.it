<?php

declare(strict_types=1);

use App\Modules\Ai\Http\Controllers\AiKeysController;
use App\Modules\Ai\Http\Controllers\QuestionsController;
use Illuminate\Support\Facades\Route;

// AI con la propria chiave (pacchetto gratuito «ai_byok»): fornitore, modello e chiave per tutte le funzioni AI. Salvare e
// togliere la chiave chiedono la password, come per i pagamenti (scelta del titolare del 3/12/2026).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:ai_byok', 'can:org.settings'])->prefix('gestionale')->group(static function (): void {
    Route::get('/ai', [AiKeysController::class, 'index'])->name('ai.keys');
    Route::put('/ai', [AiKeysController::class, 'save'])->middleware('password.confirm')->name('ai.keys.save');
    Route::post('/ai/prova', [AiKeysController::class, 'check'])->name('ai.keys.check');
    Route::delete('/ai', [AiKeysController::class, 'clear'])->middleware('password.confirm')->name('ai.keys.clear');
});

// Domande sui dati (funzione «ai_questions»): ognuno vede solo le metriche dei suoi permessi e solo la sua cronologia.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:ai_questions'])->prefix('gestionale')->group(static function (): void {
    Route::get('/domande-sui-dati', [QuestionsController::class, 'index'])->name('ai.questions');
    Route::post('/domande-sui-dati', [QuestionsController::class, 'ask'])->middleware('db.long')->name('ai.questions.ask');
    Route::delete('/domande-sui-dati/{question}', [QuestionsController::class, 'destroy'])->whereUuid('question')->name('ai.questions.delete');
    Route::delete('/domande-sui-dati', [QuestionsController::class, 'clear'])->name('ai.questions.clear');
});
