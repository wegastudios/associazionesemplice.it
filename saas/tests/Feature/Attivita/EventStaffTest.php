<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Staff dell'evento (dal plugin): la segreteria indica i gestori, che dall'area soci vedono i prenotati e registrano gli
// ingressi. Dati inventati, data fissa.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-10 20:30:00'));
    config(['saas.event_staff.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Delta');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $ids = $this->orgContext()->run($this->org->id, function (): array {
        $rita = Person::create(['first_name' => 'Rita', 'last_name' => 'Verdi', 'type' => 'volunteer', 'email' => 'rita@example.com']);
        $sara = Person::create(['first_name' => 'Sara', 'last_name' => 'Blu', 'type' => 'ordinary', 'email' => 'sara@example.com']);
        $paolo = Person::create(['first_name' => 'Paolo', 'last_name' => 'Gialli', 'type' => 'ordinary', 'email' => 'paolo@example.com']);
        $franco = Person::create(['first_name' => 'Franco', 'last_name' => 'Neri', 'type' => 'founder']);
        $gino = Person::create(['first_name' => 'Gino', 'last_name' => 'Bianchi', 'type' => 'guest', 'host_person_id' => $paolo->id]);
        $activities = app(ActivityService::class);
        $sessions = app(SessionService::class);
        $cena = $activities->save(null, ['name' => 'Cena sociale', 'kind' => 'recurring', 'social_year' => '2026', 'instructor_person_id' => $rita->id]);
        $gita = $activities->save(null, ['name' => 'Gita al lago', 'kind' => 'recurring', 'social_year' => '2026']);
        $corso = (string) Str::uuid7();
        DB::table('app.activities')->insert(['org_id' => $this->org->id, 'id' => $corso, 'kind' => 'course', 'name' => 'Yoga', 'social_year' => '2026', 'created_at' => now(), 'updated_at' => now()]);
        $sessions->addDates($cena->id, '2026-12-10', null, false, '20:00', '23:30', null, 10);
        $sessions->addDates($gita->id, '2026-12-10', null, false, '20:00', '23:30', null, null);
        $cenaSession = $sessions->sessions($cena)[0]['id'];
        $gitaSession = $sessions->sessions($gita)[0]['id'];

        return [
            'rita' => $rita->id, 'sara' => $sara->id, 'paolo' => $paolo->id, 'franco' => $franco->id, 'gino' => $gino->id,
            'cena' => $cena->id, 'gita' => $gita->id, 'corso' => $corso, 'cenaSession' => $cenaSession,
            'cenaBooking' => $sessions->book($cenaSession, $paolo->id)->id, 'gitaBooking' => $sessions->book($gitaSession, $paolo->id)->id,
        ];
    });
    $this->ids = $ids;
});

/** Entra nell'area soci con il link preparato dalla segreteria e restituisce il cookie della sessione. */
function eventStaffCookie(object $test, string $personId): string
{
    $link = (string) $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$personId}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));
    $cookie = (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
    // Da qui in poi agisce solo il socio: nessun operatore collegato.
    auth()->forgetGuards();

    return $cookie;
}

/** Aggiunge Sara allo staff della cena dal gestionale. */
function eventStaffAddSara(object $test, bool $cash = false): void
{
    $test->actingAs($test->owner)->post("/gestionale/attivita/{$test->ids['cena']}/staff", ['person_id' => $test->ids['sara'], 'can_cash' => $cash ? 1 : 0])
        ->assertSessionHasNoErrors()->assertSessionHas('status');
    auth()->forgetGuards();
}

