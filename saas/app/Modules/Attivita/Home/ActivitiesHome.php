<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Home;

use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\TrialService;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Home: lezioni ed eventi di oggi; chi ha fatto una prova gratuita negli ultimi 30 giorni e non si è iscritto. */
final readonly class ActivitiesHome implements HomeWidget
{
    /** Prove recenti senza iscrizione mostrate in Bacheca, al massimo. */
    private const TRIALS_SHOWN = 10;

    public function __construct(private AttendanceService $attendance, private TrialService $trials) {}

    public function items(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople)) {
            return [];
        }
        $today = now('Europe/Rome')->toDateString();
        $out = [];
        foreach ($this->attendance->calendar($today, $today) as $x) {
            $detail = $x['taken'] !== null ? $x['taken'].($x['capacity'] !== null ? ' su '.$x['capacity'] : '').' prenotati' : $x['kind'];
            $out[] = HomeItem::today($x['start'] ?? '00:00', $x['title'], $detail, $x['session_id'] !== null ? '/gestionale/attivita/date/'.$x['session_id'] : '/gestionale/attivita/'.$x['activity_id']);
        }
        foreach (array_slice($this->trials->notEnrolled(now('Europe/Rome')->subDays(30)->toDateString()), 0, self::TRIALS_SHOWN) as $t) {
            $out[] = HomeItem::todo('Prova senza iscrizione: '.$t['name'], '/gestionale/attivita/'.$t['activity_id'], 'info',
                $t['activity_name'].' · '.TrialService::daysText([$t['last_date']]).($t['count'] > 1 ? ' (prove: '.$t['count'].')' : ''), 70);
        }

        return $out;
    }
}
