<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Sito\Contracts\PublicCourse;
use App\Modules\Sito\Contracts\PublicEvent;
use App\Modules\Sito\Contracts\SiteContent;

/**
 * Dal contratto di Attività (attività «sul sito») ai contenuti che il generatore mette nelle pagine: gli eventi con la
 * loro prima data futura, i corsi con i giorni e gli orari della settimana. Le locandine arrivano con la tappa delle
 * immagini (togliere i dati EXIF e produrre WebP/AVIF): per ora le pagine non le mostrano.
 *
 * @phpstan-import-type PublicActivity from PublicActivities
 */
final readonly class ActivityContent
{
    public function __construct(private PublicActivities $activities) {}

    public function forSite(): SiteContent
    {
        $events = [];
        $courses = [];
        foreach ($this->activities->all() as $a) {
            if ($a['kind'] === 'event') {
                $event = $this->event($a);
                if ($event !== null) {
                    $events[] = $event;
                }
            } else {
                $courses[] = $this->course($a);
            }
        }
        usort($events, static fn (PublicEvent $x, PublicEvent $y): int => [$x->startsAt, $x->name] <=> [$y->startsAt, $y->name]);
        usort($courses, static fn (PublicCourse $x, PublicCourse $y): int => $x->name <=> $y->name);

        return new SiteContent($events, $courses);
    }

    /** @param  PublicActivity  $a */
    private function event(array $a): ?PublicEvent
    {
        $first = $a['sessions'][0] ?? null;
        if ($first === null) {
            return null;
        }
        $start = $first['date'].' '.($first['start'] ?? '00:00');

        return new PublicEvent(
            $a['id'], $a['name'], $a['description'] ?? '', $start,
            $first['end'] !== null ? $first['date'].' '.$first['end'] : null,
            $first['location'] ?? $a['location'], $a['price_cents'], $first['free_seats'], null, $a['updated_at'],
        );
    }

    /** @param  PublicActivity  $a */
    private function course(array $a): PublicCourse
    {
        $first = $a['sessions'][0] ?? null;
        $schedule = [];
        foreach ($a['weekdays'] as $day) {
            $schedule[] = ['weekday' => $day, 'from' => $first['start'] ?? '', 'to' => $first['end'] ?? ''];
        }

        return new PublicCourse($a['id'], $a['name'], $a['description'] ?? '', $schedule, $a['location'], $a['price_cents'], $first['free_seats'] ?? null, null, $a['updated_at']);
    }
}
