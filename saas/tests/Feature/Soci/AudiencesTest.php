<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Soci\Contracts\AudienceGroup;
use App\Modules\Soci\Contracts\Audiences;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\ConsentSource;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\ConsentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Destinatari delle comunicazioni (contratti per l'add-on Comunicazioni): gruppi di soci, ospiti all'email di chi li
 * ospita, consensi per canale, iscritti e prenotati di un'attività. Dati inventati.
 */

function audienceMembership(string $orgId, string $personId, string $from, string $to): void
{
    DB::table('app.memberships')->insert([
        'org_id' => $orgId, 'id' => Str::uuid7()->toString(), 'person_id' => $personId, 'social_year' => substr($from, 0, 4),
        'valid_from' => $from, 'valid_to' => $to, 'source' => 'manual', 'created_at' => now(),
    ]);
}

it('sceglie i gruppi di soci e porta l\'ospite all\'email di chi lo ospita', function (): void {
    $org = $this->createOrg('Polisportiva Alfa');
    $today = now()->toDateString();

    $ids = $this->orgContext()->run($org->id, function () use ($org, $today): array {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'phone' => '3331112222', 'type' => 'ordinary']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Verdi', 'email' => 'bruno@example.com', 'type' => 'volunteer']);
        $carla = Person::create(['first_name' => 'Carla', 'last_name' => 'Bianchi', 'email' => 'carla@example.com', 'type' => 'ordinary']);
        $dario = Person::create(['first_name' => 'Dario', 'last_name' => 'Neri', 'type' => 'guest', 'host_person_id' => $anna->id]);
        audienceMembership($org->id, $anna->id, now()->subMonths(2)->toDateString(), now()->addMonths(6)->toDateString());
        audienceMembership($org->id, $bruno->id, now()->subMonths(11)->toDateString(), now()->addDays(10)->toDateString());
        audienceMembership($org->id, $carla->id, now()->subYears(2)->toDateString(), now()->subMonths(3)->toDateString());
        app(ConsentService::class)->set($anna->id, ConsentChannel::Newsletter, true, ConsentSource::Paper);
        app(ConsentService::class)->set($anna->id, ConsentChannel::Rules, true, ConsentSource::Paper);

        return ['anna' => $anna->id, 'bruno' => $bruno->id, 'carla' => $carla->id, 'dario' => $dario->id, 'today' => $today];
    });

    $this->orgContext()->run($org->id, function () use ($ids): void {
        $a = app(Audiences::class);
        $col = static fn (array $rows): array => array_column($rows, 'id');

        expect($col($a->group(AudienceGroup::Active)))->toEqualCanonicalizing([$ids['anna'], $ids['bruno']])
            ->and($col($a->group(AudienceGroup::Expiring)))->toBe([$ids['bruno']])
            ->and($col($a->group(AudienceGroup::Expired)))->toBe([$ids['carla']])
            ->and($col($a->group(AudienceGroup::Volunteers)))->toBe([$ids['bruno']])
            ->and($col($a->group(AudienceGroup::WithoutRules)))->not->toContain($ids['anna'])
            ->and($col($a->group(AudienceGroup::All)))->toHaveCount(4);

        $guest = $a->group(AudienceGroup::Guests)[0];
        expect($guest['id'])->toBe($ids['dario'])
            ->and($guest['email'])->toBe('anna@example.com')
            ->and($guest['via_host'])->toBeTrue();

        $anna = $a->people([$ids['anna']])[0];
        expect($anna['phone'])->toBe('3331112222')
            ->and($anna['active_until'])->not->toBeNull()
            ->and($anna['via_host'])->toBeFalse();

        expect($a->withConsent(ConsentChannel::Newsletter, [$ids['anna'], $ids['bruno']]))->toBe([$ids['anna']])
            ->and($a->consenting(ConsentChannel::Newsletter))->toBe([$ids['anna']]);
    });
});

it('dà gli iscritti di un corso nel mese e i prenotati di una data', function (): void {
    $org = $this->createOrg('Polisportiva Alfa');

    $this->orgContext()->run($org->id, function () use ($org): void {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'type' => 'ordinary']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Verdi', 'type' => 'ordinary']);
        $activity = Str::uuid7()->toString();
        DB::table('app.activities')->insert(['org_id' => $org->id, 'id' => $activity, 'kind' => 'course', 'name' => 'Yoga', 'social_year' => now()->format('Y'), 'created_at' => now(), 'updated_at' => now()]);
        $month = now()->format('Y-m');
        DB::table('app.enrollments')->insert([
            ['org_id' => $org->id, 'id' => Str::uuid7()->toString(), 'activity_id' => $activity, 'person_id' => $anna->id, 'start_month' => $month, 'end_month' => null, 'cancelled_at' => null],
            ['org_id' => $org->id, 'id' => Str::uuid7()->toString(), 'activity_id' => $activity, 'person_id' => $bruno->id, 'start_month' => $month, 'end_month' => null, 'cancelled_at' => now()],
        ]);
        $session = Str::uuid7()->toString();
        $day = now()->addDays(3)->toDateString();
        DB::table('app.activity_sessions')->insert(['org_id' => $org->id, 'id' => $session, 'activity_id' => $activity, 'session_date' => $day]);
        DB::table('app.session_bookings')->insert(['org_id' => $org->id, 'id' => Str::uuid7()->toString(), 'session_id' => $session, 'person_id' => $bruno->id, 'status' => 'booked']);

        $p = app(ActivityParticipants::class);
        expect($p->enrolled($activity))->toBe([$anna->id])
            ->and($p->booked($activity, $day))->toBe([$bruno->id])
            ->and($p->booked($activity))->toBe([$bruno->id])
            ->and($p->booked($activity, now()->toDateString()))->toBe([]);

        $empty = Str::uuid7()->toString();
        $archived = Str::uuid7()->toString();
        DB::table('app.activities')->insert([
            ['org_id' => $org->id, 'id' => $empty, 'kind' => 'event', 'name' => 'Gita', 'social_year' => now()->format('Y'), 'archived_at' => null, 'created_at' => now(), 'updated_at' => now()],
            ['org_id' => $org->id, 'id' => $archived, 'kind' => 'course', 'name' => 'Vecchio', 'social_year' => now()->format('Y'), 'archived_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $rosters = collect($p->rosters())->keyBy('id');
        expect($rosters->keys()->all())->toEqualCanonicalizing([$activity, $empty])
            ->and($rosters[$activity]['enrolled'])->toBe([$anna->id])
            ->and($rosters[$activity]['count'])->toBe(1)
            ->and($rosters[$activity]['kind'])->toBe('course')
            ->and($rosters[$empty]['count'])->toBe(0)
            ->and($p->rosters(now()->subMonths(2)->toDateString())[0]['count'] ?? 0)->toBe(0);
    });

    // RLS: un'altra associazione non vede attività né iscritti della prima.
    $other = $this->createOrg('Circolo Beta');
    $this->orgContext()->run($other->id, function (): void {
        expect(app(ActivityParticipants::class)->rosters())->toBe([]);
    });
});
