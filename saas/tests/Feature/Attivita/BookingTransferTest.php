<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\BookingTickets;
use App\Modules\Attivita\Contracts\GroupBookings;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\BookingTransferService;
use App\Modules\Attivita\Services\EntryService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\GroupBookingService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\MemberReceipts;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// «Cedi il posto» (dal plugin, transfer_booking). Dati inventati; i fondatori hanno la tessera sempre valida.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2029-12-20 10:00:00'));
    Notification::fake();
    Storage::fake('org_files');
    $this->org = $this->createOrg('Polisportiva Alfa');
    [$this->anna, $this->bruno, $this->gino, $this->activity, $this->sid] = $this->orgContext()->run($this->org->id, function (): array {
        $anna = Person::create(['type' => 'founder', 'first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11'])->id;
        $bruno = Person::create(['type' => 'founder', 'first_name' => 'Bruno', 'last_name' => "D'Àmico", 'email' => 'bruno@example.com', 'card_number' => '22'])->id;
        $gino = Person::create(['type' => 'guest', 'first_name' => 'Gino', 'last_name' => 'Verdi', 'host_person_id' => $anna])->id;
        $a = app(ActivityService::class)->save(null, ['name' => 'Gita al lago', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 500, 'guest_fee_cents' => 800]);
        Activity::query()->whereKey($a->id)->update(['ticket_qr' => true]);
        app(SessionService::class)->addDates($a->id, '2030-01-10', null, false, '09:00', '12:00', null, 1);

        return [$anna, $bruno, $gino, $a->id, (string) ActivitySession::query()->where('activity_id', $a->id)->sole()->id];
    });
});

/** @return array{me: bool, people: list<string>, new_guests: list<array{first: string, last: string, phone: string, email: string}>, others: list<array{last: string, card: string}>} */
function transferSel(array $over = []): array
{
    return $over + ['me' => false, 'people' => [], 'new_guests' => [], 'others' => []];
}

function payBooking(string $bookingId): void
{
    app(SessionService::class)->collect($bookingId, Account::query()->sole()->id, '2029-12-20', null, null);
}

it('la segreteria cede un posto pagato a un ospite: il posto risulta pagato, resta la differenza e in prima nota non cambia niente', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $b = $svc->book($this->sid, $this->anna);
        payBooking($b->id);

        $to = app(BookingTransferService::class)->byStaff($b->id, $this->gino, null);

        expect($to->person_id)->toBe($this->gino)->and($to->fee_due_cents)->toBe(800)->and($to->booked_by)->toBeNull()
            ->and($svc->settled([$b->id, $to->id]))->toBe([$to->id => 500])
            ->and(app(BookingTransferService::class)->remaining($to))->toBe(300)
            ->and($b->fresh()?->status)->toBe('cancelled')->and($b->fresh()?->transferred_to)->toBe($this->gino)
            ->and(SessionBooking::query()->where('status', 'booked')->count())->toBe(1);
        $tx = DB::table('app.transactions')->where('amount_cents', 500)->sole();
        expect($tx->person_id)->toBe($this->anna)->and($tx->description)->not->toContain('ceduto');

        // Nel registro solo identificativi.
        $log = DB::table('audit.log')->where('action', 'booking.transferred')->value('details');
        expect(is_string($log) ? $log : '')->toContain($this->gino)->not->toContain('Rossi')->not->toContain('Verdi');

        // Da prenotati: chi ha ceduto non è attivo e non ha più versamenti.
        $rows = collect($svc->bookings($this->sid))->keyBy('person_id');
        expect($rows[$this->anna]['active'])->toBeFalse()->and($rows[$this->anna]['transferred'])->toBeTrue()->and($rows[$this->anna]['paid'])->toBe(0)
            ->and($rows[$this->gino]['transferred'])->toBeFalse()->and($rows[$this->gino]['paid'])->toBe(500);

        // Il posto torna indietro con il suo incasso; poi, annullato e riprenotato da altri, l'incasso non segue chi ha ceduto.
        $back = app(BookingTransferService::class)->byStaff($to->id, $this->anna, null);
        expect($back->id)->toBe($b->id)->and($back->transferred_to)->toBeNull()->and($svc->settled([$b->id, $to->id]))->toBe([$b->id => 500]);
        $again = app(BookingTransferService::class)->byStaff($b->id, $this->gino, null);
        $svc->cancelBooking($again->id);
        $new = $svc->book($this->sid, $this->anna);
        expect($new->id)->toBe($b->id)->and($svc->settled([$new->id]))->toBe([]);
    });
});

