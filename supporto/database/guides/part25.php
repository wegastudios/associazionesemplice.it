<?php

// Guida del gestionale «Quanto restano i documenti». La cancellazione automatica è accesa in demo e in produzione dal 9/12/2026 (sì di Luca).
return [
    [
        'topic' => 'gestionale', 'section' => 'Impostazioni', 'slug' => 'gestionale-quanto-restano-i-documenti',
        'title' => 'Quanto restano i documenti e cos\'è l\'Archivio documenti',
        'body' => <<<'MD'
> Vale per il gestionale online.

Il gestionale conserva i file dell'associazione. Per quanto tempo restano dipende dall'**Archivio documenti**.

**Quali documenti riguarda**: gli allegati della prima nota, i file dei rimborsi ai volontari, i PDF delle ricevute e gli archivi ZIP dell'anno, i documenti della vita associativa.

## Cos'è l'Archivio documenti
L'Archivio documenti è uno spazio cloud a disposizione dell'associazione, dove i documenti restano **fino a 10 anni**. **Non è una conservazione a norma**: la conservazione di legge dei documenti resta a carico dell'associazione, che si organizza con il proprio commercialista.

## Con l'Archivio documenti attivo
Finché l'Archivio documenti è attivo e pagato, non si cancella niente prima dei **10 anni**.

## Senza l'Archivio documenti
I file di un documento si cancellano:
- **12 mesi dopo la chiusura dell'anno fiscale** a cui il documento appartiene;
- se l'anno non è mai stato chiuso, **24 mesi dopo la fine dell'anno**: il gestionale te lo ricorda, perciò **chiudi l'anno**;
- se il documento non ha un anno fiscale, **12 mesi dal giorno del caricamento**.

Si cancellano solo i **file**. Le righe restano sempre: il movimento, la ricevuta, il rimborso, il libro soci, il testo dei verbali, le fotografie degli anni chiusi. Al posto del file resta una traccia: per esempio lo scarico di una ricevuta dice «PDF cancellato per fine conservazione».

## Gli avvisi
Il titolare riceve un avviso per email **prima della cancellazione**: il primo circa **60 giorni** prima (mai meno di 7), poi a **30** e a **7 giorni**, con quanti file stanno per essere cancellati.

Per non perdere niente: da **Gestionale → Esportazione completa** scarica l'esportazione, che comprende anche i file.

## Se disdici l'Archivio documenti
I documenti degli anni già chiusi seguono la regola normale: 12 mesi dalla chiusura dell'anno. Per i documenti senza chiusura d'anno (anno aperto o senza anno) i 12 mesi si contano **dal caricamento**, non dalla disdetta: i file più vecchi di 12 mesi si cancellano quindi poco dopo la fine del periodo già pagato. Prima di quella data arrivano gli avvisi a 60, 30 e 7 giorni. Scarica l'esportazione completa **prima**.

## Lo spazio
L'Archivio documenti decide quanto a lungo restano i documenti, non quanto spazio hai. Lo spazio dell'associazione è unico e condiviso; se i documenti conservati lo superano, puoi aggiungere spazio.
MD,
    ],
];
