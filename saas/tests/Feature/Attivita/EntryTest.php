<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\BookingTickets;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Services\EntryService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Ingresso alle date con il biglietto QR. Dati inventati.

beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    $this->activity = (string) Str::uuid7();
    $this->session = (string) Str::uuid7();
    $this->booking = (string) Str::uuid7();
    $this->orgContext()->run($this->alfa->id, function (): void {
        $org = $this->alfa->id;
        $person = Person::create(['type' => 'founder', 'first_name' => 'Franca', 'last_name' => 'Fondatrice'])->id;
        DB::table('app.activities')->insert(['org_id' => $org, 'id' => $this->activity, 'kind' => 'event', 'name' => 'Cena sociale', 'social_year' => '2026', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app.activity_sessions')->insert(['org_id' => $org, 'id' => $this->session, 'activity_id' => $this->activity, 'session_date' => '2026-12-10', 'start_time' => '20:00', 'end_time' => '23:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app.session_bookings')->insert(['org_id' => $org, 'id' => $this->booking, 'session_id' => $this->session, 'person_id' => $person, 'status' => 'booked']);
    });
    $this->code = BookingTickets::code($this->booking);
});

it('il codice si legge solo se la firma è giusta', function (): void {
    expect(BookingTickets::bookingOf($this->code))->toBe($this->booking)->and(BookingTickets::bookingOf(" {$this->code}\n"))->toBe($this->booking)
        // Si cambia davvero l'ultimo carattere: se era già «0» si usa «1» (prima falliva a caso).
        ->and(BookingTickets::bookingOf(substr($this->code, 0, -1).(str_ends_with($this->code, '0') ? '1' : '0')))->toBeNull()->and(BookingTickets::bookingOf('AS1-'.$this->booking))->toBeNull()
        ->and(BookingTickets::svg($this->booking))->toContain('<svg');
});

it('l\'ingresso è aperto dalla mezz\'ora prima alla fine, e si può togliere', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        $svc = app(EntryService::class);
        $at = fn (string $d) => new DateTimeImmutable($d, new DateTimeZone('Europe/Rome'));
        expect($svc->lookup($this->code, $at('2026-12-10 19:00'))['reason'])->toContain('presto')
            ->and($svc->lookup($this->code, $at('2026-12-09 20:00'))['reason'])->toContain('Non è ancora il giorno')
            ->and($svc->lookup($this->code, $at('2026-12-10 23:30'))['reason'])->toContain('finito')
            ->and($svc->lookup($this->code, $at('2026-12-11 10:00'))['reason'])->toContain('passata');
        expect(fn () => $svc->register($this->code, false, null, $at('2026-12-10 19:00')))->toThrow(ActivityError::class);

        $ok = $svc->register($this->code, false, null, $at('2026-12-10 19:45'));
        expect($ok['entered'])->toBeTrue()->and(DB::table('app.attendance')->where('present', true)->count())->toBe(1);
        expect(fn () => $svc->register($this->code, false, null, $at('2026-12-10 19:50')))->toThrow(ActivityError::class);
        $undo = $svc->register($this->code, true, null, $at('2026-12-10 20:10'));
        expect($undo['entered'])->toBeFalse();
    });
});

it('una prenotazione annullata o una data annullata non entra, e un codice di un\'altra associazione non si legge', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        DB::table('app.session_bookings')->where('id', $this->booking)->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        expect(app(EntryService::class)->lookup($this->code, new DateTimeImmutable('2026-12-10 20:00', new DateTimeZone('Europe/Rome')))['reason'])->toContain('annullata');
    });
    expect(fn () => $this->orgContext()->run($this->beta->id, fn () => app(EntryService::class)->lookup($this->code)))->toThrow(ActivityError::class);
});

it('la pagina mostra un codice sbagliato come errore e uno giusto con i dati', function (): void {
    $this->actingAs($this->anna)->get('/gestionale/attivita/ingresso?codice=AS1-sbagliato')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Attivita/Ingresso')->where('error', 'Codice non valido.'));
    $this->actingAs($this->anna)->get('/gestionale/attivita/ingresso?codice='.$this->code)->assertOk()->assertInertia(fn (Assert $page) => $page->where('ticket.person', 'Fondatrice Franca')->where('ticket.activity', 'Cena sociale'));
    $this->actingAs($this->anna)->post('/gestionale/attivita/ingresso', ['codice' => 'AS1-sbagliato'])->assertSessionHasErrors('form');
});

it('il socio vede il biglietto solo se l\'evento lo prevede, ed è il suo', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        $svc = app(MemberActivities::class);
        $person = (string) DB::table('app.session_bookings')->where('id', $this->booking)->value('person_id');
        DB::table('app.activity_sessions')->where('id', $this->session)->update(['session_date' => now('Europe/Rome')->addDays(5)->toDateString()]);

        expect(fn () => $svc->ticket($this->booking, $person))->toThrow(ActivityError::class);

        DB::table('app.activities')->where('id', $this->activity)->update(['ticket_qr' => true]);
        $t = $svc->ticket($this->booking, $person);
        expect($t['code'])->toBe($this->code)->and($t['activity'])->toBe('Cena sociale')->and($t['svg'])->toContain('<svg');

        expect(fn () => $svc->ticket($this->booking, (string) Str::uuid7()))->toThrow(ActivityError::class);
    });
});
