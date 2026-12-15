<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\AccessController;
use App\Modules\AreaSoci\Http\Controllers\ApplicationFeeController;
use App\Modules\AreaSoci\Http\Controllers\BankTransferController;
use App\Modules\AreaSoci\Http\Controllers\CardDesignController;
use App\Modules\AreaSoci\Http\Controllers\CourseRequestController;
use App\Modules\AreaSoci\Http\Controllers\DemoMemberEntryController;
use App\Modules\AreaSoci\Http\Controllers\DonationCampaignsController;
use App\Modules\AreaSoci\Http\Controllers\GroupBookingController;
use App\Modules\AreaSoci\Http\Controllers\MemberAreaController;
use App\Modules\AreaSoci\Http\Controllers\MemberChargeController;
use App\Modules\AreaSoci\Http\Controllers\MemberEventStaffController;
use App\Modules\AreaSoci\Http\Controllers\MemberLifeController;
use App\Modules\AreaSoci\Http\Controllers\MemberNoticesController;
use App\Modules\AreaSoci\Http\Controllers\MemberPaymentsController;
use App\Modules\AreaSoci\Http\Controllers\MemberRefundsController;
use App\Modules\AreaSoci\Http\Controllers\MemberResourcesController;
use App\Modules\AreaSoci\Http\Controllers\MemberStatementController;
use App\Modules\AreaSoci\Http\Controllers\PaymentSettingsController;
use App\Modules\AreaSoci\Http\Controllers\ProcessingFeesController;
use App\Modules\AreaSoci\Http\Controllers\PublicDonationController;
use App\Modules\AreaSoci\Http\Controllers\PushController;
use App\Modules\AreaSoci\Http\Controllers\PwaController;
use App\Modules\AreaSoci\Http\Controllers\StaffCardController;
use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Http\Controllers\TwoFactorController;
use App\Modules\AreaSoci\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

$domain = config('saas.members_domain');

