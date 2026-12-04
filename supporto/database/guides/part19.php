<?php

// Guida del gestionale: orari, turni e promemoria dei corsi e degli eventi.
// BOZZA: non pubblicare finché l'Audit non scrive che i turni sono accesi per i clienti.
return [
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-orari-turni-e-promemoria',
        'title' => 'Orari, turni e promemoria di corsi ed eventi',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

## L'orario settimanale di un corso

Nella scheda del corso, alla voce **Orario**, indichi per ogni giorno della settimana l'ora di inizio e di fine. Per lo stesso giorno puoi indicare più fasce. L'orario compare nel calendario, nelle presenze e nell'area soci.

**Cambiare l'orario da un giorno in poi.** Nel riquadro **«Cambia l'orario da un giorno in poi»** scegli la fascia, il giorno da cui vale e il nuovo orario, poi premi **«Cambia l'orario»**. Le lezioni prima di quel giorno restano come erano. Non puoi andare oltre la fine dell'anno delle attività: per l'anno dopo usa **«Riproponi»**.

## Riproporre un'attività per l'anno dopo

**«Riproponi»** crea la stessa attività nell'anno successivo, con le stesse impostazioni: contributo, orario, turni e luogo. Iscritti, prenotazioni e turni assegnati restano nell'anno vecchio.

## Eventi a turni

Negli eventi con la prenotazione delle date, nella scheda indichi la **«Durata di un turno (minuti)»**. Quando aggiungi le date, l'orario di ogni giorno si divide in turni da prenotare uno per uno. Con 0 non ci sono turni. In **«Prenotazione»** scegli:

- **posti per turno**: ogni turno ha i posti della data;
- **un turno, una prenotazione**: il turno è di chi lo prenota e delle persone che prenota insieme. Non c'è lista d'attesa.

Se ci sono turni già prenotati da oggi in poi non puoi cambiare la durata né il modo. Se cambi l'orario di una data, i turni fuori dal nuovo orario si tolgono, ma non quelli prenotati: il gestionale ti dice chi spostare.

## Corsi a turni

Nella scheda del corso indichi la **«Durata di un turno (minuti)»**: ogni lezione si divide in turni. Il contributo resta quello del corso: il turno dice solo a che ora viene la persona.

**Chi sta in un turno** (**«Chi sta in un turno»**)

- **posti per turno**: indichi quante persone stanno in un turno;
- **un turno, una iscrizione**: il turno è di una persona sola, o delle persone iscritte insieme.

**Come si sceglie il turno** (**«Come si sceglie il turno»**)

- **fisso, ogni settimana**: il turno si sceglie all'iscrizione, in segreteria o con la richiesta dall'area soci, e vale ogni settimana. Dalla scheda, accanto all'iscritto, **«Cambia turno»** lo cambia da un giorno in poi. Se una lezione si sposta, la persona tiene lo stesso turno nella lezione spostata.
- **da prenotare a ogni lezione**: gli iscritti prenotano il turno di ogni lezione dall'area soci, nella pagina **Corsi**, fino al giorno della lezione. La segreteria vede chi ha prenotato in **«Turni delle prossime lezioni»** e da lì prenota, cambia o toglie il turno per un iscritto. Ogni persona ha un turno per lezione: se ne sceglie un altro, il primo si libera.

**Cosa si blocca**

- Con turni assegnati o prenotati da oggi in poi non puoi cambiare la durata dei turni né il modo di sceglierli.
- Se il nuovo orario lascia fuori qualcuno, il cambio d'orario si ferma e il messaggio dice giorno, turno e nomi: sposta quelle persone, poi riprova.
- Chi chiude l'iscrizione perde il turno dal mese dopo l'ultimo mese.

Nelle **presenze** di un corso a turni gli iscritti sono in ordine di turno.

## Il promemoria «domani»

Se nella configurazione dei soci sono accesi i **promemoria**, il pomeriggio del giorno prima il gestionale manda un'email:

- a chi ha prenotato una data di un evento, con il turno se l'evento è a turni;
- a chi ha prenotato il turno di una lezione, nei corsi con il turno da prenotare.

Per il turno fisso non parte nessun promemoria, perché sarebbe un'email ogni settimana. Ogni persona riceve una sola email per data. Per un minore o un ospite senza email, l'email va al genitore o tutore, o a chi l'ha portato.

## Aggiungere date e turni al calendario del telefono

Nell'area soci, nelle pagine **Eventi** e **Corsi**, **«Aggiungi al calendario»** scarica un file con le date prenotate e i turni dei prossimi 60 giorni. Il file si apre con Google Calendar, Apple Calendar o Outlook. Vale per la scheda aperta (il socio o il minore). Per avere le date nuove basta scaricarlo di nuovo.

Le date degli **ospiti** non sono nel file: gli ospiti non hanno una loro scheda nell'area soci.

## L'elenco delle date raggruppato per giorno

Nella scheda di un evento e nella pagina **Eventi** dell'area soci, gli orari o i turni dello stesso giorno sono sotto un'unica intestazione.

Per cambiare l'orario di un evento o di un corso e capire cosa succede a iscrizioni e pagamenti vedi anche [Creare un corso o un evento](guida:gestionale-creare-un-corso-o-un-evento).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'gestionale-un-socio-non-trova-il-turno-che-vuole',
        'title' => 'Gestionale: un socio non trova il turno che vuole',
        'body' => <<<'MD'
Il turno è pieno: nell'area soci compare «occupato». Puoi aumentare i posti per turno solo se nessuno ha ancora turni da oggi in poi; altrimenti il socio sceglie un altro turno. Vedi [Orari, turni e promemoria di corsi ed eventi](guida:gestionale-orari-turni-e-promemoria).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'gestionale-cambio-d-orario-non-si-salva',
        'title' => 'Gestionale: ho cambiato l\'orario e non me lo fa salvare',
        'body' => <<<'MD'
Qualcuno ha un turno fuori dal nuovo orario: il messaggio dice giorno, turno e nomi. Sposta quelle persone in un altro turno, poi riprova a cambiare l'orario. Vedi [Orari, turni e promemoria di corsi ed eventi](guida:gestionale-orari-turni-e-promemoria).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'gestionale-il-promemoria-di-domani-non-e-arrivato',
        'title' => 'Gestionale: il promemoria di domani non è arrivato',
        'body' => <<<'MD'
Controlla che i promemoria siano accesi nella configurazione dei soci, che la persona (o il suo tutore) abbia un'email valida e che la prenotazione ci fosse ancora il giorno prima. Per i corsi con il turno fisso il promemoria non parte mai: sarebbe un'email ogni settimana. Vedi [Orari, turni e promemoria di corsi ed eventi](guida:gestionale-orari-turni-e-promemoria).
MD,
    ],
];
