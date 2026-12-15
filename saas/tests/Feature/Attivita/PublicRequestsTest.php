<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Attivita\Mail\PublicRequestMail;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\PublicRequest;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\BookingTransferService;
use App\Modules\Attivita\Services\CourseSlotService;
use App\Modules\Attivita\Services\GuestInvites;
use App\Modules\Attivita\Services\PublicActivityService;
use App\Modules\Attivita\Services\PublicRequestService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\BankTransfer;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\Soci\Services\PeopleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Richieste di posto dal sito per chi non è socio (dal plugin, EventRequests). Dati inventati, data fissa.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-13 10:00:00'));
    config(['saas.public_requests.enabled' => true]);
    app()->forgetScopedInstances();
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Kappa');
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set('ente.email', 'segreteria@kappa.example'));
});

/** @return array{0: Activity, 1: string} evento sul sito aperto ai non soci e la sua data */
function publicRequestEvent(bool $approval = false, int $guestFee = 0, int $capacity = 5): array
{
    $a = app(ActivityService::class)->save(null, [
        'name' => 'Cena sociale', 'kind' => 'recurring', 'social_year' => now()->format('Y'), 'fee_cents' => $guestFee, 'hold_hours' => 24,
    ]);
    DB::table('app.activities')->where('id', $a->id)->update(['on_site' => true, 'site_requests' => true, 'site_approval' => $approval]);
    $s = app(SessionService::class);
    $s->addDates($a->id, now()->addDays(5)->toDateString(), null, false, '20:00', null, null, $capacity);

    return [$a->fresh() ?? $a, $s->sessions($a)[0]['id']];
}

/** @return array{first_name: string, last_name: string, email: string, phone: string, tax_code: string, birth_date: string} */
function publicApplicant(string $email = 'giuseppe@example.org'): array
{
    return ['first_name' => 'Giuseppe', 'last_name' => 'Verdi', 'email' => $email, 'phone' => '333 1234567', 'tax_code' => 'VRDGPP75B10F205B', 'birth_date' => '1975-02-10'];
}

it('con l\'interruttore spento la richiesta è chiusa', function (): void {
    config(['saas.public_requests.enabled' => false]);
    app()->forgetScopedInstances();
    $this->orgContext()->run($this->org->id, function (): void {
        [$a] = publicRequestEvent();
        $open = app(PublicRequests::class)->open($a->id);

        expect($open['open'])->toBeFalse()
            ->and($open['reason'])->not->toBeNull()
            ->and($open['dates'])->toBe([])
            ->and(app(PublicRequests::class)->confirm(str_repeat('a', 64)))->toBe(PublicRequests::INVALID);
    });
});

it('senza approvazione la conferma registra l\'ospite dal sito senza ospitante e lo prenota', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(guestFee: 1500);
        $open = app(PublicRequests::class)->open($a->id);
        expect($open['open'])->toBeTrue()
            ->and($open['dates'][0]['session_id'])->toBe($session)
            ->and($open['dates'][0]['free'])->toBe(5)
            ->and($open['fee_cents'])->toBe(1500)
            ->and($open['prepay'])->toBeTrue()
            ->and($open['fields'])->toBe(['tax_code', 'birth_date']);

        $token = app(PublicRequests::class)->request($a->id, $session, publicApplicant());
        expect(DB::table('app.session_bookings')->count())->toBe(0)
            ->and(app(PublicRequests::class)->confirm($token))->toBe(PublicRequests::BOOKED);

        $guest = Person::query()->where('email', 'giuseppe@example.org')->sole();
        expect($guest->type->value)->toBe('guest')
            ->and($guest->via_site)->toBeTrue()
            ->and($guest->host_person_id)->toBeNull()
            ->and(DB::table('app.session_bookings')->where('session_id', $session)->where('person_id', $guest->id)->value('status'))->toBe('booked')
            ->and(DB::table('app.public_requests')->value('status'))->toBe('booked')
            ->and(DB::table('app.public_requests')->value('deadline'))->not->toBeNull();

        // Un secondo clic sullo stesso collegamento non prenota due volte.
        expect(app(PublicRequests::class)->confirm($token))->toBe(PublicRequests::BOOKED)
            ->and(DB::table('app.session_bookings')->count())->toBe(1);

        // Nel registro niente dati personali.
        $log = json_encode(DB::table('audit.log')->where('action', 'like', 'public_request.%')->pluck('details')->all(), JSON_THROW_ON_ERROR);
        expect($log)->not->toContain('Verdi')->not->toContain('giuseppe@')->not->toContain('VRDGPP');

        // La segreteria può salvare la scheda dell'ospite senza socio ospitante.
        app(PeopleService::class)->update($guest->id, ['first_name' => 'Giuseppe', 'phone' => '333 7654321']);
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => $m->subject === 'Prenotazione: Cena sociale'
        && str_contains(implode(' ', $m->lines), '24 ore') && str_contains(implode(' ', $m->lines), 'segreteria@kappa.example'));
});