// Area soci: https://<slug>.<dominio dei soci>/area. Il sito dell'associazione (pacchetto Sito) avrà il resto.
// Le stesse pagine rispondono anche sul dominio personalizzato dell'associazione (solo se verificato: lo decide
// `member-org`), con gli stessi indirizzi e i nomi preceduti da «custom.»: link e codice arrivano sullo stesso dominio.
$memberArea = function (): void {
    Route::get('/accesso', [AccessController::class, 'show'])->name('member.login');
    Route::post('/accesso', [AccessController::class, 'request'])->name('member.login.request');
    Route::post('/accesso/codice', [AccessController::class, 'code'])->name('member.login.code');
    // Solo demo (DemoEnvironment::memberEntryOpen): altrove il controller risponde 404. Nessun dato arriva dalla richiesta.
    Route::post('/accesso/demo', DemoMemberEntryController::class)->name('member.login.demo');
    Route::get('/entra/{token}', [AccessController::class, 'linkPage'])->where('token', '[A-Za-z0-9_-]{43}')->name('member.login.link');
    Route::post('/entra/{token}', [AccessController::class, 'link'])->where('token', '[A-Za-z0-9_-]{43}')->name('member.login.link.enter');
    Route::get('/verifica/{person}', [MemberAreaController::class, 'verify'])->whereUuid('person')->middleware('signed')->name('member.verify');
    // Verifica in due passaggi: il codice dopo il primo passaggio e il ripristino via email (telefono e codici di riserva persi).
    Route::get('/accesso/verifica', [TwoFactorController::class, 'codePage'])->name('member.tfa.code');
    Route::post('/accesso/verifica', [TwoFactorController::class, 'code'])->middleware('throttle:member-tfa')->name('member.tfa.code.check');
    Route::post('/accesso/verifica/ripristino', [TwoFactorController::class, 'requestReset'])->middleware('throttle:member-tfa-reset')->name('member.tfa.reset.request');
    Route::get('/verifica/ripristino/{token}', [TwoFactorController::class, 'resetPage'])->where('token', '[A-Za-z0-9_-]{43}')->name('member.tfa.reset');
    Route::post('/verifica/ripristino/{token}', [TwoFactorController::class, 'reset'])->where('token', '[A-Za-z0-9_-]{43}')->middleware('throttle:member-tfa')->name('member.tfa.reset.confirm');

    // App installabile (spenta di default): manifest, service worker e pagina offline, senza accesso. 404 se l'associazione non l'ha accesa.
    Route::get('/app.webmanifest', [PwaController::class, 'manifest'])->name('member.pwa.manifest');
    Route::get('/sw.js', [PwaController::class, 'worker'])->name('member.pwa.worker');
    Route::get('/offline', [PwaController::class, 'offline'])->name('member.pwa.offline');

    Route::middleware('member')->group(function (): void {
        Route::get('/', [MemberAreaController::class, 'card'])->name('member.home');
        Route::get('/tessera/pdf', [MemberAreaController::class, 'cardPdf'])->middleware('throttle:member-receipt')->name('member.card.pdf');
        Route::get('/profilo', [MemberAreaController::class, 'profile'])->name('member.profile');
        Route::post('/tessera/rigenera', [MemberAreaController::class, 'regenerateCard'])->middleware('throttle:10,10')->name('member.card.regenerate');
        Route::put('/profilo', [MemberAreaController::class, 'updateProfile'])->middleware('throttle:member-profile')->name('member.profile.update');
        Route::put('/profilo/consensi', [MemberAreaController::class, 'consent'])->middleware('throttle:30,10')->name('member.profile.consent');
        Route::get('/quote', [MemberAreaController::class, 'payments'])->name('member.payments');
        Route::get('/ricevute/{receipt}.pdf', [MemberAreaController::class, 'receipt'])->whereUuid('receipt')->middleware('throttle:member-receipt')->name('member.receipt');
        Route::get('/attestazione/{year}.pdf', [MemberStatementController::class, 'show'])->where('year', '20[0-9]{2}')->middleware('throttle:member-receipt')->name('member.statement');
        Route::get('/eventi', [MemberAreaController::class, 'events'])->name('member.events');
        Route::get('/calendario.ics', [MemberAreaController::class, 'calendar'])->middleware('throttle:member-receipt')->name('member.calendar');
        Route::get('/prenotazioni/{booking}/biglietto', [MemberAreaController::class, 'ticket'])->whereUuid('booking')->middleware('throttle:member-receipt')->name('member.events.ticket');
        Route::post('/eventi/{session}/prenota', [MemberAreaController::class, 'book'])->whereUuid('session')->middleware('throttle:member-book')->name('member.events.book')->middleware('member-rules');
        Route::post('/eventi/{session}/attesa', [MemberAreaController::class, 'waitlist'])->whereUuid('session')->middleware('throttle:member-book')->name('member.events.waitlist')->middleware('member-rules');
        Route::post('/prenotazioni/{booking}/annulla', [MemberAreaController::class, 'cancel'])->whereUuid('booking')->middleware('throttle:member-cancel')->name('member.events.cancel');
        Route::post('/prenotazioni/{booking}/sposta', [MemberAreaController::class, 'move'])->whereUuid('booking')->middleware('throttle:member-cancel')->name('member.events.move');
        // Prenotazione per più persone (riepilogo, poi conferma) e prenotazioni fatte da altri soci o per altri soci.
        Route::post('/eventi/{session}/gruppo', [GroupBookingController::class, 'preview'])->whereUuid('session')->middleware('throttle:member-book')->name('member.group.preview')->middleware('member-rules');
        Route::post('/eventi/{session}/gruppo/conferma', [GroupBookingController::class, 'confirm'])->whereUuid('session')->middleware('throttle:member-book')->name('member.group.confirm')->middleware('member-rules');
        Route::post('/prenotazioni/{booking}/cedi', [GroupBookingController::class, 'transfer'])->whereUuid('booking')->middleware('throttle:member-book')->name('member.group.transfer')->middleware('member-rules');
        Route::post('/eventi/gruppo/annulla', [GroupBookingController::class, 'cancelDraft'])->middleware('throttle:member-cancel')->name('member.group.cancel');
        Route::post('/prenotazioni/{booking}/non-partecipo', [GroupBookingController::class, 'decline'])->whereUuid('booking')->middleware('throttle:member-cancel')->name('member.group.decline');
        Route::post('/prenotazioni/{booking}/conferma', [GroupBookingController::class, 'confirmForMe'])->whereUuid('booking')->middleware('throttle:member-cancel')->name('member.group.accept');
        Route::post('/prenotazioni/{booking}/annulla-per-altri', [GroupBookingController::class, 'cancelForOther'])->whereUuid('booking')->middleware('throttle:member-cancel')->name('member.group.cancel-other');
        // Eventi che gestisci (staff dell'evento): spenti con SAAS_EVENT_STAFF, e 404 a chi non è referente o staff dell'evento.
        Route::get('/eventi-gestiti', [MemberEventStaffController::class, 'index'])->name('member.managed.events');
        Route::post('/eventi-gestiti/prenotazioni/{booking}/ingresso', [MemberEventStaffController::class, 'checkIn'])->whereUuid('booking')->middleware('throttle:member-book')->name('member.managed.checkin');
        Route::post('/eventi-gestiti/sul-posto', [MemberEventStaffController::class, 'walkIn'])->middleware('throttle:member-book')->name('member.managed.walk-in');
        Route::post('/eventi-gestiti/prenotazioni/{booking}/incassa', [MemberEventStaffController::class, 'collect'])->whereUuid('booking')->middleware('throttle:member-book')->name('member.managed.collect');
        Route::get('/corsi', [CourseRequestController::class, 'index'])->name('member.courses');
        Route::post('/corsi/{activity}/richiesta', [CourseRequestController::class, 'request'])->whereUuid('activity')->middleware('throttle:member-book')->name('member.courses.request')->middleware('member-rules');
        Route::post('/corsi/{activity}/turno', [CourseRequestController::class, 'bookSlot'])->whereUuid('activity')->middleware('throttle:member-book')->name('member.courses.slot')->middleware('member-rules');
        Route::post('/corsi/{activity}/ritirati', [CourseRequestController::class, 'withdraw'])->whereUuid('activity')->middleware('throttle:member-cancel')->name('member.courses.withdraw');
        Route::get('/avvisi', [MemberNoticesController::class, 'index'])->name('member.notices');
        Route::post('/avvisi', [MemberNoticesController::class, 'send'])->middleware('throttle:10,10')->name('member.notices.send');
        Route::post('/regolamento', [MemberAreaController::class, 'acceptRules'])->middleware('throttle:10,10')->name('member.rules.accept');
        Route::put('/profilo/prenotazioni-altri', [GroupBookingController::class, 'othersOption'])->middleware('throttle:member-profile')->name('member.group.option');
        Route::post('/scheda/{person}', [AccessController::class, 'switch'])->whereUuid('person')->name('member.switch');
        Route::post('/esci', [AccessController::class, 'logout'])->name('member.logout');
        Route::post('/esci-ovunque', [AccessController::class, 'logoutAll'])->name('member.logout.all');
        Route::post('/profilo/verifica/accendi', [TwoFactorController::class, 'start'])->middleware('throttle:member-tfa')->name('member.tfa.start');
        Route::post('/profilo/verifica/conferma', [TwoFactorController::class, 'confirm'])->middleware('throttle:member-tfa')->name('member.tfa.confirm');
        Route::post('/profilo/verifica/annulla', [TwoFactorController::class, 'cancel'])->middleware('throttle:member-tfa')->name('member.tfa.cancel');
        Route::post('/profilo/verifica/codici', [TwoFactorController::class, 'regenerate'])->middleware('throttle:member-tfa')->name('member.tfa.regenerate');
        Route::post('/profilo/verifica/spegni', [TwoFactorController::class, 'disable'])->middleware('throttle:member-tfa')->name('member.tfa.disable');
        // Notifiche push (spente di default): il socio le attiva su ogni suo dispositivo. 404 se l'associazione non le ha accese.
        Route::post('/notifiche', [PushController::class, 'subscribe'])->middleware('throttle:member-profile')->name('member.push.subscribe');
        Route::post('/notifiche/togli', [PushController::class, 'unsubscribe'])->middleware('throttle:member-profile')->name('member.push.unsubscribe');
        Route::post('/notifiche/prova', [PushController::class, 'test'])->middleware('throttle:member-tfa')->name('member.push.test');
        // Tessera nel telefono (spenta di default): 404 se l'associazione non l'ha accesa o non ha caricato i certificati.
        Route::get('/wallet/apple', [WalletController::class, 'apple'])->middleware('throttle:member-profile')->name('member.wallet.apple');
        Route::get('/wallet/google', [WalletController::class, 'google'])->middleware('throttle:member-profile')->name('member.wallet.google');
        Route::get('/risorse', [MemberResourcesController::class, 'index'])->name('member.resources');
        Route::post('/risorse/{resource}/prenota', [MemberResourcesController::class, 'book'])->whereUuid('resource')->middleware('throttle:member-book')->name('member.resources.book');
        Route::get('/risorse/prenotazioni/{reservation}/qr', [MemberResourcesController::class, 'ticket'])->whereUuid('reservation')->middleware('throttle:member-receipt')->name('member.resources.ticket');
        Route::post('/risorse/prenotazioni/{reservation}/annulla', [MemberResourcesController::class, 'cancel'])->whereUuid('reservation')->middleware('throttle:member-cancel')->name('member.resources.cancel');
        Route::post('/risorse/{resource}/lista-attesa', [MemberResourcesController::class, 'waitlistJoin'])->whereUuid('resource')->middleware('throttle:member-book')->name('member.resources.wait');
        Route::post('/risorse/{resource}/lista-attesa/esci', [MemberResourcesController::class, 'waitlistLeave'])->whereUuid('resource')->middleware('throttle:member-cancel')->name('member.resources.unwait');
        // Rimborsi spese dei volontari (E8b): spenti con SAAS_VOLUNTEER_REFUNDS (404).
        Route::get('/rimborsi', [MemberRefundsController::class, 'index'])->name('member.refunds');
        Route::post('/rimborsi', [MemberRefundsController::class, 'store'])->middleware('throttle:member-book')->name('member.refunds.store');
        Route::post('/rimborsi/{refund}/ritira', [MemberRefundsController::class, 'withdraw'])->whereUuid('refund')->middleware('throttle:member-cancel')->name('member.refunds.withdraw');
        Route::get('/rimborsi/{refund}/file', [MemberRefundsController::class, 'file'])->whereUuid('refund')->middleware('throttle:member-receipt')->name('member.refunds.file');
        // Vita associativa (add-on association_life): assemblee e deleghe, votazioni, convenzioni, documenti. 404 se l'add-on è spento.
        Route::get('/vita', [MemberLifeController::class, 'index'])->name('member.life');
        Route::post('/vita/assemblee/{assembly}/delega', [MemberLifeController::class, 'delegate'])->whereUuid('assembly')->middleware('throttle:member-book')->name('member.life.delegate');
        Route::post('/vita/assemblee/{assembly}/delega/revoca', [MemberLifeController::class, 'revoke'])->whereUuid('assembly')->middleware('throttle:member-cancel')->name('member.life.revoke');
        Route::post('/vita/votazioni/{poll}/voto', [MemberLifeController::class, 'vote'])->whereUuid('poll')->middleware('throttle:member-book')->name('member.life.vote');
        Route::get('/vita/convenzioni/{convention}/logo', [MemberLifeController::class, 'logo'])->whereUuid('convention')->middleware('throttle:member-receipt')->name('member.life.logo');
        Route::get('/vita/documenti/{document}', [MemberLifeController::class, 'document'])->whereUuid('document')->middleware('throttle:member-receipt')->name('member.life.document');
        Route::get('/crediti/qr/{code}', [MemberChargeController::class, 'show'])->where('code', '[a-f0-9]{24}')->name('member.charge');
        Route::post('/crediti/qr/{code}', [MemberChargeController::class, 'pay'])->where('code', '[a-f0-9]{24}')->middleware('throttle:member-book')->name('member.charge.pay');
        Route::get('/paga', [MemberPaymentsController::class, 'index'])->name('member.pay');
        Route::post('/crediti/mese', [MemberPaymentsController::class, 'payMonthInCoins'])->middleware('throttle:member-book')->name('member.pay.coins');
        Route::post('/paga', [MemberPaymentsController::class, 'checkout'])->middleware('throttle:20,10')->name('member.pay.checkout');
        Route::post('/bonifico/email', [BankTransferController::class, 'send'])->middleware('throttle:member-bank')->name('member.bank.email');
        Route::get('/pagamenti/{payment}/esito', [MemberPaymentsController::class, 'result'])->whereUuid('payment')->middleware('throttle:member-pay-result')->name('member.pay.result');
        Route::get('/pagamenti/{payment}/annullato', [MemberPaymentsController::class, 'cancelled'])->whereUuid('payment')->name('member.pay.cancelled');
    });
};

