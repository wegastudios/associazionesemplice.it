<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use DateTimeImmutable;

/**
 * Regole pure delle spese attribuite ai fondi e della quadratura per persona (dal plugin, BalanceWatchRules, passi E9b-E9c):
 * come dividere una spesa tra i fondi, in che ordine, la quadratura rimborsato contro documentato e la finestra delle
 * verifiche di fine anno fiscale.
 *
 * @phpstan-type ReconRow array{person_id: string, reimbursed: int, documented: int, diff: int, status: string}
 * @phpstan-type Window array{start: string, end: string, notice_start: string, phase: string}
 */
final class FundWatchRules
{
    public const RECON_OK = 'ok';

    public const RECON_UNCOVERED = 'uncovered'; // rimborsato senza documentazione: da regolarizzare

    public const RECON_UNPAID = 'unpaid';       // documentato e non rimborsato: da rimborsare

    /** Chiusura dell'anno con rimborsi non documentati (impostazione watch_close_mode). */
    public const MODE_OFF = 0;

    public const MODE_WARN = 1;

    public const MODE_CONFIRM = 2;

    public const MODE_BLOCK = 3;

    /**
     * Come dividere una spesa tra più fondi, nell'ordine dato, ognuno al massimo per quanto gli manca.
     *
     * @param  array<string, int>  $capacity  fondo => centesimi ancora da coprire, già nell'ordine di precedenza
     * @return array<string, int> fondo => centesimi
     */
    public static function split(int $cents, array $capacity): array
    {
        $out = [];
        foreach ($capacity as $fundId => $room) {
            if ($cents <= 0) {
                break;
            }
            $part = min($cents, max(0, $room));
            if ($part > 0) {
                $out[$fundId] = $part;
                $cents -= $part;
            }
        }

        return $out;
    }

    /**
     * Ordine dei fondi candidati: prima quelli della stessa attività della spesa, poi i più vecchi.
     *
     * @template T of array{id: string, activity_id: string|null, created_at: string}
     *
     * @param  list<T>  $funds
     * @return list<T>
     */
    public static function orderFunds(array $funds, ?string $activityId): array
    {
        usort($funds, static function (array $a, array $b) use ($activityId): int {
            $sa = $activityId !== null && $a['activity_id'] === $activityId ? 0 : 1;
            $sb = $activityId !== null && $b['activity_id'] === $activityId ? 0 : 1;

            return [$sa, $a['created_at'], $a['id']] <=> [$sb, $b['created_at'], $b['id']];
        });

        return $funds;
    }

    /**
     * Quadratura per persona: rimborsato dai fondi contro spese documentate attribuite ai suoi fondi.
     *
     * @param  array<string, int>  $reimbursed  persona => centesimi rimborsati
     * @param  array<string, int>  $documented  persona => centesimi documentati
     * @param  int  $tolerance  differenza (centesimi) sotto cui una persona risulta in pari
     * @return list<ReconRow> prima chi ha le differenze più grandi
     */
    public static function reconcile(array $reimbursed, array $documented, int $tolerance): array
    {
        $rows = [];
        foreach (array_unique([...array_keys($reimbursed), ...array_keys($documented)]) as $pid) {
            $r = $reimbursed[$pid] ?? 0;
            $d = $documented[$pid] ?? 0;
            $diff = $r - $d;
            $status = self::RECON_OK;
            if ($diff > max(0, $tolerance)) {
                $status = self::RECON_UNCOVERED;
            } elseif (-$diff > max(0, $tolerance)) {
                $status = self::RECON_UNPAID;
            }
            $rows[] = ['person_id' => $pid, 'reimbursed' => $r, 'documented' => $d, 'diff' => $diff, 'status' => $status];
        }
        usort($rows, static fn (array $a, array $b): int => abs($b['diff']) <=> abs($a['diff']) ?: $a['person_id'] <=> $b['person_id']);

        return $rows;
    }

    /**
     * Le persone con una differenza oltre la tolleranza: solo quelle da regolarizzare, o anche quelle da rimborsare.
     *
     * @template T of array{status: string}
     *
     * @param  list<T>  $rows
     * @return list<T>
     */
    public static function gaps(array $rows, bool $onlyUncovered = false): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (self::isGap($r['status'], $onlyUncovered)) {
                $out[] = $r;
            }
        }

        return $out;
    }

    private static function isGap(string $status, bool $onlyUncovered): bool
    {
        return $status === self::RECON_UNCOVERED || (! $onlyUncovered && $status === self::RECON_UNPAID);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::RECON_OK => 'in pari',
            self::RECON_UNCOVERED => 'rimborsato senza documenti: da regolarizzare',
            self::RECON_UNPAID => 'documentato e non rimborsato: da rimborsare',
            default => '',
        };
    }

    /**
     * La finestra delle verifiche di fine anno fiscale: dal primo giorno del mese che sta $lead mesi prima dell'ultimo mese
     * dell'anno c'è l'avviso fisso («fixed»); nei $notice mesi prima, il preavviso che si può chiudere («notice»).
     *
     * @return Window
     */
    public static function yearEndWindow(string $today, string $yearStart, string $yearEnd, int $lead, int $notice): array
    {
        $from = (new DateTimeImmutable(substr($yearEnd, 0, 7).'-01'))->modify('-'.max(1, min(3, $lead)).' months')->format('Y-m-d');
        $noticeStart = max($yearStart, (new DateTimeImmutable($from))->modify('-'.max(0, min(11, $notice)).' months')->format('Y-m-d'));
        $phase = '';
        if ($today >= $from && $today <= $yearEnd) {
            $phase = 'fixed';
        } elseif ($notice > 0 && $today >= $noticeStart && $today < $from) {
            $phase = 'notice';
        }

        return ['start' => $from, 'end' => $yearEnd, 'notice_start' => $noticeStart, 'phase' => $phase];
    }
}
