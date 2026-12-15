<?php

// Gestionale online: funzioni sempre attive che non avevano una guida (confronto con main del 14/12/2026).
return [
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-attestati-di-partecipazione',
        'title' => 'Rilasciare gli attestati di partecipazione',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

Dalla scheda di un corso o di un evento apri **Attestati**: si apre **«Attestati di partecipazione»**.

## Accendere gli attestati
1. Spunta **«Attestati accesi per questa attività»**.
2. Scrivi le **«Presenze minime (%)»**.
3. In **«Chi firma»** scegli «Il presidente», «Il responsabile dell’attività» oppure «Presidente e responsabile».
4. Se vuoi, aggiungi il **«Testo proprio (facoltativo)»** e premi **Salva**.

## Rilasciare
Scegli il periodo con **Dal** e **Al** e premi **«Cambia periodo»**. Accanto a chi ne ha diritto premi **Rilascia**, poi **PDF** oppure **«Invia per email»**.

- Ne ha diritto chi raggiunge la percentuale di presenze, **dal giorno dopo la fine del periodo**.
- Se la persona non ha un'email, scarica l'attestato e consegnalo a mano.
- Per inviare per email servono email e telefono della segreteria in **Dati dell'ente**.

Per rilasciare serve il permesso di modificare i soci e di gestire i corsi.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-biglietto-e-ingresso',
        'title' => 'Biglietto con codice QR e ingresso agli eventi',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

## Accendere il biglietto
Nella scheda dell'attività spunta **«Biglietto QR per ogni prenotazione»** (compare solo per il tipo **«Evento con prenotazioni»**, non per i corsi). Dall'area soci, sulla prenotazione, il socio tocca **«Mostra il biglietto»**. Se la prenotazione l'ha fatta un altro, il biglietto compare dopo che il socio l'ha confermata.

## Controllare l'ingresso
La pagina **«Ingresso con il biglietto»** si apre dall'indirizzo del gestionale seguito da `/gestionale/attivita/ingresso`.

1. Scrivi il **«Codice del biglietto»**, oppure usa **«Scansiona con la fotocamera»** (se il tuo browser lo permette).
2. Premi **Controlla**, poi **«Registra l’ingresso»**. Con **«Togli l’ingresso»** lo annulli.

Per le date di un giorno l'ingresso si apre **mezz'ora prima** dell'inizio e resta aperto fino alla fine. Se provi prima compare «È presto: l'ingresso si apre alle …»; una prenotazione annullata non entra.

## Ingresso sul posto
Nella stessa pagina, per chi **non ha prenotato** (date di oggi di eventi che si ripetono): scegli **Data**, **Persona** e **«Incassa sul conto»**, poi **«Registra ingresso»**. Nasce la ricevuta. Se non ci sono posti non si registra. Serve il permesso di gestire corsi e soci e di registrare gli incassi.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-prove-gratuite',
        'title' => 'Prove gratuite dei corsi',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

1. Nei dati del corso imposta **«Giorni di prova gratuiti»** (da 0 a 30).
2. **A prova fatta**, nella scheda del corso apri **«Prove gratuite»**, indica **«Chi ha fatto la prova»** e il **Giorno** e premi **«Registra la prova»**. Con **Togli** la cancelli.

La prova si registra dopo, non si prenota in anticipo: non è un'iscrizione e non crea debiti.

> **Chi non è socio non è coperto dall'assicurazione dell'associazione.** Per i non soci il gestionale lo ricorda e chiede di prenderne visione.

Il riquadro non compare se i giorni di prova sono 0 o se il corso è archiviato.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-corsi-dall-area-soci',
        'title' => 'I corsi dall\'area soci: richieste di iscrizione',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_media}, {piano_grande}

## Il socio chiede l'iscrizione
In **Eventi** tocca **«Iscriviti ai corsi»**. Compaiono i corsi aperti nel mese in corso.