Route::domain('{org}.'.(is_string($domain) ? $domain : 'associazionesemplice.it'))->where(['org' => '[a-z0-9-]{3,40}'])
    ->middleware(['web', 'cookie-session', 'member-org'])->prefix('area')->group($memberArea);

Route::name('custom.')->domain('{host}')->where(['host' => '[a-z0-9]([a-z0-9.-]{2,251}[a-z0-9])?'])
    ->middleware(['web', 'cookie-session', 'member-org'])->prefix('area')->group($memberArea);

// Donazione pubblica, senza accesso e aperta anche ai non soci: pochi invii per indirizzo e per associazione.
// Come l'area soci, sessione nel cookie (marchio «cookie-session»): niente riga nel database per ogni visita.
Route::middleware(['web', 'cookie-session'])->group(function (): void {
    Route::get('/dona/{slug}', [PublicDonationController::class, 'show'])->name('donation.form');
    Route::post('/dona/{slug}', [PublicDonationController::class, 'store'])->middleware('throttle:donations')->name('donation.submit');
    Route::get('/dona/{slug}/{payment}/esito', [PublicDonationController::class, 'result'])->whereUuid('payment')->name('donation.result');
    Route::get('/dona/{slug}/{payment}/annullato', [PublicDonationController::class, 'cancelled'])->whereUuid('payment')->name('donation.cancelled');
    // Quota con la domanda di adesione: il link firmato arriva con l'email di ricevuta (opzione spenta di partenza).
    Route::get('/adesione/{slug}/quota/{token}', [ApplicationFeeController::class, 'show'])->where('token', '[0-9a-f.-]{70,90}')->name('application.pay');
    Route::post('/adesione/{slug}/quota/{token}', [ApplicationFeeController::class, 'pay'])->where('token', '[0-9a-f.-]{70,90}')->middleware('throttle:donations')->name('application.pay.submit');
    Route::get('/adesione/{slug}/quota/{token}/{payment}/esito', [ApplicationFeeController::class, 'result'])->where('token', '[0-9a-f.-]{70,90}')->whereUuid('payment')->name('application.pay.result');
    Route::get('/adesione/{slug}/quota/{token}/{payment}/annullato', [ApplicationFeeController::class, 'cancelled'])->where('token', '[0-9a-f.-]{70,90}')->whereUuid('payment')->name('application.pay.cancelled');
});

