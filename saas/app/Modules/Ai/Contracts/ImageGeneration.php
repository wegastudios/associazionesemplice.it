<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

/**
 * Immagini e loghi con l'AI per l'associazione corrente (saas/docs/AI.md). Solo con la chiave dell'associazione e solo con
 * i fornitori che sanno farle (OpenAI, Gemini): con gli altri risulta «non disponibile per le immagini».
 *
 * Ogni richiesta conta nel tetto tecnico mensile dello scopo «image» (saas.ai.caps); una richiesta fallita non conta.
 * L'immagine non viene salvata qui: chi chiama la elabora (formato, EXIF) e la salva nello spazio dell'associazione.
 * Prima di produrla si controlla però che nello spazio del piano ci sia posto (StorageQuota).
 */
interface ImageGeneration
{
    /** Lo scopo dei tetti mensili. */
    public const PURPOSE = 'image';

    /** C'è un fornitore utilizzabile per le immagini: funzione accesa, chiave salvata, fornitore capace. */
    public function available(): bool;

    /**
     * @throws AiError con un messaggio leggibile (mai la chiave né il corpo della risposta del fornitore)
     */
    public function generate(string $prompt): GeneratedImage;
}
