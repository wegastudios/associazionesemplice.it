<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use DateTimeImmutable;

/**
 * Regole pure dei registri IVA e della liquidazione periodica (add-on Fiscale). Scritte dalle norme, non dal plugin.
 *
 * DA FAR CONTROLLARE AI CONSULENTI prima di accendere la funzione. Fonti (fino al 31/12/2026; dal 1/1/2027 gli stessi
 * istituti stanno nel Testo unico IVA, D.Lgs. 19/1/2026 n. 10, GU n. 24 del 30/1/2026 S.O. n. 4, che dal 1/1/2027
 * abroga gli articoli del DPR 633/72 qui citati (art. 170 c. 1 lett. a; art. 171). Corrispondenze lette nelle note di
 * provenienza del testo in GU, DA FAR CONTROLLARE: art. 23 → art. 86 TU, art. 24 → art. 87, art. 25 → art. 88,
 * art. 19-ter → art. 60, art. 74 c. 6 → art. 139 c. 6):
 * - registri: DPR 633/72 art. 23 (fatture emesse; TU art. 86), art. 24 (corrispettivi; TU art. 87), art. 25 (acquisti;
 *   TU art. 88);
 * - liquidazione mensile: DPR 100/98 art. 1 c. 1, versamento entro il 16 del mese dopo;
 * - liquidazione trimestrale su opzione: DPR 542/99 art. 7, versamento entro il 16 del secondo mese dopo il trimestre; il
 *   quarto trimestre entro il 16 marzo dell'anno dopo;
 * - proroga di agosto: DL 16/2012 art. 3-quater (i versamenti dal 1° al 20 agosto si fanno entro il 20);
 * - scadenza di sabato o di festivo: si passa al primo giorno lavorativo dopo (DL 70/2011 art. 7 c. 2 lett. l).
 * La liquidazione definitiva è del commercialista (decisione del titolare, 3/12/2026): il gestionale prepara i registri e
 * un riepilogo del periodo (IVA a debito, a credito, credito dal periodo prima) con la scadenza come promemoria. Non
 * calcola gli interessi della trimestrale, il rinvio dei versamenti piccoli né le soglie di volume d'affari, e non
 * calcola l'acconto di dicembre (L. 405/1990 art. 6) né la dichiarazione annuale: li decide il commercialista. Le colonne
 * «interest» delle liquidazioni restano a zero (quelle chiuse prima di questa regola restano com'erano).
 *
 * Importi in centesimi.
 *
 * @phpstan-type Period array{key: string, label: string, from: string, to: string, due: string, quarter: int|null}
 * @phpstan-type Settlement array{debit: int, credit: int, carried_in: int, balance: int, interest: int, payable: int, carried_out: int}
 */
final class VatRules
{
    public const MONTHLY = 'monthly';

    public const QUARTERLY = 'quarterly';

    private const MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    public static function isRegime(string $regime): bool
    {
        return $regime === self::MONTHLY || $regime === self::QUARTERLY;
    }

    /** @return array<string, string> */
    public static function regimeLabels(): array
    {
        return [self::MONTHLY => 'Mensile', self::QUARTERLY => 'Trimestrale'];
    }

