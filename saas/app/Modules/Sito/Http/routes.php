<?php

declare(strict_types=1);

use App\Modules\Sito\Http\Controllers\PublicSiteController;
use App\Modules\Sito\Http\Controllers\SiteBookingController;
use App\Modules\Sito\Http\Controllers\SiteModulesController;
use App\Modules\Sito\Http\Controllers\SiteReportController;
use App\Modules\Sito\Http\Controllers\SitesController;
use App\Modules\Sito\Http\Controllers\SiteServicesController;
use App\Modules\Sito\Services\ReservedPaths;
use Illuminate\Support\Facades\Route;

// Add-on «site»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:site', 'can:org.settings'])->prefix('gestionale')->group(static function (): void {
    Route::get('/sito', [SitesController::class, 'index'])->name('site.index');
    Route::post('/sito', [SitesController::class, 'store'])->name('site.store');
    Route::get('/sito/{site}', [SitesController::class, 'show'])->whereUuid('site')->name('site.show');
    Route::get('/sito/{site}/anteprima', [SitesController::class, 'preview'])->whereUuid('site')->name('site.preview');
    Route::put('/sito/{site}/testo', [SitesController::class, 'setText'])->whereUuid('site')->name('site.text');
    Route::put('/sito/{site}/blocco', [SitesController::class, 'setLocked'])->whereUuid('site')->name('site.lock');
    Route::put('/sito/{site}/immagine', [SitesController::class, 'setImage'])->whereUuid('site')->name('site.image.set');
    Route::put('/sito/{site}/questionario', [SitesController::class, 'setBrief'])->whereUuid('site')->name('site.brief');
    Route::post('/sito/{site}/rigenera', [SitesController::class, 'regenerate'])->whereUuid('site')->name('site.regenerate');
    Route::put('/sito/{site}/trasparenza', [SitesController::class, 'prepareTransparency'])->whereUuid('site')->name('site.transparency');
    Route::delete('/sito/{site}/trasparenza', [SitesController::class, 'removeTransparency'])->whereUuid('site')->name('site.transparency.off');
    Route::post('/sito/{site}/immagini', [SitesController::class, 'addImage'])->whereUuid('site')->name('site.image.add');
    Route::post('/sito/{site}/immagini/genera', [SitesController::class, 'generateImage'])->whereUuid('site')->name('site.image.generate');
    Route::get('/sito/{site}/immagini/{asset}', [SitesController::class, 'image'])->whereUuid(['site', 'asset'])->name('site.image');
    Route::delete('/sito/{site}/immagini/{asset}', [SitesController::class, 'removeImage'])->whereUuid(['site', 'asset'])->name('site.image.remove');
    Route::put('/sito/{site}/pubblica', [SitesController::class, 'publish'])->whereUuid('site')->name('site.publish');
    Route::put('/sito/{site}/dominio', [SitesController::class, 'setDomain'])->whereUuid('site')->name('site.domain');
    Route::put('/sito/{site}/statistiche', [SitesController::class, 'setStats'])->whereUuid('site')->name('site.stats');
    Route::put('/sito/{site}/whatsapp', [SitesController::class, 'setWhatsapp'])->whereUuid('site')->name('site.whatsapp');
    Route::put('/sito/{site}/colori', [SitesController::class, 'setColors'])->whereUuid('site')->name('site.colors');
    Route::post('/sito/{site}/percorso/proposte', [SitesController::class, 'proposeStructures'])->whereUuid('site')->name('site.wizard.propose');
    Route::put('/sito/{site}/percorso/feedback', [SitesController::class, 'structureFeedback'])->whereUuid('site')->name('site.wizard.feedback');
    Route::post('/sito/{site}/percorso/scelta', [SitesController::class, 'chooseStructure'])->whereUuid('site')->name('site.wizard.choose');
    Route::delete('/sito/{site}/percorso', [SitesController::class, 'leaveWizard'])->whereUuid('site')->name('site.wizard.leave');
    Route::post('/sito/{site}/blocchi', [SitesController::class, 'addBlock'])->whereUuid('site')->name('site.blocks.add');
    Route::delete('/sito/{site}/blocchi', [SitesController::class, 'removeBlock'])->whereUuid('site')->name('site.blocks.remove');
    Route::put('/sito/{site}/blocchi/sposta', [SitesController::class, 'moveBlock'])->whereUuid('site')->name('site.blocks.move');
    Route::put('/sito/{site}/blocchi/variante', [SitesController::class, 'setBlockVariant'])->whereUuid('site')->name('site.blocks.variant');
    Route::put('/sito/{site}/pagina', [SitesController::class, 'renamePage'])->whereUuid('site')->name('site.page.rename');
    Route::post('/sito/{site}/immagini/abbina', [SitesController::class, 'fillImages'])->whereUuid('site')->name('site.images.fill');
    Route::post('/sito/{site}/logo', [SitesController::class, 'setLogo'])->whereUuid('site')->name('site.logo.set');
    Route::delete('/sito/{site}/logo', [SitesController::class, 'removeLogo'])->whereUuid('site')->name('site.logo.remove');
    Route::put('/sito/{site}/servizi/{code}', [SiteServicesController::class, 'update'])->whereUuid('site')->where('code', '[a-z0-9_]{1,40}')->middleware('password.confirm')->name('site.service');
    Route::delete('/sito/{site}/servizi/{code}', [SiteServicesController::class, 'destroy'])->whereUuid('site')->where('code', '[a-z0-9_]{1,40}')->name('site.service.off');
    Route::post('/sito/{site}/moduli', [SiteModulesController::class, 'store'])->whereUuid('site')->middleware('password.confirm')->name('site.module');
    Route::delete('/sito/{site}/moduli/{module}', [SiteModulesController::class, 'withdraw'])->whereUuid(['site', 'module'])->name('site.module.withdraw');
    Route::put('/sito/{site}/moduli/{module}/accendi', [SiteModulesController::class, 'on'])->whereUuid(['site', 'module'])->middleware('password.confirm')->name('site.module.on');
    Route::put('/sito/{site}/moduli/{module}/spegni', [SiteModulesController::class, 'off'])->whereUuid(['site', 'module'])->name('site.module.off');
    Route::put('/sito/{site}/ritira', [SitesController::class, 'unpublish'])->whereUuid('site')->name('site.unpublish');
    Route::put('/sito/{site}/versioni/{version}/ripristina', [SitesController::class, 'restore'])->whereUuid(['site', 'version'])->name('site.restore');
});

