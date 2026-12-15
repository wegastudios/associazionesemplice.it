<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Models\Reservation;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Cambiare l'id nell'indirizzo non apre né tocca le cose di un altro socio o di un'altra associazione. Dati inventati.

/** @return array{booking: string, from: string, to: string, reservation: string} una prenotazione a un evento gratuito e una di una risorsa */
function otherIdsBookings(string $personId): array
{
    $a = app(ActivityService::class)->save(null, ['name' => 'Visite al museo', 'kind' => 'recurring', 'social_year' => '2026', 'fee_cents' => 0]);
    Activity::query()->whereKey($a->id)->update(['ticket_qr' => true]);
    app(SessionService::class)->addDates($a->id, '2026-11-23', '2026-11-30', true, '10:00', '11:00', null, 10);
    [$from, $to] = ActivitySession::query()->where('activity_id', $a->id)->orderBy('session_date')->pluck('id')->all();
    $court = app(ResourceService::class)->save(null, ['name' => 'Campo 1', 'category' => 'court', 'typology' => 'hourly', 'open_time' => '08:00', 'close_time' => '22:00',
        'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 2, 'fee_cents' => 1000, 'advance_days' => 7]);
    app(ReservationService::class)->book($court->id, ['person_id' => $personId, 'date' => '2026-11-18', 'start' => '18:00', 'units' => 1], null);

    return ['booking' => app(SessionService::class)->book($from, $personId)->id, 'from' => $from, 'to' => $to,
        'reservation' => (string) Reservation::query()->where('person_id', $personId)->sole()->id];
}

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-16 10:00:00')); // data vicina a oggi: la sessione del socio ha anche orari scritti dal database
    Notification::fake();
    Queue::fake();
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'resources' => ['hourly' => ['tier' => 2, 'web' => true]]], null);
        }
    });
    $this->org = $this->createOrg('Circolo Beta');
    $this->other = $this->createOrg('Polisportiva Alfa');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    [$anna, $this->own, $this->bruno] = $this->orgContext()->run($this->org->id, function (): array {
        app(OrgSettings::class)->set('ente.email', 'segreteria@beta.example');
        app(OrgSettings::class)->set('ente.phone', '06 1234567');
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com'])->id;

        return [$anna, otherIdsBookings($anna), otherIdsBookings(Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri'])->id)];
    });
    $this->carla = $this->orgContext()->run($this->other->id, fn (): array => otherIdsBookings(Person::create(['first_name' => 'Carla', 'last_name' => 'Bianchi'])->id));

    $link = (string) $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$anna}/area-soci/link")->json('link');
    $cookie = (string) $this->post($this->host.substr($link, strlen(StaffLinkController::baseUrl($this->org->slug))))->getCookie('as_socio', false)?->getValue();
    $this->member = fn () => $this->withUnencryptedCookie('as_socio', $cookie);
});

it('biglietto, annulla, sposta, conferma e annulla risorsa rifiutano l\'id di un altro socio o di un\'altra associazione', function (string $whose): void {
    $x = $this->{$whose};
    $area = $this->host.'/area';
    $refused = ['ledger' => 'Prenotazione non trovata.'];

    ($this->member)()->get("{$area}/prenotazioni/{$x['booking']}/biglietto")->assertNotFound();
    ($this->member)()->post("{$area}/prenotazioni/{$x['booking']}/annulla")->assertSessionHasErrors($refused);
    ($this->member)()->post("{$area}/prenotazioni/{$x['booking']}/sposta", ['to_session_id' => $x['to']])->assertSessionHasErrors($refused);
    ($this->member)()->post("{$area}/prenotazioni/{$x['booking']}/cedi", ['me' => true])->assertSessionHasErrors($refused);
    ($this->member)()->post("{$area}/prenotazioni/{$x['booking']}/conferma")->assertSessionHasErrors($refused);
    ($this->member)()->post("{$area}/prenotazioni/{$x['booking']}/annulla-per-altri")->assertSessionHasErrors($refused);
    ($this->member)()->post("{$area}/risorse/prenotazioni/{$x['reservation']}/annulla")->assertSessionHasErrors($refused);

    // Niente è cambiato nelle cose dell'altro.
    $this->orgContext()->run($whose === 'carla' ? $this->other->id : $this->org->id, function () use ($x): void {
        $b = SessionBooking::query()->findOrFail($x['booking']);
        expect($b->status)->toBe('booked')->and($b->session_id)->toBe($x['from'])->and($b->confirmed_at)->toBeNull()
            ->and(Reservation::query()->findOrFail($x['reservation'])->status)->toBe('booked');
    });
})->with(['altro socio' => 'bruno', 'altra associazione' => 'carla']);

it('con i propri id le stesse pagine funzionano', function (): void {
    $area = $this->host.'/area';

    ($this->member)()->get("{$area}/prenotazioni/{$this->own['booking']}/biglietto")->assertOk();
    ($this->member)()->post("{$area}/prenotazioni/{$this->own['booking']}/sposta", ['to_session_id' => $this->own['to']])->assertSessionHasNoErrors();
    $this->orgContext()->run($this->org->id, fn () => expect(SessionBooking::query()->findOrFail($this->own['booking'])->session_id)->toBe($this->own['to']));
    ($this->member)()->post("{$area}/prenotazioni/{$this->own['booking']}/annulla")->assertSessionHas('status', 'Prenotazione annullata.');
    ($this->member)()->post("{$area}/risorse/prenotazioni/{$this->own['reservation']}/annulla")->assertSessionHas('status', 'Prenotazione annullata.');
});
