<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Http\Controllers\BroadcastsController;
use App\Modules\Comunicazioni\Http\Controllers\NewsletterController;
use App\Modules\Comunicazioni\Http\Controllers\SmsController;
use Illuminate\Support\Facades\Route;

// Add-on «communications»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:communications'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:people.view')->group(static function (): void {
        Route::get('/comunicazioni', [BroadcastsController::class, 'index'])->name('comunicazioni.index');
        Route::get('/comunicazioni/sms', [SmsController::class, 'index'])->name('comunicazioni.sms');
        Route::get('/comunicazioni/newsletter', [NewsletterController::class, 'index'])->name('comunicazioni.newsletter');
        Route::get('/comunicazioni/{broadcast}', [BroadcastsController::class, 'show'])->whereUuid('broadcast')->name('comunicazioni.show');
    });

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/comunicazioni', [BroadcastsController::class, 'store'])->name('comunicazioni.store');
        Route::post('/comunicazioni/prova', [BroadcastsController::class, 'test'])->name('comunicazioni.test');
        Route::post('/comunicazioni/sms', [SmsController::class, 'store'])->name('comunicazioni.sms.store');
        Route::post('/comunicazioni/sms/impostazioni', [SmsController::class, 'settings'])->name('comunicazioni.sms.settings');
        Route::post('/comunicazioni/sms/collegamento', [SmsController::class, 'check'])->name('comunicazioni.sms.check');
        Route::post('/comunicazioni/newsletter/impostazioni', [NewsletterController::class, 'settings'])->name('comunicazioni.newsletter.settings');
        Route::post('/comunicazioni/newsletter/lista', [NewsletterController::class, 'list'])->name('comunicazioni.newsletter.list');
        Route::post('/comunicazioni/newsletter/collegamento', [NewsletterController::class, 'check'])->name('comunicazioni.newsletter.check');
        Route::post('/comunicazioni/{broadcast}/riprova', [BroadcastsController::class, 'retry'])->whereUuid('broadcast')->name('comunicazioni.retry');
    });
});
