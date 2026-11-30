<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\GroupBookingService;
use App\Modules\Attivita\Services\MemberActivitiesService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Prenotazione per più persone dall'area soci (dal plugin: book_group, other_member, decline). Dati inventati.

beforeEach(function (): void {
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Alfa');
    [$this->anna, $this->bruno, $this->sid] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => "D'Àmico", 'email' => 'bruno@example.com', 'card_number' => '22', 'birth_date' => '1975-05-05']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($bruno->id, $cash, 3000);
        $a = app(ActivityService::class)->save(null, ['name' => 'Gita al lago', 'kind' => 'recurring', 'social_year' => app(MembershipService::class)->socialYearLabel(), 'fee_cents' => 1500, 'guest_fee_cents' => 2000]);
        app(SessionService::class)->addDates($a->id, now()->addDays(5)->toDateString(), null, false, '09:00', null, null, 10);

        return [$anna, $bruno, ActivitySession::query()->where('activity_id', $a->id)->value('id')];
    });
});

function groupSel(array $over = []): array
{
    return $over + ['me' => true, 'people' => [], 'new_guests' => [], 'others' => []];
}

it('riepilogo e conferma: io, un ospite nuovo e un altro socio, tutti a carico di chi prenota', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $g = app(GroupBookingService::class);
        $sel = groupSel(['new_guests' => [['first' => 'Gino', 'last' => 'Verdi', 'phone' => '333 1234567', 'email' => '']], 'others' => [['last' => 'damico', 'card' => '22']]]);

        $p = $g->preview($this->sid, $this->anna->id, $sel, '10.0.0.1');
        expect(array_column($p['lines'], 'label'))->toBe(['Io', 'Gino Verdi (ospite)', 'damico (socio con tessera n. 22)'])
            ->and($p['total'])->toBe(1500 + 2000 + 1500);

        expect($g->confirm($this->sid, $this->anna->id, $sel, '10.0.0.1', $p['total']))->toBe(3);
        $rows = SessionBooking::query()->where('session_id', $this->sid)->get()->keyBy('person_id');
        expect($rows[$this->anna->id]->booked_by)->toBeNull()
            ->and($rows[$this->bruno->id]->booked_by)->toBe($this->anna->id)
            ->and(Person::query()->where('first_name', 'Gino')->value('host_person_id'))->toBe($this->anna->id);

        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $to): bool => $to->routes['mail'] === 'bruno@example.com' && $n->subject === 'Prenotazione per te: Gita al lago');

        // Il contributo dell'altro socio è tra i dovuti di chi ha prenotato, con la tessera e non il nome.
        $dues = app(ActivityDues::class)->dues([$this->anna->id]);
        expect(collect($dues)->pluck('label')->filter(fn (string $l): bool => str_contains($l, 'socio con tessera n. 22'))->count())->toBe(1)
            ->and(app(ActivityDues::class)->dues([$this->bruno->id]))->toBe([]);
    });
});

it('se il contributo cambia fra riepilogo e conferma non prenota nessuno', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        expect(fn () => app(GroupBookingService::class)->confirm($this->sid, $this->anna->id, groupSel(), '10.0.0.1', 999))
            ->toThrow(ActivityError::class, GroupBookingService::CHANGED);
        expect(SessionBooking::query()->count())->toBe(0);
    });
});

it('un altro socio sbagliato dà sempre la stessa frase, non prenota nessuno e dopo 5 tentativi blocca', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $g = app(GroupBookingService::class);
        $bad = groupSel(['others' => [['last' => 'Bianchi', 'card' => '22']]]);
        for ($i = 0; $i < 5; $i++) {
            expect(fn () => $g->confirm($this->sid, $this->anna->id, $bad, '10.0.0.2', 3000))->toThrow(ActivityError::class, GroupBookingService::OTHER_FAIL);
        }
        expect(SessionBooking::query()->count())->toBe(0)
            ->and(fn () => $g->preview($this->sid, $this->anna->id, $bad, '10.0.0.2'))->toThrow(ActivityError::class, GroupBookingService::TOO_MANY)
            ->and(DB::table('audit.log')->where('action', 'booking.other_member_failed')->count())->toBe(5);
    });
});

it('chi ha spento l\'opzione non si può prenotare, con la stessa frase', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(GroupPeople::class)->setBookableByOthers($this->bruno->id, false);
        expect(fn () => app(GroupBookingService::class)->confirm($this->sid, $this->anna->id, groupSel(['me' => false, 'others' => [['last' => "D'Amico", 'card' => '22']]]), '10.0.0.3', 1500))
            ->toThrow(ActivityError::class, GroupBookingService::OTHER_FAIL);
    });
});

