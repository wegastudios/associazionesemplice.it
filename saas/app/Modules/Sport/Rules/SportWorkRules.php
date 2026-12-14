<?php

declare(strict_types=1);

namespace App\Modules\Sport\Rules;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Lavoro sportivo dilettantistico: compensi, soglie e scadenze. Regole scritte da zero dalle norme, NON dal plugin.
 *
 * ┌──────────────────────────────────────────────────────────────────────────────────────────────────────────────┐
 * │ DA FAR CONTROLLARE AI CONSULENTI prima di accendere la funzione (scritto il 2/12/2026 su fonti ufficiali e di   │
 * │ settore, da confermare sui testi di legge e sulle circolari in vigore). Nulla è acceso in produzione.          │
 * └──────────────────────────────────────────────────────────────────────────────────────────────────────────────┘
 *
 * Fonti:
 *  - D.Lgs. 28 febbraio 2021, n. 36 (riforma dello sport), art. 25 (lavoratore sportivo: atleta, allenatore, istruttore,
 *    direttore tecnico, direttore sportivo, preparatore atletico, direttore di gara; più le mansioni necessarie allo
 *    svolgimento dell'attività) e artt. 28-36 (rapporti di lavoro, regime fiscale e previdenziale); come modificato dal
 *    D.Lgs. 29 agosto 2023, n. 120 e da D.Lgs. 5 ottobre 2022, n. 163.
 *  - D.Lgs. 36/2021, art. 36, commi 6 e seguenti, e art. 35: compensi fino a 5.000 € l'anno non soggetti a contributi
 *    previdenziali; compensi fino a 15.000 € l'anno non concorrono alla formazione del reddito (IRPEF); oltre i
 *    15.000 € la ritenuta si applica solo sulla parte che li eccede (Agenzia delle Entrate, risposta all'interpello
 *    n. 14/2025). Il limite di 15.000 € è cumulato su tutti gli incarichi sportivi (circolare AdE 7/E del 2026, da verificare).
 *  - Comunicazione del rapporto al RASD (Registro nazionale delle attività sportive dilettantistiche) / UNILAV-Sport entro il
 *    30° giorno del mese successivo all'inizio (FAQ del Dipartimento per lo Sport, 19 marzo 2024).
 *
 * Le soglie e la ritenuta qui sotto sono i valori di partenza: l'ente li può cambiare (SportFiscalRules, regole fiscali). Le aliquote contributive (che cambiano
 * di anno in anno con le circolari INPS) NON stanno qui: il modulo calcola solo la base su cui si applicano.
 * Tutti gli importi sono in centesimi interi.
 */
final class SportWorkRules
{
    /** Compensi cumulati l'anno fino a cui non si pagano contributi previdenziali (5.000 €). */
    public const CONTRIBUTION_FREE_CENTS = 500_000;

    /** Compensi cumulati l'anno fino a cui non c'è reddito imponibile (15.000 €). */
    public const TAX_FREE_CENTS = 1_500_000;

    /** Ritenuta a titolo d'acconto sulla parte che eccede i 15.000 €, in percentuale (da confermare con i consulenti). */
    public const WITHHOLDING_PERCENT = 20;

    /** Tetto mensile dei rimborsi forfettari ai volontari sportivi in occasione di eventi (400 €), che concorrono ai 15.000 €. */
    public const VOLUNTEER_FLAT_MONTH_CENTS = 40_000;

    public const BAND_FREE = 'free';

    public const BAND_CONTRIBUTIONS = 'contributions';

