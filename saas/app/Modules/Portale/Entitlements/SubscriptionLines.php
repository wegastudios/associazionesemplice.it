<?php

declare(strict_types=1);

namespace App\Modules\Portale\Entitlements;

/**
 * Regole pure sulle righe dell'abbonamento v3: quali righe valgono oggi. Una riga vale da `starts_on` fino a `ends_on` più i
 * giorni di tolleranza (gli stessi del v2: il rinnovo arriva dal webhook di Stripe e può tardare), e se è stata tolta fino a
 * `retired_on` compreso (l'ultimo giorno pagato, senza tolleranza: è il cliente che l'ha tolta).
 *
 * @phpstan-type Line array{id: string, kind: string, code: string, version: int, qty: int, period: string|null, net_cents: int|null, starts_on: string, ends_on: string, retired_on: string|null, for: string|null}
 */
final class SubscriptionLines
{
    /** @param  Line  $line */
    public static function current(array $line, string $today, int $graceDays): bool
    {
        if ($line['starts_on'] > $today) {
            return false;
        }
        if ($line['retired_on'] !== null && $line['retired_on'] < $today) {
            return false;
        }

        return date('Y-m-d', (int) strtotime($line['ends_on'].' +'.max(0, $graceDays).' days')) >= $today;
    }

    /**
     * La riga del piano (o del bundle) che vale: quella in corso con la fine più lontana; senza righe in corso, l'ultima
     * scaduta (i diritti restano quelli, è lo stato dell'associazione a dire se è sospesa).
     *
     * @param  list<Line>  $lines
     * @return Line
     */
    public static function plan(array $lines, string $today, int $graceDays): array
    {
        $plans = array_values(array_filter($lines, static fn (array $l): bool => $l['kind'] === 'plan'));
        usort($plans, static fn (array $a, array $b): int => strcmp($b['ends_on'], $a['ends_on']));
        foreach ($plans as $line) {
            if (self::current($line, $today, $graceDays)) {
                return $line;
            }
        }

        return $plans[0];
    }

    /**
     * Gli add-on che lavorano oggi, nella forma di PlanLimits (codice, quantità, versione comprata). Lo stesso add-on su
     * due righe in corso (due ordini) somma le quantità; la versione è quella della riga più vecchia.
     *
     * @param  list<Line>  $lines
     * @return list<array{code: string, qty: int, version: int}>
     */
    public static function addons(array $lines, string $today, int $graceDays): array
    {
        $out = [];
        foreach ($lines as $line) {
            if ($line['kind'] !== 'addon' || ! self::current($line, $today, $graceDays)) {
                continue;
            }
            if (isset($out[$line['code']])) {
                $out[$line['code']]['qty'] += $line['qty'];
            } else {
                $out[$line['code']] = ['code' => $line['code'], 'qty' => $line['qty'], 'version' => $line['version']];
            }
        }

        return array_values($out);
    }

    /**
     * Le ricariche ancora valide, per add-on: unità comprate e scadenza, dalla più vecchia (si consumano in quest'ordine).
     *
     * @param  list<Line>  $lines
     * @return list<array{id: string, for: string, qty: int, ends_on: string}>
     */
    public static function recharges(array $lines, string $today): array
    {
        $out = [];
        foreach ($lines as $line) {
            if ($line['kind'] === 'recharge' && $line['for'] !== null && $line['starts_on'] <= $today && $line['ends_on'] >= $today) {
                $out[] = ['id' => $line['id'], 'for' => $line['for'], 'qty' => $line['qty'], 'ends_on' => $line['ends_on']];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['ends_on'], $b['ends_on']));

        return $out;
    }
}