it('con l\'approvazione resta in attesa finché la segreteria non approva', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(approval: true);
        $service = app(PublicRequestService::class);
        $token = $service->request($a->id, $session, publicApplicant());

        expect($service->confirm($token))->toBe(PublicRequests::PENDING)
            ->and(DB::table('app.session_bookings')->count())->toBe(0)
            ->and($service->pendingCount())->toBe(1);
        $row = $service->pending()[0];
        expect($row['name'])->toBe('Giuseppe Verdi')
            ->and($row['member'])->toBeNull();

        expect($service->approve($row['id']))->toContain('Richiesta approvata')
            ->and(DB::table('app.public_requests')->value('status'))->toBe('booked')
            ->and(DB::table('app.session_bookings')->where('session_id', $session)->value('status'))->toBe('booked')
            ->and(DB::table('app.public_requests')->value('deadline'))->toBeNull() // gratuito: nessun termine
            ->and($service->pendingCount())->toBe(0);
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => str_starts_with($m->subject, 'Richiesta di partecipazione da approvare'));
});

it('il codice fiscale di un socio non prenota e non lo dice a chi chiede', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent();
        Person::create(['first_name' => 'Mario', 'last_name' => 'Rossi', 'tax_code' => 'RSSMRA80A01H501U']);
        $service = app(PublicRequestService::class);
        $token = $service->request($a->id, $session, ['tax_code' => 'RSSMRA80A01H501U', 'birth_date' => '1980-01-01'] + publicApplicant());

        expect($service->confirm($token))->toBe(PublicRequests::PENDING)
            ->and(DB::table('app.session_bookings')->count())->toBe(0)
            ->and($service->pending()[0]['member'])->toBe('Mario Rossi');

        $id = $service->pending()[0]['id'];
        expect(fn () => $service->approve($id))->toThrow(ActivityError::class, 'socio Mario Rossi');
        expect($service->reject($id))->toContain('rifiutata')
            ->and(DB::table('app.public_requests')->value('status'))->toBe('rejected');
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => str_contains(implode(' ', $m->lines), 'codice fiscale del socio Mario Rossi'));
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => str_contains(implode(' ', $m->lines), 'purtroppo la tua richiesta'));
});

it('un collegamento sconosciuto, malformato o scaduto non vale', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent();
        $service = app(PublicRequestService::class);
        $token = $service->request($a->id, $session, publicApplicant());

        expect($service->confirm(str_repeat('b', 64)))->toBe(PublicRequests::INVALID)
            ->and($service->confirm('corto'))->toBe(PublicRequests::INVALID)
            ->and($service->confirm($token.'!'))->toBe(PublicRequests::INVALID);

        $this->travel(25)->hours();
        expect($service->confirm($token))->toBe(PublicRequests::INVALID)
            ->and(DB::table('app.session_bookings')->count())->toBe(0);
    });
});

it('rifiuta i dati non validi e i minorenni', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent();
        $service = app(PublicRequestService::class);

        expect(fn () => $service->request($a->id, $session, ['tax_code' => 'ABC'] + publicApplicant()))->toThrow(ActivityError::class, 'codice fiscale');
        expect(fn () => $service->request($a->id, $session, ['birth_date' => '2015-01-01'] + publicApplicant()))->toThrow(ActivityError::class, 'maggiorenne');
        expect(fn () => $service->request($a->id, null, publicApplicant()))->toThrow(ActivityError::class, 'Scegli una delle date');
        expect(DB::table('app.public_requests')->count())->toBe(0);
    });
});

it('la coda ha un tetto e una stessa email non chiede troppi posti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(capacity: 50);
        app(OrgSettings::class)->set(PublicRequestService::MAX, 2);
        $service = app(PublicRequestService::class);
        $service->request($a->id, $session, publicApplicant('uno@example.org'));
        $service->request($a->id, $session, publicApplicant('due@example.org'));

        expect(fn () => $service->request($a->id, $session, publicApplicant('tre@example.org')))->toThrow(ActivityError::class, 'non possiamo ricevere altre richieste');

        app(OrgSettings::class)->set(PublicRequestService::MAX, 100);
        foreach (range(1, 19) as $i) {
            $service->request($a->id, $session, publicApplicant('uno@example.org'));
        }
        expect(fn () => $service->request($a->id, $session, publicApplicant('uno@example.org')))->toThrow(ActivityError::class, 'molti posti');
    });
});

