<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Jobs\SendBookingMovedEmail;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Spostare una prenotazione su un'altra data dello stesso evento (dal plugin 1.4.2). Dati di prova inventati; il 4/3/2030 è un lunedì.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2030-03-04 10:00:00'));
    Notification::fake();
    Queue::fake();
    $this->org = $this->createOrg('Polisportiva Delta');
});

/** @return array{0: string, 1: array<string, string>} l'evento e le sue date (giorno => id), un posto per data */
function moveEvent(): array
{
    $a = app(ActivityService::class)->save(null, ['name' => 'Visite al museo', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 0]);
    app(SessionService::class)->addDates($a->id, '2030-03-04', '2030-03-25', true, '10:00', '11:00', null, 1);
    $dates = [];
    foreach (ActivitySession::query()->where('activity_id', $a->id)->get() as $s) {
        $dates[$s->session_date->format('Y-m-d')] = $s->id;
    }

    return [$a->id, $dates];
}

it('la segreteria sposta la prenotazione: stessa riga, la data lasciata va alla lista d\'attesa, email con la data nuova', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        [, $d] = moveEvent();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com'])->id;
        $marco = Person::create(['first_name' => 'Marco', 'last_name' => 'Verdi'])->id;
        $booking = $svc->book($d['2030-03-11'], $anna);
        $svc->waitlistJoin($d['2030-03-11'], $marco);

        expect($svc->moveBooking($booking->id, $d['2030-03-18']))->toBe(['Verdi Marco'])
            ->and(SessionBooking::query()->findOrFail($booking->id)->session_id)->toBe($d['2030-03-18'])
            ->and(SessionBooking::query()->where('person_id', $anna)->count())->toBe(1)
            ->and(SessionBooking::query()->where('session_id', $d['2030-03-11'])->where('status', 'booked')->value('person_id'))->toBe($marco);

        Queue::assertPushed(SendBookingMovedEmail::class, fn (SendBookingMovedEmail $j): bool => $j->bookingId === $booking->id && $j->fromSessionId === $d['2030-03-11']);
        $svc->sendMoved($booking->id, $d['2030-03-11']);
    });
    Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject === 'Prenotazione spostata: Visite al museo'
        && $n->lines[0] === 'la prenotazione per «Visite al museo» è stata spostata dal 11/03/2030 alle 10:00 al 18/03/2030 alle 10:00.');
});

it('non si sposta su una data piena, annullata, già della persona o dopo la presenza registrata', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        [$activity, $d] = moveEvent();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
        $luigi = Person::create(['first_name' => 'Luigi', 'last_name' => 'Bianchi'])->id;
        $booking = $svc->book($d['2030-03-11'], $anna);
        $svc->book($d['2030-03-18'], $luigi);
        $svc->cancelBooking($svc->book($d['2030-03-25'], $anna)->id);
        $svc->cancelSession($d['2030-03-04']);

        expect(fn () => $svc->moveBooking($booking->id, $d['2030-03-18']))->toThrow(ActivityError::class, 'Posti esauriti')
            ->and(fn () => $svc->moveBooking($booking->id, $d['2030-03-04']))->toThrow(ActivityError::class, 'non è più disponibile')
            ->and(fn () => $svc->moveBooking($booking->id, $d['2030-03-25']))->toThrow(ActivityError::class, 'ha già una prenotazione')
            ->and(fn () => $svc->moveBooking($booking->id, $d['2030-03-11']))->toThrow(ActivityError::class, 'Scegli un\'altra data')
            ->and(array_column($svc->moveTargets($booking->id), 'id'))->toBe([$d['2030-03-18']]);

        // La presenza segnata nella data di partenza ferma lo spostamento (come l'ingresso registrato del plugin).
        $this->travelTo(new DateTimeImmutable('2030-03-11 18:00:00'));
        app(AttendanceService::class)->save($activity, '2030-03-11', [$anna], null);
        $svc->cancelBooking(SessionBooking::query()->where('person_id', $luigi)->sole()->id);
        expect(fn () => $svc->moveBooking($booking->id, $d['2030-03-18']))->toThrow(ActivityError::class, 'La presenza è già registrata');
    });
});

