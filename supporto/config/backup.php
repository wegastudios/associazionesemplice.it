<?php

return [
    // Copia cifrata del database del supporto nello stesso spazio dei backup del gestionale.
    // La chiave PUBBLICA è la stessa del gestionale (SAAS_BACKUP_PUBLIC_KEY, 32 byte in base64); senza, la copia non parte.
    'public_key' => env('SUPPORT_BACKUP_PUBLIC_KEY'),
    // Cartella «production» dello spazio dei backup (la stessa letta da backup-readonly.sh).
    'path' => env('SUPPORT_BACKUP_PATH', dirname(base_path()).'/saas/shared/storage/app/backups/production'),
    'days' => 30,
    'mysqldump' => env('SUPPORT_MYSQLDUMP', 'mysqldump'),
];