it('il lavoro orario libera il posto non pagato dopo il termine e cancella le richieste mai confermate', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(guestFee: 1500);
        $service = app(PublicRequestService::class);
        $token = $service->request($a->id, $session, publicApplicant());
        expect($service->confirm($token))->toBe(PublicRequests::BOOKED);
        $service->request($a->id, $session, publicApplicant('mai@example.org')); // mai confermata

        expect($service->run()['released'])->toBe(0); // il termine non è passato
        $this->travel(25)->hours();
        expect($service->run(dry: true)['released'])->toBe(1)
            ->and(DB::table('app.session_bookings')->value('status'))->toBe('booked');

        $done = $service->run();
        expect($done['released'])->toBe(1)
            ->and($done['unconfirmed'])->toBe(1)
            ->and(DB::table('app.session_bookings')->value('status'))->toBe('cancelled')
            ->and(DB::table('app.public_requests')->count())->toBe(1)
            ->and(DB::table('app.public_requests')->value('status'))->toBe('expired')
            ->and($service->run()['released'])->toBe(0);

        // Dopo 30 giorni la richiesta chiusa si cancella (contiene dati personali).
        $this->travel(31)->days();
        expect($service->run()['purged'])->toBe(1)
            ->and(DB::table('app.public_requests')->count())->toBe(0);
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => $m->subject === 'Posto liberato: Cena sociale');
});

it('la coda della segreteria esiste solo con l\'interruttore acceso', function (): void {
    $anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $anna, OrgRole::Owner);

    $this->actingAs($anna)->get('/gestionale/attivita/richieste-dal-sito')->assertOk();

    config(['saas.public_requests.enabled' => false]);
    app()->forgetScopedInstances();
    $this->actingAs($anna)->get('/gestionale/attivita/richieste-dal-sito')->assertNotFound();
});

/** @return array{first_name: string, last_name: string, tax_code: string, birth_date: string} un'altra persona, maggiorenne */
function publicCompanion(): array
{
    return ['first_name' => 'Chiara', 'last_name' => 'Bianchi', 'tax_code' => 'BNCLRA85M41H501Z', 'birth_date' => '1985-08-01'];
}

/** @return array{first_name: string, last_name: string, tax_code: string, birth_date: string} un'altra persona, minorenne */
function publicMinor(): array
{
    return ['first_name' => 'Gianni', 'last_name' => 'Bianchi', 'tax_code' => 'BNCGNN12B02F205J', 'birth_date' => '2012-02-02'];
}

/**
 * Corso mensile sul sito aperto ai non soci: 40 € i soci, 50 € gli ospiti, lunedì e mercoledì.
 *
 * @param  array<string, mixed>  $over
 */
function publicRequestCourse(array $over = []): Activity
{
    $a = app(ActivityService::class)->save(null, $over + [
        'name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(), 'billing' => 'monthly',
        'fee_cents' => 4000, 'guest_fee_cents' => 5000, 'weekdays' => [1, 3], 'first_month' => 'full', 'hold_hours' => 24,
    ]);
    DB::table('app.activities')->where('id', $a->id)->update(['on_site' => true, 'site_requests' => true]);

    return $a->fresh() ?? $a;
}

