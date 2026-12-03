<?php

declare(strict_types=1);

/*
 * Modelli di AI proposti per l'AI con la propria chiave (modulo Ai, saas/docs/AI.md). Questo è l'UNICO posto dove si
 * tengono: i nomi cambiano spesso, si aggiornano qui senza toccare il codice. Nessun prezzo.
 *
 * - recommended: la lista breve consigliata per fornitore (il primo è quello di partenza).
 * - exclude: modelli del fornitore NON adatti a scrivere testi (immagini, audio, embedding, moderazione, in dismissione):
 *   espressioni regolari sull'identificativo, applicate all'elenco «altri modelli» preso dal fornitore.
 * - cache_hours: ogni quanto si riprende l'elenco dal fornitore (si riprende comunque alla prova di collegamento).
 */
return [
    'recommended' => [
        'openai' => ['gpt-4o-mini', 'gpt-4o', 'gpt-4.1-mini', 'gpt-4.1'],
        'anthropic' => ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'],
        'gemini' => ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'],
        'mistral' => ['mistral-small-latest', 'mistral-medium-latest', 'mistral-large-latest'],
    ],
    // Modello per le immagini e i loghi, solo per i fornitori che le sanno fare (gli altri: «non disponibile per le immagini»).
    'image' => [
        'openai' => 'gpt-image-1',
        'gemini' => 'gemini-2.5-flash-image',
    ],
    'exclude' => [
        '/embed|embedding/i',
        '/whisper|transcribe|tts|speech|audio|realtime|voice/i',
        '/dall-e|gpt-image|imagen|image|veo|sora|video/i',
        '/moderation|guard|safety|rerank|ocr/i',
        '/babbage|davinci|curie|ada-|instruct|search|similarity/i',
        '/deprecated|legacy|preview-\d{2}-\d{2}|-\d{4}$/i',
    ],
    'cache_hours' => 24,
];
