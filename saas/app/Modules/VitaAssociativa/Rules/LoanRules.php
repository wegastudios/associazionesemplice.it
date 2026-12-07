<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Rules;

use DateTimeImmutable;

/** Regole pure dell'inventario e dei prestiti: stato di un bene, prestito scaduto, date, pezzi disponibili. Portate da LoanRules del plugin. */
final class LoanRules
{
    public const OUT = 'out';

    public const OVERDUE = 'overdue';

    public const RETURNED = 'returned';

    /** @return array<string, string> */
    public static function itemStates(): array
    {
        return ['good' => 'Buono', 'worn' => 'Usurato', 'broken' => 'Da riparare', 'lost' => 'Perso', 'retired' => 'Dismesso'];
    }

    /** Stati in cui il bene si può prestare. */
    public static function lendableState(string $state): bool
    {
        return in_array($state, ['good', 'worn'], true);
    }

    /** @return array<string, string> */
    public static function loanLabels(): array
    {
        return [self::OUT => 'In prestito', self::OVERDUE => 'Rientro scaduto', self::RETURNED => 'Rientrato'];
    }

    /** Un prestito non rientrato è scaduto dal giorno dopo la data di rientro prevista. */
    public static function isOverdue(string $dueOn, ?string $returnedOn, string $today): bool
    {
        return ($returnedOn === null || $returnedOn === '') && $dueOn < $today;
    }

    /** @return string out | overdue | returned */
    public static function status(string $dueOn, ?string $returnedOn, string $today): string
    {
        if ($returnedOn !== null && $returnedOn !== '') {
            return self::RETURNED;
        }

        return $dueOn < $today ? self::OVERDUE : self::OUT;
    }

    /** Giorni di ritardo (0 se non è scaduto o è già rientrato). */
    public static function daysLate(string $dueOn, ?string $returnedOn, string $today): int
    {
        if (! self::isOverdue($dueOn, $returnedOn, $today)) {
            return 0;
        }

        return (int) round((strtotime($today.' 12:00:00 UTC') - strtotime($dueOn.' 12:00:00 UTC')) / 86400);
    }

    public static function isDate(string $v): bool
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $v);

        return $dt !== false && $dt->format('Y-m-d') === $v;
    }

    /** Messaggio d'errore per le date di un prestito, null se vanno bene. */
    public static function checkDates(string $lentOn, string $dueOn): ?string
    {
        if (! self::isDate($lentOn)) {
            return 'Indica la data di uscita.';
        }
        if (! self::isDate($dueOn)) {
            return 'Indica la data di rientro prevista.';
        }

        return $dueOn < $lentOn ? 'Il rientro previsto non può venire prima dell\'uscita.' : null;
    }

    /** Messaggio d'errore per la data del rientro effettivo, null se va bene. */
    public static function checkReturn(string $lentOn, string $returnedOn): ?string
    {
        if (! self::isDate($returnedOn)) {
            return 'Indica la data del rientro.';
        }

        return $returnedOn < $lentOn ? 'Il rientro non può essere prima dell\'uscita.' : null;
    }

    /** Pezzi ancora disponibili: quantità totale meno quelli fuori. */
    public static function available(int $quantity, int $out): int
    {
        return max(0, $quantity - max(0, $out));
    }

    /** Messaggio d'errore se non si può prestare quella quantità, null se si può. */
    public static function checkQuantity(int $wanted, int $available, string $state): ?string
    {
        if (! self::lendableState($state)) {
            return 'Questo bene non si può prestare ('.mb_strtolower(self::itemStates()[$state] ?? $state).').';
        }
        if ($wanted < 1) {
            return 'Indica quanti pezzi escono.';
        }
        if ($wanted <= $available) {
            return null;
        }

        return $available === 0 ? 'Tutti i pezzi sono già in prestito.' : 'Ne restano disponibili solo '.$available.'.';
    }
}
