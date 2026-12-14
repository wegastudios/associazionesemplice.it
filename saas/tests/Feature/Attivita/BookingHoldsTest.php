<?php

declare(strict_types=1);

use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\BookingHolds;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Posto liberato se non si paga entro le ore dell'evento (come Holds del plugin). Dati inventati, data fissa.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-13 10:00:00'));
    config(['saas.booking_holds.enabled' => true]);
    $this->org = $this->createOrg('Polisportiva Iota');
});

function holdEvent(): Activity
{
    return app(ActivityService::class)->save(null, [
        'name' => 'Gita al lago', 'kind' => 'recurring', 'social_year' => now()->format('Y'), 'fee_cents' => 2000, 'hold_hours' => 24,
    ]);
}

it('dopo le ore di tolleranza libera il posto non pagato e fa entrare chi aspetta', function (): void {
    Notification::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(SessionService::class);
        $a = holdEvent();
        $s->addDates($a->id, now()->addDays(5)->toDateString(), null, false, '09:00', null, null, 2);
        $session = $s->sessions($a)[0]['id'];
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.org']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Verdi']);
        $eva = Person::create(['first_name' => 'Eva', 'last_name' => 'Neri']);
        $annaBooking = $s->book($session, $anna->id);
        $brunoBooking = $s->book($session, $bruno->id);
        $s->waitlistJoin($session, $eva->id);
        $s->collect($brunoBooking->id, Account::query()->sole()->id, now()->toDateString(), 500, null); // Bruno ha versato in parte

        expect(app(BookingHolds::class)->release())->toBe(0); // non sono ancora passate 24 ore
        $this->travel(25)->hours();
        expect(app(BookingHolds::class)->release(dry: true))->toBe(1)
            ->and(app(BookingHolds::class)->release())->toBe(1)
            ->and(DB::table('app.session_bookings')->where('id', $annaBooking->id)->value('status'))->toBe('cancelled')
            ->and(DB::table('app.session_bookings')->where('id', $brunoBooking->id)->value('status'))->toBe('booked')
            ->and(DB::table('app.session_bookings')->where('session_id', $session)->where('person_id', $eva->id)->value('status'))->toBe('booked')
            ->and(DB::table('audit.log')->where('action', 'booking.released')->count())->toBe(1)
            ->and(app(BookingHolds::class)->release())->toBe(0);
    });
    Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => str_contains($n->lines[0], 'entro 24 ore'));
});

it('senza ore di tolleranza il posto non si libera mai', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(SessionService::class);
        $a = holdEvent();
        $a->forceFill(['hold_hours' => null])->save();
        $s->addDates($a->id, now()->addDays(5)->toDateString(), null, false, '09:00', null, null, 2);
        $s->book($s->sessions($a)[0]['id'], Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id);
        $this->travel(48)->hours();

        expect(app(BookingHolds::class)->release())->toBe(0);
    });
});