// Webhook di Stripe, sul sottodominio dell'associazione: niente sessione né CSRF, vale la firma.
Route::domain('{org}.'.(is_string($domain) ? $domain : 'associazionesemplice.it'))->where(['org' => '[a-z0-9-]{3,40}'])
    ->middleware(['member-org', 'throttle:120,1'])
    ->group(function (): void {
        Route::post('/area/webhook/stripe', [MemberPaymentsController::class, 'stripeWebhook'])->name('member.webhook.stripe');
        // Avviso di Satispay: senza sessione né CSRF; l'esito si rilegge da Satispay con la nostra firma.
        Route::match(['GET', 'POST'], '/area/webhook/satispay', [MemberPaymentsController::class, 'satispayCallback'])->name('member.webhook.satispay');
        // Avviso di SumUp: senza sessione né CSRF; l'esito si rilegge da SumUp con la chiave dell'associazione.
        Route::post('/area/webhook/sumup', [MemberPaymentsController::class, 'sumupCallback'])->name('member.webhook.sumup');
    });

// Gestionale: link d'accesso preparato dalla segreteria, uscita da tutti i dispositivi.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'package:member_area', 'can:people.edit'])->prefix('gestionale')->group(function (): void {
    Route::post('/soci/{person}/area-soci/link', [StaffLinkController::class, 'create'])->whereUuid('person')->name('member.staff.link');
    Route::post('/soci/{person}/area-soci/esci', [StaffLinkController::class, 'logoutAll'])->whereUuid('person')->name('member.staff.logout');
    Route::post('/soci/{person}/area-soci/verifica-spegni', [StaffLinkController::class, 'twoFactorOff'])->whereUuid('person')->middleware('throttle:10,1')->name('member.staff.tfa-off');
});

