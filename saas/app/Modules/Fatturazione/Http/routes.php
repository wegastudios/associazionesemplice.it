<?php

declare(strict_types=1);

use App\Modules\Fatturazione\Http\Controllers\EInvoicesController;
use Illuminate\Support\Facades\Route;

// Add-on «einvoice»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:einvoice'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:accounting.view')->group(static function (): void {
        Route::get('/fatture', [EInvoicesController::class, 'index'])->name('fatture.index');
        Route::get('/fatture/nuova', [EInvoicesController::class, 'create'])->name('fatture.create');
        Route::get('/fatture/{invoice}', [EInvoicesController::class, 'show'])->whereUuid('invoice')->name('fatture.show');
        Route::get('/fatture/{invoice}/xml', [EInvoicesController::class, 'xml'])->whereUuid('invoice')->name('fatture.xml');
    });

    Route::middleware('can:accounting.edit')->group(static function (): void {
        Route::post('/fatture', [EInvoicesController::class, 'store'])->name('fatture.store');
        Route::post('/fatture/{invoice}/emetti', [EInvoicesController::class, 'issue'])->whereUuid('invoice')->name('fatture.issue');
        Route::post('/fatture/{invoice}/invia', [EInvoicesController::class, 'send'])->whereUuid('invoice')->name('fatture.send');
        Route::post('/fatture/{invoice}/stato', [EInvoicesController::class, 'refresh'])->whereUuid('invoice')->name('fatture.refresh');
        Route::post('/fatture/{invoice}/prima-nota', [EInvoicesController::class, 'registerLedger'])->whereUuid('invoice')->name('fatture.ledger');
        Route::post('/fatture/{invoice}/prima-nota/togli', [EInvoicesController::class, 'removeLedger'])->whereUuid('invoice')->name('fatture.ledger.remove');
        Route::delete('/fatture/{invoice}', [EInvoicesController::class, 'destroy'])->whereUuid('invoice')->name('fatture.destroy');
    });
});
