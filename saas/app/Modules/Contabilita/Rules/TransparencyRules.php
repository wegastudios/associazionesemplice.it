<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use DateTimeImmutable;

/**
 * Regole pure della trasparenza dei contributi pubblici (add-on Fiscale). Scritte dalle norme, non dal plugin.
 *
 * DA FAR CONTROLLARE AI CONSULENTI prima di accendere la funzione. Fonti:
 * - L. 124/2017 art. 1 c. 125 (testo modificato dal DL 34/2019 art. 35): le associazioni pubblicano sul proprio sito, o
 *   in mancanza sul portale della rete associativa, entro il 30 giugno, le sovvenzioni, i contributi e i vantaggi economici
 *   ricevuti nell'anno prima dalle pubbliche amministrazioni, se nell'anno sono almeno 10.000 €;
 * - conteggio per cassa (data dell'incasso): dalle fonti secondarie (circolare del Ministero del Lavoro n. 2/2019), DA
 *   VERIFICARE; la soglia sul totale dell'anno e non sul singolo ente erogante, DA VERIFICARE.
 *
 * Soglia e scadenza sono regole fiscali dell'ente (titolare 9/12/2026: «le leggi cambiano»): queste costanti sono i
 * valori di partenza, vedi ContabilitaFiscalRules. Il gestionale ricorda soltanto: cosa pubblicare lo decide l'ente con
 * il commercialista.
 *
 * Importi in centesimi.
 */
final class TransparencyRules
{
    /** Soglia dell'obbligo, nell'anno solare (L. 124/2017 art. 1 c. 125). */
    public const THRESHOLD_CENTS = 1_000_000;

    /** Mese e giorno della scadenza, dell'anno dopo (DL 34/2019 art. 35). */
    public const DUE_MONTH = 'giugno';

    public const DUE_DAY = 30;

    /** Il promemoria compare tanti giorni prima della scadenza (scelta del gestionale). */
    public const WARN_DAYS = 60;

    /** @return array<string, string> i mesi per la scelta della scadenza */
    public static function months(): array
    {
        return ['gennaio' => 'Gennaio', 'febbraio' => 'Febbraio', 'marzo' => 'Marzo', 'aprile' => 'Aprile', 'maggio' => 'Maggio', 'giugno' => 'Giugno',
            'luglio' => 'Luglio', 'agosto' => 'Agosto', 'settembre' => 'Settembre', 'ottobre' => 'Ottobre', 'novembre' => 'Novembre', 'dicembre' => 'Dicembre'];
    }

    /** La scadenza della pubblicazione dei contributi di $year: nell'anno dopo, il giorno oltre la fine del mese diventa l'ultimo. */
    public static function due(int $year, string $month, int $day): string
    {
        $n = array_search($month, array_keys(self::months()), true);
        $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year + 1, ($n === false ? 5 : $n) + 1));
        $last = (int) $first->format('t');

        return $first->format('Y-m-').sprintf('%02d', max(1, min($day, $last)));
    }

    /** Il totale dell'anno obbliga a pubblicare? Con soglia zero, ogni contributo. */
    public static function mustPublish(int $total, int $threshold): bool
    {
        return $total > 0 && $total >= $threshold;
    }
}