it('per più persone prenota tutti insieme e paga chi ha scritto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(guestFee: 1500);
        $service = app(PublicRequestService::class);
        expect($service->open($a->id)['max_seats'] ?? null)->toBe(PublicRequests::MAX_SEATS);

        $empty = ['first_name' => '', 'last_name' => '', 'tax_code' => '', 'birth_date' => ''];
        $token = $service->request($a->id, $session, ['companions' => [publicCompanion(), $empty, publicMinor()], 'guardian_ok' => true, 'adults_ok' => true] + publicApplicant());
        expect(DB::table('app.public_requests')->value('seats'))->toBe(3)
            ->and((string) DB::table('app.public_requests')->value('applicant_enc'))->not->toContain('Chiara')
            ->and($service->confirm($token))->toBe(PublicRequests::BOOKED)
            ->and($service->confirm($token))->toBe(PublicRequests::BOOKED); // doppia conferma: nessun altro posto

        $writer = Person::query()->where('last_name', 'Verdi')->sole();
        $minor = Person::query()->where('first_name', 'Gianni')->sole();
        $bookings = DB::table('app.session_bookings')->where('session_id', $session)->where('status', 'booked')->get();
        expect($bookings)->toHaveCount(3)
            ->and($bookings->where('person_id', '!=', $writer->id)->pluck('booked_by')->unique()->values()->all())->toBe([$writer->id])
            ->and($minor->type->value)->toBe('guest')
            ->and(DB::table('app.public_request_people')->count())->toBe(2)
            ->and(DB::table('app.current_consents')->where('person_id', $minor->id)->where('channel', 'privacy')->value('given_by_person_id'))->toBe($writer->id)
            ->and(DB::table('app.current_consents')->where('person_id', Person::query()->where('first_name', 'Chiara')->value('id'))->count())->toBe(0);

        $log = json_encode(DB::table('audit.log')->where('action', 'like', 'public_request.%')->pluck('details')->all(), JSON_THROW_ON_ERROR);
        expect($log)->toContain('guardian')->toContain('adults_notice')->not->toContain('Bianchi')->not->toContain('BNCGNN')->not->toContain('Verdi');

        // Non pagato entro il termine: tornano liberi tutti e tre i posti.
        $this->travel(25)->hours();
        expect($service->run()['released'])->toBe(1)
            ->and(DB::table('app.session_bookings')->where('status', 'booked')->count())->toBe(0)
            ->and(DB::table('app.public_requests')->value('status'))->toBe('expired');
        $this->travel(31)->days();
        expect($service->run()['purged'])->toBe(1)
            ->and(DB::table('app.public_request_people')->count())->toBe(0);
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => $m->subject === 'Prenotazione: Cena sociale'
        && str_contains(implode(' ', $m->lines), 'i 3 posti') && str_contains(implode(' ', $m->lines), '45,00'));
});

it('un posto pagato e poi ceduto conta come pagato: gli altri del gruppo restano', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(guestFee: 1500);
        $service = app(PublicRequestService::class);
        $service->confirm($service->request($a->id, $session, ['companions' => [publicCompanion()], 'adults_ok' => true] + publicApplicant()));
        $booking = DB::table('app.public_requests')->value('booking_id');
        app(SessionService::class)->collect($booking, Account::query()->sole()->id, '2026-05-13', null, null);
        $taker = Person::create(['type' => 'founder', 'first_name' => 'Anna', 'last_name' => 'Rossi', 'card_number' => '11'])->id;
        app(BookingTransferService::class)->byStaff($booking, $taker, null);

        $this->travel(25)->hours();
        expect($service->run()['released'])->toBe(0)
            ->and(DB::table('app.session_bookings')->where('status', 'booked')->count())->toBe(2)
            ->and(DB::table('app.public_requests')->value('status'))->toBe('booked')
            ->and(DB::table('app.public_requests')->value('deadline'))->toBeNull();
    });
});

it('se i posti non bastano per tutti non si prenota nessuno', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(capacity: 2);
        $service = app(PublicRequestService::class);
        $three = ['companions' => [publicCompanion(), publicMinor()], 'guardian_ok' => true, 'adults_ok' => true] + publicApplicant();
        expect(fn () => $service->request($a->id, $session, $three))->toThrow(ActivityError::class, 'ne restano 2');
        expect(DB::table('app.public_requests')->count())->toBe(0);

        // I posti c'erano alla richiesta ma non più alla conferma.
        $token = $service->request($a->id, $session, ['companions' => [publicCompanion()], 'adults_ok' => true] + publicApplicant());
        $member = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        app(SessionService::class)->book($session, $member->id);
        expect($service->confirm($token))->toBe(PublicRequests::INVALID)
            ->and(DB::table('app.session_bookings')->count())->toBe(1)
            ->and(Person::query()->where('type', 'guest')->count())->toBe(0)
            ->and(DB::table('app.public_requests')->value('status'))->toBe('expired');
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => str_contains(implode(' ', $m->lines), 'non bastano per tutte le persone'));
});

