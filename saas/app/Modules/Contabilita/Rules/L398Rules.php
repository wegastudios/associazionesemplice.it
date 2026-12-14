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
 * - L. 398/1991 art. 2 c. 3 e c. 5: detrazione forfettaria dell'IVA (art. 74 c. 6 DPR 633/72; dal 1/1/2027 art. 139 c. 6
 *   del Testo unico IVA, D.Lgs. 19/1/2026 n. 10, DA FAR CONTROLLARE) e reddito forfettario;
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
 * Limite e soglie degli avvisi sono regole fiscali dell'ente (titolare 9/12/2026: «le leggi cambiano»): queste costanti
 * sono i valori di partenza, vedi ContabilitaFiscalRules.
 *
 * @phpstan-type Quarter array{quarter: int, from: string, to: string, due: string}
 * @phpstan-type Limits array{cap: int, warn: int, fixed: int}
 */
final class L398Rules
{
    public const GENERAL = 'general';

    public const SPONSORSHIP = 'sponsorship';

    public const BROADCAST = 'broadcast';

    /** I tipi di provento, che il commercialista tratta in modo diverso (art. 74 c. 6 DPR 633/72; TU IVA art. 139 c. 6). */
    public const KINDS = [self::GENERAL, self::SPONSORSHIP, self::BROADCAST];

    /** Limite dei proventi commerciali dell'anno (L. 398/1991 art. 1 c. 1). */
    public const CAP = 40_000_000;

    /** Da qui un avviso che l'ente può chiudere per l'anno (decisione del titolare, 3/12/2026). */
    public const WARN_FROM = 30_000_000;

    /** Da qui l'avviso resta fisso, non si chiude (decisione del titolare, 3/12/2026, al posto del 90%). */
    public const FIXED_FROM = 38_000_000;

    public const OK = 'ok';

    /** Dai 300.000 €: avviso chiudibile. */
    public const NEAR = 'near';

    /** Dai 380.000 €: avviso fisso. */
    public const CLOSE = 'close';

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

    /**
     * I proventi (per cassa, al netto dell'IVA) rispetto al limite dei 400.000 €: sotto, vicini (dai 300.000 €, avviso
     * chiudibile), molto vicini (dai 380.000 €, avviso fisso) o oltre. Solo un avviso, mai un blocco.
     */
    /** @param  Limits|null  $limits  quelli scelti dall'ente; null = i valori di partenza */
    public static function counter(int $proceeds, ?array $limits = null): string
    {
        $limits ??= self::limits();

        return match (true) {
            $proceeds > $limits['cap'] => self::OVER,
            $proceeds >= $limits['fixed'] => self::CLOSE,
            $proceeds >= $limits['warn'] => self::NEAR,
            default => self::OK,
        };
    }

    /** @return Limits i valori di partenza */
    public static function limits(): array
    {
        return ['cap' => self::CAP, 'warn' => self::WARN_FROM, 'fixed' => self::FIXED_FROM];
    }

    /** Un importo per gli avvisi: senza i centesimi quando sono zero («400.000 €»). */
    public static function euro(int $cents): string
    {
        return $cents % 100 === 0 ? number_format(intdiv($cents, 100), 0, ',', '.').' €' : number_format($cents / 100, 2, ',', '.').' €';
    }

    /** L'avviso di questo livello si può chiudere per l'anno? Solo quello dai 300.000 € ai 380.000 €. */
    public static function dismissible(string $counter): bool
    {
        return $counter === self::NEAR;
    }

    /** Il mese («AAAA-MM») in cui il regime cessa se il limite si supera in $month: il mese dopo. */
    public static function endsFrom(string $month): string
    {
        return (new DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m');
    }
}