    public const BAND_TAXABLE = 'taxable';

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return [
            'cococo' => 'Collaborazione coordinata e continuativa sportiva',
            'occasional' => 'Prestazione occasionale',
            'employee' => 'Lavoro subordinato sportivo',
            'self_employed' => 'Lavoro autonomo con partita IVA',
        ];
    }

    /**
     * Le figure del lavoratore sportivo (art. 25 D.Lgs. 36/2021).
     *
     * @return array<string, string>
     */
    public static function roles(): array
    {
        return [
            'athlete' => 'Atleta', 'coach' => 'Allenatore', 'instructor' => 'Istruttore', 'technical_director' => 'Direttore tecnico',
            'sports_director' => 'Direttore sportivo', 'trainer' => 'Preparatore atletico', 'referee' => 'Direttore di gara', 'other' => 'Altra mansione necessaria all\'attività',
        ];
    }

    /**
     * La fascia in cui si trova chi ha già percepito $cumulativeCents nell'anno (da tutti gli incarichi sportivi).
     */
    public static function band(int $cumulativeCents, int $contributionFree = self::CONTRIBUTION_FREE_CENTS, int $taxFree = self::TAX_FREE_CENTS): string
    {
        if ($cumulativeCents > $taxFree) {
            return self::BAND_TAXABLE;
        }

        return $cumulativeCents > $contributionFree ? self::BAND_CONTRIBUTIONS : self::BAND_FREE;
    }

    /**
     * Come si divide un compenso di $grossCents se nell'anno sono già stati percepiti $priorCents (dichiarati dal percettore
     * per gli altri incarichi, più quelli già pagati dall'associazione).
     *
     * - taxable: la parte che supera i 15.000 € cumulati; su questa si fa la ritenuta;
     * - exemptTax: la parte esente da IRPEF;
     * - contributionBase: la parte che supera i 5.000 € cumulati, su cui si applicano i contributi (aliquote INPS fuori da qui);
     * - withholding: ritenuta sulla parte imponibile, arrotondata al centesimo;
     * - net: compenso meno la ritenuta (prima della quota di contributi a carico del percettore).
     *
     * @return array{taxable: int, exemptTax: int, contributionBase: int, withholding: int, net: int}
     *
     * @throws InvalidArgumentException
     */
    public static function split(int $priorCents, int $grossCents, int $contributionFree = self::CONTRIBUTION_FREE_CENTS, int $taxFree = self::TAX_FREE_CENTS, int $withholdingBp = self::WITHHOLDING_PERCENT * 100): array
    {
        if ($priorCents < 0 || $grossCents <= 0) {
            throw new InvalidArgumentException('Gli importi devono essere positivi.');
        }
        $after = $priorCents + $grossCents;
        $taxable = max(0, $after - $taxFree) - max(0, $priorCents - $taxFree);
        $contribution = max(0, $after - $contributionFree) - max(0, $priorCents - $contributionFree);
        // Percentuale in centesimi di punto (2000 = 20%), arrotondata al centesimo.
        $withholding = intdiv($taxable * $withholdingBp * 2 + 10_000, 20_000);

        return [
            'taxable' => $taxable, 'exemptTax' => $grossCents - $taxable, 'contributionBase' => $contribution,
            'withholding' => $withholding, 'net' => $grossCents - $withholding,
        ];
    }

    /**
     * Quanto manca alla prossima soglia (5.000 € e poi 15.000 €); null oltre l'ultima.
     *
     * @return array{limit: int, left: int}|null
     */
    public static function nextThreshold(int $cumulativeCents, int $contributionFree = self::CONTRIBUTION_FREE_CENTS, int $taxFree = self::TAX_FREE_CENTS): ?array
    {
        foreach ([$contributionFree, $taxFree] as $limit) {
            if ($cumulativeCents <= $limit) {
                return ['limit' => $limit, 'left' => $limit - $cumulativeCents];
            }
        }

        return null;
    }

    /**
     * Entro quando comunicare un rapporto iniziato il $startYmd: il 30° giorno del mese successivo (l'ultimo giorno se il
     * mese è più corto).
     *
     * @throws InvalidArgumentException
     */
    public static function communicationDue(string $startYmd, int $dueDay = 30): string
    {
        if (! Expiry::isDate($startYmd)) {
            throw new InvalidArgumentException('La data di inizio non è valida.');
        }
        $first = (new DateTimeImmutable($startYmd))->modify('first day of next month');
        $day = min($dueDay, (int) $first->format('t'));

        return $first->format('Y-m-').str_pad((string) $day, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Controlla i dati di un contratto di lavoro sportivo.
     *
     * @param  array<string, mixed>  $in
     * @param  list<string>  $extraRoles  figure aggiunte dall'ente (oltre a quelle di legge)
     * @return array{kind: string, role: string, role_detail: string, starts_on: string, ends_on: string|null, fee_note: string}
     *
     * @throws InvalidArgumentException
     */
    public static function cleanContract(array $in, array $extraRoles = []): array
    {
        $kind = self::text($in['kind'] ?? '', 20);
        if (! isset(self::kinds()[$kind])) {
            throw new InvalidArgumentException('Scegli il tipo di rapporto.');
        }
        $role = self::text($in['role'] ?? '', 30);
        if (! isset(self::roles()[$role]) && ! in_array($role, $extraRoles, true)) {
            throw new InvalidArgumentException('Scegli la figura del lavoratore sportivo.');
        }
        $start = self::text($in['starts_on'] ?? '', 10);
        if (! Expiry::isDate($start)) {
            throw new InvalidArgumentException('Indica la data di inizio del rapporto.');
        }
        $end = self::text($in['ends_on'] ?? '', 10);
        if ($end !== '' && (! Expiry::isDate($end) || $end < $start)) {
            throw new InvalidArgumentException('La data di fine non è valida: non può essere prima dell\'inizio.');
        }

        return ['kind' => $kind, 'role' => $role, 'role_detail' => self::text($in['role_detail'] ?? '', 120),
            'starts_on' => $start, 'ends_on' => $end === '' ? null : $end, 'fee_note' => self::text($in['fee_note'] ?? '', 255)];
    }

    private static function text(mixed $value, int $max): string
    {
        return mb_substr(trim(strip_tags(is_string($value) || is_numeric($value) ? (string) $value : '')), 0, $max);
    }
}
