<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use DateTimeImmutable;

/**
 * Regole pure del regime della L. 398/1991 (add-on Fiscale). Scritte dalle norme, non dal plugin.
 *
 * DA FAR CONTROLLARE AI CONSULENTI prima di accendere la funzione. Fonti:
 * - L. 398/1991 art. 1 (testo vigente al 3/12/2026): proventi commerciali dell'anno prima non oltre 400.000 €; opzione
 *   per almeno 3 anni; superato il limite, il regime cessa dal mese dopo;
 * - L. 398/1991 art. 2 c. 3 e c. 5: detrazione forfettaria dell'IVA (art. 74 c. 6 DPR 633/72, dal 1/1/2027 il Testo unico
 *   IVA, D.Lgs. 19/1/2026 n. 10) e reddito forfettario;
 * - versamento trimestrale entro il 16 del secondo mese dopo il trimestre: dalle fonti secondarie, norma esatta DA
 *   VERIFICARE (DPR 544/1999). Il quarto trimestre, per la stessa regola, entro il 16 febbraio dell'anno dopo.
 *
 * Decisioni del titolare (3/12/2026): il regime non dipende dalla forma dell'ente (ogni ente con la partita IVA decide se
 * applicarlo, spento di partenza per tutti, ASD comprese: le norme possono cambiare); il gestionale passa solo i dati
 * dei proventi per tipo e ricorda le scadenze. La detrazione forfettaria, l'IVA dovuta, il reddito (3% più plusvalenze),
 * le annotazioni e la dichiarazione li calcola e li fa il commercialista: qui non si calcolano.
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

    /** I tipi di provento, che il commercialista tratta in modo diverso (art. 74 c. 6 DPR 633/72). */
    public const KINDS = [self::GENERAL, self::SPONSORSHIP, self::BROADCAST];

    /** Limite dei proventi commerciali dell'anno (L. 398/1991 art. 1 c. 1). */
    public const CAP = 40_000_000;

    /** Avviso quando i proventi arrivano a questa percentuale del limite. */
    public const WARN_PCT = 90;

    public const OK = 'ok';

    public const NEAR = 'near';

    public const OVER = 'over';

    /** @return array<string, string> */
    public static function kindLabels(): array
    {
        return [self::GENERAL => 'Provento commerciale', self::SPONSORSHIP => 'Sponsorizzazione', self::BROADCAST => 'Diritti radio-TV'];
    }

    public static function isKind(string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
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

    /** Il mese («AAAA-MM») in cui il regime cessa se il limite si supera in $month: il mese dopo. */
    public static function endsFrom(string $month): string
    {
        return (new DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m');
    }
}