// Gestionale: tessera e codice QR di un socio.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'package:member_area', 'can:people.view'])->prefix('gestionale')->group(function (): void {
    Route::get('/soci/{person}/tessera', [StaffCardController::class, 'show'])->whereUuid('person')->name('member.staff.card');
    Route::get('/soci/{person}/tessera/pdf', [StaffCardController::class, 'pdf'])->whereUuid('person')->middleware('throttle:60,1')->name('member.staff.card.pdf');
    Route::post('/soci/{person}/tessera/rigenera', [StaffCardController::class, 'regenerate'])->whereUuid('person')->middleware(['can:people.edit', 'throttle:10,1'])->name('member.staff.card.regenerate');
});

// Gestionale: pagamenti online (impostazioni per chi gestisce l'associazione, elenco per la contabilità).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'package:member_area'])->prefix('gestionale')->group(function (): void {
    Route::get('/pagamenti-online', [PaymentSettingsController::class, 'index'])->middleware('can:accounting.view')->name('payments.online');
    Route::put('/pagamenti-online', [PaymentSettingsController::class, 'update'])->middleware(['can:org.settings', 'password.confirm'])->name('payments.online.update');
    Route::put('/pagamenti-online/bonifico', [BankTransferController::class, 'update'])->middleware(['can:org.settings', 'password.confirm'])->name('payments.bank.update');
    Route::put('/pagamenti-online/donazioni', [PaymentSettingsController::class, 'donations'])->middleware('can:org.settings')->name('payments.online.donations');
    Route::get('/pagamenti-online/raccolte', [DonationCampaignsController::class, 'index'])->middleware('can:org.settings')->name('payments.online.campaigns');
    Route::post('/pagamenti-online/raccolte', [DonationCampaignsController::class, 'save'])->middleware('can:org.settings')->name('payments.online.campaigns.save');
    Route::delete('/pagamenti-online/raccolte/{campaign}', [DonationCampaignsController::class, 'destroy'])->whereNumber('campaign')->middleware('can:org.settings')->name('payments.online.campaigns.delete');
    Route::get('/pagamenti-online/commissioni', [ProcessingFeesController::class, 'index'])->middleware('can:org.settings')->name('payments.online.fees');
    Route::put('/pagamenti-online/commissioni', [ProcessingFeesController::class, 'update'])->middleware('can:org.settings')->name('payments.online.fees.update');
    Route::post('/pagamenti-online/prova/{provider}', [PaymentSettingsController::class, 'test'])->whereIn('provider', ['stripe', 'paypal', 'satispay', 'sumup'])->middleware('can:org.settings')->name('payments.online.test');
    Route::post('/pagamenti-online/satispay/collega', [PaymentSettingsController::class, 'connectSatispay'])->middleware(['can:org.settings', 'password.confirm'])->name('payments.online.satispay');
    Route::post('/pagamenti-online/{payment}/controllato', [PaymentSettingsController::class, 'reviewed'])->whereUuid('payment')->middleware('can:accounting.edit')->name('payments.online.reviewed');
    Route::post('/pagamenti-online/{payment}/rimborso', [PaymentSettingsController::class, 'refund'])->whereUuid('payment')->middleware(['can:accounting.refund', 'password.confirm'])->name('payments.online.refund');
});

