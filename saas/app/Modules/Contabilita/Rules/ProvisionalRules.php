<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use App\Modules\Contabilita\Contracts\Money;
use DateTimeImmutable;

/**
 * Regole pure del rendiconto provvisorio (dal plugin, BalanceWatchRules): tendenza a fine anno stimata dai giorni
 * trascorsi, avvisi sulle soglie (spese non coperte, avanzo troppo alto), mesi dell'anno fiscale, quota del preventivo per
 * i mesi conclusi. Il resto sta in {@see \App\Modules\Contabilita\Fiscal\ProvisionalStatement}.
 *
 * @phpstan-type Alert array{kind: string, gap: int, percent: int|null}
 */
final class ProvisionalRules
{
    public const UNCOVERED = 'uncovered';

    public const SURPLUS = 'surplus';

    /** Giorni di un mese «tipo» per trasformare i mesi minimi in giorni. */
    public const DAYS_PER_MONTH = 30;

    /**
     * Stima di fine anno: quanto già registrato, riportato all'anno intero in proporzione ai giorni trascorsi.
     *
     * @return array{income: int, expense: int}
     */
    public static function projection(int $income, int $expense, int $elapsedDays, int $totalDays): array
    {
        if ($elapsedDays <= 0 || $totalDays <= 0) {
            return ['income' => 0, 'expense' => 0];
        }
        $scale = $totalDays / min($elapsedDays, $totalDays);

        return ['income' => (int) round($income * $scale), 'expense' => (int) round($expense * $scale)];
    }

    /** Sono passati abbastanza giorni per fidarsi della tendenza? */
    public static function enoughData(int $elapsedDays, int $minMonths): bool
    {
        return $elapsedDays >= max(1, $minMonths) * self::DAYS_PER_MONTH;
    }

    /**
     * Gli avvisi sulla tendenza di fine anno. Spese non coperte: le uscite superano le entrate di più di $overPct per cento
     * delle entrate. Avanzo troppo alto: le entrate superano le uscite di più di $surplusPct per cento delle uscite.
     *
     * @return list<Alert>
     */
    public static function alerts(int $income, int $expense, int $overPct, int $surplusPct): array
    {
        $out = [];
        $gap = $expense - $income;
        if ($gap > 0 && ($income <= 0 || $gap * 100 > max(0, $overPct) * $income)) {
            $out[] = ['kind' => self::UNCOVERED, 'gap' => $gap, 'percent' => $income > 0 ? (int) round($gap * 100 / $income) : null];
        }
        $gap = $income - $expense;
        if ($gap > 0 && ($expense <= 0 || $gap * 100 > max(0, $surplusPct) * $expense)) {
            $out[] = ['kind' => self::SURPLUS, 'gap' => $gap, 'percent' => $expense > 0 ? (int) round($gap * 100 / $expense) : null];
        }

        return $out;
    }

    /** @param Alert $alert il messaggio per chi legge: cosa succede a fine anno e cosa fare */
    public static function message(array $alert): string
    {
        $gap = Money::format($alert['gap']);
        $pct = $alert['percent'] === null ? '' : ' ('.$alert['percent'].'% in più)';
        if ($alert['kind'] === self::UNCOVERED) {
            return 'Di questo passo l\'anno si chiude con uscite superiori alle entrate di '.$gap.$pct.': le spese non sono coperte. Conviene rimandare o ridurre le spese non urgenti e cercare nuove entrate (quote, eventi, contributi) prima della fine dell\'anno.';
        }

        return 'Di questo passo l\'anno si chiude con entrate superiori alle uscite di '.$gap.$pct.': un avanzo molto più alto del necessario. Conviene usarlo per le attività dei soci (corsi, eventi, attrezzature) o rivedere le quote, e parlarne in consiglio direttivo.';
    }

    public static function title(string $kind): string
    {
        return $kind === self::UNCOVERED ? 'Spese non coperte' : 'Avanzo troppo alto';
    }

    /** Mesi interi già conclusi dell'anno fiscale che inizia il giorno $startsOn: 0 nel primo mese, 11 nell'ultimo. */
    public static function completedMonths(string $today, string $startsOn): int
    {
        $start = (int) substr($startsOn, 5, 2);
        $months = ((int) substr($today, 0, 4) - (int) substr($startsOn, 0, 4)) * 12 + (int) substr($today, 5, 2) - $start;

        return max(0, min(12, $months));
    }

    /**
     * I 12 mesi («AAAA-MM») dell'anno fiscale che inizia il giorno $startsOn.
     *
     * @return list<string>
     */
    public static function months(string $startsOn): array
    {
        $first = new DateTimeImmutable(substr($startsOn, 0, 7).'-01');
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            $out[] = $first->modify('+'.$i.' months')->format('Y-m');
        }

        return $out;
    }

    /**
     * Primo e ultimo giorno di un mese «AAAA-MM».
     *
     * @return array{0: string, 1: string}
     */
    public static function monthRange(string $month): array
    {
        $first = new DateTimeImmutable($month.'-01');

        return [$first->format('Y-m-d'), $first->modify('last day of this month')->format('Y-m-d')];
    }

    /** Giorni da una data all'altra, entrambe comprese. */
    public static function daysBetween(string $from, string $to): int
    {
        $a = new DateTimeImmutable($from);
        $b = new DateTimeImmutable($to);

        return $b < $a ? 0 : (int) $a->diff($b)->days + 1;
    }

    /** Quanto sta già dentro il preventivo annuale in proporzione ai mesi conclusi. */
    public static function plannedShare(int $annualCents, int $completedMonths): int
    {
        return (int) round($annualCents * max(0, min(12, $completedMonths)) / 12);
    }
}