it('la segreteria aggiunge i gestori con le regole del plugin', function (): void {
    $cena = $this->ids['cena'];
    $this->actingAs($this->owner)->get("/gestionale/attivita/{$cena}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('eventStaff', []));

    $this->actingAs($this->owner)->post("/gestionale/attivita/{$cena}/staff", ['person_id' => $this->ids['gino']])
        ->assertSessionHasErrors(['staff' => 'Può gestire un evento solo un socio o volontario (non un ospite).']);
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$cena}/staff", ['person_id' => $this->ids['rita']])
        ->assertSessionHasErrors(['staff' => 'È già il referente dell\'evento: ha già tutti i permessi.']);
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$this->ids['corso']}/staff", ['person_id' => $this->ids['sara']])
        ->assertSessionHasErrors(['staff' => 'I gestori si indicano per gli eventi con le date.']);
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$cena}/staff", ['person_id' => $this->ids['sara']])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Aggiunto allo staff dell\'evento: ora vede i prenotati e registra gli ingressi dall\'area soci.');
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$cena}/staff", ['person_id' => $this->ids['sara'], 'can_cash' => 1])
        ->assertSessionHasErrors(['staff' => 'È già tra i gestori dell\'evento.']);

    $this->actingAs($this->owner)->post("/gestionale/attivita/{$cena}/staff/{$this->ids['sara']}/cassa", ['can_cash' => 1])->assertSessionHas('status', 'Incasso sul posto aggiornato.');
    $this->actingAs($this->owner)->get("/gestionale/attivita/{$cena}")->assertInertia(fn (Assert $p) => $p->has('eventStaff', 1)
        ->where('eventStaff.0.name', 'Blu Sara')->where('eventStaff.0.can_cash', true));

    $this->actingAs($this->owner)->post("/gestionale/attivita/{$cena}/staff/{$this->ids['sara']}/togli")->assertSessionHas('status', 'Tolto dallo staff.');
    $this->orgContext()->run($this->org->id, function (): void {
        expect(DB::table('app.activity_staff')->count())->toBe(0)
            ->and(DB::table('audit.log')->whereIn('action', ['event_staff.added', 'event_staff.cash', 'event_staff.removed'])->count())->toBe(3);
        $log = json_encode(DB::table('audit.log')->where('action', 'like', 'event_staff.%')->pluck('details')->all(), JSON_THROW_ON_ERROR);
        expect($log)->not->toContain('Sara')->not->toContain('Blu');
    });
});

it('il socio dello staff vede solo i suoi eventi e segna l\'ingresso', function (): void {
    eventStaffAddSara($this);
    $sara = eventStaffCookie($this, $this->ids['sara']);

    $this->withUnencryptedCookie('as_socio', $sara)->get($this->host.'/area')->assertOk()->assertInertia(fn (Assert $p) => $p->where('member.eventStaff', true));
    $this->withUnencryptedCookie('as_socio', $sara)->get($this->host.'/area/eventi-gestiti')->assertOk()->assertInertia(fn (Assert $p) => $p->component('AreaSoci/EventiGestiti')
        ->where('desk.day', '2026-12-10')->where('desk.today', true)->has('desk.sessions', 1)
        ->where('desk.sessions.0.activity', 'Cena sociale')->where('desk.sessions.0.can_walk_in', false)->where('desk.walk_in_people', [])
        ->has('desk.sessions.0.bookings', 1)->where('desk.sessions.0.bookings.0.name', 'Gialli Paolo')->where('desk.sessions.0.bookings.0.entered', false));

    $booking = $this->ids['cenaBooking'];
    $this->withUnencryptedCookie('as_socio', $sara)->post($this->host."/area/eventi-gestiti/prenotazioni/{$booking}/ingresso")
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Ingresso registrato per Gialli Paolo.');
    $this->withUnencryptedCookie('as_socio', $sara)->post($this->host."/area/eventi-gestiti/prenotazioni/{$booking}/ingresso")
        ->assertSessionHasErrors(['staff' => 'L\'ingresso è già stato registrato.']);
    $this->withUnencryptedCookie('as_socio', $sara)->get($this->host.'/area/eventi-gestiti')->assertInertia(fn (Assert $p) => $p->where('desk.sessions.0.bookings.0.entered', true)
        ->where('desk.sessions.0.counts.present', 1));

    // La prenotazione di un evento che non gestisce: come se non esistesse.
    $this->withUnencryptedCookie('as_socio', $sara)->post($this->host."/area/eventi-gestiti/prenotazioni/{$this->ids['gitaBooking']}/ingresso")->assertNotFound();

    $this->withUnencryptedCookie('as_socio', $sara)->post($this->host."/area/eventi-gestiti/prenotazioni/{$booking}/ingresso", ['togli' => 1])
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Ingresso tolto per Gialli Paolo.');

    $this->orgContext()->run($this->org->id, function () use ($booking): void {
        expect(DB::table('app.attendance')->where('activity_id', $this->ids['cena'])->where('person_id', $this->ids['paolo'])->value('present'))->toBeFalse()
            ->and(DB::table('app.attendance')->where('activity_id', $this->ids['gita'])->exists())->toBeFalse()
            ->and(DB::table('audit.log')->where('action', 'event_staff.checkin')->where('actor_type', 'member')->where('actor_id', $this->ids['sara'])->count())->toBe(1)
            ->and(DB::table('audit.log')->where('action', 'event_staff.checkin_undone')->count())->toBe(1);
        $log = json_encode(DB::table('audit.log')->where('action', 'like', 'event_staff.%')->pluck('details')->all(), JSON_THROW_ON_ERROR);
        expect($log)->toContain($booking)->not->toContain('Paolo')->not->toContain('Gialli');
    });
});