it('il biglietto di chi cede non vale più, quello nuovo sì', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        $old = BookingTickets::code($b->id);
        $to = app(BookingTransferService::class)->byStaff($b->id, $this->bruno, null);
        $at = new DateTimeImmutable('2030-01-10 09:00', new DateTimeZone('Europe/Rome'));

        expect(app(EntryService::class)->lookup($old, $at)['valid'])->toBeFalse()
            ->and(app(EntryService::class)->lookup($old, $at)['reason'])->toContain('ceduto')
            ->and(fn () => app(EntryService::class)->register($old, false, null, $at))->toThrow(ActivityError::class, 'ceduto')
            ->and(fn () => app(MemberActivities::class)->ticket($b->id, $this->anna))->toThrow(ActivityError::class, 'Prenotazione non trovata')
            ->and(app(EntryService::class)->lookup(BookingTickets::code($to->id), $at)['valid'])->toBeTrue()
            ->and(app(MemberActivities::class)->ticket($to->id, $this->bruno)['code'])->not->toBe($old);
    });
});

it('se il posto lo paga un altro socio, con la segreteria il pagante resta lui', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $b = $svc->book($this->sid, $this->gino, null, false, null, $this->anna);
        payBooking($b->id);
        $to = app(BookingTransferService::class)->byStaff($b->id, $this->bruno, null);

        expect($to->booked_by)->toBe($this->anna)->and($svc->settled([$to->id]))->toBe([$to->id => 800])
            ->and(DB::table('app.transactions')->where('amount_cents', 800)->value('person_id'))->toBe($this->anna);
    });
});

it('non si cede a chi è già prenotato, alla stessa persona, dopo la presenza, né una prenotazione annullata', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $t = app(BookingTransferService::class);
        ActivitySession::query()->whereKey($this->sid)->update(['capacity' => null]);
        $b = $svc->book($this->sid, $this->anna);
        $other = $svc->book($this->sid, $this->bruno);

        expect(fn () => $t->byStaff($b->id, $this->bruno, null))->toThrow(ActivityError::class, 'Bruno ha già una prenotazione')
            ->and(fn () => $t->byStaff($b->id, $this->anna, null))->toThrow(ActivityError::class, 'persona diversa')
            ->and($b->fresh()?->status)->toBe('booked');
        $svc->cancelBooking($other->id);
        expect(fn () => $t->byStaff($other->id, $this->gino, null))->toThrow(ActivityError::class, 'non è attiva');

        $this->travelTo(new DateTimeImmutable('2030-01-10 10:00:00'));
        app(AttendanceService::class)->markOne($this->activity, '2030-01-10', $this->anna, true, null);
        expect(fn () => $t->byStaff($b->id, $this->gino, null))->toThrow(ActivityError::class, 'presenza è già registrata');
    });
});

it('a evento iniziato il socio non cede più, la segreteria sì', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        $this->travelTo(new DateTimeImmutable('2030-01-10 09:30:00', new DateTimeZone('Europe/Rome')));

        expect(fn () => app(GroupBookings::class)->transfer($b->id, $this->anna, $this->anna, transferSel(['people' => [$this->gino]]), '10.0.0.1'))->toThrow(ActivityError::class, 'già iniziato')
            ->and(app(BookingTransferService::class)->byStaff($b->id, $this->gino, null)->person_id)->toBe($this->gino);
    });
});

