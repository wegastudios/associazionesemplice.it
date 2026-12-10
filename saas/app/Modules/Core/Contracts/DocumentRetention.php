<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Documenti con una scadenza (decisioni del titolare del 9/12/2026). Si cancellano solo i FILE, mai le righe: prima nota,
 * ricevute, verbali e fotografie degli anni restano. Le regole sono uguali per tutti e le calcola il motore del Portale
 * (DocumentExpiry):
 *  - con l'Archivio documenti attivo e pagato: fine dell'anno fiscale + 10 anni;
 *  - senza: 12 mesi dopo la più tarda tra la fine dell'anno fiscale e la sua chiusura nel gestionale; un anno mai chiuso,
 *    fine dell'anno + 24 mesi; senza anno fiscale, 12 mesi dal caricamento;
 *  - Archivio disdetto, finito il periodo pagato: gli anni chiusi contano 12 mesi dalla chiusura, il resto dal caricamento;
 *  - a servizio finito: non si cancella nessun file per i 12 mesi in cui si può riattivare.
 * Avvisi al titolare a 60, 30 e 7 giorni; mai una cancellazione senza un avviso di almeno 7 giorni prima.
 * Ogni modulo che tiene documenti si registra con il tag TAG e lavora dentro l'associazione (OrgContext).
 */
interface DocumentRetention
{
    public const TAG = 'saas.document-retention';

    /** Che cosa sono, per i conteggi e gli avvisi (per esempio «allegati della prima nota»). */
    public function label(): string;

    /**
     * I documenti dell'associazione corrente che hanno ancora il file.
     *
     * @return iterable<RetainedDocument>
     */
    public function documents(): iterable;

    /**
     * Toglie per sempre i file indicati (mai le righe), lascia la traccia «cancellato per fine conservazione» e scrive nel
     * registro delle azioni. Anche negli anni fiscali chiusi: è l'unica eccezione, uguale per tutti. Restituisce quanti.
     *
     * @param  list<string>  $ids
     */
    public function forget(array $ids): int;
}