// Il sito pubblicato, sulla radice del sottodominio (solo GET, senza sessione). Va registrato per ultimo: /area, i webhook e /dona
// restano delle loro rotte. I prefissi riservati non sono mai di un sito.
$domain = config('saas.members_domain');
Route::domain('{site}.'.(is_string($domain) ? $domain : 'associazionesemplice.it'))->middleware('throttle:240,1')
    ->where(['site' => ReservedPaths::sitePattern(), 'path' => ReservedPaths::routePattern()])
    ->get('/{path?}', [PublicSiteController::class, 'show'])->name('site.public');

// Segnalazione pubblica di un sito: sull'indirizzo dell'applicazione (i siti non hanno moduli), poche per indirizzo.
Route::middleware(['web', 'cookie-session'])->group(static function (): void {
    Route::get('/segnala/{site}', [SiteReportController::class, 'show'])->where('site', '[a-z0-9-]{3,63}')->name('site.report');
    Route::post('/segnala/{site}', [SiteReportController::class, 'store'])->where('site', '[a-z0-9-]{3,63}')->middleware('throttle:5,60')->name('site.report.send');
    // Prenotazione o iscrizione dal sito di chi non è socio (solo se Attività la offre).
    Route::get('/prenota/{site}/conferma/{token}', [SiteBookingController::class, 'confirmForm'])->where(['site' => '[a-z0-9-]{3,63}', 'token' => '[A-Za-z0-9_-]{16,200}'])->middleware('throttle:30,60')->name('site.booking.confirm');
    Route::post('/prenota/{site}/conferma/{token}', [SiteBookingController::class, 'confirm'])->where(['site' => '[a-z0-9-]{3,63}', 'token' => '[A-Za-z0-9_-]{16,200}'])->middleware('throttle:10,60');
    Route::get('/prenota/{site}/{activity}', [SiteBookingController::class, 'show'])->where('site', '[a-z0-9-]{3,63}')->whereUuid('activity')->middleware('throttle:60,60')->name('site.booking');
    Route::post('/prenota/{site}/{activity}', [SiteBookingController::class, 'store'])->where('site', '[a-z0-9-]{3,63}')->whereUuid('activity')->middleware('throttle:10,60');
});
