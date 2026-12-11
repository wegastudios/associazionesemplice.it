<?php

declare(strict_types=1);

/**
 * Tessera nel telefono: il certificato di Apple Wallet è UNO, della piattaforma (un solo account Apple Developer
 * di Associazione Semplice, decisione dell'11/12/2026). I file stanno sul server fuori dal repository (di solito in
 * ~/saas/shared/), mai nel database e mai in chat; qui ci sono solo i percorsi. Vedi docs/WALLET_APPLE.md.
 *
 * Due modi, uno dei due: un file .p12 con la sua password, oppure certificato e chiave privata in PEM (senza password).
 * Il certificato intermedio Apple WWDR serve sempre. Passbook: identificativo del pass, Team ID e scadenza si leggono
 * dal certificato stesso, così c'è un posto solo dove cambiarli.
 */
return [
    'apple' => [
        'p12_path' => env('WALLET_APPLE_P12_PATH'),
        'p12_password' => env('WALLET_APPLE_P12_PASSWORD'),
        'cert_path' => env('WALLET_APPLE_CERT_PATH'),
        'key_path' => env('WALLET_APPLE_KEY_PATH'),
        'wwdr_path' => env('WALLET_APPLE_WWDR_PATH'),
    ],
    // Promemoria per lo staff (docs/WALLET_APPLE.md): date e nomi, nessun segreto. Se mancano, quel promemoria non parte.
    'reminders' => [
        // Scadenza dell'iscrizione annuale ad Apple Developer Program (Y-m-d); si aggiorna ogni anno dopo il rinnovo.
        'developer_renews_on' => env('WALLET_APPLE_DEVELOPER_RENEWS_ON'),
        // Chi rinnova (nome o ruolo): compare negli avvisi.
        'renewer' => env('WALLET_APPLE_RENEWER'),
    ],
];