it('senza «può incassare sul posto» niente ingresso sul posto; il referente sì', function (): void {
    eventStaffAddSara($this);
    $sara = eventStaffCookie($this, $this->ids['sara']);
    $rita = eventStaffCookie($this, $this->ids['rita']);
    $walkIn = ['session_id' => $this->ids['cenaSession'], 'person_id' => $this->ids['franco']];

    $this->withUnencryptedCookie('as_socio', $sara)->post($this->host.'/area/eventi-gestiti/sul-posto', $walkIn)->assertNotFound();

    $this->withUnencryptedCookie('as_socio', $rita)->get($this->host.'/area/eventi-gestiti')->assertOk()->assertInertia(fn (Assert $p) => $p->where('desk.sessions.0.can_walk_in', true)
        ->where('desk.walk_in_people', fn ($people): bool => collect($people)->pluck('name')->contains('Neri Franco') && ! collect($people)->pluck('name')->contains('Bianchi Gino')));
    $this->withUnencryptedCookie('as_socio', $rita)->post($this->host.'/area/eventi-gestiti/sul-posto', ['session_id' => $this->ids['cenaSession'], 'person_id' => $this->ids['gino']])
        ->assertSessionHasErrors(['staff' => 'Sul posto lo staff registra solo i soci: gli ospiti li gestisce la segreteria.']);
    $this->withUnencryptedCookie('as_socio', $rita)->post($this->host.'/area/eventi-gestiti/sul-posto', $walkIn)
        ->assertSessionHasNoErrors()->assertSessionHas('status', 'Ingresso sul posto registrato per Neri Franco: il contributo resta da incassare in segreteria.');

    $this->orgContext()->run($this->org->id, function (): void {
        expect(DB::table('app.session_bookings')->where('session_id', $this->ids['cenaSession'])->where('person_id', $this->ids['franco'])->value('status'))->toBe('booked')
            ->and(DB::table('app.attendance')->where('activity_id', $this->ids['cena'])->where('person_id', $this->ids['franco'])->value('present'))->toBeTrue();
    });

    // Con l'incasso sul posto acceso anche Sara lo può fare.
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$this->ids['cena']}/staff/{$this->ids['sara']}/cassa", ['can_cash' => 1])->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->withUnencryptedCookie('as_socio', $sara)->get($this->host.'/area/eventi-gestiti')->assertInertia(fn (Assert $p) => $p->where('desk.sessions.0.can_walk_in', true));
});

it('un socio che non gestisce eventi non vede la voce e riceve 404', function (): void {
    eventStaffAddSara($this);
    $paolo = eventStaffCookie($this, $this->ids['paolo']);

    $this->withUnencryptedCookie('as_socio', $paolo)->get($this->host.'/area')->assertOk()->assertInertia(fn (Assert $p) => $p->where('member.eventStaff', false));
    $this->withUnencryptedCookie('as_socio', $paolo)->get($this->host.'/area/eventi-gestiti')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $paolo)->post($this->host."/area/eventi-gestiti/prenotazioni/{$this->ids['cenaBooking']}/ingresso")->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $paolo)->post($this->host.'/area/eventi-gestiti/sul-posto', ['session_id' => $this->ids['cenaSession'], 'person_id' => $this->ids['franco']])->assertNotFound();

    $this->orgContext()->run($this->org->id, function (): void {
        expect(DB::table('app.attendance')->count())->toBe(0);
    });
});