it('l\'altro socio si toglie: il posto si libera, chi aveva prenotato è avvisato e per quella data nessuno lo riprenota', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $g = app(GroupBookingService::class);
        $sel = groupSel(['me' => false, 'others' => [['last' => 'damico', 'card' => '22']]]);
        $g->confirm($this->sid, $this->anna->id, $sel, '10.0.0.4', 1500);
        $b = SessionBooking::query()->where('person_id', $this->bruno->id)->sole();
        expect(collect(app(MemberActivitiesService::class)->upcoming($this->bruno->id))->firstWhere('booking_id', $b->id)['by_other'])->toBeTrue();

        app(MemberActivitiesService::class)->decline($b->id, $this->bruno->id);
        expect($b->fresh()?->status)->toBe('cancelled')->and($b->fresh()?->declined_at)->not->toBeNull();
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $to): bool => $to->routes['mail'] === 'anna@example.com'
            && $n->lines[1] === 'Non devi pagare il contributo per questa persona.');

        expect(fn () => $g->confirm($this->sid, $this->anna->id, $sel, '10.0.0.4', 1500))->toThrow(ActivityError::class, GroupBookingService::OTHER_FAIL);
    });
});

it('l\'altro socio conferma: la prenotazione è sua, il contributo resta a chi l\'ha fatta; prima della conferma chi ha prenotato può annullare', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $g = app(GroupBookingService::class);
        $m = app(MemberActivitiesService::class);
        $sel = groupSel(['me' => false, 'others' => [['last' => 'damico', 'card' => '22']]]);
        $g->confirm($this->sid, $this->anna->id, $sel, '10.0.0.5', 1500);
        $b = SessionBooking::query()->where('person_id', $this->bruno->id)->sole();
        expect($m->bookedForOthers($this->anna->id))->toHaveCount(1)
            ->and($m->bookedForOthers($this->anna->id)[0]['who'])->toBe("D'Àmico Bruno, socio con tessera n. 22");

        $m->cancelForOther($b->id, $this->anna->id);
        expect($b->fresh()?->status)->toBe('cancelled');

        $g->confirm($this->sid, $this->anna->id, $sel, '10.0.0.5', 1500);
        $b = SessionBooking::query()->where('person_id', $this->bruno->id)->sole();
        $m->confirmForMe($b->id, $this->bruno->id);
        expect($b->fresh()?->confirmed_at)->not->toBeNull()
            ->and($b->fresh()?->booked_by)->toBe($this->anna->id)
            ->and($m->bookedForOthers($this->anna->id))->toBe([])
            ->and(fn () => $m->cancelForOther($b->id, $this->anna->id))->toThrow(ActivityError::class, 'Prenotazione non trovata.');
    });
});

it('l\'incasso di una prenotazione fatta per un altro socio va a chi paga, con «per socio con tessera n.»', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(GroupBookingService::class)->confirm($this->sid, $this->anna->id, groupSel(['me' => false, 'others' => [['last' => 'damico', 'card' => '22']]]), '10.0.0.6', 1500);
        $b = SessionBooking::query()->where('person_id', $this->bruno->id)->sole();
        app(SessionService::class)->collect($b->id, Account::query()->sole()->id, now()->toDateString(), null, null);

        $tx = DB::table('app.transactions')->where('activity_id', ActivitySession::query()->whereKey($this->sid)->value('activity_id'))->latest('created_at')->first();
        expect($tx->person_id)->toBe($this->anna->id)
            ->and($tx->description)->toContain('per socio con tessera n. 22');
    });
});

it('controlli comuni: almeno una persona, al massimo 10, ospiti nuovi con cellulare', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $g = app(GroupBookingService::class);
        expect(fn () => $g->preview($this->sid, $this->anna->id, groupSel(['me' => false]), '10.0.0.7'))->toThrow(ActivityError::class, 'Scegli almeno una persona da prenotare.')
            ->and(fn () => $g->preview($this->sid, $this->anna->id, groupSel(['others' => array_fill(0, 10, ['last' => 'X', 'card' => '1'])]), '10.0.0.7'))->toThrow(ActivityError::class, 'al massimo 10 persone')
            ->and(fn () => $g->preview($this->sid, $this->anna->id, groupSel(['new_guests' => [['first' => 'Gino', 'last' => 'Verdi', 'phone' => '', 'email' => '']]]), '10.0.0.7'))
            ->toThrow(ActivityError::class, 'Gino: Per gli ospiti il cellulare è obbligatorio');
    });
});
