<?php

// Guida del gestionale «Fattura elettronica»: la funzione è in SIMULAZIONE (il ponte con lo SDI è finto). Togliere l'avviso in testa solo quando il Gestionale conferma l'invio reale.
return [
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-fattura-elettronica',
        'title' => 'Fattura elettronica: emettere, ricevere e registrare',
        'body' => <<<'MD'
> **Per ora è una SIMULAZIONE:** le fatture non arrivano allo SDI e non hanno valore fiscale. Il gestionale lo ricorda con un avviso nelle pagine delle fatture. Il collegamento con il Sistema di Interscambio (SDI) dell'Agenzia delle Entrate non è ancora attivo: puoi provare tutti i passaggi, ma **nessuna fattura arriva davvero allo SDI** e oggi **non si ricevono fatture dei fornitori**. Finché non lo comunichiamo, per le fatture vere continua a usare il tuo programma o il tuo commercialista.

> Vale per il gestionale online. Disponibile con il piano {piano_media} o superiore, come funzione aggiunta alla tua associazione.

La fattura elettronica serve alle associazioni che emettono fatture, per esempio per l'attività commerciale. Dal gestionale prepari la fattura, la controlli, la fai partire e vedi come va; poi la registri in prima nota quando i soldi arrivano.

## Dove si trova
Nel menu **Fatture**:
- **Fatture elettroniche**: l'elenco delle fatture emesse, con quante ne hai ancora a disposizione;
- **Fatture ricevute**: quelle che arrivano dai fornitori;
- **Archivio documenti**: la consultazione delle fatture emesse e ricevute, solo se l'hai attivato.

Servono i permessi di contabilità.

## Emettere una fattura
1. In **Fatture elettroniche** premi **Nuova fattura**: cliente, righe, aliquote IVA, regime fiscale. Il regime è quello dell'ultima fattura che hai fatto, e lo puoi cambiare sulla singola fattura. Si salva come **bozza**: una bozza con errori si salva ma non si emette, e si può eliminare.
2. Con **Emetti** il gestionale controlla i dati e, quando sono giusti, emette la fattura: assegna il numero (per esempio 12/2026, progressivo per anno) e prepara il file nel formato richiesto dall'Agenzia delle Entrate.
3. Da questo momento la fattura **non si modifica più**. Se c'è un errore si corregge con una **nota di credito**.
4. Con **Invia** la fai partire. Nella simulazione passa da un collegamento finto e gli stati (inviata, consegnata, accettata o scartata) sono simulati. Dal dettaglio puoi anche scaricare il file XML e il PDF di cortesia. Il documento valido ai fini fiscali è il file XML; il PDF è solo una copia da leggere.

Se il collegamento non risponde la fattura resta «emessa» e l'invio si riprova: non si crea una fattura doppia. Una fattura scartata dallo SDI è come se non fosse mai stata emessa e il numero a disposizione ti viene restituito.

Il **bollo da 2 €** viene indicato da solo quando le righe senza IVA superano 77,47 €.

## Quante fatture puoi fare
Il pacchetto comprende **50 fatture all'anno** (anno solare). Finite quelle, usi le **ricariche**, a partire dalla più vecchia: ogni ricarica vale 12 mesi dall'acquisto. Oltre la quota l'invio si ferma con l'invito a ricaricare. Le fatture ricevute non contano mai.

## Registrare l'incasso in prima nota
La fattura emessa non va in prima nota da sola: quando i soldi sono arrivati la registri tu, scegliendo conto, data, modalità e voce d'entrata. La nota di credito storna l'entrata della fattura che corregge, ma solo se quella fattura ha un solo movimento (una sola aliquota IVA); negli altri casi lo storno si fa a mano. **Togli dalla prima nota** annulla la registrazione.

## Le fatture ricevute
**Oggi non funziona ancora**: finché la piattaforma non ha il suo codice destinatario, la pagina **Fatture ricevute** dice «la ricezione non è ancora attiva». Quando sarà attiva vedrai le fatture dei fornitori con fornitore, numero, data e totale. **Controlla ora** le scarica subito. Puoi registrarle come spesa dopo la tua conferma, scegliendo conto, data, modalità e tipo di costo (generale o di un'attività): si registra il totale con IVA, senza scorporarla. Le note di credito ricevute e i file che non si leggono si registrano a mano.

Per riceverle il fornitore dovrà conoscere il codice destinatario della piattaforma, che andrà registrato nel **Cassetto fiscale** dell'Agenzia delle Entrate: la pagina ti guiderà.

## Conservazione: resta dell'associazione
I file delle fatture emesse e ricevute e le ricevute dello SDI restano nel gestionale e finiscono sempre nell'**esportazione completa**, anche se la fattura elettronica è spenta; per ogni file c'è l'impronta (SHA-256) con cui controllare che non sia cambiato. La conservazione prevista dalla legge è però **dell'associazione**: di solito si usa il servizio gratuito dell'Agenzia delle Entrate, a cui l'ente aderisce. L'**Archivio documenti** del gestionale non è una conservazione a norma: è un modo comodo per tenere e consultare i file. Il gestionale non fa ancora l'invio vero allo SDI, la ricezione né la conservazione sostitutiva.

Se disattivi la fattura elettronica scarica prima l'esportazione: i dati restano per un periodo limitato e poi vengono cancellati.
MD,
    ],
];
