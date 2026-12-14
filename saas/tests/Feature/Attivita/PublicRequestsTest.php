<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Attivita\Mail\PublicRequestMail;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\PublicRequestService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\PeopleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Richieste di posto dal sito per chi non è socio (dal plugin, EventRequests; fase 1). Dati inventati, data fissa.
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
        foreach (range(1, 9) as $i) {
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
