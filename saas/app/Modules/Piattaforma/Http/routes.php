<?php

declare(strict_types=1);

use App\Modules\Piattaforma\Http\Controllers\AdminCatalogController;
use App\Modules\Piattaforma\Http\Controllers\AdminCatalogEditorController;
use App\Modules\Piattaforma\Http\Controllers\AdminConsoleController;
use App\Modules\Piattaforma\Http\Controllers\AdminExternalBackupController;
use App\Modules\Piattaforma\Http\Controllers\AdminLoginController;
use App\Modules\Piattaforma\Http\Controllers\AdminOrgsController;
use App\Modules\Piattaforma\Http\Controllers\AdminOwnerExportsController;
use App\Modules\Piattaforma\Http\Controllers\AdminSettingsController;
use App\Modules\Piattaforma\Http\Controllers\AdminSiteModerationController;
use App\Modules\Piattaforma\Http\Controllers\AdminSiteModulesController;
use App\Modules\Piattaforma\Http\Controllers\AdminSubscriptionsController;
use App\Modules\Piattaforma\Http\Controllers\AdminUsageController;
use App\Modules\Piattaforma\Http\Controllers\StaffSsoController;
use App\Modules\Piattaforma\Http\Middleware\UsePlatformSession;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

/*
 * Amministrazione della piattaforma (sempre /saas/admin; app./admin è dei clienti). Sessione, cookie e guardia propri
 * (UsePlatformSession); lo staff è separato dagli operatori. L'accesso richiede email, password e codice a due passaggi.
 */

