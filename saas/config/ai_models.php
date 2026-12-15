<?php

declare(strict_types=1);

/*
 * Modelli di AI proposti per l'AI con la propria chiave (modulo Ai, saas/docs/AI.md). Questo è l'UNICO posto dove si
 * tengono: i nomi cambiano spesso, si aggiornano qui senza toccare il codice. Nessun prezzo.
 *
 * Controllati sulle pagine ufficiali dei fornitori il 15/12/2026: gpt-4o e gpt-4.1 chiudono il 14/1/2027, gemini-2.5 il 1/12/2026,
 * mistral-medium è in dismissione (30/4/2027).
 *
 * - recommended: la lista breve consigliata per fornitore (il primo è quello di partenza).
 * - exclude: modelli del fornitore NON adatti a scrivere testi (immagini, audio, embedding, moderazione, in dismissione):
 *   espressioni regolari sull'identificativo, applicate all'elenco «altri modelli» preso dal fornitore.
 * - cache_hours: ogni quanto si riprende l'elenco dal fornitore (si riprende comunque alla prova di collegamento).
 */
return [
    'recommended' => [
        'openai' => ['gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol'],
        'anthropic' => ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'],
        'gemini' => ['gemini-3.5-flash-lite', 'gemini-3.6-flash', 'gemini-3.8-flash'],
        'mistral' => ['mistral-small-latest', 'mistral-large-4-0'],
    ],
    // Modello per le immagini e i loghi, solo per i fornitori che le sanno fare (gli altri: «non disponibile per le immagini»).
    'image' => [
        'openai' => 'gpt-image-2.6-flare',
        // Spegnimento annunciato non prima del 15/3/2027: sostituirlo prima.
        'gemini' => 'gemini-2.5-flash-image',
    ],
    'exclude' => [
        '/embed|embedding/i',
        '/whisper|transcribe|tts|speech|audio|realtime|voice/i',
        '/dall-e|gpt-image|imagen|image|nano-banana|veo|sora|video/i',
        '/live|translate|computer-use|robotics/i',
        '/moderation|guard|safety|rerank|ocr/i',
        '/babbage|davinci|curie|ada-|instruct|search|similarity/i',
        '/deprecated|legacy|preview-\d{2}-\d{2}|-\d{4}$/i',
    ],
    'cache_hours' => 24,
];
