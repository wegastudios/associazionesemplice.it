<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Http\Controllers\BroadcastsController;
use App\Modules\Comunicazioni\Http\Controllers\NewsletterController;
use App\Modules\Comunicazioni\Http\Controllers\SentMailController;
use App\Modules\Comunicazioni\Http\Controllers\SmsController;
use Illuminate\Support\Facades\Route;

// Add-on «communications»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:communications'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:activities.view')->group(static function (): void {
        Route::get('/comunicazioni', [BroadcastsController::class, 'index'])->name('comunicazioni.index');
        Route::get('/comunicazioni/sms', [SmsController::class, 'index'])->name('comunicazioni.sms');
        Route::get('/comunicazioni/newsletter', [NewsletterController::class, 'index'])->name('comunicazioni.newsletter');
        Route::get('/comunicazioni/{broadcast}', [BroadcastsController::class, 'show'])->whereUuid('broadcast')->name('comunicazioni.show');
    });

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/comunicazioni', [BroadcastsController::class, 'store'])->name('comunicazioni.store');
        Route::post('/comunicazioni/prova', [BroadcastsController::class, 'test'])->name('comunicazioni.test');
        Route::post('/comunicazioni/sms', [SmsController::class, 'store'])->name('comunicazioni.sms.store');
        // Salvare e togliere le chiavi dei fornitori chiede la conferma della password, come per i pagamenti (scelta del titolare, 3/12/2026).
        Route::post('/comunicazioni/sms/impostazioni', [SmsController::class, 'settings'])->middleware('password.confirm')->name('comunicazioni.sms.settings');
        Route::delete('/comunicazioni/sms/impostazioni', [SmsController::class, 'clear'])->middleware('password.confirm')->name('comunicazioni.sms.clear');
        Route::post('/comunicazioni/sms/collegamento', [SmsController::class, 'check'])->name('comunicazioni.sms.check');
        Route::post('/comunicazioni/sms/promemoria', [SmsController::class, 'reminders'])->middleware('can:org.settings')->name('comunicazioni.sms.reminders');
        Route::post('/comunicazioni/newsletter/impostazioni', [NewsletterController::class, 'settings'])->middleware('password.confirm')->name('comunicazioni.newsletter.settings');
        Route::delete('/comunicazioni/newsletter/impostazioni', [NewsletterController::class, 'clear'])->middleware('password.confirm')->name('comunicazioni.newsletter.clear');
        Route::post('/comunicazioni/newsletter/lista', [NewsletterController::class, 'list'])->name('comunicazioni.newsletter.list');
        Route::post('/comunicazioni/newsletter/collegamento', [NewsletterController::class, 'check'])->name('comunicazioni.newsletter.check');
        Route::post('/comunicazioni/{broadcast}/riprova', [BroadcastsController::class, 'retry'])->whereUuid('broadcast')->name('comunicazioni.retry');
    });
});

// Registro della posta in uscita: per ogni associazione, anche senza l'add-on Comunicazioni.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'can:org.settings'])->get('/gestionale/posta-inviata', [SentMailController::class, 'index'])->name('mail.sent');
