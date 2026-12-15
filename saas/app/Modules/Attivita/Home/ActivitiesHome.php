<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Home;

use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\GuestInvites;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\PublicRequestService;
use App\Modules\Attivita\Services\TrialService;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Home: lezioni ed eventi di oggi; chi ha fatto una prova gratuita negli ultimi 30 giorni e non si è iscritto; importi a favore scaduti. */
final readonly class ActivitiesHome implements HomeWidget
{
    /** Prove recenti senza iscrizione mostrate in Bacheca, al massimo. */
    private const TRIALS_SHOWN = 10;

    public function __construct(private AttendanceService $attendance, private TrialService $trials, private Features $features) {}

    public function items(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewActivities)) {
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
        if ($this->features->enabled(Feature::PublicRequests)) {
            $site = app(PublicRequestService::class);
            ['full' => $full, 'seats' => $refused] = $site->queueAlert();
            if ($full !== null) { // come l'avviso in Bacheca del plugin: le richieste nuove non entrano
                $out[] = HomeItem::todo('Le richieste dal sito sono al limite', '/gestionale/attivita/richieste-dal-sito', 'warn', $full, 35);
            }
            if ($refused !== null) {
                $out[] = HomeItem::todo('Richieste dal sito respinte: troppi posti chiesti', '/gestionale/attivita/richieste-dal-sito', 'info', $refused, 45);
            }
            $requests = $site->pendingCount();
            if ($requests > 0) {
                $out[] = HomeItem::todo(($requests === 1 ? '1 richiesta' : $requests.' richieste').' dal sito da approvare', '/gestionale/attivita/richieste-dal-sito', 'warn', null, 40);
            }
        }
        // Ospiti da invitare ad associarsi (dal plugin): restano tra i «Da fare» finché qualcuno non preme «Fatto».
        $invites = app(GuestInvites::class)->count();
        if ($invites > 0) {
            $out[] = HomeItem::todo(($invites === 1 ? '1 ospite' : $invites.' ospiti').' da invitare ad associarsi', '/gestionale/attivita/ospiti-da-invitare', 'info', null, 60);
        }
        if ($this->features->enabled(Feature::LessonsBilling) && $operator->can(Ability::ManageCourses)) {
            $expired = count(app(LessonCreditService::class)->expiredOpen());
            if ($expired > 0) {
                $out[] = HomeItem::todo(($expired === 1 ? '1 importo a favore scaduto' : $expired.' importi a favore scaduti').' da chiudere', '/gestionale/attivita', 'warn', null, 50);
            }
        }

        return $out;
    }
}
