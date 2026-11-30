<?php

// Guide del plugin 1.3.43 / Pro 1.3.29: attestati di partecipazione.
// Guida nuova: prima all'Audit per la revisione, poi si pubblica.
return [
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'attestati-di-partecipazione',
        'title' => 'Attestati di partecipazione',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

## Cosa sono

L'attestato di partecipazione è un PDF che dice che una persona ha partecipato a un corso o a un evento, con le presenze e le ore. Lo rilascia l'associazione, con una o due firme. Si calcola dal registro presenze, quindi serve il registro compilato. È una funzione del Pro.

## Accenderlo per un corso o un evento

1. Apri la scheda del corso o dell'evento.
2. Nel riquadro «Attestato di partecipazione» spunta **«Rilascia l'attestato»**.
3. Scegli chi firma, la soglia e, se vuoi, un testo solo per questa attività.
4. Salva.

Ogni attività decide da sé. Quelle che non lo accendono non mostrano nulla ai soci.

## Chi firma

Nel riquadro scegli **Presidente**, **Responsabile** oppure **Entrambi**.

- **Il presidente** è la persona che in anagrafica ha la carica di presidente nel consiglio direttivo.
- **Il responsabile** è l'istruttore del corso o il referente dell'evento. Dopo il primo salvataggio puoi sceglierne un altro tra il referente e le persone dello staff dell'evento.
- Sotto il nome compare la carica: «Il presidente», «L'istruttore» o «Il responsabile».

Se manca qualcosa, il riquadro te lo dice senza bloccarti. Per esempio: nessun presidente in anagrafica, oppure un firmatario senza firma caricata. In quel caso sull'attestato resta la riga vuota con il nome, e si può firmare a mano.

## La soglia

La soglia è la percentuale minima di presenze per avere l'attestato. Di partenza è il 75%.

- Contano solo gli incontri con le presenze registrate. Una data senza registro non conta né come presenza né come assenza.
- Le ore sono la somma della durata degli incontri in cui la persona era presente. Per i corsi valgono gli orari delle lezioni, anche quelle spostate; per gli eventi gli orari delle date.
- Se gli incontri non hanno orari, la frase sulle ore si toglie da sola.

## Il periodo

- **Evento:** dalla prima all'ultima data.
- **Corso:** l'anno delle attività, stretto alle date di inizio e fine del corso se le hai indicate.
- Dal pannello degli attestati puoi scegliere un periodo diverso (date «dal» e «al»).

## Il testo e i segnaposto

Il testo di partenza è in **Impostazioni → Privacy, regolamento e ricevute → Attestati di partecipazione**. Vale per tutte le attività, salvo quelle che ne hanno uno proprio nel riquadro della scheda.

Puoi usare questi segnaposto: `{nome}`, `{cognome}`, `{attivita}`, `{dal}`, `{al}`, `{presenze}`, `{totale}`, `{ore}`, `{associazione}`. Il programma li sostituisce con i dati della persona e dell'attività.

Il testo di partenza è questo:

> Si attesta che {nome} {cognome} ha partecipato a «{attivita}» dal {dal} al {al}, con {presenze} presenze su {totale} incontri, per un totale di {ore} ore.

Se lasci il campo vuoto, si usa il testo di partenza.

## La riga in fondo

In fondo all'attestato c'è una riga piccola, accesa di partenza:

> Attestato di partecipazione rilasciato dall'associazione. Non costituisce titolo formativo riconosciuto.

Puoi cambiarla o spegnerla nella stessa pagina delle impostazioni. Conviene lasciarla: chiarisce che non è un titolo riconosciuto.

## Caricare le firme

La firma è un'immagine. Il programma la sistema da solo: taglia i margini, rende trasparente lo sfondo chiaro e la ridimensiona. Prima di salvare ti mostra l'anteprima su fondo bianco e su fondo a scacchi. Se va bene premi **«Conferma»**, altrimenti annulla e carica un'altra foto.

**Consigli per la foto:**

- firma con una penna nera su un foglio bianco;
- fotografa con una buona luce, senza ombre sul foglio;
- inquadra solo la firma, anche dal telefono;
- vanno bene JPG o PNG, fino a 5 MB.

Se la foto è tutta chiara o tutta scura, o la firma è troppo piccola, il programma te lo dice.

**Dove si carica:**

- **Il presidente:** in Impostazioni → Privacy, regolamento e ricevute, nella sezione degli attestati.
- **Volontari e istruttori:** dalla loro scheda, nel riquadro «Firma per gli attestati». Possono anche caricarla da soli dall'area soci, in «La mia firma», se firmano per almeno un'attività.
- Dalla scheda la segreteria può anche togliere una firma.

**Chi può cambiare la firma del presidente e del vicepresidente:** solo gli amministratori, il presidente e il vicepresidente. Gli altri, compresi i dipendenti con l'area Anagrafica, vedono la firma ma non possono cambiarla.

## Cosa vede il socio, e quando

Nell'area soci, nella sezione «Attività», accanto al corso o all'evento con l'attestato acceso:

- **dopo l'ultimo incontro del periodo**, se è sopra la soglia, vede **«Scarica l'attestato»**;
- **prima dell'ultimo incontro**, vede «disponibile dal …»;
- **sotto la soglia**, vede quante presenze servono.

Ogni attestato ha un numero, progressivo per anno. Se lo scarichi di nuovo, il numero resta lo stesso.

## Mandarlo per email a tutti

1. Apri **Registri → Presenze**, scegli il corso o l'evento e premi **«Attestati di partecipazione»**. Ci arrivi anche dal riquadro nella scheda dell'attività.
2. Vedi l'elenco dei partecipanti con presenze, ore, percentuale e se raggiungono la soglia. Se un attestato è già stato rilasciato, vedi il numero e, se è partito, la data dell'invio.
3. Per una persona sola: **«Scarica»** (il PDF) oppure **«Manda per email»**.
4. Per tutti: **«Manda a tutti quelli sopra la soglia»**. Prima di partire, il programma ti dice quante persone sono.

«Manda a tutti» manda l'attestato solo a chi non l'ha ancora ricevuto. Alla fine vedi l'esito, per esempio «Attestati mandati: 12. 2 senza indirizzo email.»

- **Senza indirizzo:** se né la persona né chi ne è responsabile o la ospita hanno un'email, l'attestato non parte. Aggiungi l'indirizzo nella scheda e premi di nuovo «Manda a tutti»: partono solo quelli che mancano.
- **Tetto orario delle email:** gli invii contano nel tetto di **Limiti e soglie**. Se lo raggiungi, il programma si ferma e te lo dice; più tardi premi di nuovo «Manda a tutti».
- Se gli attestati sono tanti, l'invio va avanti a pezzi e vedi una barra di avanzamento. Puoi anche chiudere la pagina: continua da solo, più lentamente.

## Minori

L'attestato di un minore va ai suoi genitori o tutori (i responsabili indicati nella scheda), sia per email sia nell'area soci: il genitore lo scarica dalla sua area.

## Privacy

- Le firme si salvano **cifrate** e compaiono solo sull'attestato. Non hanno mai un indirizzo da aprire.
- Le firme entrano nelle copie di sicurezza e nei dati della persona quando li scarichi.
- Gli attestati non si conservano come file: si rigenerano dal registro, con lo stesso numero.
- **Se anonimizzi una persona, la sua firma si cancella.**
- **Per ora una persona che firma gli attestati non si può eliminare.** Prima togli la firma o scegli un altro firmatario.
- Il caricamento e la cancellazione di una firma e ogni attestato rilasciato o mandato restano nel registro delle azioni.

## Nella demo

Nella demo le firme non si caricano: nessun file arriva sul server. Puoi provare tutto il resto. Le email non escono: l'attestato risulta mandato, ma non arriva a nessuno.

MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'perche-un-socio-non-vede-scarica-l-attestato',
        'title' => 'Perché un socio non vede «Scarica l\'attestato»?',
        'body' => <<<'MD'
Controlla tre cose: l'attività ha l'attestato acceso, l'ultimo incontro del periodo è passato e il socio è sopra la soglia. Se è sotto, nella sua area vede quante presenze servono. La soglia di partenza è il 75%, la cambi nel riquadro della scheda dell'attività. Vedi [Attestati di partecipazione](guida:attestati-di-partecipazione).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'le-assenze-non-registrate-contano-per-l-attestato',
        'title' => 'Le assenze non registrate contano per l\'attestato?',
        'body' => <<<'MD'
No. Contano solo gli incontri con le presenze segnate nel registro. Una data senza registro non pesa né in un senso né nell'altro. Se un corso ha date senza registro, compila il registro prima di rilasciare gli attestati. Vedi [Attestati di partecipazione](guida:attestati-di-partecipazione).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'posso-far-firmare-l-istruttore-invece-del-presidente',
        'title' => 'Posso far firmare l\'istruttore invece del presidente?',
        'body' => <<<'MD'
Sì. Nella scheda del corso o dell'evento scegli «Responsabile», oppure «Entrambi» per due firme. Il responsabile è l'istruttore del corso o il referente dell'evento; la sua firma si carica dalla sua scheda o dall'area soci. Vedi [Attestati di partecipazione](guida:attestati-di-partecipazione).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'se-rilascio-di-nuovo-un-attestato-cambia-il-numero',
        'title' => 'Se rilascio di nuovo un attestato cambia il numero?',
        'body' => <<<'MD'
No. Per la stessa persona, attività e periodo il numero resta quello già dato. Si aggiornano solo presenze e ore, se nel frattempo hai corretto il registro. Il numero è progressivo per anno. Vedi [Attestati di partecipazione](guida:attestati-di-partecipazione).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'manda-a-tutti-due-volte-arrivano-due-email',
        'title' => 'Ho premuto «Manda a tutti» due volte: arrivano due email?',
        'body' => <<<'MD'
No. «Manda a tutti» salta chi l'ha già ricevuto. Per mandarlo di nuovo a una persona usa «Manda per email» sulla sua riga. Alla fine vedi l'esito, con quante persone sono rimaste senza indirizzo email. Vedi [Attestati di partecipazione](guida:attestati-di-partecipazione).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'l-attestato-vale-come-titolo-formativo',
        'title' => 'L\'attestato vale come titolo formativo?',
        'body' => <<<'MD'
No. È un attestato di partecipazione rilasciato dall'associazione; la riga in fondo lo dice. Per titoli riconosciuti servono enti e procedure apposite. In fondo all'attestato c'è una riga piccola che lo dice: conviene lasciarla accesa. Vedi [Attestati di partecipazione](guida:attestati-di-partecipazione).
MD,
    ],
];
