<?php

declare(strict_types=1);

use App\Modules\Soci\Http\Controllers\ApplicationsController;
use App\Modules\Soci\Http\Controllers\IncompleteCardsController;
use App\Modules\Soci\Http\Controllers\MemberBookController;
use App\Modules\Soci\Http\Controllers\PeopleController;
use App\Modules\Soci\Http\Controllers\PeopleTransferController;
use App\Modules\Soci\Http\Controllers\PrivacyNoticeController;
use App\Modules\Soci\Http\Controllers\PublicApplicationController;
use App\Modules\Soci\Http\Controllers\RuntsController;
use App\Modules\Soci\Http\Controllers\SociExtrasController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'two-factor', 'operator'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:people.view')->group(function (): void {
        Route::get('/soci', [PeopleController::class, 'index'])->name('people');
        Route::get('/soci/informativa', PrivacyNoticeController::class)->name('people.privacy-notice');
        Route::get('/soci/cerca', [PeopleController::class, 'lookup'])->name('people.lookup');
        Route::get('/soci/da-completare', IncompleteCardsController::class)->name('people.incomplete');
        Route::get('/soci/livelli', [SociExtrasController::class, 'levels'])->name('levels');
        Route::get('/soci/libro', [MemberBookController::class, 'index'])->name('member-book');
        Route::get('/soci/runts', [RuntsController::class, 'index'])->name('runts');
        Route::get('/soci/{person}', [PeopleController::class, 'show'])->whereUuid('person')->name('people.show');
        Route::get('/domande', [ApplicationsController::class, 'index'])->name('applications');
        Route::get('/domande/{application}', [ApplicationsController::class, 'show'])->whereUuid('application')->name('applications.show');
    });

    Route::middleware('can:people.edit')->group(function (): void {
        Route::get('/soci/nuovo', [PeopleController::class, 'create'])->name('people.create');
        Route::get('/soci/primo-numero-libero', [PeopleController::class, 'firstFreeCard'])->name('people.first-free-card');
        Route::get('/soci/importa', [PeopleTransferController::class, 'form'])->name('people.import');
        Route::post('/soci/importa', [PeopleTransferController::class, 'import'])->middleware('db.long')->name('people.import.run');
        Route::post('/soci/importa/{import}/annulla', [PeopleTransferController::class, 'cancel'])->whereUuid('import')->name('people.import.cancel');
        Route::post('/soci/importa/{import}/riprendi', [PeopleTransferController::class, 'resume'])->whereUuid('import')->name('people.import.resume');
        Route::get('/soci/modello-import.csv', [PeopleTransferController::class, 'template'])->name('people.import.template');
        Route::post('/soci', [PeopleController::class, 'store'])->name('people.store');
        Route::put('/soci/{person}', [PeopleController::class, 'update'])->whereUuid('person')->name('people.update');
        Route::post('/soci/{person}/uscita', [PeopleController::class, 'leave'])->whereUuid('person')->name('people.leave');
        // Sospendi e Riattiva (SAAS_MEMBER_SUSPENSION, 404 se spento).
        Route::post('/soci/{person}/sospendi', [PeopleController::class, 'suspend'])->whereUuid('person')->name('people.suspend');
        Route::post('/soci/{person}/riattiva', [PeopleController::class, 'reactivate'])->whereUuid('person')->name('people.reactivate');
        // «Elimina» = anonimizza: spento con SAAS_PERSON_DELETE (404).
        Route::post('/soci/{person}/elimina', [PeopleController::class, 'destroy'])->whereUuid('person')->name('people.destroy');
        Route::post('/soci/{person}/tessera-manuale', [PeopleController::class, 'grant'])->whereUuid('person')->name('people.grant');
        Route::post('/tessere/{membership}/togli', [PeopleController::class, 'revoke'])->whereUuid('membership')->name('memberships.revoke');
        Route::post('/soci/{person}/consensi', [PeopleController::class, 'consent'])->whereUuid('person')->name('people.consent');
        Route::post('/domande/{application}/accogli', [ApplicationsController::class, 'approve'])->whereUuid('application')->name('applications.approve');
        Route::post('/domande/{application}/respingi', [ApplicationsController::class, 'reject'])->whereUuid('application')->name('applications.reject');
        Route::post('/soci/{person}/tutori', [SociExtrasController::class, 'linkGuardian'])->whereUuid('person')->name('guardians.link');
        Route::post('/soci/{person}/tutori/{guardian}/operativo', [SociExtrasController::class, 'operativeGuardian'])->whereUuid(['person', 'guardian'])->name('guardians.operative');
        Route::delete('/soci/{person}/tutori/{guardian}', [SociExtrasController::class, 'unlinkGuardian'])->whereUuid(['person', 'guardian'])->name('guardians.unlink');
    });

    // Export con codice fiscale e note, anche per il commercialista come nel plugin; ogni export finisce nel registro.
    Route::middleware(['can:people.export', 'exports.allowed', 'throttle:10,1'])->group(function (): void {
        Route::get('/soci/esporta', [PeopleTransferController::class, 'export'])->middleware('db.long')->name('people.export');
        Route::get('/soci/libro.pdf', [MemberBookController::class, 'pdf'])->middleware('db.long')->name('member-book.pdf');
        Route::get('/soci/libro.csv', [MemberBookController::class, 'csv'])->middleware('db.long')->name('member-book.csv');
        // Richiesta di accesso ai dati (art. 15 GDPR, come il plugin): il fascicolo JSON di una persona. Contiene i certificati medici: serve anche quel permesso.
        Route::get('/soci/{person}/dati-personali.json', [PeopleController::class, 'personalData'])->whereUuid('person')->middleware('can:health.view')->name('people.personal-data');
    });

    // Dati sanitari: non per il commercialista.
    Route::middleware('can:health.view')->group(function (): void {
        Route::get('/certificati', [SociExtrasController::class, 'certificates'])->name('certificates');
        Route::get('/certificati/{certificate}/file', [SociExtrasController::class, 'downloadCertificate'])->whereUuid('certificate')->name('certificates.file');
        Route::middleware('can:people.edit')->group(function (): void {
            Route::post('/soci/{person}/certificati', [SociExtrasController::class, 'addCertificate'])->whereUuid('person')->name('certificates.add');
            Route::delete('/certificati/{certificate}', [SociExtrasController::class, 'deleteCertificate'])->whereUuid('certificate')->name('certificates.delete');
            Route::post('/certificati/{certificate}/tieni', [SociExtrasController::class, 'keepCertificate'])->whereUuid('certificate')->name('certificates.keep');
        });
    });

    // Il rinnovo con incasso scrive in prima nota: servono anche i permessi della contabilità.
    Route::middleware(['can:people.edit', 'can:accounting.edit', 'can:accounting.income'])
        ->post('/soci/{person}/tessera', [PeopleController::class, 'renew'])->whereUuid('person')->name('people.renew');

    Route::middleware('can:org.settings')->group(function (): void {
        Route::post('/soci/impostazioni', [PeopleController::class, 'settings'])->name('people.settings');
        Route::post('/domande/impostazioni', [ApplicationsController::class, 'settings'])->name('applications.settings');
        Route::post('/soci/livelli', [SociExtrasController::class, 'storeLevel'])->name('levels.store');
        Route::put('/soci/livelli/{level}', [SociExtrasController::class, 'updateLevel'])->whereUuid('level')->name('levels.update');
    });
});

// Domanda di adesione pubblica, senza accesso: pochi invii per indirizzo e per associazione. Sessione nel cookie (H19).
Route::middleware(['web', 'cookie-session'])->group(function (): void {
    Route::get('/adesione/{slug}', [PublicApplicationController::class, 'show'])->name('application.form');
    Route::post('/adesione/{slug}', [PublicApplicationController::class, 'store'])->middleware('throttle:applications')->name('application.submit');
    Route::get('/adesione/{slug}/conferma/{token}', [PublicApplicationController::class, 'confirmPage'])->where('token', '[A-Za-z0-9_-]{43}')->name('application.confirm');
    Route::post('/adesione/{slug}/conferma/{token}', [PublicApplicationController::class, 'confirm'])->where('token', '[A-Za-z0-9_-]{43}')->middleware('throttle:applications-confirm')->name('application.confirm.submit');
});