it('per più persone rifiuta i dati incompleti, i minorenni senza dichiarazione, i doppioni e i troppi posti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(capacity: 50);
        $service = app(PublicRequestService::class);
        $ask = fn (array $companions, array $more = []): string => $service->request($a->id, $session, ['companions' => $companions] + $more + publicApplicant());

        expect(fn () => $ask([publicMinor()]))->toThrow(ActivityError::class, 'genitore o tutore');
        expect(fn () => $ask([publicMinor()], ['guardian_ok' => false]))->toThrow(ActivityError::class, 'genitore o tutore');
        // Gli altri adulti: la dichiarazione serve ogni volta; per soli minorenni no.
        expect(fn () => $ask([publicCompanion()]))->toThrow(ActivityError::class, 'gli altri adulti');
        expect(fn () => $ask([publicCompanion(), publicMinor()], ['guardian_ok' => true, 'adults_ok' => false]))->toThrow(ActivityError::class, 'gli altri adulti');
        expect(fn () => $ask([['tax_code' => 'ABC'] + publicCompanion()]))->toThrow(ActivityError::class, 'Altra persona 1');
        expect(fn () => $ask([['birth_date' => ''] + publicCompanion()]))->toThrow(ActivityError::class, 'Altra persona 1');
        expect(fn () => $ask([['tax_code' => publicApplicant()['tax_code']] + publicCompanion()]))->toThrow(ActivityError::class, 'due volte');

        app(PublicActivityService::class)->update($a->id, true, null, true, false, 2);
        expect(app(PublicActivityService::class)->settings($a->id)['requests']['max_seats'] ?? null)->toBe(2)
            ->and($service->open($a->id)['max_seats'] ?? null)->toBe(2);
        expect(fn () => $ask([publicCompanion(), publicMinor()], ['guardian_ok' => true]))->toThrow(ActivityError::class, 'al massimo 2 posti');
        expect(DB::table('app.public_requests')->count())->toBe(0);
    });
});

it('un socio tra le altre persone manda tutta la richiesta alla segreteria, senza dirlo a chi scrive', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent();
        Person::create(['first_name' => 'Chiara', 'last_name' => 'Bianchi', 'tax_code' => 'BNCLRA85M41H501Z']);
        $service = app(PublicRequestService::class);
        $token = $service->request($a->id, $session, ['companions' => [publicCompanion()], 'adults_ok' => true] + publicApplicant());

        expect($service->confirm($token))->toBe(PublicRequests::PENDING)
            ->and(DB::table('app.session_bookings')->count())->toBe(0)
            ->and(Person::query()->where('type', 'guest')->count())->toBe(0);
        $row = $service->pending()[0];
        expect($row['member'])->toBe('Chiara Bianchi')
            ->and($row['others'])->toBe(['Chiara Bianchi'])
            ->and($row['seats'])->toBe(2);
        expect(fn () => $service->approve($row['id']))->toThrow(ActivityError::class, 'socio Chiara Bianchi');
        expect($service->pendingCount())->toBe(1);
    });
});

it('un ospite oltre il limite di partecipazioni è invitato ad associarsi', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(OrgSettings::class)->set(GuestInvites::LIMIT, 1);
        $service = app(PublicRequestService::class);
        [$first, $one] = publicRequestEvent();
        expect($service->confirm($service->request($first->id, $one, publicApplicant())))->toBe(PublicRequests::BOOKED);

        // Scrive lui, dalla sua email: legge il motivo.
        [$second, $two] = publicRequestEvent();
        $service->confirm($service->request($second->id, $two, publicApplicant()));
        expect(DB::table('app.session_bookings')->count())->toBe(1)
            ->and(DB::table('app.public_requests')->where('session_id', $two)->value('status'))->toBe('rejected');

        // Da un'altra email non si dice nulla: decide la segreteria, che non può prenotarlo come ospite.
        expect($service->confirm($service->request($second->id, $two, publicApplicant('altra@example.org'))))->toBe(PublicRequests::PENDING);
        $row = $service->pending()[0];
        expect($row['join'])->toBe('Giuseppe Verdi (1 volta)');
        expect(fn () => $service->approve($row['id']))->toThrow(ActivityError::class, 'limite di partecipazioni');
        expect($service->reject($row['id']))->toContain('rifiutata');

        // Se per gli ospiti il contributo è più alto, il limite non vale.
        DB::table('app.activities')->where('id', $second->id)->update(['guest_fee_cents' => 2000]);
        expect($service->confirm($service->request($second->id, $two, publicApplicant())))->toBe(PublicRequests::BOOKED);
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => str_contains(implode(' ', $m->lines), 'Hai già partecipato 1 volta come ospite'));
});

