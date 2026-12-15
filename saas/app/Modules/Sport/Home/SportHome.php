<?php

declare(strict_types=1);

namespace App\Modules\Sport\Home;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Sport\Rules\Expiry;
use App\Modules\Sport\Rules\InsuranceRules;
use App\Modules\Sport\Services\AffiliationService;
use App\Modules\Sport\Services\InsuranceService;
use App\Modules\Sport\Services\WorkService;

/**
 * Bacheca: affiliazioni e tessere in scadenza o scadute da poco, volontari senza copertura assicurativa, comunicazioni
 * dei rapporti di lavoro sportivo da fare. Sono solo avvisi: non bloccano nulla.
 */
final readonly class SportHome implements HomeWidget
{
    /** Le scadute da più di questi giorni sono storia (stagioni passate), non si segnalano. */
    private const RECENT_DAYS = 60;

    public function __construct(private AddOns $addOns, private AffiliationService $affiliations, private InsuranceService $insurance, private WorkService $work) {}

    public function items(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople) || ! $this->addOns->enabled(Feature::Sport)) {
            return [];
        }
        $today = AffiliationService::today();
        $out = [];

        $aff = $this->recent($this->affiliations->affiliations('', '', $today), $today);
        if ($aff['expiring'] + $aff['expired'] > 0) {
            $out[] = HomeItem::todo('Affiliazioni: '.self::text($aff), '/gestionale/sport/affiliazioni', $aff['expired'] > 0 ? 'danger' : 'warn', 'Apri le affiliazioni', 40);
        }
        $cards = $this->recent($this->affiliations->cards([], $today), $today);
        if ($cards['expiring'] + $cards['expired'] > 0) {
            $out[] = HomeItem::todo('Tessere degli enti: '.self::text($cards), '/gestionale/sport/tessere', $cards['expired'] > 0 ? 'danger' : 'warn', 'Apri le tessere', 41);
        }
        $ins = $this->insurance->counts($today);
        $uncovered = $ins[InsuranceRules::NONE] + $ins[InsuranceRules::EXPIRED];
        if ($uncovered > 0) {
            $out[] = HomeItem::todo($uncovered === 1 ? '1 volontario senza copertura assicurativa' : "{$uncovered} volontari senza copertura assicurativa", '/gestionale/sport/assicurazioni', 'danger', 'Apri le assicurazioni', 42);
        }
        if ($ins[InsuranceRules::EXPIRING] > 0) {
            $n = $ins[InsuranceRules::EXPIRING];
            $out[] = HomeItem::todo($n === 1 ? '1 assicurazione in scadenza' : "{$n} assicurazioni in scadenza", '/gestionale/sport/assicurazioni', 'warn', 'Apri le assicurazioni', 43);
        }
        $overdue = 0;
        $pending = 0;
        foreach ($operator->can(Ability::IssueRefunds) ? $this->work->contracts($today) : [] as $c) {
            $overdue += $c['comm_status'] === 'overdue' ? 1 : 0;
            $pending += $c['comm_status'] === 'pending' ? 1 : 0;
        }
        if ($overdue + $pending > 0) {
            $parts = [];
            if ($overdue > 0) {
                $parts[] = $overdue === 1 ? '1 scaduta' : "{$overdue} scadute";
            }
            if ($pending > 0) {
                $parts[] = $pending === 1 ? '1 da fare' : "{$pending} da fare";
            }
            $out[] = HomeItem::todo('Comunicazioni dei rapporti di lavoro sportivo: '.implode(', ', $parts), '/gestionale/sport/lavoro', $overdue > 0 ? 'danger' : 'warn', 'Apri il lavoro sportivo', 44);
        }

        return $out;
    }

    /**
     * Quante scadono presto e quante sono scadute da poco.
     *
     * @param  list<array{status: string, expires_on: string|null}>  $rows
     * @return array{expiring: int, expired: int}
     */
    private function recent(array $rows, string $today): array
    {
        $limit = now('Europe/Rome')->subDays(self::RECENT_DAYS)->toDateString();
        $n = ['expiring' => 0, 'expired' => 0];
        foreach ($rows as $r) {
            if ($r['status'] === Expiry::EXPIRING) {
                $n['expiring']++;
            } elseif ($r['status'] === Expiry::EXPIRED && $r['expires_on'] !== null && $r['expires_on'] >= $limit && $r['expires_on'] <= $today) {
                $n['expired']++;
            }
        }

        return $n;
    }

    /**
     * Per nomi femminili (affiliazioni, tessere): «1 scaduta, 2 in scadenza».
     *
     * @param  array{expiring: int, expired: int}  $n
     */
    private static function text(array $n): string
    {
        $parts = [];
        if ($n['expired'] > 0) {
            $parts[] = $n['expired'] === 1 ? '1 scaduta' : "{$n['expired']} scadute";
        }
        if ($n['expiring'] > 0) {
            $parts[] = "{$n['expiring']} in scadenza";
        }

        return implode(', ', $parts);
    }
}
