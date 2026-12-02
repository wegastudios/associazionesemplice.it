<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Sito\Services\ActivityContent;

// Dal contratto di Attività ai contenuti del sito: eventi con la prima data, corsi con i giorni della settimana.
it('trasforma le attività sul sito in eventi e corsi', function (): void {
    $fake = new class implements PublicActivities
    {
        public function all(): array
        {
            return [
                ['id' => 'e2', 'name' => 'Tombola', 'kind' => 'event', 'description' => null, 'location' => 'Sala', 'price_cents' => 0, 'guest_price_cents' => null, 'weekdays' => [], 'starts_on' => null, 'ends_on' => null, 'has_poster' => false, 'updated_at' => '2026-12-01T10:00:00+01:00',
                    'sessions' => [['date' => '2026-12-28', 'start' => '17:00', 'end' => null, 'location' => null, 'free_seats' => null]]],
                ['id' => 'e1', 'name' => 'Concerto', 'kind' => 'event', 'description' => 'Musica', 'location' => 'Teatro', 'price_cents' => 1000, 'guest_price_cents' => 1500, 'weekdays' => [], 'starts_on' => null, 'ends_on' => null, 'has_poster' => true, 'updated_at' => '2026-12-01T10:00:00+01:00',
                    'sessions' => [['date' => '2026-12-20', 'start' => '21:00', 'end' => '23:00', 'location' => 'Sala Grande', 'free_seats' => 5]]],
                ['id' => 'e3', 'name' => 'Senza date', 'kind' => 'event', 'description' => null, 'location' => null, 'price_cents' => 0, 'guest_price_cents' => null, 'weekdays' => [], 'starts_on' => null, 'ends_on' => null, 'has_poster' => false, 'updated_at' => '2026-12-01T10:00:00+01:00', 'sessions' => []],
                ['id' => 'c1', 'name' => 'Yoga', 'kind' => 'course', 'description' => 'Per tutti', 'location' => 'Palestra', 'price_cents' => 2500, 'guest_price_cents' => null, 'weekdays' => [1, 3], 'starts_on' => '2026-09-15', 'ends_on' => '2027-06-30', 'has_poster' => false, 'updated_at' => '2026-12-01T10:00:00+01:00',
                    'sessions' => [['date' => '2026-12-07', 'start' => '18:00', 'end' => '19:00', 'location' => null, 'free_seats' => 3]]],
            ];
        }

        public function poster(string $activityId): ?array
        {
            return null;
        }

        public function changedSince(DateTimeInterface $since): array
        {
            return [];
        }
    };

    $content = (new ActivityContent($fake))->forSite();

    expect(array_map(static fn ($e): string => $e->name, $content->events))->toBe(['Concerto', 'Tombola'])
        ->and($content->events[0]->startsAt)->toBe('2026-12-20 21:00')->and($content->events[0]->endsAt)->toBe('2026-12-20 23:00')
        ->and($content->events[0]->place)->toBe('Sala Grande')->and($content->events[0]->seatsFree)->toBe(5)
        ->and($content->events[1]->description)->toBe('')->and($content->events[1]->place)->toBe('Sala')
        ->and($content->courses)->toHaveCount(1)
        ->and($content->courses[0]->schedule)->toBe([['weekday' => 1, 'from' => '18:00', 'to' => '19:00'], ['weekday' => 3, 'from' => '18:00', 'to' => '19:00']])
        ->and($content->courses[0]->feeCents)->toBe(2500);
});
