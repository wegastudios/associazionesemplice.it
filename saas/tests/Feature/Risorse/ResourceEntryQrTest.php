<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\EntryService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Contracts\MemberResources;
use App\Modules\Risorse\Contracts\ReservationTickets;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Ingresso con il QR delle prenotazioni di una risorsa (come Resources::check_in del plugin). Dati inventati.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-13 08:00:00'));
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['resources' => ['hourly' => ['tier' => 2, 'web' => false], 'seasonal' => ['tier' => 5, 'web' => false]]], null);
        }
    });
    $this->org = $this->createOrg('Circolo Mu');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->anna, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, function (): void {
        $court = app(ResourceService::class)->save(null, ['name' => 'Campo 1', 'category' => 'court', 'typology' => 'hourly', 'open_time' => '08:00', 'close_time' => '22:00',
            'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 2, 'fee_cents' => 1000, 'entry_qr' => true]);
        $this->court = $court->id;
        $this->person = Person::create(['first_name' => 'Bruno', 'last_name' => 'Verdi'])->id;
        $this->reservation = app(ReservationService::class)->book($court->id, ['person_id' => $this->person, 'date' => '2026-05-15', 'start' => '18:00', 'units' => 1], null)[0];
    });
    $this->code = ReservationTickets::code($this->reservation);
});

it('il codice si legge solo con la firma giusta', function (): void {
    expect(ReservationTickets::reservationOf($this->code))->toBe($this->reservation)
        ->and(ReservationTickets::reservationOf(substr($this->code, 0, -1).(str_ends_with($this->code, '0') ? '1' : '0')))->toBeNull()
        ->and(ReservationTickets::looksLike(' '.$this->code))->toBeTrue()
        ->and(ReservationTickets::svg($this->reservation))->toContain('<svg');
});

it('la pagina Ingresso registra la prenotazione della risorsa dalla mezz\'ora prima alla fine, una volta sola', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(EntryService::class);
        $at = fn (string $d) => new DateTimeImmutable($d, new DateTimeZone('Europe/Rome'));
        $t = $svc->lookup($this->code, $at('2026-05-15 17:00'));
        expect($t['activity'])->toBe('Campo 1')->and($t['person'])->toBe('Verdi Bruno')->and($t['start'])->toBe('18:00')->and($t['end'])->toBe('19:00')
            ->and($t['reason'])->toContain('presto')
            ->and($svc->lookup($this->code, $at('2026-05-15 19:30'))['reason'])->toContain('finita');
        expect(fn () => $svc->register($this->code, false, null, $at('2026-05-15 17:00')))->toThrow(ActivityError::class);

        expect($svc->register($this->code, false, null, $at('2026-05-15 17:40'))['entered'])->toBeTrue()
            ->and(DB::table('app.reservations')->where('id', $this->reservation)->value('checked_in_at'))->not->toBeNull();
        expect(fn () => $svc->register($this->code, false, null, $at('2026-05-15 17:45')))->toThrow(ActivityError::class, 'già stato registrato');
        expect($svc->register($this->code, true, null, $at('2026-05-15 18:10'))['entered'])->toBeFalse();
    });
    $this->actingAs($this->anna)->get('/gestionale/attivita/ingresso?codice=AR1-sbagliato')->assertOk()->assertInertia(fn (Assert $page) => $page->where('error', 'Codice non valido.'));
    $this->actingAs($this->anna)->get('/gestionale/attivita/ingresso?codice='.$this->code)->assertOk()->assertInertia(fn (Assert $page) => $page->where('ticket.activity', 'Campo 1'));
});

it('senza la scelta accesa o con la prenotazione annullata non entra', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $at = new DateTimeImmutable('2026-05-15 18:00', new DateTimeZone('Europe/Rome'));
        DB::table('app.resources')->where('id', $this->court)->update(['entry_qr' => false]);
        expect(app(EntryService::class)->lookup($this->code, $at)['reason'])->toContain('non è attivo');
        DB::table('app.resources')->where('id', $this->court)->update(['entry_qr' => true]);
        DB::table('app.reservations')->where('id', $this->reservation)->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        expect(app(EntryService::class)->lookup($this->code, $at)['reason'])->toContain('annullata');
    });
});

it('il socio vede il QR solo delle sue prenotazioni di risorse con l\'ingresso con il QR', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(MemberResources::class);
        expect($svc->mine([$this->person])[0]['ticket'])->toBeTrue()
            ->and($svc->ticket($this->reservation, $this->person)['code'])->toBe($this->code);
        $other = Person::create(['first_name' => 'Carla', 'last_name' => 'Neri'])->id;
        expect(fn () => $svc->ticket($this->reservation, $other))->toThrow(ResourceError::class);
        DB::table('app.resources')->where('id', $this->court)->update(['entry_qr' => false]);
        expect($svc->mine([$this->person])[0]['ticket'])->toBeFalse()
            ->and(fn () => $svc->ticket($this->reservation, $this->person))->toThrow(ResourceError::class);
    });
});
