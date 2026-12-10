<?php

// Guida del gestionale: spostare e annullare le prenotazioni agli eventi (rilascio gestionale del 7/12).
// Guide nuove: prima all'Audit per la revisione, poi si pubblicano.
return [
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-spostare-e-annullare-una-prenotazione-a-un-evento',
        'title' => 'Spostare o annullare una prenotazione a un evento',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

Chi ha prenotato un evento può cambiare data o turno senza annullare e prenotare di nuovo. La segreteria lo fa sempre; il socio lo fa da solo, nell'area soci, entro certi termini.

## Dalla segreteria

Nella pagina della data dell'evento premi **«Sposta»** accanto alla prenotazione e scegli un'altra data o un altro turno **dello stesso evento** che abbia un posto libero. Il socio riceve un'email.

Per annullare una prenotazione e decidere cosa fare dei soldi già incassati vedi [Cancellare un'iscrizione o una prenotazione e annullare un'attività](guida:gestionale-cancellare-iscrizioni-e-annullare-attivita).

## Dall'area soci

Il socio può annullare o cambiare data da solo in questi casi:

- **Prenotazione gratuita**: fino all'inizio dell'evento.
- **Prenotazione a pagamento**: solo se l'evento è **annullabile** e prima del termine stabilito: 24 ore, 48 ore o una settimana prima.

Negli altri casi nell'area soci non trova i pulsanti e scrive alla segreteria, che può sempre spostare o annullare dalla pagina della data.

Se un socio annulla una prenotazione già pagata, la segreteria riceve un avviso **«Contributo da restituire»**: i soldi non tornano da soli, si restituiscono come descritto nella guida sulle cancellazioni.

## Rendere annullabile un evento a pagamento

1. Apri la scheda dell'**Evento con prenotazioni**.
2. Spunta **«Il socio può annullare o cambiare data da solo anche se è a pagamento»**.
3. Scegli fino a quando, in **«Fino a»**, oppure lascia il termine predefinito dell'associazione.

Il termine predefinito si imposta in **Corsi ed eventi → «Termine per annullare o cambiare data»**: di partenza è di 48 ore. Lo cambia chi può gestire le impostazioni. Il termine scelto nella scheda dell'evento vale al posto di quello predefinito, che si usa solo se lì lasci **«Predefinito dell'associazione»**.

## Spostare una prenotazione con incassi

Una prenotazione con incassi registrati in prima nota e non annullati, anche solo un acconto, si sposta solo su una data **dello stesso anno fiscale**. Una prenotazione senza incassi si sposta su qualunque anno. Per passare a una data di un altro anno si annulla la prenotazione e si prenota di nuovo.

Per le regole sugli anni chiusi vedi [Chiudere l'esercizio e leggere il rendiconto](guida:gestionale-chiudere-l-esercizio-e-leggere-il-rendiconto).
MD,
    ],
];