it('l\'iscrizione a un corso passa sempre dalla segreteria e parte dal mese in corso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $a = publicRequestCourse();
        $service = app(PublicRequestService::class);
        $open = $service->open($a->id);
        expect($open['open'])->toBeTrue()
            ->and($open['kind'])->toBe('course')
            ->and($open['dates'])->toBe([])
            ->and($open['approval'])->toBeTrue()
            ->and($open['fee_cents'])->toBe(5000)
            ->and($open['fee_unit'] ?? null)->toBe('al mese')
            ->and($open['max_seats'] ?? null)->toBe(1);

        expect(fn () => $service->request($a->id, null, ['companions' => [publicMinor()], 'guardian_ok' => true] + publicApplicant()))->toThrow(ActivityError::class, 'una persona sola');

        $token = $service->request($a->id, null, publicApplicant());
        expect($service->confirm($token))->toBe(PublicRequests::PENDING)
            ->and($service->confirm($token))->toBe(PublicRequests::PENDING)
            ->and(DB::table('app.enrollments')->count())->toBe(0);
        $row = $service->pending()[0];
        expect($row['course'])->toBeTrue()->and($row['activity'])->toBe('Yoga');

        expect($service->approve($row['id']))->toContain('iscritta al corso come ospite');
        $e = DB::table('app.enrollments')->where('activity_id', $a->id)->sole();
        expect($e->start_month)->toBe('2026-05')
            ->and(Person::query()->whereKey($e->person_id)->value('via_site'))->toBeTrue()
            ->and(DB::table('app.public_requests')->value('enrollment_id'))->toBe($e->id)
            ->and(DB::table('app.public_requests')->value('deadline'))->not->toBeNull();
        expect(fn () => $service->approve($row['id']))->not->toThrow(ActivityError::class); // già gestita: non iscrive due volte
        expect(DB::table('app.enrollments')->count())->toBe(1);

        // Senza pagamento entro il termine l'iscrizione si cancella.
        $this->travel(25)->hours();
        expect($service->run()['released'])->toBe(1)
            ->and(DB::table('app.enrollments')->value('cancelled_at'))->not->toBeNull()
            ->and(DB::table('app.public_requests')->value('status'))->toBe('expired');
    });
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => $m->subject === 'Iscrizione: Yoga' && str_contains(implode(' ', $m->lines), 'maggio 2026') && str_contains(implode(' ', $m->lines), '50,00'));
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => $m->subject === 'Iscrizione annullata: Yoga');
});

it('l\'iscrizione pagata dopo l\'approvazione resta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $a = publicRequestCourse();
        $service = app(PublicRequestService::class);
        $service->confirm($service->request($a->id, null, publicApplicant()));
        $service->approve($service->pending()[0]['id']);
        $person = DB::table('app.enrollments')->value('person_id');
        app(ActivityService::class)->collect($a->id, $person, Account::query()->sole()->id, '2026-05-13', ['2026-05']);

        $this->travel(25)->hours();
        expect($service->run()['released'])->toBe(0)
            ->and(DB::table('app.enrollments')->value('cancelled_at'))->toBeNull()
            ->and(DB::table('app.public_requests')->value('deadline'))->toBeNull();
    });
});

it('un corso finito o archiviato non accetta richieste e quelle in attesa si chiudono', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $a = publicRequestCourse();
        $service = app(PublicRequestService::class);
        $service->confirm($service->request($a->id, null, publicApplicant()));

        DB::table('app.activities')->where('id', $a->id)->update(['starts_on' => '2026-05-01', 'ends_on' => '2026-05-12']); // finito ieri
        expect($service->open($a->id)['open'])->toBeFalse();
        expect(fn () => $service->request($a->id, null, publicApplicant()))->toThrow(ActivityError::class, 'questo corso');
        expect($service->approve($service->pending()[0]['id']))->toContain('non si può più accogliere')
            ->and(DB::table('app.enrollments')->count())->toBe(0)
            ->and(DB::table('app.public_requests')->value('status'))->toBe('rejected');
    });
});

