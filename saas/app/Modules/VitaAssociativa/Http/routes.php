<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Http\Controllers\AssembliesController;
use App\Modules\VitaAssociativa\Http\Controllers\BoardController;
use App\Modules\VitaAssociativa\Http\Controllers\ConventionsController;
use App\Modules\VitaAssociativa\Http\Controllers\DocumentsController;
use App\Modules\VitaAssociativa\Http\Controllers\ImagesController;
use App\Modules\VitaAssociativa\Http\Controllers\InventoryController;
use App\Modules\VitaAssociativa\Http\Controllers\MinutesController;
use App\Modules\VitaAssociativa\Http\Controllers\PollsController;
use Illuminate\Support\Facades\Route;

// Add-on «association_life»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:association_life'])->prefix('gestionale')->group(static function (): void {
    Route::middleware('can:people.view')->group(static function (): void {
        Route::get('/vita-associativa/verbali', [MinutesController::class, 'index'])->name('life.minutes');
        Route::get('/vita-associativa/direttivo', [BoardController::class, 'index'])->name('life.board');
        Route::get('/vita-associativa/verbali/{minute}/stampa.pdf', [MinutesController::class, 'print'])->whereUuid('minute')->name('life.minutes.print');
        Route::get('/vita-associativa/verbali/{minute}/firmato', [MinutesController::class, 'openSigned'])->whereUuid('minute')->name('life.minutes.signed');
        Route::get('/vita-associativa/assemblee', [AssembliesController::class, 'index'])->name('life.assemblies');
        Route::get('/vita-associativa/assemblee/{assembly}', [AssembliesController::class, 'show'])->whereUuid('assembly')->name('life.assemblies.show');
        Route::get('/vita-associativa/assemblee/{assembly}/foglio-presenze.csv', [AssembliesController::class, 'sheet'])->whereUuid('assembly')->name('life.assemblies.sheet');
        Route::get('/vita-associativa/votazioni', [PollsController::class, 'index'])->name('life.polls');
        Route::get('/vita-associativa/votazioni/{poll}', [PollsController::class, 'show'])->whereUuid('poll')->name('life.polls.show');
        Route::get('/vita-associativa/votazioni/{poll}/risultati.pdf', [PollsController::class, 'pdf'])->whereUuid('poll')->name('life.polls.pdf');
        Route::get('/vita-associativa/votazioni/{poll}/risultati.csv', [PollsController::class, 'csv'])->whereUuid('poll')->name('life.polls.csv');

        Route::get('/vita-associativa/documenti', [DocumentsController::class, 'index'])->name('life.documents');
        Route::get('/vita-associativa/documenti.csv', [DocumentsController::class, 'csv'])->name('life.documents.csv');
        Route::get('/vita-associativa/documenti/{document}/apri', [DocumentsController::class, 'open'])->whereUuid('document')->name('life.documents.open');
    });

    // Come nel plugin, il Commercialista non vede inventario e convenzioni: activities.view lo esclude (decisione del Gestionale).
    Route::middleware('can:activities.view')->group(static function (): void {
        Route::get('/vita-associativa/inventario', [InventoryController::class, 'index'])->name('life.inventory');
        Route::get('/vita-associativa/inventario/beni.csv', [InventoryController::class, 'itemsCsv'])->name('life.inventory.items.csv');
        Route::get('/vita-associativa/inventario/prestiti.csv', [InventoryController::class, 'loansCsv'])->name('life.inventory.loans.csv');
        Route::get('/vita-associativa/convenzioni', [ConventionsController::class, 'index'])->name('life.conventions');
        Route::get('/vita-associativa/convenzioni.csv', [ConventionsController::class, 'csv'])->name('life.conventions.csv');
        Route::get('/vita-associativa/inventario/{item}/foto', [ImagesController::class, 'openItem'])->whereUuid('item')->name('life.inventory.photo');
        Route::get('/vita-associativa/convenzioni/{convention}/logo', [ImagesController::class, 'openConvention'])->whereUuid('convention')->name('life.conventions.logo');
    });

    Route::middleware('can:people.edit')->group(static function (): void {
        Route::post('/vita-associativa/verbali', [MinutesController::class, 'store'])->name('life.minutes.store');
        Route::put('/vita-associativa/verbali/{minute}', [MinutesController::class, 'update'])->whereUuid('minute')->name('life.minutes.update');
        Route::post('/vita-associativa/verbali/{minute}/togli', [MinutesController::class, 'destroy'])->whereUuid('minute')->name('life.minutes.delete');
        Route::post('/vita-associativa/verbali/{minute}/firmato', [MinutesController::class, 'upload'])->whereUuid('minute')->name('life.minutes.signed.upload');
        Route::post('/vita-associativa/verbali/{minute}/firmato/togli', [MinutesController::class, 'removeSigned'])->whereUuid('minute')->name('life.minutes.signed.remove');

        Route::post('/vita-associativa/direttivo', [BoardController::class, 'assign'])->name('life.board.assign');
        Route::post('/vita-associativa/direttivo/posti', [BoardController::class, 'seats'])->name('life.board.seats');
        Route::post('/vita-associativa/direttivo/{person}/togli', [BoardController::class, 'remove'])->whereUuid('person')->name('life.board.remove');

        Route::post('/vita-associativa/assemblee', [AssembliesController::class, 'store'])->name('life.assemblies.store');
        Route::put('/vita-associativa/assemblee/{assembly}', [AssembliesController::class, 'update'])->whereUuid('assembly')->name('life.assemblies.update');
        Route::post('/vita-associativa/assemblee/{assembly}/togli', [AssembliesController::class, 'destroy'])->whereUuid('assembly')->name('life.assemblies.delete');
        Route::post('/vita-associativa/assemblee/{assembly}/convoca', [AssembliesController::class, 'convene'])->whereUuid('assembly')->name('life.assemblies.convene');
        Route::post('/vita-associativa/assemblee/{assembly}/stato', [AssembliesController::class, 'state'])->whereUuid('assembly')->name('life.assemblies.state');
        Route::post('/vita-associativa/assemblee/{assembly}/presenze', [AssembliesController::class, 'attendance'])->whereUuid('assembly')->name('life.assemblies.attendance');
        Route::post('/vita-associativa/assemblee/{assembly}/deleghe', [AssembliesController::class, 'addProxy'])->whereUuid('assembly')->name('life.assemblies.proxy');
        Route::post('/vita-associativa/assemblee/{assembly}/deleghe/togli', [AssembliesController::class, 'removeProxy'])->whereUuid('assembly')->name('life.assemblies.proxy.remove');
        Route::post('/vita-associativa/assemblee/{assembly}/chiudi', [AssembliesController::class, 'hold'])->whereUuid('assembly')->name('life.assemblies.hold');
        Route::post('/vita-associativa/assemblee/{assembly}/verbale', [AssembliesController::class, 'minutes'])->whereUuid('assembly')->name('life.assemblies.minutes');

        Route::post('/vita-associativa/votazioni', [PollsController::class, 'store'])->name('life.polls.store');
        Route::put('/vita-associativa/votazioni/{poll}', [PollsController::class, 'update'])->whereUuid('poll')->name('life.polls.update');
        Route::post('/vita-associativa/votazioni/{poll}/togli', [PollsController::class, 'destroy'])->whereUuid('poll')->name('life.polls.delete');

        Route::post('/vita-associativa/inventario', [InventoryController::class, 'storeItem'])->name('life.inventory.store');
        Route::put('/vita-associativa/inventario/{item}', [InventoryController::class, 'updateItem'])->whereUuid('item')->name('life.inventory.update');
        Route::post('/vita-associativa/inventario/{item}/togli', [InventoryController::class, 'destroyItem'])->whereUuid('item')->name('life.inventory.delete');
        Route::post('/vita-associativa/inventario/{item}/prestito', [InventoryController::class, 'lend'])->whereUuid('item')->name('life.inventory.lend');
        Route::post('/vita-associativa/prestiti/{loan}/rientro', [InventoryController::class, 'returnLoan'])->whereUuid('loan')->name('life.inventory.return');

        Route::post('/vita-associativa/convenzioni', [ConventionsController::class, 'store'])->name('life.conventions.store');
        Route::post('/vita-associativa/convenzioni/categorie', [ConventionsController::class, 'categories'])->name('life.conventions.categories');
        Route::put('/vita-associativa/convenzioni/{convention}', [ConventionsController::class, 'update'])->whereUuid('convention')->name('life.conventions.update');
        Route::post('/vita-associativa/convenzioni/{convention}/archivia', [ConventionsController::class, 'archive'])->whereUuid('convention')->name('life.conventions.archive');
        Route::post('/vita-associativa/convenzioni/{convention}/ripristina', [ConventionsController::class, 'restore'])->whereUuid('convention')->name('life.conventions.restore');
        Route::post('/vita-associativa/convenzioni/{convention}/avvisa', [ConventionsController::class, 'announce'])->whereUuid('convention')->name('life.conventions.announce');
        Route::post('/vita-associativa/convenzioni/{convention}/togli', [ConventionsController::class, 'destroy'])->whereUuid('convention')->name('life.conventions.delete');

        Route::post('/vita-associativa/documenti', [DocumentsController::class, 'store'])->name('life.documents.store');
        Route::post('/vita-associativa/documenti/{document}', [DocumentsController::class, 'update'])->whereUuid('document')->name('life.documents.update');
        Route::post('/vita-associativa/documenti/{document}/togli', [DocumentsController::class, 'destroy'])->whereUuid('document')->name('life.documents.delete');

        Route::post('/vita-associativa/inventario/{item}/foto', [ImagesController::class, 'setItem'])->whereUuid('item')->name('life.inventory.photo.set');
        Route::post('/vita-associativa/inventario/{item}/foto/togli', [ImagesController::class, 'removeItem'])->whereUuid('item')->name('life.inventory.photo.remove');
        Route::post('/vita-associativa/convenzioni/{convention}/logo', [ImagesController::class, 'setConvention'])->whereUuid('convention')->name('life.conventions.logo.set');
        Route::post('/vita-associativa/convenzioni/{convention}/logo/togli', [ImagesController::class, 'removeConvention'])->whereUuid('convention')->name('life.conventions.logo.remove');
    });
});