    /**
     * I periodi di liquidazione dell'anno solare (l'IVA va per anno solare, non per anno fiscale dell'associazione).
     *
     * @return list<Period>
     */
    public static function periods(int $year, string $regime): array
    {
        $out = [];
        if ($regime === self::QUARTERLY) {
            for ($q = 1; $q <= 4; $q++) {
                $from = sprintf('%04d-%02d-01', $year, $q * 3 - 2);
                $to = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $q * 3)))->modify('last day of this month')->format('Y-m-d');
                $due = $q === 4 ? sprintf('%04d-03-16', $year + 1) : (new DateTimeImmutable($from))->modify('+4 months')->format('Y-m-16');
                $out[] = ['key' => sprintf('%04d-T%d', $year, $q), 'label' => $q.'º trimestre '.$year, 'from' => $from, 'to' => $to, 'due' => self::dueDate($due), 'quarter' => $q];
            }

            return $out;
        }
        for ($m = 1; $m <= 12; $m++) {
            $from = sprintf('%04d-%02d-01', $year, $m);
            $first = new DateTimeImmutable($from);
            $out[] = ['key' => sprintf('%04d-%02d', $year, $m), 'label' => ucfirst(self::MONTHS[$m - 1]).' '.$year, 'from' => $from,
                'to' => $first->modify('last day of this month')->format('Y-m-d'), 'due' => self::dueDate($first->modify('first day of next month')->format('Y-m-16')), 'quarter' => null];
        }

        return $out;
    }

    /** La scadenza effettiva: proroga di agosto al 20, poi sabato, domenica e festivi al primo giorno lavorativo. */
    public static function dueDate(string $date): string
    {
        $d = new DateTimeImmutable($date);
        if ($d->format('m') === '08' && (int) $d->format('d') <= 20) {
            $d = $d->setDate((int) $d->format('Y'), 8, 20);
        }
        while ((int) $d->format('N') >= 6 || self::holiday($d)) {
            $d = $d->modify('+1 day');
        }

        return $d->format('Y-m-d');
    }

    /** Festività nazionali (L. 260/1949 e successive), con Pasquetta. */
    public static function holiday(DateTimeImmutable $d): bool
    {
        if (in_array($d->format('m-d'), ['01-01', '01-06', '04-25', '05-01', '06-02', '08-15', '11-01', '12-08', '12-25', '12-26'], true)) {
            return true;
        }

        return $d->format('Y-m-d') === self::easter((int) $d->format('Y'))->modify('+1 day')->format('Y-m-d');
    }

    /** Pasqua (calcolo gregoriano anonimo, senza l'estensione calendar di PHP). */
    public static function easter(int $y): DateTimeImmutable
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $month, $day));
    }

    /**
     * Il riepilogo di un periodo, per il commercialista. $carriedIn è quanto arriva dal periodo prima: positivo un credito
     * da detrarre (negativo solo da liquidazioni chiuse prima del 3/12/2026, con il vecchio rinvio sotto i 100 €). Il
     * risultato: il saldo a debito indicativo (senza interessi né rinvii: li decide il commercialista) e il credito che
     * passa al periodo dopo.
     *
     * @return Settlement
     */
    public static function settle(int $debit, int $credit, int $carriedIn, string $regime): array
    {
        $balance = $debit - $credit - $carriedIn;

        return ['debit' => $debit, 'credit' => $credit, 'carried_in' => $carriedIn, 'balance' => $balance, 'interest' => 0,
            'payable' => max(0, $balance), 'carried_out' => max(0, -$balance)];
    }

    /**
     * IVA e imponibile di un importo IVA compresa (come lo registra la prima nota).
     *
     * @return array{taxable: int, vat: int}
     */
    public static function split(int $gross, ?int $rate): array
    {
        if ($rate === null || $rate <= 0) {
            return ['taxable' => $gross, 'vat' => 0];
        }
        $s = Vat::split($gross, $rate, true);

        return ['taxable' => $s['net'], 'vat' => $s['vat']];
    }

    /**
     * L'IVA detraibile di un acquisto (decisione del titolare, 3/12/2026). DA FAR CONTROLLARE AI CONSULENTI. Fonti:
     * - spesa in uso promiscuo (DPR 633/72 art. 19 c. 4; per gli enti non commerciali art. 19-ter, TU IVA art. 60, DA FAR CONTROLLARE): si detrae solo la quota
     *   imputabile all'attività commerciale, con la percentuale scritta sulla spesa ($expenseBp; vuota = tutta);
     * - pro-rata (art. 19 c. 5 e art. 19-bis): con operazioni esenti la detrazione si riduce alla percentuale dell'anno
     *   ($prorataBp; vuota = nessun pro-rata). La percentuale la calcola il commercialista; qui si scrive.
     * Le due riduzioni si applicano una dopo l'altra, arrotondando al centesimo. La parte non detraibile è un costo.
     * Percentuali in centesimi di punto (10000 = 100%).
     */
    public static function deductible(int $vat, ?int $expenseBp, ?int $prorataBp): int
    {
        $d = $expenseBp === null ? $vat : (int) round($vat * $expenseBp / 10000);

        return $prorataBp === null ? $d : (int) round($d * $prorataBp / 10000);
    }

    /** Il periodo («AAAA-MM» o «AAAA-Tn») è valido per l'anno e la periodicità? */
    public static function validPeriod(string $key, int $year, string $regime): bool
    {
        foreach (self::periods($year, $regime) as $p) {
            if ($p['key'] === $key) {
                return true;
            }
        }

        return false;
    }
}
