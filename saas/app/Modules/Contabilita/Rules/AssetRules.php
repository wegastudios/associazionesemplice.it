<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

/**
 * Cespiti e ammortamenti della partita doppia (fase F3, scelta C4 del titolare). DA FAR CONTROLLARE AI CONSULENTI.
 * Fonti:
 * - codice civile art. 2426 c. 1 n. 2: il costo delle immobilizzazioni a uso durevole si ammortizza ogni anno secondo la
 *   residua possibilità di utilizzazione; OIC 16 (materiali) e OIC 24 (immateriali); OIC 35 per gli enti del Terzo settore;
 * - aliquote proposte: coefficienti del D.M. 31/12/1988, usati di solito come riferimento anche nel bilancio civilistico;
 * - primo anno a metà: art. 102 c. 2 del TUIR; OIC 16 lo ammette quando la quota rappresenta bene l'uso del primo anno.
 * L'associazione può cambiare aliquota e metà del primo anno bene per bene.
 *
 * @phpstan-type Kind array{label: string, account: string, rate_bp: int}
 */
final class AssetRules
{
    public const TANGIBLE = 'SP.B.II';

    public const INTANGIBLE = 'SP.B.I';

    /** Aliquota in centesimi di punto (1.000 = 10%). */
    public const MAX_RATE_BP = 10000;

    /** Piano di ammortamento: quote costanti sul costo. */
    public const STRAIGHT = 'straight';

    /** Piano di ammortamento: quote decrescenti sul valore residuo (DA FAR CONTROLLARE AI CONSULENTI). */
    public const DECLINING = 'declining';

    /** Il provento di un bene ricevuto in dono, al valore normale: erogazioni liberali (A.R4 del Mod. B). DA FAR CONTROLLARE AI CONSULENTI. */
    public const DONATION_REVENUE = 'RG.A.R4';

    /**
     * Beni di costo unitario non superiore a 516,46 €: il costo va tutto nell'anno, non nel registro (DPR 917/1986, TUIR,
     * art. 102 c. 5). Valore di partenza: l'ente lo può cambiare (decisione del titolare, 3/12/2026). DA FAR CONTROLLARE
     * AI CONSULENTI.
     */
    public const SMALL_VALUE = 51646;

    /** @var array<string, Kind> */
    private const KINDS = [
        'buildings' => ['label' => 'Fabbricati', 'account' => self::TANGIBLE, 'rate_bp' => 300],
        'plant' => ['label' => 'Impianti', 'account' => self::TANGIBLE, 'rate_bp' => 1000],
        'equipment' => ['label' => 'Attrezzature (anche sportive)', 'account' => self::TANGIBLE, 'rate_bp' => 1550],
        'furniture' => ['label' => 'Mobili e arredi', 'account' => self::TANGIBLE, 'rate_bp' => 1200],
        'electronics' => ['label' => 'Computer e macchine d\'ufficio elettroniche', 'account' => self::TANGIBLE, 'rate_bp' => 2000],
        'vehicles' => ['label' => 'Automezzi e furgoni', 'account' => self::TANGIBLE, 'rate_bp' => 2000],
        'cars' => ['label' => 'Autovetture', 'account' => self::TANGIBLE, 'rate_bp' => 2500],
        'other_tangible' => ['label' => 'Altri beni materiali', 'account' => self::TANGIBLE, 'rate_bp' => 1000],
        'software' => ['label' => 'Software e licenze', 'account' => self::INTANGIBLE, 'rate_bp' => 2000],
        'leasehold' => ['label' => 'Migliorie su beni di terzi', 'account' => self::INTANGIBLE, 'rate_bp' => 2000],
    ];

    /** @return array<string, Kind> */
    public static function kinds(): array
    {
        return self::KINDS;
    }

    /** @return Kind|null */
    public static function kind(string $key): ?array
    {
        return self::KINDS[$key] ?? null;
    }

    /** Il fondo ammortamento del conto del bene. */
    public static function fundFor(string $account): string
    {
        return $account === self::INTANGIBLE ? 'SP.B.I.F' : 'SP.B.II.F';
    }

    /**
     * Le quote di ammortamento anno per anno, da $from a $to compresi.
     * Prima di $from il bene ha già $prior di ammortamento (fatto prima di usare il gestionale); nell'anno d'acquisto
     * la quota è a metà se $halfFirst; nell'anno della dismissione e dopo, niente quota (regola di partenza: la pagina lo
     * segnala e il commercialista applica le norme in vigore, decisione del titolare 3/12/2026); mai oltre il costo.
     *
     * Con $method {@see self::DECLINING} (quote decrescenti, decisione del titolare 3/12/2026, DA FAR CONTROLLARE AI
     * CONSULENTI) l'aliquota si applica al valore residuo dell'inizio dell'anno invece che al costo.
     *
     * @return array<int, int> anno => quota in centesimi
     */
    public static function schedule(int $cost, int $prior, int $rateBp, bool $halfFirst, int $acquiredYear, ?int $disposedYear, int $from, int $to, string $method = self::STRAIGHT): array
    {
        $out = [];
        $done = max(0, $prior);
        $rate = max(0, min(self::MAX_RATE_BP, $rateBp));
        for ($y = max($from, $acquiredYear); $y <= $to; $y++) {
            if ($disposedYear !== null && $y >= $disposedYear) {
                break;
            }
            $base = $method === self::DECLINING ? $cost - $done : $cost;
            $full = intdiv($base * $rate + 5000, 10000);
            $quota = $halfFirst && $y === $acquiredYear ? intdiv($full + 1, 2) : $full;
            $quota = max(0, min($quota, $cost - $done));
            $out[$y] = $quota;
            $done += $quota;
        }

        return $out;
    }
}
