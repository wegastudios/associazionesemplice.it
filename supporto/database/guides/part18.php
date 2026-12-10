<?php

// Guide della versione 1.4.0: turni, cambio orario, prima nota collegata, fondi per anno fiscale, competenza.
// Guide nuove: prima all'Audit per la revisione, poi si pubblicano.
return [
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'eventi-a-turni',
        'title' => 'Eventi a turni',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Un evento a turni divide ogni data in tanti turni, ognuno con il suo orario. Serve per esempio per un bagno sonoro «ogni giovedì dalle 10 alle 18» con incontri da mezz'ora.

## Impostarlo

Vale solo per gli eventi ricorrenti.

1. Nella scheda **Turni** dell'evento scrivi **«Dividi in turni da N minuti»**. Con 0 non ci sono turni.
2. Scegli la modalità:
   - **un turno = una prenotazione (persona o gruppo)**: chi prenota per primo, da solo o con il suo gruppo, occupa il turno. È la scelta di partenza;
   - **posti per turno**: ogni turno ha i posti che indichi nel campo dei posti di **«Aggiungi date»**.
3. Aggiungi le date come sempre. «Ogni giovedì dalle 10 alle 18» a turni da 30 minuti diventa 16 turni, ognuno con il suo orario.

Ogni data deve avere l'ora di inizio e di fine nello stesso giorno. L'ultimo pezzo, se è più corto di un turno, non si crea. Si possono creare al massimo 2000 turni per volta. La scelta vale per le date che aggiungi da ora: quelle già create restano come sono.

## Dividere in turni le date già create

Se hai già le date intere e solo dopo imposti la durata dei turni, nella scheda dell'evento, sotto **«Cambia orario»**, trovi **«Dividi in turni le date future»** (compare quando la durata dei turni è impostata). Divide in turni le date future ancora intere, con lo stesso luogo e gli stessi posti per turno. La data di oggi conta solo se non è ancora iniziata. Le **date con prenotazioni o pagamenti restano intere**: il messaggio finale le elenca, così sai quali ritoccare a mano.

## Cosa vede chi prenota

Nell'area soci i turni sono raggruppati per giorno, con l'orario di ognuno e «Turno libero» o «Turno occupato» (con i posti: «N posti liberi» o «Posti esauriti · lista d'attesa»). Chi non è socio chiede dalla pagina pubblica dell'evento, come per gli altri eventi.

Se un turno è già preso compare «Questo turno è già prenotato: scegli un altro orario.» Un gruppo prenotato insieme occupa un solo turno.

## Contributo, promemoria e calendario

Il contributo resta quello dell'evento: ogni persona paga per il turno che prenota. Il promemoria dice «nel tuo turno dalle … alle …». Nel calendario (.ics) chi ha prenotato riceve i suoi turni e quelli delle persone che ha prenotato; gli altri un appuntamento per giorno.

## Cambiare l'orario

Vedi [Cambiare l'orario da un giorno in poi](guida:cambiare-l-orario-da-un-giorno-in-poi).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'corsi-a-turni',
        'title' => 'Corsi a turni',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

In un corso a turni ogni lezione è divisa in turni, per esempio giovedì 10:30–11:00. Lezioni, presenze e contributi restano quelli del corso.

## Impostarlo

Nella scheda **Turni** del corso scrivi **«Dividi in turni da N minuti»** e scegli come si sceglie il turno:

- **turno fisso scelto all'iscrizione**: ogni iscritto ha lo stesso turno ogni settimana;
- **turno da prenotare ogni settimana**: l'iscritto paga il corso come sempre e ogni settimana sceglie un turno libero.

Con **«un turno = una prenotazione»** il turno è di una sola iscrizione (persona o gruppo). Con **«posti per turno»** scrivi i posti di ogni turno (almeno 2). Ogni lezione deve avere l'ora di inizio e di fine e durare almeno un turno.

## Il turno fisso

- **Dalla segreteria**, nel modulo di iscrizione scegli il turno tra quelli liberi (le opzioni occupate sono spente). Senza scelta resta «senza turno, da assegnare».
- **Dall'area soci**, chi chiede l'iscrizione indica **«Il tuo turno, ogni settimana»**, oppure lascia «lo sceglie la segreteria». Quando approvi la richiesta il turno si assegna, se è ancora libero.
- Il socio vede il suo turno in **Attività** e nel calendario dell'area soci: «Il tuo turno: giovedì 10:30–11:00».
- Per cambiarlo, nella scheda del corso scegli il nuovo turno e il giorno da cui vale, poi premi **«Cambia turno»**. I mesi passati restano com'erano.

## Il turno da prenotare ogni settimana

Il socio, dall'area soci, vede le prossime lezioni e prenota, sposta o toglie il suo turno (**«Prenota»**, **«Togli il turno»**). La segreteria può farlo per lui dalla scheda del corso. Si prenota solo se l'iscrizione è valida in quel mese e la lezione è futura.

## Presenze

Nel registro delle presenze gli iscritti sono in ordine di turno e accanto al nome c'è «(turno 10:30–11:00)» oppure «(senza turno)».

## Cosa non fa

- **Nessun promemoria per singola lezione o per singolo turno**: gli avvisi restano quelli del corso.
- **Il file del calendario (.ics) contiene il corso intero**, non i turni del socio.
- **Durata e modo di scelta non si cambiano** quando qualcuno ha già un turno da oggi in poi. Prima vanno tolti i turni, oppure si crea un nuovo corso con **«Riproponi»**.
- **Se il corso viene annullato**, i turni si liberano dal mese dopo l'ultimo mese pagato.

Per cambiare l'orario di un corso a turni vedi [Cambiare l'orario da un giorno in poi](guida:cambiare-l-orario-da-un-giorno-in-poi).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'cambiare-l-orario-da-un-giorno-in-poi',
        'title' => 'Cambiare l\'orario da un giorno in poi',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Per esempio «da gennaio dalle 12:30 alle 18». Serve il permesso dell'area **Corsi** o **Eventi**.

## Un evento ricorrente

Nella scheda dell'evento, nel riquadro **«Cambia orario da un giorno in poi»**:

1. Scegli **«Dal»** il giorno da cui vale il nuovo orario.
2. Scegli il giorno della settimana, oppure «tutti i giorni». Se in un giorno ci sono più date, indica con **«solo le date delle ore»** quale orario cambiare.
3. Scrivi il **«Nuovo orario»** e premi **«Cambia orario»**.

Chi è già prenotato resta prenotato. Alla fine leggi l'elenco delle persone da avvisare, con la data e l'orario di prima.

**Evento a turni.** Serve anche l'ora di fine. I turni dentro il nuovo orario restano con le loro prenotazioni, quelli fuori si annullano e quelli mancanti si creano. Se un turno fuori orario ha prenotazioni il cambio si ferma e il messaggio dice chi spostare: sposta o annulla quelle prenotazioni, poi riprova.

**Date intere in un evento a turni.** Se il giorno ha una sola data che non è un turno (per esempio una data dalle 10 alle 18:30 creata prima di dividere in turni), cambia solo l'orario di quella data, come in un evento senza turni: la data e le sue prenotazioni restano, e alla fine leggi l'elenco delle persone da avvisare. Non viene divisa in turni.

## Un corso

Nella parte **Date delle lezioni**, nel riquadro **«Cambia orario da un giorno in poi»**, scegli la lezione settimanale, il giorno e il nuovo orario. Fino al giorno prima resta l'orario di adesso, dal giorno scelto vale il nuovo. Le lezioni spostate o annullate a mano restano com'erano; iscrizioni e contributi non cambiano. Il corso non mostra un elenco di persone da avvisare: lo fai tu.

**Corso a turni.** Serve anche l'ora di fine. Se il nuovo orario lascia fuori dei turni già assegnati o prenotati il cambio si blocca e il messaggio elenca i soci interessati: spostali in un altro turno, poi riprova.

## Fino a quando

Il cambio non va oltre la fine dell'anno delle attività. Per l'anno dopo cambia l'orario nell'attività dell'anno dopo, creandola con **«Riproponi»** se non c'è ancora.

Vedi anche [Eventi a turni](guida:eventi-a-turni) e [Corsi a turni](guida:corsi-a-turni).
MD,
    ],
    [
        'topic' => 'pagamenti', 'section' => 'Incassi e spese', 'slug' => 'prima-nota-collegata-a-persone-eventi-e-corsi',
        'title' => 'Prima nota collegata a persone, eventi e corsi',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Dalla **Prima nota** puoi arrivare alla scheda della persona e dell'attività, e dalle schede ai movimenti collegati.

## Nell'elenco

Nella colonna **Persona** il nome è un collegamento alla scheda. Se il pagamento è di un altro compare «(pagato da …)». Sotto la voce, l'evento o il corso è un collegamento alla sua scheda. I collegamenti compaiono solo a chi può aprire quella pagina.

## Dalle schede

- Nella scheda di una persona, in **Ultimi movimenti**, premi **«Tutti i suoi movimenti in prima nota»**: vedi anche quelli pagati per altri.
- Nella scheda di un corso o di un evento, nel riepilogo, premi **«Movimenti in prima nota»**.

## Con il filtro

La prima nota mostra tutti gli anni, con il titolo «Prima nota — tutti gli anni» e un riquadro che dice di chi o di quale attività sono i movimenti, con il collegamento «mostra tutta la prima nota». I totali di entrate e uscite seguono il filtro. Con il filtro non si può scaricare il file per Excel.

## Se elimini un evento

I movimenti restano, ma perdono il collegamento: nella descrizione compare «[Evento eliminato: nome] …».

Per i dipendenti serve il permesso **«Vedere fondi, casse e conti»**.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'fondi-per-anno-fiscale',
        'title' => 'Fondi per anno fiscale',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Ogni fondo vive nel suo anno fiscale. Quello che resta a fine anno passa da solo all'anno dopo come **«saldo dall'anno prima»**: non entra in prima nota e non è una spesa del nuovo anno, perché l'accantonamento è già contato nell'anno in cui l'hai fatto. È lo stesso fondo, non uno nuovo con lo stesso nome. Un reincasso o una nuova spesa veri si registrano come movimenti normali.

## Dove lo vedi

- **Nella scheda del fondo**: «Saldo dall'anno prima …, accantonato nell'anno …, rimborsato o liberato nell'anno …».
- **In Contabilità → Report, scegliendo l'anno fiscale**, sotto **«Fondi per anno fiscale»**: per ogni anno il saldo dall'anno prima, l'accantonato, il rimborsato o liberato e il saldo a fine anno, con «passa al …».
- **In Anni fiscali**, la colonna **«Fondi: saldo a fine anno»**.
- **Nel rendiconto per cassa (Mod. D)** del {piano_fiscale}, sotto la disponibilità reale, la riga **«di cui vincolato nei fondi (rimborsi ai volontari)»**: è la parte dei soldi in cassa che spetta ai volontari.

Un rimborso o una liberazione copre prima gli accantonamenti più vecchi.

## La chiusura dell'anno

I fondi non rimborsati **non fermano più** la chiusura dell'anno fiscale: il saldo passa all'anno dopo. Per i dettagli e le altre verifiche vedi [Verifiche di fine anno e chiusura](guida:verifiche-di-fine-anno-e-chiusura).

## Dettagli dei totali

Vedi [Conti, fondi e giroconti](guida:conti-fondi-e-giroconti).
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'fondi-rimborso-annullato-evento-eliminato-porta-a-zero',
        'title' => 'Fondi: rimborso annullato, evento eliminato e «Porta a zero»',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

## Se annulli il pagamento di un rimborso

Se in prima nota annulli l'uscita di un rimborso pagato da un fondo, **il fondo si riapre** con quella somma. Dalla sua scheda la paghi di nuovo o la liberi. L'operazione resta nel registro delle azioni. Nei dettagli dei fondi lo stato è «liquidato, ma il pagamento del rimborso è stato annullato in prima nota».

I fondi già chiusi con un rimborso annullato prima di questa regola si riaprono da soli, una volta, dopo l'aggiornamento.

## Se elimini un evento

- Gli accantonamenti degli incassi annullati smettono di contare.
- Quello che resta da rimborsare si **libera** con la nota «Liberato: evento eliminato (nome)» e il fondo si chiude se va a zero. La liberazione va nell'anno degli accantonamenti; se quell'anno è chiuso va nel primo anno aperto, come «Rettifica di anni precedenti (anno …)».
- Liberazioni e rimborsi già fatti restano: il fondo non va sotto zero per l'eliminazione.
- Se oggi sei in un anno chiuso la liberazione non si fa: il fondo resta aperto e lo sistemi dalla sua scheda.

## Fondi sotto zero e «Porta a zero»

Un fondo va sotto zero quando si è rimborsato o liberato più di quanto resta accantonato, di solito perché dopo il rimborso è stato annullato un incasso. Nella pagina **Conti** compare la sezione **«Fondi sotto zero»**.

Nel rendiconto la parte in più conta già come uscita dell'anno della quota venuta meno, cioè dell'anno in cui il referente ha lavorato («Rimborsi pagati oltre l'accantonato»). Con **«Porta a zero»** la differenza diventa un accantonamento di quelle stesse date e il fondo torna a zero: l'anno della spesa non cambia. Se quell'anno è chiuso, va nel primo anno aperto come rettifica di anni precedenti. Il pulsante chiede conferma e non si usa mai da solo.

Serve il permesso **«Vedere fondi, casse e conti»**.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'rendiconto-per-competenza-e-per-cassa',
        'title' => 'Rendiconto per competenza e per cassa',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}. Con {piano_contabile} i fondi sono già per competenza e i rimborsi spese contano al pagamento.

Il rendiconto ha due viste. Le scegli in **Contabilità → Report**, con i pulsanti **«Per competenza»** e **«Per cassa»**.

- **Per competenza** (di partenza): è la gestione dell'associazione. Parte dalla cassa, aggiunge gli accantonamenti per i rimborsi dell'anno, toglie le somme liberate e non conta i rimborsi già accantonati.
- **Per cassa**: solo entrate e uscite di cassa dell'anno, i rimborsi contano quando si pagano. È il fac simile per il commercialista (Mod. D).

## Il raccordo

Sotto la vista per competenza, **«Raccordo tra cassa e competenza»** parte da **«Risultato per cassa»** e mostra le righe che portano a **«Risultato per competenza»**: accantonamenti dell'anno, somme liberate, rimborsi pagati e già accantonati, rimborsi pagati oltre l'accantonato, rimborsi spese di competenza dell'anno non ancora pagati o pagati nell'anno ma di anni prima, altre rettifiche. Le righe a zero non compaiono.

## Rimborsi spese per competenza

Un rimborso spese approvato è un'uscita dell'**anno della spesa**, sotto la sua voce, anche se lo paghi dopo. Il pagamento non si conta due volte. Se l'anno della spesa è chiuso, va nel primo anno aperto come **«Rettifiche di anni precedenti (anno …)»**. I rimborsi già pagati in anni chiusi restano come erano.

## Il Mod. D

Il Mod. D è sempre per cassa. È un fac simile: fallo controllare e presentare al commercialista.

## Gestione per cassa pura

In **Contabilità → Opzioni contabili** puoi accendere **«Gestione per cassa pura»** (spenta di partenza). Allora c'è solo la vista per cassa: entrate e uscite contano quando i soldi entrano ed escono, senza accantonamenti e senza raccordo. I fondi continuano a dire quanto si deve ai volontari.

## Anni già chiusi

Gli anni già chiusi non si toccano: la competenza vale dagli anni aperti.

La parte fiscale è dell'associazione: per i dubbi chiedi al tuo consulente. Per i fondi vedi [Fondi per anno fiscale](guida:fondi-per-anno-fiscale).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'posso-chiudere-l-anno-con-fondi-non-rimborsati',
        'title' => 'Posso chiudere l\'anno fiscale se ci sono fondi non rimborsati?',
        'body' => <<<'MD'
Sì: i fondi non rimborsati non fermano più la chiusura. Il saldo passa da solo all'anno dopo come «saldo dall'anno prima» e resta lo stesso fondo. Restano le altre verifiche di fine anno, per esempio quella sui rimborsi senza spese documentate nel {piano_fiscale}. Vedi [Fondi per anno fiscale](guida:fondi-per-anno-fiscale).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'perche-un-iscritto-risulta-senza-turno',
        'title' => 'Perché un iscritto al corso risulta «senza turno»?',
        'body' => <<<'MD'
Nel corso a turni fisso, chi si è iscritto senza scegliere il turno resta «senza turno, da assegnare» finché la segreteria non glielo dà, dalla scheda del corso con **«Cambia turno»**. Nel registro delle presenze gli iscritti senza turno sono in fondo all'elenco. Vedi [Corsi a turni](guida:corsi-a-turni).
MD,
    ],
];
