<?php

// Guida del gestionale «Quanto restano i documenti»: BOZZA, DA NON PUBBLICARE finché la regola dei 12 mesi
// (SAAS_ADDON_PURGE) non è approvata da Luca, dal consulente e dal DPO e accesa in produzione.
return [
    [
        'topic' => 'gestionale', 'section' => 'Impostazioni', 'slug' => 'gestionale-quanto-restano-i-documenti',
        'title' => 'Quanto restano i documenti e cos\'è l\'Archivio documenti',
        'body' => <<<'MD'
> Vale per il gestionale online.

Il gestionale conserva i file dell'associazione: allegati della prima nota, giustificativi dei rimborsi, PDF delle ricevute, fatture, documenti della vita associativa, allegati dei verbali, certificati. Per quanto tempo restano dipende dall'**Archivio documenti**.

## Cos'è l'Archivio documenti
L'Archivio documenti è uno spazio cloud a disposizione dell'associazione, dove i documenti restano **fino a 10 anni**. **Non è una conservazione a norma**: la conservazione di legge dei documenti resta a carico dell'associazione, che si organizza con il proprio commercialista.

## Con l'Archivio documenti attivo
Finché l'Archivio documenti è attivo e pagato, non si cancella niente prima dei 10 anni.

## Senza l'Archivio documenti
I file di un documento si cancellano **12 mesi dopo la chiusura dell'anno fiscale** a cui il documento appartiene. In pratica:
- conta la data più tarda tra la fine dell'anno fiscale e il giorno in cui chiudi l'anno nel gestionale; da lì partono i 12 mesi;
- se non chiudi l'anno, i documenti si cancellano comunque, dopo un periodo più lungo, e il gestionale te lo ricorda con un avviso: **chiudi l'anno**;
- senza anni fiscali né contabilità, i 12 mesi partono dal giorno del caricamento o dell'emissione.

Si cancellano solo i **file**. Restano sempre le registrazioni: prima nota, ricevute emesse, libro soci, il testo dei verbali e le fotografie degli anni chiusi. Al posto del file resta una traccia: «file cancellato il … per fine conservazione».

## Gli avvisi
Prima di ogni scadenza il titolare riceve un avviso nel gestionale e per email **60, 30 e 7 giorni prima**, con quanti file stanno per essere cancellati e il collegamento per esportare tutto.

Per non perdere niente: dalla pagina **Copie di sicurezza** scarica l'esportazione completa, che comprende anche i file.

## Se disdici l'Archivio documenti
Finché dura il periodo già pagato non si cancella nulla, così puoi riattivarlo. Quando il periodo finisce valgono le regole di chi non ha l'Archivio. Prima, nella pagina di disdetta vedi quanti documenti verranno cancellati, e arrivano gli avvisi a 60, 30 e 7 giorni.

## Lo spazio
L'Archivio documenti decide quanto a lungo restano i documenti, non quanto spazio hai. Lo spazio dell'associazione è unico e condiviso; se i documenti conservati lo superano, puoi aggiungere spazio.
MD,
    ],
];