it('il socio sposta la sua prenotazione fino al giorno prima, solo verso date prenotabili con posto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $member = app(MemberActivities::class);
        [, $d] = moveEvent();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
        $luigi = Person::create(['first_name' => 'Luigi', 'last_name' => 'Bianchi'])->id;
        $booking = $svc->book($d['2030-03-11'], $anna);
        $svc->book($d['2030-03-18'], $luigi);

        $event = collect($member->upcoming($anna))->firstWhere('booking_id', $booking->id);
        expect(array_column($event['moves'], 'id'))->toBe([$d['2030-03-04'], $d['2030-03-25']])
            ->and(fn () => $member->move($booking->id, $anna, $d['2030-03-18']))->toThrow(ActivityError::class, 'posti sono finiti')
            ->and(fn () => $member->move($booking->id, $luigi, $d['2030-03-25']))->toThrow(ActivityError::class, 'Prenotazione non trovata')
            ->and($member->move($booking->id, $anna, $d['2030-03-25']))->toBe([])
            ->and(SessionBooking::query()->findOrFail($booking->id)->session_id)->toBe($d['2030-03-25']);

        // Il giorno stesso i termini sono scaduti: resta la segreteria.
        $this->travelTo(new DateTimeImmutable('2030-03-25 08:00:00'));
        expect(fn () => $member->move($booking->id, $anna, $d['2030-03-04']))->toThrow(ActivityError::class, 'termini per cambiare');
    });
});


it('con un contributo il socio non sposta né annulla da solo: scrive alla segreteria', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $member = app(MemberActivities::class);
        $a = app(ActivityService::class)->save(null, ['name' => 'Cena sociale', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 2500]);
        $svc->addDates($a->id, '2030-03-11', '2030-03-18', true, '20:00', '23:00', null, 10);
        $d = ActivitySession::query()->where('activity_id', $a->id)->orderBy('session_date')->pluck('id')->all();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
        $booking = $svc->book($d[0], $anna);
        $event = collect($member->upcoming($anna))->firstWhere('booking_id', $booking->id);

        expect($event['moves'])->toBe([])
            ->and($event['cancellable'])->toBeFalse()
            ->and(fn () => $member->move($booking->id, $anna, $d[1]))->toThrow(ActivityError::class, 'scrivi alla segreteria')
            ->and(fn () => $member->cancel($booking->id, $anna))->toThrow(ActivityError::class, 'scrivi alla segreteria')
            ->and($svc->moveBooking($booking->id, $d[1]))->toBe([]);
    });
});

it('una prenotazione pagata si sposta libera nello stesso anno fiscale, non in un altro (i movimenti non si modificano)', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        // Anno delle attività da settembre: lo stesso evento ha date in due anni fiscali (solari).
        app(OrgSettings::class)->set(MembershipService::START_MONTH, 9);
        $this->travelTo(new DateTimeImmutable('2030-12-01 10:00:00'));
        $svc = app(SessionService::class);
        $a = app(ActivityService::class)->save(null, ['name' => 'Concerto', 'kind' => 'recurring', 'social_year' => '2030/2031', 'fee_cents' => 1000]);
        $svc->addDates($a->id, '2030-12-09', '2031-01-06', true, '21:00', '23:00', null, 10);
        $d = ActivitySession::query()->where('activity_id', $a->id)->get()->mapWithKeys(fn (ActivitySession $s): array => [$s->session_date->format('Y-m-d') => $s->id])->all();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
        $booking = $svc->book($d['2030-12-09'], $anna);

        expect(array_column($svc->moveTargets($booking->id, true), 'id'))->toBe([$d['2030-12-16'], $d['2030-12-23'], $d['2030-12-30'], $d['2031-01-06']]);
        $svc->collect($booking->id, Account::query()->sole()->id, '2030-12-01', null, null);

        expect(fn () => $svc->moveBooking($booking->id, $d['2031-01-06']))->toThrow(ActivityError::class, 'competenza dell\'anno fiscale 2030')
            ->and(array_column($svc->moveTargets($booking->id, true), 'id'))->toBe([$d['2030-12-16'], $d['2030-12-23'], $d['2030-12-30']])
            ->and($svc->moveBooking($booking->id, $d['2030-12-30']))->toBe([])
            ->and($svc->paid([$booking->id])[$booking->id] ?? 0)->toBeGreaterThan(0);
    });
});
