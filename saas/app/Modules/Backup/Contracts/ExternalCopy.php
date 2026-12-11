<?php

declare(strict_types=1);

namespace App\Modules\Backup\Contracts;

/**
 * Copia esterna dei dump (decisione del titolare del 4/12/2026): una seconda destinazione SFTP, configurata dal pannello
 * «Gestisci SaaS», in aggiunta allo spazio dei backup. Porta i database e, dal 10/12/2026, i CSV dei conteggi d'uso,
 * cifrati con la chiave pubblica dei backup; mai i file delle associazioni né le chiavi. Qui la prova di collegamento e lo
 * stato per la pagina.
 */
interface ExternalCopy
{
    /** Azioni nel registro della piattaforma (core.platform_audit), senza valori. */
    public const UPDATED = 'backup_external.updated';

    public const TESTED = 'backup_external.tested';

    public const ACTIVATED = 'backup_external.activated';

    public const DEACTIVATED = 'backup_external.deactivated';

    /**
     * Scrive un piccolo file di prova nella cartella, lo rilegge e lo cancella. Il messaggio è per lo staff: dice cosa non
     * va senza mostrare credenziali.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(): array;

    /**
     * Stato per la pagina: destinazione impostata, attiva dal pannello, interruttore del server, ultima prova, ultima
     * modifica e ultima copia di recupero delle chiavi (che resta offline, fuori da questa copia).
     *
     * @return array{configured: bool, active: bool, enabled: bool, last_test: array{ok: bool, at: string}|null, last_change: string|null, recovery_at: string|null, can_activate: bool, sync: array{ok_at: string|null, error_since: string|null, reason: string|null, notified: bool}}
     */
    public function status(): array;

    /**
     * Per il controllo di salute (solo avviso): null se la copia non è in funzione o va bene; altrimenti il problema
     * (invio non riuscito, o nessun invio riuscito da più di 3 ore).
     */
    public function problem(): ?string;
}
