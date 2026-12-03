<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

/**
 * Testo con l'AI per l'associazione corrente (saas/docs/AI.md). Oggi solo con la chiave dell'associazione (pacchetto
 * gratuito ai_byok, decisione del titolare del 3/12/2026): niente fornitore nostro, niente crediti.
 *
 * Ogni richiesta conta nel tetto tecnico mensile dello scopo ($purpose, uno di {@see self::PURPOSES}); una richiesta
 * fallita non conta. Se chi chiama lavora dentro una transazione e la annulla, il conteggio si annulla con lei.
 */
interface TextGeneration
{
    /** Scopi ammessi: ognuno ha il suo tetto mensile (configurazione saas.ai.caps). */
    public const PURPOSES = ['site', 'data_question'];

    /** C'è un fornitore utilizzabile: funzione accesa, pacchetto compreso, chiave salvata. */
    public function available(): bool;

    /**
     * Manda la richiesta al fornitore scelto dall'associazione e restituisce il testo della risposta.
     *
     * @throws AiError con un messaggio leggibile (mai la chiave né il corpo della risposta del fornitore)
     */
    public function complete(string $purpose, string $system, string $user, bool $json = true): string;
}