// Gestionale: App dei soci (add-on a sé, member_app): installazione sul telefono, notifiche e tessera nel telefono (Wallet). Senza l'add-on queste rotte non esistono (404).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'package:member_area', 'addon:member_app', 'can:org.settings'])->prefix('gestionale')->group(function (): void {
    Route::get('/area-soci/app', [PwaController::class, 'show'])->name('member.staff.pwa.show');
    Route::put('/area-soci/app', [PwaController::class, 'update'])->name('member.staff.pwa');
    Route::delete('/area-soci/app/chiavi', [PwaController::class, 'resetKeys'])->middleware('password.confirm')->name('member.staff.pwa.keys');
    Route::put('/area-soci/wallet', [WalletController::class, 'update'])->middleware('can:org.settings')->name('member.staff.wallet');
    Route::post('/area-soci/wallet/google', [WalletController::class, 'saveGoogle'])->middleware(['can:org.settings', 'password.confirm', 'throttle:10,1'])->name('member.staff.wallet.google');
    Route::delete('/area-soci/wallet', [WalletController::class, 'clear'])->middleware(['can:org.settings', 'password.confirm'])->name('member.staff.wallet.clear');
});

// Aspetto della tessera: colore, logo e sfondo scelti dall'associazione.
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'package:member_area', 'can:org.settings'])->prefix('gestionale/area-soci/tessera')->group(function (): void {
    Route::get('/', [CardDesignController::class, 'edit'])->name('member.staff.card-design');
    Route::post('/', [CardDesignController::class, 'update'])->middleware('throttle:20,1')->name('member.staff.card-design.save');
    Route::get('/anteprima', [CardDesignController::class, 'preview'])->middleware('throttle:30,1')->name('member.staff.card-design.preview');
});