it('chi ha pagato resta il pagante: la ricevuta è sua e chi riceve il posto non la vede né la apre', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        payBooking($b->id);
        app(BookingTransferService::class)->byStaff($b->id, $this->bruno, null);

        $receipts = app(MemberReceipts::class);
        $mine = $receipts->forPeople([$this->anna]);
        expect($mine)->toHaveCount(1)->and($mine[0]['total'])->toBe(500)
            ->and($receipts->forPeople([$this->bruno]))->toBe([])
            ->and($receipts->pdf($mine[0]['id'], [$this->bruno]))->toBeNull()
            ->and($receipts->pdf($mine[0]['id'], [$this->anna]))->not->toBeNull();
        // Anche l'attestazione annuale dei versamenti resta a chi ha pagato.
        $st = app(AnnualStatements::class);
        expect($st->years($this->anna))->toBe([2029])->and($st->pdf($this->anna, 2029)['total'])->toBe(500)->and($st->years($this->bruno))->toBe([]);
    });
});

it('con l\'incasso in un anno fiscale chiuso il posto si cede e la prima nota non cambia', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $b = $svc->book($this->sid, $this->anna);
        payBooking($b->id);
        $this->travelTo(new DateTimeImmutable('2030-01-05 10:00:00'));
        app(FiscalYearService::class)->close(2029);
        $before = (array) DB::table('app.transactions')->where('amount_cents', 500)->sole();

        $to = app(BookingTransferService::class)->byStaff($b->id, $this->bruno, null);
        expect($svc->settled([$to->id]))->toBe([$to->id => 500])
            ->and((array) DB::table('app.transactions')->where('amount_cents', 500)->sole())->toBe($before);
    });
});

it('il socio cede a un ospite nuovo: il contributo resta a suo carico e la differenza è tra i suoi dovuti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        payBooking($b->id);
        expect(collect(app(MemberActivities::class)->upcoming($this->anna))->firstWhere('booking_id', $b->id)['transferable'])->toBeTrue();

        $left = app(GroupBookings::class)->transfer($b->id, $this->anna, $this->anna, transferSel(['new_guests' => [['first' => 'Nuovo', 'last' => 'Amico', 'phone' => '333 9999991', 'email' => '']]]), '10.0.0.1');

        $guest = Person::query()->where('last_name', 'Amico')->sole();
        $to = SessionBooking::query()->where('person_id', $guest->id)->sole();
        expect($left)->toBe(300)->and($guest->getAttribute('host_person_id'))->toBe($this->anna)
            ->and($to->status)->toBe('booked')->and($to->booked_by)->toBe($this->anna)
            ->and(array_column(app(ActivityDues::class)->dues([$this->anna]), 'amount_cents', 'key'))->toBe(['b:'.$to->id => 300]);
    });
});

it('se il posto non si cede, l\'ospite nuovo non resta in anagrafica', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        $g = app(GroupBookings::class);
        $sel = transferSel(['new_guests' => [['first' => 'Gino', 'last' => 'Verdi', 'phone' => '333 9999991', 'email' => '']]]);

        expect(fn () => $g->transfer($b->id, $this->anna, $this->anna, $sel, '10.0.0.1'))->toThrow(ActivityError::class, 'Hai già questo ospite')
            ->and(fn () => $g->transfer($b->id, $this->anna, $this->anna, transferSel(), '10.0.0.1'))->toThrow(ActivityError::class, 'Scegli a chi cedere')
            ->and(fn () => $g->transfer($b->id, $this->anna, $this->anna, transferSel(['people' => [$this->gino], 'others' => [['last' => 'damico', 'card' => '22']]]), '10.0.0.1'))->toThrow(ActivityError::class, 'una persona sola')
            ->and(Person::query()->where('type', 'guest')->count())->toBe(1)->and($b->fresh()?->status)->toBe('booked');
    });
});

