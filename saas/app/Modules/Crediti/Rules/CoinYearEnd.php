<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Rules;

use DateTimeImmutable;

/**
 * L'anno sociale della moneta (dal plugin, CoinExpiry): è quello della tessera, cioè l'anno fiscale, con il mese d'inizio
 * dell'associazione (decisione del 18/11/2026). Solo date «AAAA-MM-GG», nessun accesso al database.
 */
final class CoinYearEnd
{
    /** Giorni prima della fine dell'anno sociale in cui parte l'email di avviso. */
    public const NOTICE_DAYS = 30;

    /** @return array{start: string, end: string, label: string} l'anno sociale che contiene $date */
    public static function yearOf(string $date, int $startMonth): array
    {
        $d = new DateTimeImmutable($date);
        $y = (int) $d->format('n') >= $startMonth ? (int) $d->format('Y') : (int) $d->format('Y') - 1;

        return self::year($y, $startMonth);
    }

    /** @return array{start: string, end: string, label: string} l'anno sociale finito prima di quello che contiene $date */
    public static function previousOf(string $date, int $startMonth): array
    {
        return self::year((int) substr(self::yearOf($date, $startMonth)['start'], 0, 4) - 1, $startMonth);
    }

    /** Il giorno da cui parte l'avviso: trenta giorni prima della fine. */
    public static function noticeFrom(string $end): string
    {
        return (new DateTimeImmutable($end))->modify('-'.self::NOTICE_DAYS.' days')->format('Y-m-d');
    }

    /** Il giorno dopo la fine: quello in cui la moneta scade. */
    public static function dayAfter(string $end): string
    {
        return (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
    }

    /** «Scaduti a fine anno sociale 2026» (o «2025/2026»): l'etichetta della voce, e la chiave di «una volta per anno». */
    public static function label(string $yearLabel): string
    {
        return 'Scaduti a fine anno sociale '.$yearLabel;
    }

    /** @return array{start: string, end: string, label: string} */
    private static function year(int $startYear, int $startMonth): array
    {
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $startYear, $startMonth));

        return ['start' => $start->format('Y-m-d'), 'end' => $start->modify('+1 year')->modify('-1 day')->format('Y-m-d'),
            'label' => $startMonth === 1 ? (string) $startYear : $startYear.'/'.($startYear + 1)];
    }
}
