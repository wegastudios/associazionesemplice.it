<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

/**
 * Cespiti e ammortamenti della partita doppia (fase F3, scelta C4 del titolare). DA FAR CONTROLLARE AI CONSULENTI.
 * Fonti:
 * - codice civile art. 2426 c. 1 n. 2: il costo delle immobilizzazioni a uso durevole si ammortizza ogni anno secondo la
 *   residua possibilità di utilizzazione; OIC 16 (materiali) e OIC 24 (immateriali); OIC 35 per gli enti del Terzo settore;
 * - aliquote proposte: coefficienti del D.M. 31/12/1988 (modificato dai D.M. 7/11/1992 e 28/3/1996), usati di solito come
 *   riferimento anche nel bilancio civilistico. Ricontrollate il 3/12/2026 su fonti secondarie (iperammortamenti.it,
 *   fiscomania.com; il testo ufficiale in PDF non si legge in automatico): Gruppo XXIII specie 2ª «Altre attività» e Gruppo XX
 *   specie 1ª (campi sportivi): edifici 3%, impianti termotecnici ed elettrici 10%, attrezzature 15,5% (XX; 15% le
 *   «attrezzature varie» del XXIII), mobili e macchine ordinarie d'ufficio 12% (arredamento 15%), macchine d'ufficio
 *   elettroniche 20%, autoveicoli da trasporto 20%, autovetture 25%. Nessuna tabella nuova trovata;
 * - dal 1/1/2027 il nuovo TUIR (D.Lgs. 19/6/2026 n. 117, G.U. n. 152 del 3/7/2026, S.O. n. 26) sostituisce il DPR 917/1986:
 *   secondo le fonti secondarie l'ammortamento dei beni materiali passa dall'art. 102 all'art. 111. DA VERIFICARE sul testo
 *   ufficiale, insieme all'articolo che riprende i beni fino a 516,46 €;
 * - primo anno a metà: art. 102 c. 2 del TUIR (dal 2027 art. 111 del D.Lgs. 117/2026, da verificare); OIC 16 lo ammette
 *   quando la quota rappresenta bene l'uso del primo anno.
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
     * art. 102 c. 5; dal 2027 il nuovo TUIR, D.Lgs. 117/2026, articolo da verificare). Valore di partenza: l'ente lo può
     * cambiare (decisione del titolare, 3/12/2026). DA FAR CONTROLLARE
     * AI CONSULENTI.
     */
    public const SMALL_VALUE = 51646;

    /** @var array<string, Kind> */
    private const KINDS = [
        'buildings' => ['label' => 'Fabbricati', 'account' => self::TANGIBLE, 'rate_bp' => 300],
        'plant' => ['label' => 'Impianti', 'account' => self::TANGIBLE, 'rate_bp' => 1000],
        'equipment' => ['label' => 'Attrezzature (anche sportive)', 'account' => self::TANGIBLE, 'rate_bp' => 1550],
        'furniture' => ['label' => 'Mobili e macchine ordinarie d\'ufficio', 'account' => self::TANGIBLE, 'rate_bp' => 1200],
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
     * la quota è a metà se $halfFirst; nell'anno della dismissione la quota è la parte dell'anno fino alla data
     * ($disposedPartBp, in centesimi di punto: titolare 9/12/2026, regola fiscale cespiti.quota_dismissione; 0 = nessuna
     * quota, come prima), dopo niente; mai oltre il costo.
     *
     * Con $method {@see self::DECLINING} (quote decrescenti, decisione del titolare 3/12/2026, DA FAR CONTROLLARE AI
     * CONSULENTI) l'aliquota si applica al valore residuo dell'inizio dell'anno invece che al costo.
     *
     * @return array<int, int> anno => quota in centesimi
     */
    public static function schedule(int $cost, int $prior, int $rateBp, bool $halfFirst, int $acquiredYear, ?int $disposedYear, int $from, int $to, string $method = self::STRAIGHT, int $disposedPartBp = 0): array
    {
        $out = [];
        $done = max(0, $prior);
        $rate = max(0, min(self::MAX_RATE_BP, $rateBp));
        $part = max(0, min(10000, $disposedPartBp));
        for ($y = max($from, $acquiredYear); $y <= $to; $y++) {
            if ($disposedYear !== null && ($y > $disposedYear || ($y === $disposedYear && $part === 0))) {
                break;
            }
            $base = $method === self::DECLINING ? $cost - $done : $cost;
            $full = intdiv($base * $rate + 5000, 10000);
            $quota = $halfFirst && $y === $acquiredYear ? intdiv($full + 1, 2) : $full;
            if ($y === $disposedYear) {
                $quota = intdiv($quota * $part + 5000, 10000);
            }
            $quota = max(0, min($quota, $cost - $done));
            $out[$y] = $quota;
            $done += $quota;
        }

        return $out;
    }
}
