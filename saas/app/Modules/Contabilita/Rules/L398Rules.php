<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use DateTimeImmutable;

/**
 * Regole pure del regime della L. 398/1991 (add-on Fiscale). Scritte dalle norme, non dal plugin.
 *
 * DA FAR CONTROLLARE AI CONSULENTI prima di accendere la funzione. Fonti:
 * - L. 398/1991 art. 1 (testo vigente al 3/12/2026): solo ASD e SSD (D.Lgs. 36/2021 art. 6) affiliate a federazioni o
 *   enti di promozione sportiva; proventi commerciali dell'anno prima non oltre 400.000 €; opzione per almeno 3 anni;
 *   superato il limite, il regime cessa dal mese dopo;
 * - L. 398/1991 art. 2 c. 3: IVA con la detrazione forfettaria dell'art. 74 c. 6 DPR 633/72 (dal 1/1/2027 l'articolo
 *   corrispondente del Testo unico IVA, D.Lgs. 19/1/2026 n. 10, da prendere dalle tabelle di corrispondenza);
 * - art. 74 c. 6 DPR 633/72: detrazione del 50% dell'IVA sui proventi; 1/3 per le cessioni o concessioni di diritti
 *   di ripresa radiotelevisiva; 50% per le sponsorizzazioni (dal 2015 secondo le fonti secondarie: DA VERIFICARE);
 * - L. 398/1991 art. 2 c. 5: reddito imponibile = 3% dei proventi commerciali più le plusvalenze patrimoniali;
 * - versamento trimestrale entro il 16 del secondo mese dopo il trimestre, senza interessi, niente dichiarazione IVA
 *   annuale, proventi nel prospetto del D.M. 11/2/1997: dalle fonti secondarie, norma esatta DA VERIFICARE
 *   (DPR 544/1999). Il quarto trimestre, per la stessa regola, entro il 16 febbraio dell'anno dopo.
 *
 * Importi in centesimi.
 *
 * @phpstan-type Quarter array{quarter: int, from: string, to: string, due: string}
 */
final class L398Rules
{
    public const GENERAL = 'general';

    public const SPONSORSHIP = 'sponsorship';

    public const BROADCAST = 'broadcast';

    /** Limite dei proventi commerciali dell'anno (L. 398/1991 art. 1 c. 1). */
    public const CAP = 40_000_000;

    /** Avviso quando i proventi arrivano a questa percentuale del limite. */
    public const WARN_PCT = 90;

    /** Reddito forfettario: percentuale dei proventi (L. 398/1991 art. 2 c. 5). */
    public const INCOME_PCT = 3;

    /** Detrazione forfettaria per tipo di provento: [numeratore, denominatore] (art. 74 c. 6 DPR 633/72). */
    public const DEDUCTION = [self::GENERAL => [1, 2], self::SPONSORSHIP => [1, 2], self::BROADCAST => [1, 3]];

    public const OK = 'ok';

    public const NEAR = 'near';

    public const OVER = 'over';

    /** @return array<string, string> */
    public static function kindLabels(): array
    {
        return [self::GENERAL => 'Provento commerciale (detrazione 50%)', self::SPONSORSHIP => 'Sponsorizzazione (detrazione 50%)', self::BROADCAST => 'Diritti radio-TV (detrazione 1/3)'];
    }

    public static function isKind(string $kind): bool
    {
        return isset(self::DEDUCTION[$kind]);
    }

    /** La detrazione forfettaria sull'IVA dei proventi di un tipo (arrotondata al centesimo). */
    public static function deduction(int $vat, string $kind): int
    {
        [$num, $den] = self::DEDUCTION[$kind] ?? self::DEDUCTION[self::GENERAL];

        return (int) round($vat * $num / $den);
    }

    /**
     * I quattro trimestri dell'anno con la scadenza del versamento.
     *
     * @return list<Quarter>
     */
    public static function quarters(int $year): array
    {
        $out = [];
        for ($q = 1; $q <= 4; $q++) {
            $from = sprintf('%04d-%02d-01', $year, $q * 3 - 2);
            $to = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $q * 3)))->modify('last day of this month')->format('Y-m-d');
            $due = (new DateTimeImmutable($from))->modify('+4 months')->format('Y-m-16');
            $out[] = ['quarter' => $q, 'from' => $from, 'to' => $to, 'due' => VatRules::dueDate($due)];
        }

        return $out;
    }

    /** I proventi rispetto al limite dei 400.000 €: sotto, vicini (dal 90%) o oltre. Solo un avviso, mai un blocco. */
    public static function counter(int $proceeds): string
    {
        return match (true) {
            $proceeds > self::CAP => self::OVER,
            $proceeds * 100 >= self::CAP * self::WARN_PCT => self::NEAR,
            default => self::OK,
        };
    }

    /** Reddito imponibile stimato: 3% dei proventi più le plusvalenze. */
    public static function income(int $proceeds, int $capitalGains): int
    {
        return (int) round(max(0, $proceeds) * self::INCOME_PCT / 100) + max(0, $capitalGains);
    }

    /** Il mese («AAAA-MM») in cui il regime cessa se il limite si supera in $month: il mese dopo. */
    public static function endsFrom(string $month): string
    {
        return (new DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m');
    }
}
