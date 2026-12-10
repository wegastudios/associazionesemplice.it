<?php

declare(strict_types=1);

use App\Modules\Fatturazione\Http\Controllers\ArchiveController;
use App\Modules\Fatturazione\Http\Controllers\EInvoicesController;
use App\Modules\Fatturazione\Http\Controllers\InboxController;
use Illuminate\Support\Facades\Route;

// Add-on «einvoice»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:einvoice'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:accounting.view')->group(static function (): void {
        Route::get('/fatture-ricevute', [InboxController::class, 'index'])->name('ricevute.index');
        Route::get('/fatture-ricevute/{item}', [InboxController::class, 'show'])->whereUuid('item')->name('ricevute.show');
        Route::get('/fatture-ricevute/{item}/xml', [InboxController::class, 'xml'])->whereUuid('item')->name('ricevute.xml');
        Route::get('/fatture', [EInvoicesController::class, 'index'])->name('fatture.index');
        Route::get('/fatture/nuova', [EInvoicesController::class, 'create'])->name('fatture.create');
        Route::get('/fatture/{invoice}', [EInvoicesController::class, 'show'])->whereUuid('invoice')->name('fatture.show');
        Route::get('/fatture/{invoice}/xml', [EInvoicesController::class, 'xml'])->whereUuid('invoice')->name('fatture.xml');
        Route::get('/fatture/{invoice}/pdf', [EInvoicesController::class, 'pdf'])->whereUuid('invoice')->name('fatture.pdf');
    });

    Route::middleware('can:accounting.edit')->group(static function (): void {
        Route::post('/fatture-ricevute/scarica', [InboxController::class, 'fetch'])->name('ricevute.fetch');
        Route::post('/fatture-ricevute/{item}/prima-nota', [InboxController::class, 'register'])->whereUuid('item')->name('ricevute.ledger');
        Route::post('/fatture-ricevute/{item}/prima-nota/togli', [InboxController::class, 'unregister'])->whereUuid('item')->name('ricevute.ledger.remove');
        Route::post('/fatture-ricevute/{item}/metti-da-parte', [InboxController::class, 'ignore'])->whereUuid('item')->name('ricevute.ignore');
        Route::post('/fatture-ricevute/{item}/ripristina', [InboxController::class, 'restore'])->whereUuid('item')->name('ricevute.restore');
        Route::post('/fatture', [EInvoicesController::class, 'store'])->name('fatture.store');
        Route::post('/fatture/{invoice}/emetti', [EInvoicesController::class, 'issue'])->whereUuid('invoice')->name('fatture.issue');
        Route::post('/fatture/{invoice}/invia', [EInvoicesController::class, 'send'])->whereUuid('invoice')->name('fatture.send');
        Route::post('/fatture/{invoice}/stato', [EInvoicesController::class, 'refresh'])->whereUuid('invoice')->name('fatture.refresh');
        Route::post('/fatture/{invoice}/prima-nota', [EInvoicesController::class, 'registerLedger'])->whereUuid('invoice')->name('fatture.ledger');
        Route::post('/fatture/{invoice}/prima-nota/togli', [EInvoicesController::class, 'removeLedger'])->whereUuid('invoice')->name('fatture.ledger.remove');
        Route::delete('/fatture/{invoice}', [EInvoicesController::class, 'destroy'])->whereUuid('invoice')->name('fatture.destroy');
    });
});

// Add-on «einvoice_archive» (Archivio documenti): le fatture in sola lettura anche con la fattura elettronica spenta.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:einvoice_archive', 'can:accounting.view'])->prefix('gestionale')->group(static function (): void {
    Route::get('/fatture-archivio', [ArchiveController::class, 'index'])->name('fatture.archivio');
    Route::get('/fatture-archivio/emesse/{invoice}/xml', [ArchiveController::class, 'issuedXml'])->whereUuid('invoice')->name('fatture.archivio.emessa');
    Route::get('/fatture-archivio/ricevute/{item}/xml', [ArchiveController::class, 'receivedXml'])->whereUuid('item')->name('fatture.archivio.ricevuta');
});