it('per un corso a turno fisso si sceglie il turno, assegnato all\'approvazione se è ancora libero', function (): void {
    app(Features::class)->set($this->org->id, Feature::Shifts, FeatureSetting::On, null);
    $this->orgContext()->run($this->org->id, function (): void {
        $a = publicRequestCourse(['name' => 'Ceramica', 'slot_minutes' => 30, 'slot_mode' => 'single', 'schedule' => [
            ['day' => 1, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
            ['day' => 3, 'start' => '18:00', 'end' => '19:00', 'from' => null, 'until' => null],
        ]]);
        $service = app(PublicRequestService::class);
        expect(array_column($service->open($a->id)['slots'] ?? [], 'key'))->toBe(['1|18:00', '1|18:30', '3|18:00', '3|18:30']);
        expect(fn () => $service->request($a->id, null, ['slot' => '2|10:00'] + publicApplicant()))->toThrow(ActivityError::class, 'turno scelto');

        $service->confirm($service->request($a->id, null, ['slot' => '3|18:30'] + publicApplicant()));
        $row = $service->pending()[0];
        expect($row['slot'])->toContain('18:30');
        $service->approve($row['id']);
        $person = DB::table('app.enrollments')->value('person_id');
        expect(app(CourseSlotService::class)->fixedNext($a->id, $person)?->slot_start)->toBe('18:30');
    });
});

it('una stessa connessione non chiede troppi posti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent(capacity: 100);
        $service = app(PublicRequestService::class);
        foreach (range(1, PublicRequestService::SEATS_PER_IP) as $i) {
            $service->request($a->id, $session, ['ip' => '203.0.113.7'] + publicApplicant("p{$i}@example.org"));
        }
        expect(fn () => $service->request($a->id, $session, ['ip' => '203.0.113.7'] + publicApplicant('altra@example.org')))->toThrow(ActivityError::class, 'Da questa connessione');
        expect($service->request($a->id, $session, ['ip' => '203.0.113.8'] + publicApplicant('altra@example.org')))->toBeString();
    });
});

it('con il bonifico attivo l\'email dice i due passi e le coordinate dell\'associazione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(OrgSettings::class)->set(BankTransfer::ENABLED, true);
        app(OrgSettings::class)->set(BankTransfer::ACCOUNTS, (string) json_encode([['holder' => 'Polisportiva Kappa', 'iban' => 'IT60X0542811101000000123456']]));
        $service = app(PublicRequestService::class);
        [$a, $session] = publicRequestEvent(guestFee: 1500);
        expect($service->confirm($service->request($a->id, $session, publicApplicant())))->toBe(PublicRequests::BOOKED);

        $course = publicRequestCourse();
        $service->confirm($service->request($course->id, null, publicApplicant('corso@example.org')));
        $service->approve($service->pending()[0]['id']);
    });
    $bank = static fn (PublicRequestMail $m, string ...$texts): bool => collect([...$texts, 'Intestato a: Polisportiva Kappa', 'IBAN: IT60 X054 2811 1010 0000 0123 456',
        'manda la ricevuta del bonifico alla segreteria (segreteria@kappa.example)', '24 ore'])->every(fn (string $t): bool => str_contains(implode("\n", $m->lines), $t));
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => $m->subject === 'Prenotazione: Cena sociale'
        && $bank($m, 'bonifico istantaneo di 15,00', 'Causale: Verdi Giuseppe - Cena sociale', 'scrivendo «Cena sociale – Verdi»', 'il posto torna libero'));
    Notification::assertSentOnDemand(PublicRequestMail::class, fn (PublicRequestMail $m): bool => $m->subject === 'Iscrizione: Yoga'
        && $bank($m, 'bonifico istantaneo di 50,00', 'Causale: Verdi Giuseppe - Yoga', 'l\'iscrizione viene annullata'));
});

it('i dati facoltativi di chi scrive vanno nella scheda solo quando si crea', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $service = app(PublicRequestService::class);
        [$first, $one] = publicRequestEvent();
        $token = $service->request($first->id, $one, ['birth_place' => 'Milano', 'address' => 'Via Roma 1', 'zip' => '20121', 'city' => 'Milano', 'province' => 'mi',
            'companions' => [['address' => 'Via Altrui 9'] + publicCompanion()], 'adults_ok' => true] + publicApplicant());
        $kept = PublicRequest::query()->sole();
        expect($kept->field('address'))->toBe('Via Roma 1')
            ->and($kept->field('province'))->toBe('MI')
            ->and((string) DB::table('app.public_requests')->value('applicant_enc'))->not->toContain('Via Roma');

        expect($service->confirm($token))->toBe(PublicRequests::BOOKED);
        $guest = Person::query()->where('last_name', 'Verdi')->sole();
        expect($guest->birth_place)->toBe('Milano')
            ->and($guest->address)->toBe(['text' => 'Via Roma 1, 20121 Milano (MI)'])
            ->and(Person::query()->where('first_name', 'Chiara')->sole()->address)->toBeNull() // delle altre persone non si chiedono
            ->and(PublicRequest::query()->sole()->field('address'))->toBe(''); // ora sta nella scheda

        // La scheda c'è già: altri dati nel modulo non la cambiano.
        [$second, $two] = publicRequestEvent();
        expect($service->confirm($service->request($second->id, $two, ['birth_place' => 'Torino', 'address' => 'Via Nuova 2'] + publicApplicant())))->toBe(PublicRequests::BOOKED);
        $same = Person::query()->where('last_name', 'Verdi')->sole();
        expect($same->birth_place)->toBe('Milano')->and($same->address)->toBe(['text' => 'Via Roma 1, 20121 Milano (MI)']);

        $log = json_encode(DB::table('audit.log')->pluck('details')->all(), JSON_THROW_ON_ERROR);
        expect($log)->not->toContain('Via Roma')->not->toContain('Via Nuova');
    });
});