1. Premi **«Chiedi l'iscrizione»**.
2. In **«Chi iscrivi»** scegli te stesso, i minori, gli ospiti; se serve, **«Il turno, ogni settimana»**.
3. Puoi usare **«Iscrivi ospiti nuovi»** o **«Iscrivi altri soci»** (con cognome e numero di tessera) e confermare.

Si possono iscrivere fino a **10 persone**; ospiti e altri soci solo se la tua tessera è valida. Chi iscrive paga; per un altro socio adulto paga **solo il primo mese**. Il socio iscritto da altri può usare **«Ritirati dal corso»**: resta fino a fine mese, o fino all'ultimo mese pagato. Negli altri casi per ritirarsi si scrive alla segreteria.

## La segreteria approva
Nella scheda del corso, **«Richieste di iscrizione»** (compare solo se ce ne sono): **Approva**, **«Approva tutte»** per quelle inviate insieme, oppure **Rifiuta** (chi l'ha fatta riceve un'email). Approvando, la persona è iscritta dal mese in corso. Se il turno chiesto non è più libero, assegnalo dalla scheda.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-prenotare-per-piu-persone',
        'title' => 'Prenotare un evento per più persone',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_media}, {piano_grande}

Vale per gli **eventi che si ripetono**, con le date dei prossimi 60 giorni.

1. Nell'area soci, in **Eventi**, premi **«Prenota per più persone»** (non compare se le prenotazioni sono chiuse o resta meno di 2 posti).
2. In **«Chi prenoti»** scegli le persone; puoi aggiungere **«Ospiti nuovi»** o **«Altri soci»** (solo con la tua tessera valida).
3. Premi **«Vedi il totale»** e poi **«Conferma e prenota»**.

Al massimo **10 persone**: si prenotano tutte o nessuna, e il riepilogo vale 10 minuti. **Paga chi prenota.**

## Se ti ha prenotato un altro socio
Tocca **Conferma** (la prenotazione diventa tua) oppure **«Non partecipo»** (solo prima dell'inizio: chi ha prenotato viene avvisato e non c'è rimborso automatico). Chi ha prenotato può annullare per te solo se non è pagata, fino al giorno prima e se non hai ancora confermato.

Se non vuoi che altri soci ti prenotino o ti iscrivano, in **Profilo** spegni **«Altri soci possono prenotarmi agli eventi e iscrivermi ai corsi»** (di partenza è acceso).
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Soci', 'slug' => 'gestionale-uscita-tessera-consensi-e-codice',
        'title' => 'Uscita di un socio, tessera senza incasso, consensi e codice QR',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

Queste operazioni si fanno dalla scheda della persona e richiedono il permesso di modificare i soci.

## Registrare l'uscita
**Altro** → **«Uscita dall'associazione»**: indica la **Data** (non futura, né prima dell'ingresso) e, se vuoi, il **Motivo**, poi **«Registra l'uscita»** e conferma. La scheda e lo storico restano.

## Tessera senza incasso
In **Tessera** → **Tesseramento**, scrivi **«Tessera senza incasso: motivo»** e premi **«Registra la tessera»** dell'anno. Non vale per ospiti, tutori, fondatori o usciti. Con **Togli** elimini una tessera nata così; per una tessera pagata si annulla la quota in prima nota.

## Consensi
Nella scheda **Consensi** (informativa sulla privacy, regolamento, uso delle immagini, messaggi SMS, newsletter) scegli la provenienza («Modulo cartaceo», «A voce» o «Registrato dalla segreteria»), poi **«Registra consenso»** o **Revoca**. Per un minore lo dà un tutore.

## Codice QR della tessera
Se un socio ha perso il telefono o ha condiviso il codice, sotto la tessera nell'area soci c'è **«Rigenera il codice»**: il codice vecchio smette subito di valere, anche sulla tessera stampata.
MD,
    ],
];