Route::middleware('web')->prefix(UsePlatformSession::path())->group(function (): void {
    // Ingresso dal portale (accesso unico dello staff): spento finché SAAS_STAFF_SSO non è acceso; senza CSRF perché è
    // una POST dal portale, protetta dalla firma del token.
    Route::post('sso', [StaffSsoController::class, 'receive'])->middleware('throttle:platform-login')
        ->withoutMiddleware([ValidateCsrfToken::class, PreventRequestForgery::class])->name('platform.sso');
    Route::get('accesso', [AdminLoginController::class, 'show'])->name('platform.login');
    Route::post('accesso', [AdminLoginController::class, 'login'])->middleware('throttle:platform-login');
    Route::get('verifica', [AdminLoginController::class, 'showVerify'])->name('platform.verify');
    Route::post('verifica', [AdminLoginController::class, 'verify'])->middleware('throttle:platform-code');
    Route::get('attivazione', [AdminLoginController::class, 'showEnroll'])->name('platform.enroll');
    Route::post('attivazione', [AdminLoginController::class, 'enroll'])->middleware('throttle:platform-code');
    // La verifica in due passaggi dello staff è facoltativa (decisione del titolare del 26/11/2026).
    Route::post('attivazione/salta', [AdminLoginController::class, 'skipEnroll'])->middleware('throttle:platform-code')->name('platform.enroll.skip');

    Route::middleware('platform.staff')->group(function (): void {
        Route::get('/', [AdminConsoleController::class, 'home'])->name('platform.home');
        Route::get('catalogo', [AdminCatalogController::class, 'show'])->name('platform.catalog');
        Route::get('catalogo/bozza', [AdminCatalogController::class, 'draft'])->name('platform.catalog.draft');
        Route::middleware('platform.staff:write')->group(function (): void {
            Route::post('catalogo/bozza', [AdminCatalogController::class, 'save'])->name('platform.catalog.save');
            Route::post('catalogo/scarta', [AdminCatalogController::class, 'discard'])->name('platform.catalog.discard');
            Route::post('catalogo/pubblica', [AdminCatalogController::class, 'publish'])->middleware('throttle:10,1')->name('platform.catalog.publish');
        });
        // Editor a moduli (piani, pacchetti, promozioni): stessa bozza del JSON.
        Route::get('catalogo/piani', [AdminCatalogEditorController::class, 'plans'])->name('platform.plans');
        Route::get('catalogo/pacchetti', [AdminCatalogEditorController::class, 'addons'])->name('platform.addons');
        Route::get('catalogo/promozioni', [AdminCatalogEditorController::class, 'promos'])->name('platform.promos');
        Route::get('catalogo/condizioni', [AdminCatalogEditorController::class, 'terms'])->name('platform.terms');
        Route::middleware('platform.staff:write')->group(function (): void {
            Route::get('catalogo/piani/nuovo', [AdminCatalogEditorController::class, 'planNew'])->name('platform.plans.new');
            Route::post('catalogo/piani/nuovo', [AdminCatalogEditorController::class, 'planCreate'])->name('platform.plans.create');
            Route::get('catalogo/pacchetti/nuovo', [AdminCatalogEditorController::class, 'addonNew'])->name('platform.addons.new');
            Route::post('catalogo/pacchetti/nuovo', [AdminCatalogEditorController::class, 'addonCreate'])->name('platform.addons.create');
        });
        Route::get('catalogo/piani/{code}', [AdminCatalogEditorController::class, 'planEdit'])->where('code', '[a-z][a-z0-9_]{1,39}')->name('platform.plans.edit');
        Route::get('catalogo/pacchetti/{code}', [AdminCatalogEditorController::class, 'addonEdit'])->where('code', '[a-z][a-z0-9_]{1,39}')->name('platform.addons.edit');
        Route::middleware('platform.staff:write')->group(function (): void {
            Route::post('catalogo/piani/{code}', [AdminCatalogEditorController::class, 'planSave'])->where('code', '[a-z][a-z0-9_]{1,39}')->name('platform.plans.save');
            Route::post('catalogo/pacchetti/{code}', [AdminCatalogEditorController::class, 'addonSave'])->where('code', '[a-z][a-z0-9_]{1,39}')->name('platform.addons.save');
            Route::post('catalogo/promozioni', [AdminCatalogEditorController::class, 'promosSave'])->name('platform.promos.save');
            Route::post('catalogo/condizioni', [AdminCatalogEditorController::class, 'termsSave'])->name('platform.terms.save');
        });
        Route::get('abbonamenti', [AdminSubscriptionsController::class, 'index'])->name('platform.subscriptions');
        // Associazioni e, nella scheda, gli interruttori delle funzioni per singola associazione.
        Route::get('associazioni', [AdminOrgsController::class, 'index'])->name('platform.orgs');
        Route::get('associazioni/funzioni.csv', [AdminOrgsController::class, 'export'])->name('platform.orgs.export');
        Route::get('associazioni/{org}', [AdminOrgsController::class, 'show'])->whereUuid('org')->name('platform.orgs.show');
        Route::post('associazioni/{org}/funzioni', [AdminOrgsController::class, 'saveFeatures'])->whereUuid('org')
            ->middleware(['platform.staff:write', 'throttle:30,1'])->name('platform.orgs.features');
        // Copia completa per il titolare (chiusura del servizio, o su sua richiesta): Core\Contracts\OwnerExports.
        Route::post('associazioni/{org}/copia-titolare', [AdminOrgsController::class, 'ownerExport'])->whereUuid('org')
            ->middleware(['platform.staff:write', 'throttle:10,1'])->name('platform.orgs.owner-export');
        // Le copie per i titolari, con stato e scadenza; la richiesta per tutte le associazioni (super amministratore).
        Route::get('copie-titolari', [AdminOwnerExportsController::class, 'index'])->name('platform.owner-exports');
        Route::post('copie-titolari/tutte', [AdminOwnerExportsController::class, 'prepareAll'])
            ->middleware(['platform.staff:write', 'throttle:3,1'])->name('platform.owner-exports.all');
        // Moderazione dei siti pubblicati (copyright e segnalazioni): sospendi e riattiva con il motivo.
        Route::get('moderazione-siti', [AdminSiteModerationController::class, 'index'])->name('platform.sites');
        Route::post('moderazione-siti/{org}/{site}/sospendi', [AdminSiteModerationController::class, 'suspend'])->whereUuid(['org', 'site'])
            ->middleware(['platform.staff:write', 'throttle:20,1'])->name('platform.sites.suspend');
        Route::post('moderazione-siti/{org}/{site}/riattiva', [AdminSiteModerationController::class, 'resume'])->whereUuid(['org', 'site'])
            ->middleware(['platform.staff:write', 'throttle:20,1'])->name('platform.sites.resume');
        Route::post('moderazione-siti/segnalazioni/{report}/gestita', [AdminSiteModerationController::class, 'handleReport'])->whereUuid('report')
            ->middleware(['platform.staff:write', 'throttle:20,1'])->name('platform.sites.report.handled');
        Route::get('moderazione-siti/script', [AdminSiteModulesController::class, 'index'])->name('platform.sites.modules');
        Route::post('moderazione-siti/script/{module}/approva', [AdminSiteModulesController::class, 'approve'])->whereUuid('module')
            ->middleware(['platform.staff:write', 'throttle:20,1'])->name('platform.sites.modules.approve');
        Route::post('moderazione-siti/script/{module}/rifiuta', [AdminSiteModulesController::class, 'reject'])->whereUuid('module')
            ->middleware(['platform.staff:write', 'throttle:20,1'])->name('platform.sites.modules.reject');
        Route::post('moderazione-siti/{org}/{site}/spegni-script', [AdminSiteModulesController::class, 'disable'])->whereUuid(['org', 'site'])
            ->middleware(['platform.staff:write', 'throttle:20,1'])->name('platform.sites.modules.disable');
        Route::get('impostazioni', [AdminSettingsController::class, 'show'])->name('platform.settings');
        Route::post('impostazioni', [AdminSettingsController::class, 'save'])->middleware('platform.staff:write')->name('platform.settings.save');
        // Copia esterna dei dump su SFTP (4/12/2026): destinazione, prova di collegamento, attivazione.
        Route::get('impostazioni/copia-esterna', [AdminExternalBackupController::class, 'show'])->name('platform.settings.external');
        Route::post('impostazioni/copia-esterna', [AdminExternalBackupController::class, 'save'])
            ->middleware('platform.staff:write')->name('platform.settings.external.save');
        Route::post('impostazioni/copia-esterna/prova', [AdminExternalBackupController::class, 'test'])
            ->middleware(['platform.staff:write', 'throttle:6,1'])->name('platform.settings.external.test');
        Route::post('impostazioni/copia-esterna/attiva', [AdminExternalBackupController::class, 'activate'])
            ->middleware('platform.staff:write')->name('platform.settings.external.activate');
        Route::get('registro', [AdminConsoleController::class, 'audit'])->name('platform.audit');
        // Conteggi d'uso del gestionale (7/12/2026): solo numeri aggregati, in sola lettura.
        Route::get('conteggi', [AdminUsageController::class, 'index'])->name('platform.usage');
        Route::get('conteggi.csv', [AdminUsageController::class, 'csv'])->name('platform.usage.csv');
        Route::get('conteggi/archivio/{month}', [AdminUsageController::class, 'archived'])->where('month', '\d{4}-\d{2}')->name('platform.usage.archived');
        Route::post('esci', [AdminLoginController::class, 'logout'])->name('platform.logout');
    });
});