it('i dati facoltativi troppo lunghi si accorciano come nel plugin', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = publicRequestEvent();
        app(PublicRequestService::class)->request($a->id, $session, array_map(static fn (int $max): string => str_repeat('x', $max + 5), PublicRequests::OPTIONAL_FIELDS) + publicApplicant());
        $row = PublicRequest::query()->sole();
        foreach (PublicRequests::OPTIONAL_FIELDS as $field => $max) {
            expect(mb_strlen($row->field($field)))->toBe($max);
        }
    });
});

it('gli avvisi vanno alla segreteria e al referente dell\'attività, una volta sola se è lo stesso indirizzo', function (): void {
    $sent = function (): array {
        $to = [];
        Notification::assertSentOnDemand(PublicRequestMail::class, function (PublicRequestMail $m, array $channels, object $notifiable) use (&$to): bool {
            if (str_starts_with($m->subject, 'Richiesta di partecipazione da approvare')) {
                $to[] = $notifiable->routes['mail'];
            }

            return true;
        });
        sort($to);

        return $to;
    };
    $ask = function (string $email): void {
        $this->orgContext()->run($this->org->id, function () use ($email): void {
            [$a, $session] = publicRequestEvent(approval: true);
            $lead = Person::create(['type' => 'volunteer', 'first_name' => 'Vera', 'last_name' => 'Volontaria', 'email' => $email]);
            DB::table('app.activities')->where('id', $a->id)->update(['instructor_person_id' => $lead->id]);
            $service = app(PublicRequestService::class);
            $service->confirm($service->request($a->id, $session, publicApplicant()));
        });
    };

    $ask('vera@example.org');
    expect($sent())->toBe(['segreteria@kappa.example', 'vera@example.org']);

    Notification::fake();
    $ask('Segreteria@kappa.example');
    expect($sent())->toBe(['segreteria@kappa.example']);
});

it('la segreteria legge quante richieste sono state scartate', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $service = app(PublicRequestService::class);
        expect($service->queueAlert())->toBe(['full' => null, 'seats' => null]);

        [$a, $session] = publicRequestEvent(capacity: 50);
        foreach (range(1, PublicRequestService::SEATS_PER_EMAIL) as $i) {
            $service->request($a->id, $session, publicApplicant());
        }
        expect(fn () => $service->request($a->id, $session, publicApplicant()))->toThrow(ActivityError::class, 'molti posti');
        expect($service->queueAlert()['full'])->toBeNull()
            ->and($service->queueAlert()['seats'])->toContain('1 richiesta è stata respinta');

        app(OrgSettings::class)->set(PublicRequestService::MAX, 5);
        foreach (range(1, 2) as $i) {
            expect(fn () => $service->request($a->id, $session, publicApplicant('altra@example.org')))->toThrow(ActivityError::class, 'non possiamo ricevere altre richieste');
        }
        expect($service->queueAlert()['full'])->toContain('il limite è 5')->toContain('2 nuove richieste sono state scartate');
    });

    $anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $anna, OrgRole::Owner);
    $this->actingAs($anna)->get('/gestionale/attivita/richieste-dal-sito')
        ->assertInertia(fn (Assert $page) => $page->where('alert.full', fn (string $t): bool => str_contains($t, '2 nuove richieste')));
    $this->actingAs($anna)->get('/gestionale')->assertInertia(fn (Assert $page) => $page->loadDeferredProps('cruscotto', fn (Assert $reload) => $reload
        ->where('todo', fn ($todo): bool => collect($todo)->pluck('title')->intersect(['Le richieste dal sito sono al limite', 'Richieste dal sito respinte: troppi posti chiesti'])->count() === 2)));

    // Dopo qualche giorno il conteggio riparte.
    $this->travel(8)->days();
    $this->orgContext()->run($this->org->id, fn () => expect(app(PublicRequestService::class)->queueAlert()['seats'])->toBeNull());
});