it('il giorno prima la data si vede soltanto', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-09 10:00:00'));
    eventStaffAddSara($this);
    $sara = eventStaffCookie($this, $this->ids['sara']);

    $this->withUnencryptedCookie('as_socio', $sara)->get($this->host.'/area/eventi-gestiti')->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('desk.day', '2026-12-10')->where('desk.today', false)->where('desk.sessions.0.can_walk_in', false));
    $this->withUnencryptedCookie('as_socio', $sara)->post($this->host."/area/eventi-gestiti/prenotazioni/{$this->ids['cenaBooking']}/ingresso")
        ->assertSessionHasErrors(['staff' => 'Non è ancora il giorno: l\'ingresso si registra dal 10/12/2026.']);
});

it('con l\'interruttore spento non c\'è niente', function (): void {
    eventStaffAddSara($this);
    $sara = eventStaffCookie($this, $this->ids['sara']);
    config(['saas.event_staff.enabled' => false]);

    $this->withUnencryptedCookie('as_socio', $sara)->get($this->host.'/area')->assertOk()->assertInertia(fn (Assert $p) => $p->where('member.eventStaff', false));
    $this->withUnencryptedCookie('as_socio', $sara)->get($this->host.'/area/eventi-gestiti')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $sara)->post($this->host."/area/eventi-gestiti/prenotazioni/{$this->ids['cenaBooking']}/ingresso")->assertNotFound();

    $this->actingAs($this->owner)->get("/gestionale/attivita/{$this->ids['cena']}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('eventStaff', null));
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$this->ids['cena']}/staff", ['person_id' => $this->ids['paolo']])->assertNotFound();
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$this->ids['cena']}/staff/{$this->ids['sara']}/cassa", ['can_cash' => 1])->assertNotFound();
    $this->actingAs($this->owner)->post("/gestionale/attivita/{$this->ids['cena']}/staff/{$this->ids['sara']}/togli")->assertNotFound();
});

it('il referente incassa sul posto su un conto di cassa; senza «può incassare» no', function (): void {
    $account = $this->orgContext()->run($this->org->id, function (): string {
        DB::table('app.session_bookings')->where('id', $this->ids['cenaBooking'])->update(['fee_due_cents' => 1500]);

        return app(Ledger::class)->cashAccounts()[0]['id'];
    });
    eventStaffAddSara($this);
    $sara = eventStaffCookie($this, $this->ids['sara']);
    $rita = eventStaffCookie($this, $this->ids['rita']);
    $url = $this->host."/area/eventi-gestiti/prenotazioni/{$this->ids['cenaBooking']}/incassa";

    $this->withUnencryptedCookie('as_socio', $sara)->post($url, ['account_id' => $account])->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $rita)->get($this->host.'/area/eventi-gestiti')->assertInertia(fn (Assert $p) => $p->where('desk.accounts.0.id', $account));
    $this->withUnencryptedCookie('as_socio', $rita)->post($url, ['account_id' => $account])
        ->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $s): bool => str_starts_with($s, 'Incassati '));
    $this->withUnencryptedCookie('as_socio', $rita)->post($url, ['account_id' => $account])
        ->assertSessionHasErrors(['staff' => 'Per questa prenotazione non c\'è nulla da incassare.']);

    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(SessionService::class)->paid([$this->ids['cenaBooking']])[$this->ids['cenaBooking']] ?? 0)->toBe(1500);
        $log = json_encode(DB::table('audit.log')->where('action', 'event_staff.collected')->pluck('details')->all(), JSON_THROW_ON_ERROR);
        expect($log)->toContain('method')->not->toContain('1500')->not->toContain('Gialli');
    });
});
