<?php

// Guide del plugin 1.4.2: spostare una prenotazione su un'altra data o turno.
// Guide nuove: prima all'Audit per la revisione, poi si pubblicano.
return [
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'spostare-una-prenotazione-su-un-altra-data-o-turno',
        'title' => 'Spostare una prenotazione su un\'altra data o un altro turno',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Una persona prenotata a un evento può cambiare data o turno senza annullare e riprenotare. È la stessa prenotazione: contributo e pagamenti già fatti seguono la nuova data.

## Dalla segreteria

1. Apri la scheda dell'evento e, nell'elenco dei prenotati, vai alla persona.
2. Nel riquadro **«Sposta su un'altra data o un altro turno»** scegli la nuova data nel menu e premi **«Sposta»**.

Il riquadro non c'è se l'ingresso è già registrato o se non ci sono altre date future. La segreteria non è vincolata ai termini per annullare né alle prenotazioni online chiuse. La persona riceve un'email.

## Dall'area soci

Il socio, nella sua prenotazione, trova **«Cambia data o turno»**: sceglie la **«Nuova data»** e preme **«Sposta la prenotazione»**. Lo può fare solo entro i termini per annullare: gli stessi della disdetta. Se sono scaduti, il riquadro non compare e il socio può cedere il posto a un'altra persona. Un evento gratuito si sposta fino all'inizio; in un evento a pagamento «non annullabile» il socio non sposta la prenotazione: lo fa solo la segreteria.

Il socio vede solo le date future e prenotabili online, con posti liberi e, negli eventi a turni «un turno = una prenotazione», solo i turni liberi. Vale per sé o per chi segue. Se la prenotazione è stata fatta da un altro socio, va prima confermata. Gli eventi su richiesta non si spostano da qui.

## Contributo e incassi

La prenotazione non cambia: restano uguali il contributo dovuto, gli sconti e chi ha prenotato. I pagamenti già registrati passano alla nuova data. Il prezzo non si ricalcola: se la nuova data ha un contributo diverso non c'è nessuna differenza da pagare né da restituire.

## Dopo lo spostamento

- Il posto lasciato passa alla **lista d'attesa**.
- La persona, o chi ne fa le veci, riceve l'email «Prenotazione spostata»: il biglietto QR si apre di nuovo dall'area soci e vale per la nuova data.
- Resta nel registro delle azioni.

## Quando non si può

- **«Questo turno è già prenotato: scegli un altro orario.»**: il turno è occupato.
- **«Posti esauriti per questa data»**: la data è piena.
- **«Questa persona ha già una prenotazione (anche annullata) per quella data: prenotala da lì.»**
- **«I termini per cambiare questa prenotazione sono scaduti: rivolgiti alla segreteria.»** (solo dall'area soci).
- **«L'ingresso è già registrato: la prenotazione non si sposta.»**

Per cambiare l'orario di tutte le date di un evento vedi [Cambiare l'orario da un giorno in poi](guida:cambiare-l-orario-da-un-giorno-in-poi).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'un-socio-vuole-cambiare-data-della-prenotazione',
        'title' => 'Un socio vuole cambiare la data della sua prenotazione: cosa può fare?',
        'body' => <<<'MD'
Dall'area soci, nella sua prenotazione, può premere «Sposta la prenotazione» e scegliere un'altra data o un altro turno, ma solo entro i termini per annullare. Il contributo e i pagamenti già fatti seguono la nuova data. Se i termini sono scaduti si rivolge alla segreteria, che può spostarla comunque dalla scheda dell'evento. Vedi [Spostare una prenotazione su un'altra data o un altro turno](guida:spostare-una-prenotazione-su-un-altra-data-o-turno).
MD,
    ],
];
