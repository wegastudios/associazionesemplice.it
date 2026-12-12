<?php

declare(strict_types=1);

/*
 * Link affiliati di Associazione Semplice verso i fornitori che l'associazione sceglie da sé. Vuoti di partenza: la
 * pagina usa il link normale del fornitore. Con il link impostato la pagina dice che è un link affiliato. Il link va
 * diretto al fornitore (solo https), senza redirect nostri.
 */
return [
    // Programma affiliati di Brevo (lo apre il titolare): il link che dà il programma.
    'brevo_url' => env('SAAS_BREVO_PARTNER_URL'),
];
