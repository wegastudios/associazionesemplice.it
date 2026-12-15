<?php

declare(strict_types=1);

use App\Modules\Attivita\Http\Controllers\ActivitiesController;
use App\Modules\Attivita\Http\Controllers\ActivitySiteController;
use App\Modules\Attivita\Http\Controllers\AttestatiController;
use App\Modules\Attivita\Http\Controllers\CalendarFeedController;
use App\Modules\Attivita\Http\Controllers\CancellationsController;
use App\Modules\Attivita\Http\Controllers\EntryController;
use App\Modules\Attivita\Http\Controllers\EventStaffController;
use App\Modules\Attivita\Http\Controllers\GuestInvitesController;
use App\Modules\Attivita\Http\Controllers\PublicRequestsController;
use App\Modules\Attivita\Http\Controllers\SessionsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'two-factor', 'operator'])->prefix('gestionale')->group(function (): void {
    Route::middleware('can:activities.view')->group(function (): void {
        Route::get('/attivita', [ActivitiesController::class, 'index'])->name('activities');
        Route::get('/attivita/{activity}', [ActivitiesController::class, 'show'])->whereUuid('activity')->name('activities.show');
        Route::get('/attivita/date/{session}', [SessionsController::class, 'show'])->whereUuid('session')->name('sessions.show');
        Route::get('/attivita/{activity}/presenze', [SessionsController::class, 'attendance'])->whereUuid('activity')->name('activities.attendance');
        Route::get('/attivita/{activity}/attestati', [AttestatiController::class, 'show'])->whereUuid('activity')->name('activities.attestati');
        Route::get('/attivita/{activity}/attestati/{attestato}.pdf', [AttestatiController::class, 'pdf'])->whereUuid(['activity', 'attestato'])->name('activities.attestati.pdf');
        Route::get('/calendario', [SessionsController::class, 'calendar'])->name('activities.calendar');
        Route::get('/attivita/ingresso', [EntryController::class, 'show'])->name('activities.entry');
    });

    // Giorni senza lezioni dell'associazione (patrono e chiusure): impostazione dell'associazione.
    Route::put('/attivita/giorni-senza-lezioni', [ActivitiesController::class, 'saveRedDays'])->middleware('can:org.settings')->name('activities.red-days');
    Route::post('/calendario/collegamento', [CalendarFeedController::class, 'toggle'])->middleware('can:org.settings')->name('activities.ical.toggle');
    Route::post('/calendario/collegamento/rigenera', [CalendarFeedController::class, 'regenerate'])->middleware('can:org.settings')->name('activities.ical.regenerate');
    // Termine predefinito per annullare o cambiare data negli eventi annullabili (impostazione dell'associazione).
    Route::put('/attivita/termine-annullamento', [ActivitiesController::class, 'saveCancelDefault'])->middleware('can:org.settings')->name('activities.cancel-default');
    // Ospiti da invitare ad associarsi (dal plugin, GuestInvite): elenco, «Fatto» e soglia di ingressi.
    Route::get('/attivita/ospiti-da-invitare', [GuestInvitesController::class, 'index'])->middleware('can:activities.view')->name('activities.guest-invites');
    Route::post('/attivita/ospiti-da-invitare/{person}/fatto', [GuestInvitesController::class, 'done'])->whereUuid('person')->middleware('can:people.edit')->name('activities.guest-invites.done');
    Route::put('/attivita/ospiti-da-invitare/soglia', [GuestInvitesController::class, 'saveLimit'])->middleware('can:org.settings')->name('activities.guest-invites.limit');
    // Richieste di posto dal sito dei non soci (dal plugin, EventRequests): la coda della segreteria. Con l'interruttore spento 404.
    Route::get('/attivita/richieste-dal-sito', [PublicRequestsController::class, 'index'])->middleware('can:activities.view')->name('activities.public-requests');
    Route::post('/attivita/richieste-dal-sito/{publicRequest}/approva', [PublicRequestsController::class, 'approve'])->whereUuid('publicRequest')->middleware('can:people.edit')->name('activities.public-requests.approve');
    Route::post('/attivita/richieste-dal-sito/{publicRequest}/rifiuta', [PublicRequestsController::class, 'reject'])->whereUuid('publicRequest')->middleware('can:people.edit')->name('activities.public-requests.reject');
    Route::put('/attivita/attestati/modello', [AttestatiController::class, 'saveTemplate'])->middleware('can:org.settings')->name('activities.attestati.template');

    Route::middleware(['can:people.edit', 'can:courses.manage'])->group(function (): void {
        Route::get('/attivita/nuova', [ActivitiesController::class, 'create'])->name('activities.create');
        Route::post('/attivita', [ActivitiesController::class, 'store'])->name('activities.store');
        Route::put('/attivita/{activity}', [ActivitiesController::class, 'update'])->whereUuid('activity')->name('activities.update');
        Route::post('/attivita/{activity}/orario/cambia', [ActivitiesController::class, 'changeCourseTime'])->whereUuid('activity')->name('activities.schedule.change');
        Route::post('/attivita/{activity}/date/orario', [SessionsController::class, 'changeTimes'])->whereUuid('activity')->name('sessions.change-times');
        Route::post('/attivita/{activity}/date/dividi-in-turni', [SessionsController::class, 'splitIntoSlots'])->whereUuid('activity')->name('sessions.split');
        Route::post('/attivita/{activity}/riproponi', [ActivitiesController::class, 'repropose'])->whereUuid('activity')->name('activities.repropose');
        Route::post('/attivita/{activity}/archivia', [ActivitiesController::class, 'archive'])->whereUuid('activity')->name('activities.archive');
        Route::post('/attivita/{activity}/iscrizioni', [ActivitiesController::class, 'enroll'])->whereUuid('activity')->name('activities.enroll');
        Route::post('/attivita/{activity}/date', [SessionsController::class, 'addDates'])->whereUuid('activity')->name('sessions.add');
        Route::put('/attivita/date/{session}', [SessionsController::class, 'update'])->whereUuid('session')->name('sessions.update');
        Route::post('/attivita/date/{session}/annulla', [SessionsController::class, 'cancel'])->whereUuid('session')->name('sessions.cancel');
        Route::post('/attivita/date/{session}/prenota', [SessionsController::class, 'book'])->whereUuid('session')->name('sessions.book');
        Route::post('/attivita/date/{session}/attesa', [SessionsController::class, 'waitlistJoin'])->whereUuid('session')->name('sessions.waitlist');
        Route::post('/attivita/date/{session}/attesa/{person}/esci', [SessionsController::class, 'waitlistLeave'])->whereUuid(['session', 'person'])->name('sessions.waitlist.leave');
        Route::post('/attivita/prenotazioni/{booking}/annulla', [SessionsController::class, 'cancelBooking'])->whereUuid('booking')->name('bookings.cancel');
        Route::post('/attivita/prenotazioni/{booking}/sposta', [SessionsController::class, 'moveBooking'])->whereUuid('booking')->name('bookings.move');
        Route::post('/attivita/prenotazioni/{booking}/cedi', [SessionsController::class, 'transferBooking'])->whereUuid('booking')->middleware('throttle:30,1')->name('bookings.transfer');
        Route::post('/attivita/{activity}/presenze', [SessionsController::class, 'saveAttendance'])->whereUuid('activity')->name('activities.attendance.save');
        Route::put('/attivita/{activity}/attestati', [AttestatiController::class, 'save'])->whereUuid('activity')->name('activities.attestati.save');
        Route::post('/attivita/ingresso', [EntryController::class, 'register'])->name('activities.entry.register');
        Route::post('/attivita/{activity}/attestati/rilascia', [AttestatiController::class, 'issue'])->whereUuid('activity')->name('activities.attestati.issue');
        Route::post('/attivita/{activity}/attestati/{attestato}/invia', [AttestatiController::class, 'send'])->whereUuid(['activity', 'attestato'])->middleware('throttle:20,1')->name('activities.attestati.send');
        // Cancellare un'iscrizione o una prenotazione con la sorte degli incassi (R2): se tocca i soldi serve anche il permesso dei rimborsi.
        Route::get('/attivita/{activity}/iscrizioni/{person}/cancella', [CancellationsController::class, 'show'])->whereUuid(['activity', 'person'])->name('activities.registration.cancel');
        Route::post('/attivita/{activity}/iscrizioni/{person}/cancella', [CancellationsController::class, 'cancel'])->whereUuid(['activity', 'person']);
        Route::get('/attivita/{activity}/annulla-attivita', [CancellationsController::class, 'showActivity'])->whereUuid('activity')->name('activities.cancel-all');
        Route::post('/attivita/{activity}/annulla-attivita', [CancellationsController::class, 'cancelActivity'])->whereUuid('activity');
        Route::get('/attivita/prenotazioni/{booking}/cancella', [CancellationsController::class, 'showBooking'])->whereUuid('booking')->name('bookings.cancel-full');
        Route::post('/attivita/prenotazioni/{booking}/cancella', [CancellationsController::class, 'cancelBooking'])->whereUuid('booking');
        Route::post('/attivita/{activity}/iscrizioni/{person}/chiudi', [ActivitiesController::class, 'unenroll'])->whereUuid(['activity', 'person'])->name('activities.unenroll');
        Route::post('/attivita/{activity}/iscrizioni/{person}/contributo', [ActivitiesController::class, 'enrollmentPrice'])->whereUuid(['activity', 'person'])->name('activities.enrollment.price');
        Route::post('/attivita/{activity}/iscrizioni/{person}/turno', [ActivitiesController::class, 'assignSlot'])->whereUuid(['activity', 'person'])->name('activities.slot.assign');
        Route::post('/attivita/{activity}/iscrizioni/{person}/turno/lezione', [ActivitiesController::class, 'bookSlot'])->whereUuid(['activity', 'person'])->name('activities.slot.book');
        Route::post('/attivita/{activity}/prove', [ActivitiesController::class, 'addTrial'])->whereUuid('activity')->name('activities.trials.add');
        Route::delete('/attivita/{activity}/prove/{trial}', [ActivitiesController::class, 'removeTrial'])->whereUuid(['activity', 'trial'])->name('activities.trials.remove');
        Route::post('/attivita/{activity}/lezioni/annulla', [ActivitiesController::class, 'cancelLesson'])->whereUuid('activity')->name('activities.lessons.cancel');
        Route::post('/attivita/{activity}/lezioni/sposta', [ActivitiesController::class, 'moveLesson'])->whereUuid('activity')->name('activities.lessons.move');
        Route::post('/attivita/{activity}/a-favore/{credit}/recupero', [ActivitiesController::class, 'setMakeup'])->whereUuid(['activity', 'credit'])->name('activities.credits.makeup');
        Route::delete('/attivita/{activity}/a-favore/{credit}/recupero', [ActivitiesController::class, 'clearMakeup'])->whereUuid(['activity', 'credit'])->name('activities.credits.makeup.clear');
        Route::post('/attivita/a-favore/scaduti/chiudi', [ActivitiesController::class, 'closeExpiredCredits'])->name('activities.credits.close-expired');
        Route::post('/attivita/{activity}/mesi/{month}/ricalcola', [ActivitiesController::class, 'recalcMonth'])->whereUuid('activity')->where('month', '\d{4}-(0[1-9]|1[0-2])')->name('activities.months.recalc');
        Route::post('/attivita/{activity}/lezioni/tieni', [ActivitiesController::class, 'keepLesson'])->whereUuid('activity')->name('activities.lessons.keep');
        Route::delete('/attivita/{activity}/lezioni/{exception}', [ActivitiesController::class, 'restoreLesson'])->whereUuid(['activity', 'exception'])->name('activities.lessons.restore');
        Route::post('/attivita/{activity}/richieste/{enrollmentRequest}/approva', [ActivitiesController::class, 'approveRequest'])->whereUuid(['activity', 'enrollmentRequest'])->name('activities.requests.approve');
        Route::post('/attivita/{activity}/richieste/gruppo/{group}/approva', [ActivitiesController::class, 'approveGroup'])->whereUuid('activity')->where('group', '[a-f0-9]{16}')->name('activities.requests.approve-group');
        Route::post('/attivita/{activity}/richieste/{enrollmentRequest}/rifiuta', [ActivitiesController::class, 'rejectRequest'])->whereUuid(['activity', 'enrollmentRequest'])->name('activities.requests.reject');
        // Staff dell'evento (dal plugin): i soci che gestiscono prenotati e ingressi dall'area soci. Con l'interruttore spento 404.
        Route::post('/attivita/{activity}/staff', [EventStaffController::class, 'add'])->whereUuid('activity')->name('activities.staff.add');
        Route::post('/attivita/{activity}/staff/{person}/cassa', [EventStaffController::class, 'cash'])->whereUuid(['activity', 'person'])->name('activities.staff.cash');
        Route::post('/attivita/{activity}/staff/{person}/togli', [EventStaffController::class, 'remove'])->whereUuid(['activity', 'person'])->name('activities.staff.remove');
    });

    // Incassi e spese scrivono in prima nota: servono anche i permessi della contabilità.
    Route::middleware(['can:people.edit', 'can:accounting.edit', 'can:accounting.income', 'can:courses.manage'])
        ->group(function (): void {
            Route::post('/attivita/{activity}/incassi', [ActivitiesController::class, 'collect'])->whereUuid('activity')->name('activities.collect');
            Route::post('/attivita/prenotazioni/{booking}/incassa', [SessionsController::class, 'collect'])->whereUuid('booking')->name('bookings.collect');
            Route::post('/attivita/ingresso/sul-posto', [EntryController::class, 'walkIn'])->name('activities.entry.walk-in');
            Route::post('/attivita/{activity}/a-favore/{credit}/restituisci', [ActivitiesController::class, 'refundCredit'])->whereUuid(['activity', 'credit'])->name('activities.credits.refund');
        });
    Route::middleware(['can:accounting.edit', 'can:accounting.expense'])
        ->post('/attivita/{activity}/spese', [ActivitiesController::class, 'expense'])->whereUuid('activity')->name('activities.expense');

    // «Sul sito» (add-on Sito): senza l'add-on queste rotte rispondono 404.
    Route::middleware(['addon:site', 'can:people.edit'])->group(function (): void {
        Route::post('/attivita/{activity}/sito', [ActivitySiteController::class, 'update'])->whereUuid('activity')->name('activities.site.update');
        Route::get('/attivita/{activity}/sito/locandina', [ActivitySiteController::class, 'poster'])->whereUuid('activity')->name('activities.site.poster');
    });
});

// Calendario abbonabile (Google, Apple, Outlook): senza accesso né sessione, solo con il codice segreto; poche richieste per indirizzo.
Route::get('/calendario/{slug}/{token}.ics', [CalendarFeedController::class, 'feed'])
    ->where(['slug' => '[a-z0-9-]{1,63}', 'token' => '[a-f0-9]{32}'])->middleware('throttle:60,1')->name('activities.ical');