it('a un altro socio: email, conferma o rinuncia, e sempre la stessa frase per ogni rifiuto che lo riguarda', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        $g = app(GroupBookings::class);
        expect(fn () => $g->transfer($b->id, $this->anna, $this->anna, transferSel(['others' => [['last' => 'Bianchi', 'card' => '22']]]), '10.0.0.1'))->toThrow(ActivityError::class, GroupBookingService::TRANSFER_FAIL)
            ->and(DB::table('audit.log')->where('action', 'booking.other_member_failed')->count())->toBe(1);

        $g->transfer($b->id, $this->anna, $this->anna, transferSel(['others' => [['last' => 'damico', 'card' => '22']]]), '10.0.0.1');
        $to = SessionBooking::query()->where('person_id', $this->bruno)->sole();
        expect($to->booked_by)->toBe($this->anna)->and($to->confirmed_at)->toBeNull();
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $r): bool => $r->routes['mail'] === 'bruno@example.com'
            && $n->subject === 'Un posto per te: Gita al lago' && str_starts_with($n->lines[0], 'Anna Rossi ti ha ceduto il posto'));

        // Prima di cederlo a sua volta deve confermarlo.
        expect(fn () => $g->transfer($to->id, $this->bruno, $this->bruno, transferSel(['others' => [['last' => 'Rossi', 'card' => '11']]]), '10.0.0.2'))->toThrow(ActivityError::class, 'confermala prima');
        app(MemberActivities::class)->decline($to->id, $this->bruno);
        expect($to->fresh()?->status)->toBe('cancelled');
    });
});

it('il socio non cede il posto di un altro né a una persona che non è sua', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        $g = app(GroupBookings::class);
        expect(fn () => $g->transfer($b->id, $this->bruno, $this->bruno, transferSel(['me' => true]), '10.0.0.1'))->toThrow(ActivityError::class, 'Prenotazione non trovata')
            ->and(fn () => $g->transfer($b->id, $this->anna, $this->anna, transferSel(['people' => [$this->bruno]]), '10.0.0.1'))->toThrow(ActivityError::class, 'Persona non trovata')
            ->and($b->fresh()?->status)->toBe('booked');
    });
});

it('un pagamento online in corso e un pacchetto di ingressi fermano la cessione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $b = $svc->book($this->sid, $this->anna);
        $pay = (string) Str::uuid7();
        DB::table('app.online_payments')->insert(['org_id' => $this->org->id, 'id' => $pay, 'person_id' => $this->anna, 'provider' => 'stripe', 'amount_cents' => 500,
            'items' => json_encode([['key' => 'b:'.$b->id]]), 'created_at' => now()]);
        expect(fn () => app(BookingTransferService::class)->byStaff($b->id, $this->bruno, null))->toThrow(ActivityError::class, 'pagamento online in corso');
        DB::table('app.online_payments')->where('id', $pay)->update(['status' => 'cancelled']);

        SessionBooking::query()->whereKey($b->id)->update(['package_entries' => 3]);
        expect(fn () => app(BookingTransferService::class)->byStaff($b->id, $this->bruno, null))->toThrow(ActivityError::class, 'pacchetto');
    });
});

it('la pagina della segreteria cede il posto solo a chi può modificare', function (): void {
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $id = $this->orgContext()->run($this->org->id, fn (): string => app(SessionService::class)->book($this->sid, $this->anna)->id);

    $this->post("/gestionale/attivita/prenotazioni/{$id}/cedi", ['to_person_id' => $this->gino])->assertRedirect();
    expect($this->orgContext()->run($this->org->id, fn (): string => SessionBooking::query()->findOrFail($id)->status))->toBe('booked');

    $this->actingAs($op)->post("/gestionale/attivita/prenotazioni/{$id}/cedi", [])->assertSessionHasErrors('to_person_id');
    $this->actingAs($op)->post("/gestionale/attivita/prenotazioni/{$id}/cedi", ['to_person_id' => $this->gino])
        ->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $s): bool => str_starts_with($s, 'Posto ceduto: il pagamento già fatto vale per la nuova persona. Resta da pagare: 8,00'));
});

it('gli incassi passati a un\'altra prenotazione non si vedono da un\'altra associazione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $b = app(SessionService::class)->book($this->sid, $this->anna);
        payBooking($b->id);
        app(BookingTransferService::class)->byStaff($b->id, $this->bruno, null);
        expect(DB::table('app.booking_payment_moves')->count())->toBe(1);
    });
    $beta = $this->createOrg('Circolo Beta');
    $this->orgContext()->run($beta->id, fn () => expect(DB::table('app.booking_payment_moves')->count())->toBe(0));
});
