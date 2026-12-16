<?php

// Guide: corsi ed eventi.
return [
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'creare-un-corso',
        'title' => 'Creare un corso',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Un corso ha lezioni che si ripetono ogni settimana. Gli iscritti pagano **ogni mese** (rinnovo mensile) oppure una volta sola (pagamento unico).

## Cosa fare

1. Vai in **Corsi ed eventi** e crea una nuova attività di tipo **corso**.
2. Indica nome, luogo e referente.
3. Costruisci il programma: ogni riga ha **giorno e orario**. Con la spunta *ricorrente* la lezione si ripete ogni settimana (puoi anche scegliere *tutti i giorni* o *lun-ven*). Puoi aggiungere più righe, per esempio lunedì alle 20 e giovedì alle 19.
4. Imposta le **date di inizio e fine**: con la data di fine le mensilità non sono più dovute dopo quel mese. Le date devono cadere nello stesso **anno delle attività**.
5. Scegli **come si paga** e il contributo.
6. Salva.

## Riproporre un'attività

Per una nuova edizione di un corso o di un evento già fatto, nell'**elenco delle attività** premi **«Riproponi»**. La nuova edizione ha gli stessi dati (contributi, referente, regole, note, luogo e staff) ma parte vuota: iscrizioni, prenotazioni e incassi non si copiano.

## Sport e disciplina

Ogni attività ha uno **sport** e una **disciplina**, entrambi **facoltativi**. Valgono per **tutti i tipi di attività**: corsi, eventi e ricorrenti.

1. Compila la riga **«Sport e disciplina»** nel modulo **«Nuova attività»** (da **Corsi ed eventi**) oppure, per un'attività esistente, nella scheda **«Dati dell'attività»**.
2. Nel menu **«Sport»** scegli dall'**elenco di sport basato sull'elenco CONI** (o lascia «— nessuno —»).
3. In **«Disciplina secondo l'ente»** scrivi a mano la disciplina dell'ente (per esempio «Ginnastica dolce»), fino a 120 caratteri.
4. Salva.

### L'elenco degli sport

L'elenco lo gestisce l'**amministratore** (non la segreteria), dal riquadro **«Sport disponibili»** in fondo all'elenco delle attività, in **Corsi ed eventi**. Puoi:

- **aggiungere** uno sport;
- **importare** un elenco, uno per riga o separati da «;»;
- **togliere** uno sport dal menu: le attività che già lo usano lo tengono;
- **ripristinare** l'elenco di base.

Un'attività accetta anche uno sport che non è nell'elenco.

Con Pro, sport e disciplina compaiono nel file per i portali degli enti: nelle colonne **Sport** e **Disciplina** trovi quelli dei corsi a cui la persona è iscritta e degli eventi a cui è prenotata, separati da «;» (vedi [Gestire le affiliazioni agli enti](guida:affiliazioni-agli-enti)).

## Come funzionano i pagamenti

- **Rinnovo mensile**: il corso si rinnova da solo ogni mese finché non disdici il rinnovo dell'iscritto. La mensilità è dovuta dalla prima lezione del mese; prima risulta «in arrivo», poi «da pagare». Senza giorno indicato è dovuta dal 1°.
- **Pagamento unico**: il contributo è il totale (per esempio «10 incontri a 120 €»), dovuto all'iscrizione e versabile anche a rate. Se elimini l'iscrizione prima di qualunque pagamento, non è dovuto nulla.
- **A lezioni effettive**: il contributo è il prezzo di una lezione e ogni mese costa le lezioni del calendario. Vedi [Corsi a lezioni effettive](guida:corsi-a-lezioni-effettive).
- **Pagamento trimestrale**: il contributo si paga ogni trimestre. I **promemoria mensili** saltano questi corsi.

Chi si iscrive a mese iniziato a un corso con rinnovo mensile può pagare in proporzione alle lezioni che restano, e un corso può offrire giorni di prova gratuiti: vedi [Prova gratuita e primo mese dei corsi](guida:prova-gratuita-e-primo-mese-dei-corsi).

## Varianti del contributo

Puoi descrivere liberamente delle **varianti del contributo** di un **corso** (non degli eventi), per esempio «Secondo corso -25%», «Famiglia» o «Solo il sabato», e assegnarle a mano agli iscritti. Sono facoltative. **Gli sconti non sono automatici**: la variante è un prezzo alternativo che scegli tu.

### Creare le varianti

1. Apri il corso da **Corsi ed eventi** e vai nella scheda **«Dati dell'attività»**.
2. Nella riga **«Varianti del contributo»** compila **Variante** (un nome libero, fino a 60 caratteri) e **Prezzo** in euro.
3. Parti con tre righe; a ogni salvataggio se ne aggiunge una vuota. Puoi averne **al massimo 8**. Le righe senza nome vengono ignorate.
4. Salva.

Il prezzo vale per **ogni periodo di pagamento** del corso: il mese, il trimestre o l'importo unico, a seconda del tipo di pagamento.

### Assegnare una variante a un iscritto

1. Nel modulo **«Iscrivi un socio o un ospite»**, se il corso ha varianti compare **«Contributo»**: un menu con **«Quota base»** e le varianti.
2. Scegli la voce giusta e, se vuoi, scrivi una **nota** (fino a 190 caratteri, per esempio «sorella iscritta a Danza»).
3. Iscrivi la persona.

Dopo, nell'elenco degli iscritti, accanto a ogni persona trovi lo stesso menu con la nota e il pulsante **Salva**: puoi **cambiare la variante quando vuoi**. Nell'elenco leggi «· Nome variante» e la nota tra parentesi. Il cambio resta nel registro azioni.

### Cosa succede al contributo

- Il contributo dell'iscritto segue la variante in **«Pagamenti da incassare»**, nell'incasso già compilato e nei pagamenti online del socio.
- Chi si iscrive da solo dall'area soci paga sempre la **quota base**. L'iscritto non vede il nome della variante, vede solo l'importo che deve; il nome lo vede la segreteria.
- L'incasso resta una normale contributo del corso per il mese di competenza, senza il nome della variante.

> **Se cambi variante**, il dovuto si **ricalcola per tutta l'iscrizione** con il prezzo della nuova variante, anche per i mesi già passati. I versamenti già registrati restano come sono e il saldo è «dovuto meno versato»: con un prezzo più basso può comparire un credito, con uno più alto una differenza da incassare. Nei corsi a rinnovo mensile o trimestrale ogni periodo successivo usa il nuovo prezzo.

## Quando un iscritto smette di venire

Chi smette di venire ha già frequentato il periodo pagato: **non si restituisce nulla**. Nella scheda del corso, accanto all'iscrizione attiva, c'è il pulsante **«Non rinnova»**:

- l'iscritto **resta nel corso** fino alla fine del periodo già pagato (o del mese in corso);
- poi **non deve più nulla**, nemmeno i rinnovi successivi;
- **non viene tolto** dal corso.

**«Disdici il rinnovo»**, con la scelta del mese, resta per i casi particolari.

## Quando è l'associazione a non poter più tenere il corso

In questo caso (per esempio se l'insegnante non può più tenere il corso) si restituisce ciò che non è stato ancora fatto. Eliminando il corso:

- di un mese pagato per intero ma fatto a metà si restituisce la parte delle **lezioni non ancora tenute**. Esempio: mese da 60 €, 4 lezioni, 2 già tenute: si restituiscono **30 €**;
- i mesi **già svolti per intero** restano incassati;
- i mesi **senza lezioni svolte** si rendono per intero;
- con **«annulla gli incassi»** un mese fatto a metà si comporta come con la **restituzione**: gli importi a favore delle lezioni non tenute si restituiscono comunque.

## Annullare o spostare una lezione

Le **singole lezioni** di un corso si possono **annullare** o **spostare**, per esempio per una festività o per il maltempo.

1. Vai in **Corsi ed eventi** e apri il corso.
2. Apri la scheda **«Date delle lezioni»**: compaiono le lezioni dei **prossimi 60 giorni**, ciascuna con data e ora. Se non ce ne sono, leggi «Nessuna lezione nei prossimi 60 giorni».
3. Se vuoi, scrivi il **Motivo** (per esempio festività o maltempo).
4. Lascia la spunta **«avvisa gli iscritti»**, attiva di partenza, se vuoi che ricevano un avviso.
5. Scegli come procedere:
   - **Annulla solo questa lezione**: premi il pulsante;
   - **Annulla questa lezione e le successive**: annulla quella data e tutte le successive dello stesso giorno della settimana, fino alla fine del corso o dell'anno delle attività. Le lezioni passate non si toccano;
   - **Sposta**: indica la nuova data in **«Sposta a»** (l'ora di inizio e di fine sono facoltative) e premi **Sposta**.

Con la spunta gli iscritti ricevono un avviso come «La lezione di … del … è annullata» o «è spostata al …». L'avviso parte solo se chi opera può mandare avvisi per quel corso: se non parte, l'annullamento o lo spostamento resta comunque e il messaggio te lo dice.

Sotto trovi **«Lezioni cambiate»**, con quelle annullate o spostate, il motivo e il pulsante **Ripristina**, che rimette la lezione com'era. **Le quote non cambiano**. L'annullamento di lezioni **non registra rimborsi**: se serve, si restituisce a mano. Fa eccezione un corso **a lezioni effettive** con il mese già pagato: chi aveva pagato ha un importo a favore (vedi [Lezione annullata già pagata](guida:lezione-annullata-gia-pagata)). Calendario, presenze e promemoria seguono le date nuove.

## Gli iscritti

Nella scheda del corso gli iscritti stanno sotto il modulo di iscrizione. Accanto a chi deve versare c'è **Paga**, che apre l'incasso già compilato. Nel modulo di iscrizione e nell'elenco trovi anche:

- **«Salva e prossimo inserimento»**: iscrive la persona e resta sulla pagina, pronta per la successiva.
- **«Iscrivi e vai alla cassa»**: iscrive la persona e, se c'è qualcosa da pagare, apre l'incasso già compilato.
- **Togli dall'elenco**: toglie chi non è più iscritto, solo se non ha incassi registrati.

## Chi deve ancora pagare

Nel riepilogo del corso, sotto **«Ancora da incassare»**, si apre l'elenco a scomparsa **«Dettagli: da chi (N)»**. Per ogni persona con un saldo a debito vedi il nome (con il collegamento alla scheda), i **mesi non saldati** e l'importo. Chi non deve niente non compare, e la somma dell'elenco coincide con quella del riepilogo.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'creare-un-evento',
        'title' => 'Creare un evento',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Un evento ha una o più date e, se vuoi, posti limitati e un contributo.

## Cosa fare

1. Vai in **Corsi ed eventi** e crea una nuova attività di tipo **evento**.
2. Indica nome, luogo e referente.
3. Costruisci il **programma**:
   - **Data unica**: giorno, ora di inizio e di fine (per esempio *20 settembre dalle 15 alle 20*).
   - **Giorni ricorrenti**: giorni della settimana, orario e fino a quando (per esempio *tutti i martedì e venerdì dalle 19 alle 20 fino al 31 luglio*).
4. Se serve, imposta i **posti** e il **contributo**.
5. Salva.

## Regole utili

- Tutte le date di un evento devono cadere nello stesso **anno delle attività**: altrimenti l'evento non viene salvato.
- Se un incasso di un corso o di un evento cade in un anno fiscale chiuso, non si possono eliminare l'evento o l'iscrizione né cedere il posto: va prima riaperto l'ultimo anno chiuso.
- Le date già presenti non si duplicano.
- Per più date, usa l'evento ricorrente. In un evento ricorrente puoi aggiungere o togliere date con **«Aggiungi o elimina date»**.

## Chi deve ancora pagare

Nel riepilogo dell'evento, sotto **«Ancora da incassare»**, si apre l'elenco a scomparsa **«Dettagli: da chi (N)»**. Per ogni persona con un saldo a debito vedi il nome (con il collegamento alla scheda), le **date prenotate non saldate** e l'importo. Chi non deve niente non compare, e la somma dell'elenco coincide con quella del riepilogo.

## Il calendario dell'evento

Nella pagina dell'evento trovi il **Calendario dell'evento**. Lo vedi per **Mese** o per **Giorno**, e un selettore ti porta alla data che vuoi. Sotto ci sono le righe con le date.

## Chi lo gestisce

Nella scheda c'è **Gestori dell'evento**: i soci o volontari indicati possono, dall'area soci, vedere i prenotati e registrare gli ingressi solo per quell'evento (vedi [Registrare gli ingressi a un evento](guida:registrare-gli-ingressi)).

## Eliminare un evento

Solo gli amministratori possono eliminare un evento, dal pulsante **Elimina l'evento** nella scheda. Se ci sono incassi la procedura chiede cosa fare delle somme (restituirle o annullarle) e una doppia conferma; se non ci sono, basta una conferma semplice.

Eliminando un **evento** o un **corso**, il rimborso o l'annullamento riguardano **solo ciò che non è ancora stato fatto**. Gli incassi di **date già svolte**, o di **mesi con almeno una lezione già svolta**, restano in prima nota: non vengono restituiti né annullati. Per esempio, per un corso tenuto a ottobre e annullato a novembre, ottobre resta e novembre si restituisce. La pagina di eliminazione ti mostra **quanti incassi restano**.

Vale lo stesso se elimini una **singola iscrizione** (a una data di un evento o a un corso). Per la parte già fatta la pagina e il messaggio finale ti dicono **quanto manca** (da incassare) oppure **quanto avanza** (da restituire a mano).

## Annullare una data di un evento ricorrente

Negli eventi ricorrenti, accanto a **«Annulla solo questa data»** c'è **«Annulla questa data e le successive»**. Le **date passate non si toccano**. L'annullamento di una data **non registra rimborsi**: le somme si restituiscono a mano.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'lista-d-attesa-e-tolleranza-sul-pagamento',
        'title' => 'Posti limitati, lista d\'attesa e tolleranza sul pagamento',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

## Lista d'attesa

Quando i posti sono finiti, l'evento mostra **«Posti esauriti · lista d'attesa»**. Dall'elenco eventi il socio può mettere in lista sé stesso o un suo ospite, vedere la posizione e uscire dalla lista.

- Se qualcuno annulla, o se aumenti i posti, entra automaticamente il primo della lista e riceve una email. **Non vale per gli eventi su richiesta**: lì non c'è lista d'attesa e prenota la segreteria.
- Se l'attività ha dei **listini**, chi si mette in lista **sceglie il listino**: quando il posto si libera, il plugin prenota con quello. Una persona in lista **senza un listino valido** (per esempio perché si è messa in lista prima) **non entra da sola**: nella scheda dell'evento compare «manca la tariffa scelta: non entra da solo, prenotalo a mano scegliendo il listino».
- Chi nel frattempo ha la tessera scaduta, è sospeso o non ha accettato il regolamento viene saltato.
- La coda è visibile e modificabile nella scheda dell'evento.

## Tolleranza sul pagamento

Per gli eventi con posti limitati e un contributo puoi indicare, alla creazione, quante **ore** ha chi prenota per pagare con bonifico o contanti (da 0, nessun limite, a 720).

1. Nella scheda dell'evento, imposta le ore di tolleranza.
2. Salva.

Scaduto il termine senza alcun pagamento, il posto si libera, la persona riceve una email e subentra il primo della lista d'attesa. Il controllo avviene ogni ora e a ogni nuova prenotazione.

> Non si libera mai il posto di chi ha già versato (anche in parte), di chi sta pagando online, di chi ha già l'ingresso registrato o di una data passata.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'calendario-e-google-calendar',
        'title' => 'Calendario del sito e Google Calendar',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

## Il calendario per i soci

Lo shortcode `[associazionesemplice_calendario]` (o il blocco o widget «Calendario») mostra il mese con lezioni ed eventi e mette in evidenza le attività del socio. È anche una sezione dell'area soci.

## Il calendario interno

In **Strumenti → Calendari** trovi il calendario di tutte le attività. Quello della singola attività è nella sua scheda. Il calendario è raggiungibile anche dalla Bacheca.

Un evento su più giorni compare in **ognuno dei suoi giorni**, con l'indicazione **«(giorno 2 di 3)»**.

## Pubblicarlo su Google Calendar

1. In **Strumenti → Calendari** attiva la pubblicazione: viene creato un **indirizzo segreto**, in sola lettura, che contiene solo nomi, giorni, orari e luoghi.
2. In Google Calendar apri **Altri calendari › Da URL** e incolla l'indirizzo.
3. Lo stesso indirizzo funziona con Apple Calendar e Outlook.

L'indirizzo è spento di partenza e si può rigenerare quando vuoi: rigenerandolo, quello vecchio smette di funzionare.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'pagina-pubblica-degli-eventi-sul-sito',
        'title' => 'La pagina pubblica degli eventi sul sito',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Ogni evento e ogni corso può avere una **pagina pubblica** sul tuo sito, con locandina, descrizione e il modo di prenotare o iscriversi.

## Come nasce la pagina

La pagina nasce da sola dall'attività e la trovi tra gli **«Eventi sul sito»**. Resta in bozza finché non la pubblichi: nessuno la vede prima.

- Nella pagina scrivi la **descrizione**, carichi la **locandina** e scegli la **categoria**.
- **Data, luogo, contributo e posti** non si scrivono lì: arrivano dall'attività e restano sempre aggiornati.
- La **segreteria** e il **tesoriere** possono modificare le pagine e caricare le locandine.

## Cosa vede chi visita la pagina

La pagina mostra la locandina accanto ai dati, **dove si svolge** (con il collegamento alla mappa), i **contatti** con WhatsApp ed email, il pulsante **«Salva nel tuo calendario»**, i pulsanti per **condividere**, l'evento **precedente e successivo** e il collegamento **«Tutti gli eventi»**. Gli eventi che si ripetono ogni settimana compaiono nell'elenco con **una sola scheda** («Tutti i giovedì»), finché sono futuri.

## Eventi già svolti

Gli eventi passati **non spariscono**: restano visibili nell'elenco, una scheda per ogni data (qui niente «Tutti i giovedì»), con il pulsante **«Dettagli»** al posto di «Dettagli e prenotazione». Gli eventi annullati non compaiono nell'elenco.

Nella loro pagina si legge **«Si è svolto…»** con la data (oppure «Si è svolto in N date, l'ultima…»), il luogo dell'ultima data e la sezione **«Date passate»**. Non si può più prenotare e non c'è «Salva nel tuo calendario». Un evento **in corso** (per esempio una gara iniziata ieri e non ancora finita) non è considerato passato.

## Date su più giorni

Una data può avere anche una **data di fine**, nel campo **«fino al»**: serve per una gara di più giorni o per una serata che finisce dopo mezzanotte (per esempio dalle **21:30** all'**01:00** del giorno dopo). Lo trovi nella sezione **«Quando»** del modulo di creazione, su ogni **data unica**, e anche quando modifichi una data. Se lo lasci vuoto, la data finisce lo stesso giorno.

Nelle **date ricorrenti** questo campo non c'è: lì **«fino al»** indica fino a quando la data si ripete, non quando finisce.

- Una data dura **al massimo 31 giorni**. Oltre **7 giorni** il pannello ti avvisa («Questa data dura N giorni: è giusto?») e chiede di spuntare **«Confermo la durata (oltre 7 giorni)»** prima di salvare.
- Chi si prenota a una data su più giorni paga **una quota sola**, non una per giorno.
- **Solo le date su più giorni** si prenotano online **fino al giorno prima**: dal giorno di inizio, e mentre sono in corso, prenota solo la segreteria. Chi prova a prenotare online legge «Le prenotazioni online si chiudono il giorno prima: per questa data rivolgiti alla segreteria.»
- Le date **di un giorno solo** non cambiano: si prenotano online come sempre, **anche il giorno stesso**, finché non sono passate.
- L'elenco scrive la data come «Dal 12 al 14 giugno», con il distintivo **«In corso»** finché dura, e la mostra in ogni mese che attraversa.

## Cosa succede se l'evento cambia

- La pagina **non si elimina** finché l'evento esiste: se non la vuoi più vedere, rimettila in bozza.
- Se **elimini l'evento**, la pagina va nel **cestino**.
- Se l'evento viene **annullato**, scegli nella pagina se nasconderla o lasciarla con l'avviso «annullato».

## L'elenco e il calendario

Inserisci le viste con uno **shortcode**, con il blocco **«Associazione Semplice»** o con il widget **Elementor**.

| Shortcode | Cosa mostra |
|---|---|
| `[associazionesemplice_eventi]` | schede degli eventi divise per mese: di norma il mese corrente e il prossimo, con le frecce **«← mese»** e **«mese →»** per andare avanti e indietro, anche nel passato (senza frecce con `filtri="no"`) |
| `[associazionesemplice_calendario_eventi]` | calendario mensile |
| `[associazionesemplice_prossimi_eventi]` | i prossimi eventi |

Opzioni comuni: `categoria`, `limite`, `mesi` (nell'elenco a schede, quanti mesi si vedono insieme: da 1 a 6, di partenza 2), `modo="elenco"` o `modo="mese"`, `filtri="si"` o `filtri="no"`, e per i testi `titolo` (l'intestazione sopra la vista), `vuoto` (il messaggio quando non ci sono eventi) e `pulsante` (il testo del pulsante nelle schede). Esempio: `[associazionesemplice_eventi titolo="I nostri prossimi eventi"]`.

I **corsi** compaiono nel calendario con le loro **lezioni**, ciascuna con il collegamento alla pagina del corso.

## Comporre la pagina dell'evento a modo tuo

La pagina ha un'impaginazione automatica. Per comporla come vuoi, inserisci nel contenuto dell'evento i **pezzi** che ti servono: `[associazionesemplice_evento_locandina]`, `[associazionesemplice_evento_dati]`, `[associazionesemplice_evento_prenotazione]`, `[associazionesemplice_evento_dove]`, `[associazionesemplice_evento_navigazione]` e `[associazionesemplice_evento_condividi]` (o i blocchi e i widget equivalenti). Appena ce n'è uno, la pagina mostra **solo il tuo layout**. Con altri costruttori di pagine (Divi, Bricks e simili) usa lo shortcode nel loro blocco «Shortcode».

## WhatsApp della segreteria

Il pulsante **«Scrivici su WhatsApp»** usa il telefono della segreteria indicato nei **Dati dell'ente** e compare sul sito, anche nelle pagine degli eventi, solo se accendi la casella **«Pulsante WhatsApp»** in **Impostazioni → Soci e quote**. Accendila solo se quel numero è un cellulare con WhatsApp. Se per un evento hai scelto un numero diverso, vale quello.

## Se arrivi da The Events Calendar

Con **Importa da The Events Calendar** si compilano anche le pagine pubbliche: descrizione, immagine, categoria, organizzatore, luogo e sito dell'evento. Le pagine restano in bozza; la casella **«Pubblica subito le pagine degli eventi futuri»** (spenta di partenza) pubblica solo quelle con una data futura. Gli eventi che si ripetono diventano **un solo evento ricorrente**. Si importa anche la **data di fine**, quindi gli eventi su più giorni restano su più giorni. Se l'evento dura più di 31 giorni, le date restano scritte nelle note. Rilanciando l'importazione non nascono doppioni e una pagina già scritta non viene toccata.

## Pubblicare le pagine in bozza

Le pagine rimaste in bozza le trovi nell'elenco **Attività**, nella scheda **«Pagine in bozza: non si vedono ancora sul sito»**. Spunta quelle da pubblicare (o **«Seleziona tutte»**), premi **«Pubblica le pagine selezionate»** e conferma: compaiono subito sul sito.

Le pagine le pubblica chi ha il permesso per quell'area: **Eventi** per le pagine degli eventi, **Corsi** per quelle dei corsi. Amministratori e segreteria le pubblicano tutte.

Se usi una cache delle pagine, **svuotala** dopo aver pubblicato o modificato un evento. Per prenotare e iscriversi dalla pagina leggi [Prenotarsi a un evento o a un corso dal sito](guida:prenotarsi-a-un-evento-o-a-un-corso-dal-sito).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'prenotarsi-a-un-evento-o-a-un-corso-dal-sito',
        'title' => 'Prenotarsi a un evento o a un corso dal sito',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Dalla pagina pubblica di un evento o di un corso prenotano sia i **soci** sia chi **non è socio**.

## Il socio

Il socio **prenota con un clic**, entrando con il suo accesso: il modulo e le regole sono quelli dell'area soci.

**Il pagamento non si fa nella pagina.** Il contributo risulta «da versare»: il socio lo paga dall'area soci, in **Pagamenti**, se i pagamenti online sono attivi, oppure con bonifico o contanti come sempre.

## Chi non è socio

Chi non è socio compila un **modulo breve** e riceve una email con un collegamento da aprire **entro 24 ore** per confermare l'indirizzo. Il collegamento **mostra la richiesta** con il pulsante **«Conferma»**: **aprirlo non basta**, la richiesta è confermata solo premendo il pulsante (così un'anteprima della posta non conferma da sola). Prenota sempre un adulto, che risponde dei minori indicati come accompagnati.
**Dopo la conferma** legge che la segreteria esaminerà la richiesta e gli scriverà appena è approvata (per i corsi, spiegando anche come pagare). Lo stesso gli arriva per email, con oggetto **«Richiesta ricevuta: …»**.

Se non conferma entro 24 ore, la richiesta si cancella da sola.

Per gli eventi **a pagamento** il non socio **versa in anticipo con bonifico istantaneo** e manda la **ricevuta alla segreteria** entro il termine impostato in **Impostazioni → Limiti e soglie** (24 ore se non lo cambi). Se la ricevuta non arriva, il posto si annulla. Non è un pagamento online: l'incasso lo registra la segreteria.

**Se il codice fiscale è già registrato**, chi chiede non vede né il nome né lo stato di quella persona: la richiesta passa alla segreteria. Se i dati sono diversi, la segreteria riceve l'email **«Richiesta di partecipazione da verificare: …»**: approva se è la stessa persona (si usa la scheda che c'è già), altrimenti rifiuta.

## I tetti alle richieste

Per non riempire il sito di richieste inutili ci sono tre limiti, che cambi in **Impostazioni → Limiti e soglie**, gruppo **«Accessi e sicurezza»**:

- **«Richieste di evento o corso in attesa, al massimo»**: di partenza **100** (da 10 a 5000);
- **«Posti chiedibili con lo stesso indirizzo email, in 24 ore»**: di partenza **20** (da 10 a 200);
- **«Posti chiedibili dalla stessa connessione, in 24 ore»**: di partenza **40** (da 10 a 500).

**Quando il limite è raggiunto**, chi scrive legge che per ora non si ricevono altre richieste e che può riprovare più tardi o scrivere alla segreteria. Tu trovi in **Bacheca** l'avviso **«Le richieste di evento e di corso sono al limite»**, con il numero di richieste in attesa e di quelle scartate. Per far posto **approva o rifiuta** le richieste in attesa dalla scheda delle attività, oppure **alza il limite** da **Limiti e soglie**.

**Se il limite è per email o per connessione**, chi scrive legge che da quell'indirizzo o da quella connessione sono già stati chiesti molti posti nelle ultime 24 ore, con l'invito a scrivere alla segreteria. La richiesta **non viene registrata** e non parte nessuna email. L'avviso in Bacheca conta anche le richieste respinte nell'ultima settimana.

**La segreteria non ha questi limiti** quando prenota.

## Limiti per socio

Oltre ai tetti sopra, ogni socio può fare un numero limitato di operazioni ogni **10 minuti**. I valori di partenza, che cambi in **Impostazioni → Limiti e soglie → Accessi e sicurezza**, sono:

- prenotarsi o mettersi in lista d'attesa: **20**;
- annullare una prenotazione: **20**;
- modificare il proprio profilo: **10**;
- scaricare ricevute e rendiconti: **30**;
- rigenerare il proprio codice QR: **10**.

Se li supera, il socio legge «Hai fatto troppe richieste in poco tempo…» e riprova dopo qualche minuto.

## Le scelte per ogni evento

Nella pagina dell'evento, nel riquadro **«Prenotazione online»**, scegli:

- se **anche chi non è socio** può chiedere un posto dalla pagina;
- se la prenotazione è **automatica** o **su richiesta**. Su richiesta, chi vuole partecipare chiede dalla pagina dell'evento e la segreteria approva in ordine di arrivo. Non c'è lista d'attesa: chi era già in lista resta dov'è ma non entra da solo, lo prenoti tu dalla scheda dell'evento;
- quanti **posti al massimo** si possono chiedere per volta (0 = nessun limite);
- cosa fare se l'evento viene **annullato**: nascondere la pagina oppure lasciarla con l'avviso «annullato».

## Dove approva la segreteria

Le richieste compaiono nella scheda dell'attività, nel riquadro **«Richieste di partecipazione»** (per i corsi **«Richieste di iscrizione»**). Approvando, il non socio viene registrato come **ospite** e iscritto.

## I corsi

Nella pagina del corso trovi **«Come iscriversi»**: il socio con la tessera valida chiede l'iscrizione **in un clic**, chi non è socio compila il modulo e paga in anticipo con bonifico. L'iscrizione **parte dal mese corrente**, quello dell'approvazione. Approva sempre la segreteria.

Il socio può chiedere l'iscrizione anche per più persone insieme: vedi [Iscrivere più persone a un corso](guida:iscrivere-piu-persone-a-un-corso).

## Protezioni

Il modulo si protegge da solo dalle richieste automatiche, senza CAPTCHA di terzi. Chi non è socio non ha un'area personale: per annullare la prenotazione scrive alla segreteria.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'prenotare-un-evento-per-piu-persone',
        'title' => 'Prenotare un evento per più persone',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Il socio può prenotare in un solo modulo per sé, per i suoi ospiti, per i minori di cui è tutore e per altri soci.

## Come prenota il socio

1. Entra nell'**area soci** e apri la pagina dell'evento.
2. Sotto la data apri **«Prenota per più persone»**.
3. Scegli chi prenoti: te, i tuoi ospiti, i minori di cui sei tutore. Puoi aggiungere ospiti nuovi (nome, cognome e cellulare) e altri soci (cognome e numero di tessera).
4. Se l'evento ha più contributi, scegli un contributo per ogni persona.
5. Premi **«Vedi il totale»**: vedi il contributo di ciascuno e il totale. Finché non confermi, nessuno è prenotato. Il riepilogo vale 10 minuti.
6. Premi **«Conferma e prenota»**. Si prenotano tutti o nessuno.

Le regole:

- al massimo **10 persone** per volta, o meno se l'evento lo prevede;
- il contributo di tutti è **a carico di chi prenota**;
- per gli eventi su richiesta la prenotazione per più persone non c'è; per i corsi vedi [Iscrivere più persone a un corso](guida:iscrivere-piu-persone-a-un-corso);
- a posti esauriti la lista d'attesa resta per una persona alla volta.

## Un altro socio ha prenotato per te

Ricevi un'email. Nell'area soci, in **«Prossime prenotazioni»**, puoi scegliere:

- **«Conferma»**: la prenotazione diventa tua, con le regole normali, e chi l'ha fatta non può più annullarla. Il contributo resta a suo carico.
- **«Non partecipo»**: il posto si libera. Lo puoi fare fino all'inizio dell'evento. Per quella data nessun altro socio può prenotare per te.

Se non vuoi che altri soci prenotino per te, togli la spunta **«Altri soci possono prenotare per me»** in **«Il mio profilo»**. La stessa impostazione vale per le iscrizioni ai corsi.

Chi ha prenotato vede in **«Prenotazioni fatte per altri soci»** i prenotati con il numero di tessera e può usare **«Annulla prenotazione»** finché l'altro socio non conferma. Chi paga trova il riepilogo con **nome, cognome e numero di tessera** dell'altro socio nell'area soci e nell'email che riceve dopo la prenotazione; la ricevuta porta invece solo il numero di tessera.

## Per la segreteria

- Nell'elenco dei prenotati, sotto il contributo, compare **«a carico di …»**.
- Il contributo si incassa da chi ha prenotato: in **«Nuovo incasso»** scegli quella persona e trovi tra i suoi contributi anche le voci prenotate per altri, segnate **«· per Nome Cognome»**, senza altra conferma.
- Se un socio si toglie e il contributo era già versato, la segreteria riceve un'email: la restituzione è a chi ha pagato.
- **Cedere il posto a un'altra persona** (scheda dell'evento, **«Cedi il posto a un'altra persona»**): se il posto era stato prenotato e pagato da un altro socio, il cambio fatto dalla segreteria non toglie il pagante. La persona che paga resta la stessa, il residuo da pagare resta a suo carico, nel suo riepilogo compare il nuovo partecipante e la ricevuta già emessa resta sua. Quando invece è il socio a cedere il posto dall'area soci, chi lo riceve risponde del proprio contributo, come prima. In ogni caso la ricevuta e l'attestazione annuale restano a chi ha pagato, e la restituzione va a lui: vedi [Cedere il posto a un evento a un'altra persona](guida:cedere-il-posto-a-un-evento).
- Se chi partecipa vuole pagare il suo contributo, in **«Nuovo incasso»** scegli quella persona: il contributo compare in **«+ Contributo evento…»** con **«(a carico di Nome Cognome)»**, non si compila da solo e si aggiunge solo dopo una conferma. In quel caso paga chi partecipa e la parte incassata non è più dovuta da chi ha prenotato.
- Nella ricevuta di chi paga, un altro socio compare con il numero di tessera.

## Se qualcosa non va

- Se leggi **«Non è stato possibile prenotare una delle persone indicate»**: controlla cognome e numero di tessera. Non è stata prenotata nessuna persona. Il motivo preciso non viene detto, per riservatezza.
- Dopo alcuni tentativi sbagliati devi aspettare qualche minuto.
- Se usi il Pro e non l'hai aggiornato, la sezione **«Altri soci»** non compare e in amministrazione vedi l'avviso **«Aggiorna Associazione Semplice Pro…»**: aggiorna il Pro.

Per la prenotazione di una sola persona leggi [Prenotarsi a un evento o a un corso dal sito](guida:prenotarsi-a-un-evento-o-a-un-corso-dal-sito).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'iscrivere-piu-persone-a-un-corso',
        'title' => 'Iscrivere più persone a un corso',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Il socio può chiedere l'iscrizione a un corso per sé, per i suoi ospiti, per i minori di cui è tutore e per altri soci, in un solo modulo. La segreteria approva sempre.

## Come chiede il socio

1. Entra nell'**area soci** e apri la pagina del corso, nel riquadro **«Come iscriverti»**.
2. Sotto **«Chi iscrivi»** scegli le persone: te, i tuoi ospiti, i minori di cui sei tutore. Accanto a ognuno vedi il contributo del corso, al mese o a lezione.
3. Per aggiungere un ospite nuovo apri **«Iscrivi ospiti nuovi»** e compila nome, cognome, cellulare e, se vuoi, email.
4. Per aggiungere altri soci apri **«Iscrivi altri soci»** e scrivi cognome e numero di tessera di ognuno.
5. Premi **«Chiedi l'iscrizione»**.

Le regole:

- al massimo **10 persone** per volta;
- chi è già iscritto, o ha già una richiesta in attesa, non compare tra le persone da scegliere;
- l'iscrizione parte dal mese corrente, dopo la conferma della segreteria. Se il corso ha il primo mese in proporzione, si paga in proporzione alle lezioni che restano dal giorno della conferma;
- il contributo di ospiti e minori è sempre a carico di chi li gestisce, come negli altri corsi;
- se il cognome e la tessera di un altro socio non corrispondono, non parte nessuna richiesta e il socio legge una frase unica, che non dice quale dato è sbagliato;
- gli ospiti nuovi restano tra i tuoi ospiti anche se la segreteria non accoglie la richiesta.

## Iscrivere un altro socio

Chi iscrive un altro socio paga **solo il primo mese**. Dal mese dopo il contributo è della persona iscritta.

Dopo l'approvazione:

- l'altro socio riceve un'email e trova il corso nella sua area soci, in **«Le mie attività»**, con la scritta che lo ha iscritto un altro socio e fino a quale mese paga chi l'ha iscritto;
- se non vuole partecipare preme **«Ritirati dal corso»**: dal mese prossimo non è più iscritto e non deve più nulla. Chi l'aveva iscritto riceve un'email con il suo numero di tessera;
- chi l'ha iscritto trova il primo mese tra i suoi contributi da pagare e, nell'area soci, nella sezione **«Iscrizioni ai corsi fatte per altri soci»** e nell'email dopo la richiesta, il riepilogo con **nome, cognome e numero di tessera** dell'altro socio. La ricevuta porta invece solo il numero di tessera.

Se non vuoi che altri soci ti iscrivano a un corso, togli la spunta **«Altri soci possono prenotare per me»** in **«Il mio profilo»**: è la stessa impostazione degli eventi.

## Pagare in moneta interna

Con le monete interne (piani Pro) chi paga può usare le proprie monete per le mensilità di cui è il pagante: per ospiti e minori sempre, per un altro socio solo per il primo mese. Vedi [Il nome della moneta e le mensilità pagate in moneta](guida:nome-della-moneta-e-mensilita-in-moneta).

## Per la segreteria

- Le richieste compaiono nella scheda del corso, nel riquadro **«Richieste di iscrizione»**, con **«chiesta da Nome Cognome»**.
- Quando più persone sono state chieste insieme, sopra la prima compare **«Inviate insieme da Nome Cognome (N persone)»** con il pulsante **«Approva tutte»**. Puoi anche usare **«Approva»** e **«Rifiuta»** su ogni persona: una per una.
- Chi chiede per un ospite o per un minore riceve l'email di approvazione; chi iscrive un altro socio riceve l'avviso del primo mese da pagare.
- Il primo mese di un altro socio si incassa da chi l'ha iscritto: in **«Nuovo incasso»** scegli quella persona. La ricevuta riporta l'altro socio come «socio con tessera n. …».
- Dal secondo mese i contributi sono della persona iscritta, come per ogni altro socio.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'prova-gratuita-e-primo-mese-dei-corsi',
        'title' => 'Prova gratuita e primo mese dei corsi',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Questa guida spiega due scelte di ogni corso: i **giorni di prova gratuiti** e cosa paga chi si iscrive a **mese iniziato**.

## La prova gratuita

1. Apri il corso da **Corsi ed eventi** e vai nei dati del corso.
2. In **«Giorni di prova gratuiti»** scrivi quanti giorni di prova offri. **0** vuol dire nessuna prova.
3. Quando una persona fa la prova, nella scheda del corso apri il riquadro **«Prove gratuite»**, scegli la persona (o un ospite), indica il **«Giorno della prova»** e premi **«Registra la prova»**.
4. Per togliere una prova registrata per errore premi **«Togli»**.

La prova è sempre gratuita. Si registra solo per sapere chi è venuto e da quando.

**Chi non è socio non è coperto dall'assicurazione dell'associazione.** Se la persona che fa la prova non è socia (un ospite, un nuovo ospite, un genitore o un sostenitore), nel riquadro compare l'avviso e una casella da spuntare: **«La persona (o chi ne è responsabile, per un minore) ne ha preso visione»**. Prima di registrare la prova dillo alla persona (al genitore o al tutore, se è un minore) e spunta la casella: senza la spunta la prova di un non socio non si registra. Il programma ricorda chi ha registrato la presa visione e quando. Per un socio la casella non serve.

In **Bacheca** il riquadro **«Prove fatte, non ancora iscritti»** elenca chi ha fatto una prova negli ultimi 45 giorni e non si è iscritto, con i contatti per richiamarlo.

## Cosa paga chi si iscrive dopo la prova

- Chi si **iscrive nello stesso mese** paga dal giorno della prova, in proporzione alle lezioni, se il corso paga in proporzione (vedi sotto).
- Chi si iscrive **più tardi** non paga la prova.
- Nei corsi con **rinnovo trimestrale** o **pagamento unico** si paga sempre per intero.

## Il primo mese in proporzione

Nei corsi con **rinnovo mensile** puoi scegliere cosa paga chi si iscrive a mese iniziato. Nei dati del corso, alla voce **«Chi si iscrive a mese iniziato»**:

- **«Paga in proporzione alle lezioni che restano»**: è la scelta di partenza di tutti i corsi mensili, anche quelli che c'erano già. Il primo mese si paga dalla prima lezione vera dell'iscritto, in proporzione alle lezioni che restano. Un corso senza orari delle lezioni calcola la proporzione sui giorni.
- **«Paga il mese intero»**: chi si iscrive a mese iniziato paga tutto il mese.

Alcune regole:

- chi si iscrive **prima della prima lezione del mese** paga il mese intero;
- se nel mese **non restano lezioni**, per quel mese non si paga nulla;
- la scelta vale per chi si iscrive **da adesso**: le iscrizioni già fatte non cambiano mai, anche se poi cambi la scelta del corso.

## Se hai già dei corsi mensili

Dopo l'aggiornamento, nei corsi mensili che esistevano già, chi si iscrive a mese iniziato **paga in proporzione** alle lezioni che restano. Le iscrizioni già fatte non cambiano.

Per tornare al mese intero: apri il corso, vai su **«Chi si iscrive a mese iniziato»** e scegli **«Paga il mese intero»**.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'corsi-a-lezioni-effettive',
        'title' => 'Corsi a lezioni effettive',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Con **«A lezioni effettive»** il mese costa le lezioni che ci sono davvero nel calendario: un mese con cinque lezioni costa più di un mese con quattro.

## Come si imposta

1. Apri il corso da **Corsi ed eventi**.
2. Nei dati del corso, alla voce **«Come si paga»**, scegli **«A lezioni effettive»**.
3. Nel contributo scrivi il **prezzo di una lezione**. Vale anche per gli ospiti e per le varianti del contributo: anche quelli sono prezzi per lezione.
4. Salva. Il corso deve avere gli **orari delle lezioni**: senza orari non si può calcolare il numero di lezioni.

Il mese si paga **in anticipo**, sulle lezioni previste dal calendario.

## Le lezioni del mese

Nella scheda del corso il riquadro **«Lezioni del mese»** mostra, per il mese in corso e per il prossimo, quante lezioni ci sono e quanto costa il mese. Accanto leggi:

- **«previsto, può cambiare»**: il numero segue ancora il calendario;
- **«fissato»**: il numero è bloccato e uguale per tutti gli iscritti.

Le lezioni del mese si **fissano** al primo incasso del mese, quando parte il promemoria o il giorno 1 del mese, a seconda di quale arriva prima. Da quel momento due iscritti non hanno mai un numero di lezioni diverso per lo stesso mese.

## Cosa vede il socio

Per i corsi a lezioni, nel riepilogo **«Le mie attività»** dell'area soci e prima di chiedere l'iscrizione compare **«Questo mese: N lezioni, importo · Il mese prossimo: …»**. Nei mesi da pagare l'etichetta riporta le lezioni, per esempio **«Maggio 2031 (4 lezioni)»**.

## Ricalcola il mese

Se dopo la fissazione cambi il calendario, per esempio aggiungi una lezione, la nuova lezione **non entra** nel mese già fissato. Se nessuno ha ancora pagato, premi **«Ricalcola»** accanto al mese: il plugin rifà le lezioni con il calendario di adesso e il dovuto degli iscritti cambia. Ti chiede conferma prima. Il pulsante sparisce appena qualcuno ha versato per quel mese, in euro o in moneta: si può ricalcolare finché nessuno ha versato.

## Cose da sapere

- Una lezione **spostata dentro il mese** non cambia niente. Una lezione **spostata in un altro mese** resta nel mese di origine: si paga una volta sola.
- Una lezione con le **presenze già segnate** conta sempre.
- Il prezzo per lezione si fissa insieme al mese: se lo cambi, i mesi già fissati non si muovono.
- Se il corso salta i giorni rossi, quelle lezioni non si contano nel mese: vedi [Giorni rossi: festività, patrono e chiusure](guida:giorni-rossi-festivita-patrono-e-chiusure).
- Se una lezione viene annullata dopo che il mese è stato pagato, leggi [Lezione annullata già pagata](guida:lezione-annullata-gia-pagata).

## Passare a lezioni su un corso con incassi

Se un corso ha già degli incassi, per passare a un costo a lezioni (o toglierlo) devi chiudere il corso e crearne uno nuovo con **«Riproponi»**. Il plugin lo dice così: «Ci sono già incassi su questo corso: per passare a un costo a lezioni (o toglierlo) chiudi questo corso e creane uno nuovo con «Riproponi».».
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'giorni-rossi-festivita-patrono-e-chiusure',
        'title' => 'Giorni rossi: festività, patrono e chiusure',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

I **giorni rossi** sono i giorni in cui l'associazione non fa lezione: le festività nazionali, la festa del patrono e le chiusure. Ogni corso sceglie se saltarli.

## Cosa si imposta una volta sola

In **Impostazioni**, nel gruppo **Soci e quote**, trovi la riga **«Giorni senza lezioni»**:

- **«Festa del patrono»**: il giorno e il mese, per esempio 29/06. Di partenza è vuoto.
- **«Chiusure dell'associazione»**: un periodo per riga, con il motivo, per esempio «24/12/2026 - 06/01/2027 Vacanze di Natale».

Le **festività nazionali** le conosce già il plugin, compreso il 4 ottobre dal 2026.

Un cambiamento vale da oggi: le lezioni già passate non cambiano.

## Cosa si sceglie per ogni corso

Nei dati del corso trovi la spunta **«Nessuna lezione nei giorni festivi e di chiusura»**.

- **Spunta accesa**: il corso non fa lezione nei giorni rossi e quelle date spariscono dal calendario, dalle presenze, dalle quote e dalla cassa.
- **Spunta spenta**: il corso fa lezione anche nei giorni rossi, come prima.

Nei corsi nuovi la spunta parte accesa; nei corsi che esistevano già è spenta.

La scelta vale da quel giorno in poi.

## Cosa non cambia

- Le **date uniche** restano.
- Una lezione con le **presenze già segnate** non sparisce mai.
- Nei corsi a lezioni effettive i giorni rossi tolgono la lezione dal conto del mese: vedi [Corsi a lezioni effettive](guida:corsi-a-lezioni-effettive).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'lezione-annullata-gia-pagata',
        'title' => 'Lezione annullata già pagata',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Vale per i corsi **a lezioni effettive**. Se l'associazione annulla una lezione di un mese che gli iscritti hanno già pagato, nasce un **importo a favore** per ciascuno.

## Cosa succede

- La lezione esce dal dovuto del mese.
- Chi aveva **già pagato** ha l'importo a favore, pari a una lezione.
- Chi **non aveva pagato** deve semplicemente una lezione in meno.
- Se è il socio a mancare a una lezione che si tiene, non ha niente a favore.
- La quota dell'istruttore sulla lezione annullata torna all'associazione. Se il fondo è già stato liquidato, la differenza resta scritta sulla lezione. Nell'elenco dei movimenti del fondo la descrizione comincia con **«Annullo dell'accantonamento: …»**.

L'importo a favore **non è un incasso**: non compare in prima nota e non ha ricevuta.

Se tutto il gruppo recupera la lezione in un altro giorno, invece di annullarla spostala: nessuno ha importi a favore.

## Cosa può fare la segreteria

Nella scheda del corso il riquadro **«Lezioni annullate»** elenca le lezioni annullate e, per ciascuna persona, cosa succede:

- **Si scala dal rinnovo**: l'importo a favore si toglie dal rinnovo successivo **dello stesso corso**. Mai da un altro corso.
- **«Segna il recupero»**: se concordi con l'iscritto di recuperare la lezione in un'altra data, indica la data del recupero. La lezione resta dovuta e l'importo a favore non spetta. La data deve essere un giorno in cui il corso ha lezione. **«Togli il recupero»** annulla la scelta. Il recupero si segna una persona alla volta e non si segna più se l'importo è già stato scalato, restituito o chiuso.
- **«Restituisci»**: restituisce l'importo in denaro; serve il permesso **Incassi**. Il pulsante c'è solo se resta un importo a favore. Scegli il **conto** e la **data**, poi conferma: si scrive in prima nota.

Accanto a ogni riga leggi lo stato: l'importo a favore con la data di scadenza, «recupero il …», «restituito» oppure «chiuso: contributo per le attività».

## Fino a quando vale

- **Per i soci**: l'importo a favore vale fino alla **fine del primo mese dell'anno fiscale successivo** a quello della lezione. Il socio riceve un avviso circa un mese prima, uno per ogni lezione.
- **Per chi non è socio** (ospiti compresi): l'importo a favore scade l'**ultimo giorno dell'anno fiscale della lezione**, con un avviso prima della scadenza. Fino ad allora l'importo si restituisce a mano.

Quando il termine passa, in **Bacheca** compare il riquadro **«Importi a favore scaduti da chiudere»** con l'elenco, il numero di persone e il totale. Spunta la casella di conferma e premi **«Chiudi»**: gli importi restano all'associazione come **contributo per le attività**. Non si scrive niente in prima nota, perché i soldi sono già incassati. Il contributo versato non è vincolato al corso: se non viene restituito o scalato entro la scadenza, resta all'associazione come contributo per le attività.

## Mese pagato in moneta

Se il mese era stato pagato con la moneta interna, la moneta **torna subito** a chi l'ha spesa, senza aspettare il rinnovo. Vedi [Nome della moneta e mensilità pagata in moneta](guida:nome-della-moneta-e-mensilita-in-moneta).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'nome-della-moneta-e-mensilita-in-moneta',
        'title' => 'Nome della moneta e mensilità pagata in moneta',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile} e {piano_fiscale}

La moneta interna, che i soci comprano a pacchetti, ha un nome che sceglie l'associazione. Di partenza si chiama **AssoCredito** (al plurale **AssoCrediti**).

## Scegliere il nome

1. Dal menu di Associazione Semplice apri la voce con il nome della moneta (di partenza **AssoCrediti**).
2. Nel riquadro **«Nome della moneta»** scrivi il **Singolare** e il **Plurale**, per esempio «Stella» e «Stelle».
3. Premi **Salva**.

Il nome compare in area soci, email, ricevute ed esportazioni. I saldi non cambiano. Alcune regole:

- vuoto vuol dire AssoCredito e AssoCrediti; se compili solo uno dei due, vale per entrambi;
- massimo 24 caratteri, con almeno una lettera;
- non si usa il simbolo dell'euro;
- se il nome somiglia a una valuta vera, per esempio «euro» o «dollaro», il plugin ti avvisa: meglio un nome che non si confonda con il denaro.

## Pagare la mensilità di un corso in moneta

Se un corso ha un **costo nella moneta**, la mensilità si può pagare **o in euro o in moneta**, sempre per intero. Non esiste il pagamento misto.

- **Il socio** apre in area soci la sezione **Pagamenti**: sotto **«Oppure paga in AssoCrediti»** legge il saldo e trova un pulsante **«Paga N AssoCrediti»** per ogni mese pagabile, anche per i figli minorenni. Se il saldo non basta, al posto del pulsante legge «Servono N AssoCrediti, saldo M».
- **Il genitore** può pagare con la propria moneta la mensilità del figlio **minorenne** di cui risulta genitore o tutore in anagrafica.
- **La segreteria**, con il permesso Incassi, dalla scheda del corso, con il pulsante **«Paga [mese] con N AssoCrediti (saldo M)»**, per esempio «Paga Maggio 2031 con 40 AssoCrediti (saldo 100 AssoCrediti)». Nei testi al posto di «AssoCrediti» c'è il nome scelto dall'associazione.

Cosa tenere presente:

- un mese **già pagato in parte in euro** si completa in euro, non in moneta;
- se per quel mese c'è un **pagamento online appena aperto**, il pagamento in moneta aspetta: finisci il pagamento online oppure riprova dopo pochi minuti;
- il mese pagato in moneta è chiuso e non compaiono promemoria;
- la spesa **non è un incasso**: non scrive in prima nota e non ha ricevuta;
- se una **lezione è annullata**, tornano gli AssoCrediti di quella lezione; se l'**iscrizione è cancellata**, tornano quelli dei mesi non ancora cominciati e i mesi con lezioni già tenute restano pagati; se il **corso è eliminato**, scegli come per gli euro. La moneta torna a chi l'ha spesa, anche al genitore.

> Se un pagamento online arriva comunque per un mese già pagato in moneta, la segreteria lo trova da controllare e chi ha pagato riceve un'email.
## Le regole dei corsi in AssoCrediti

L'associazione sceglie come usare gli AssoCrediti nei corsi (con il nome che ha dato alla moneta). Ci sono tre regole, tutte accese di partenza:

- **pagare il mese in AssoCrediti**;
- **restituire in AssoCrediti** per lezioni annullate e cancellazioni;
- **pagamento del genitore** per il figlio minorenne.

Le tre spunte stanno nella pagina della moneta (quella con il nome della moneta, di partenza AssoCrediti), nella scheda **«Regole dei corsi in AssoCrediti»** (con il nome scelto dall'associazione). Sotto trovi **«Regolamento AssoCrediti (bozza)»**: una casella di testo di sola lettura che puoi copiare, adattare e far approvare. Il programma non la pubblica da solo.

Con la **restituzione in AssoCrediti spenta**:

- se una **lezione è annullata**, l'importo resta a favore in euro, nella scheda del corso;
- se l'**iscrizione è cancellata**, compare **«Da restituire in euro»** e la segreteria registra l'uscita;
- la quota in moneta dell'istruttore si toglie subito.

## La quota dell'istruttore in AssoCrediti

Per i mesi pagati in AssoCrediti, la quota dell'istruttore si accantona in AssoCrediti. Il fondo dell'istruttore mostra così due saldi, nella forma «X € · N AssoCrediti». Nei movimenti del fondo c'è anche la colonna della moneta. Gli AssoCrediti si convertono in euro con **«Converti AssoCrediti in euro»** (la cifra la scrive la segreteria) oppure si accreditano al volontario con **«Accredita al volontario»**, solo se è socio. Un fondo con moneta dentro non si può chiudere finché non l'hai convertita o accreditata. Se una lezione annullata cade in un mese pagato in anticipo in AssoCrediti, la moneta torna correttamente a chi l'ha spesa.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'listini-e-pacchetti-per-eventi-e-corsi',
        'title' => 'Listini e pacchetti di ingressi per eventi e corsi a date',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Con i **listini** la stessa attività può avere prezzi diversi, per esempio *Individuale*, *Di gruppo* o *Pacchetto 4 ingressi*. Chi prenota sceglie il listino che gli interessa.

## Creare i listini

1. Apri la **scheda dell'attività** (evento o corso a date) da **Attività**.
2. Nella riga **Listini** indica **nome**, **prezzo** e numero di **ingressi** di ogni listino. Per aggiungerne un altro premi **«+ Aggiungi un prezzo»**.
3. Salva.

Un listino con un solo ingresso è una prenotazione normale; un listino con più ingressi è un **pacchetto**.

## Prenotare con un listino

- **Dall'amministrazione**: in **Cassa → Prenota** (o dalla scheda dell'evento) scegli la persona e il listino.
- **Dall'area soci**: il socio vede e sceglie solo il listino, senza altre opzioni. **Se l'attività ha dei listini, la tariffa è obbligatoria**: senza sceglierne una compare «Scegli la tariffa: per questa attività bisogna sceglierne una.» Vale anche per la lista d'attesa.

## Come funzionano i pacchetti

1. Il pacchetto si **paga sulla prima prenotazione**.
2. Le altre date si prenotano con **usa pacchetto**: non c'è altro da pagare.
3. Ogni prenotazione consuma un ingresso del pacchetto. Nel modulo **«Prenota»** di un evento, scelto il socio, la casella dice quale pacchetto ha e quanti ingressi restano.

Per vedere a chi restano ingressi:

- nella pagina dell'evento c'è **«Pacchetti con ingressi ancora da usare»**, con quanti ingressi restano a ciascuno;
- in **Cassa → Prenota**, scelta la persona, vedi i suoi **«Pacchetti di …»**.

> I listini non valgono per i **corsi a mensilità**: lì il contributo resta quello mensile del corso (vedi [Creare un corso](guida:creare-un-corso)).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Ingressi e comunicazioni', 'slug' => 'registrare-gli-ingressi',
        'title' => 'Registrare gli ingressi a un evento',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale} (incasso sul posto: Pro)

Chi gestisce un evento può registrare chi entra direttamente dal telefono, senza accedere all'amministrazione.

## Prepara

1. Nella scheda dell'evento, in **Gestori dell'evento**, indica i soci o volontari che lo gestiscono (oltre al referente e agli amministratori).
2. Crea la pagina **Ingressi** (shortcode `[associazionesemplice_ingressi]`, già inclusa nell'area soci).
3. Se vuoi usare i QR, attiva il **biglietto QR** per l'evento (vedi [Attivare il QR della tessera e dei biglietti](guida:attivare-il-qr-della-tessera)).

## Il giorno dell'evento

1. Apri la pagina **Ingressi** dall'area soci e scegli la data.
2. Vedi la **lista dei prenotati** con tipo (socio o ospite), contributo (versato, da versare, gratuito), ora di ingresso e i contatori. Email e telefoni non compaiono.
3. Premi **Registra ingresso** accanto alla persona. Puoi annullare la registrazione.
4. Con il QR: premi **Scansiona** (nei browser che leggono i QR) oppure usa la fotocamera del telefono, che apre la pagina del biglietto, e lì **Registra ingresso**.

Un biglietto già usato risulta «Ingresso già registrato»: una copia del QR non entra due volte. Se il contributo non è versato, lo vedi subito.

Con **Pro**, se per l'evento è **abilitato l'incasso**, lo **staff dell'evento** può anche **addebitare AssoCrediti** (o il nome scelto dall'associazione) al socio con il QR, **senza che serva un utente WordPress**.

## Da sapere

- L'ingresso si registra **nel giorno dell'evento**. Gli amministratori possono farlo anche in un altro giorno dalla scheda dell'evento.
- Togliere una persona dai gestori la esclude subito.
- Con **Pro**, se per l'evento è **abilitato l'incasso**, lo **staff dell'evento** può incassare il contributo sul posto e **addebitare AssoCrediti** (o il nome scelto dall'associazione) al socio con il QR, anche se il socio non ha un utente WordPress.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Ingressi e comunicazioni', 'slug' => 'inviare-un-avviso-agli-iscritti',
        'title' => 'Inviare un avviso agli iscritti di un\'attività',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Chi tiene un'attività (referente), chi gestisce un evento e gli amministratori possono inviare un avviso a tutti gli iscritti di quell'attività.

## Cosa fare

1. Apri l'**area volontari** e trova l'attività.
2. Nel modulo **Invia un avviso agli iscritti** scrivi il titolo (fino a 120 caratteri) e il testo (fino a 2000).
3. Per un evento puoi inviarlo a tutte le prossime date o a una sola, dal modulo sotto la lista dei prenotati.
4. Premi **Invia**.

## Chi lo riceve e come

- Arriva **per email a ciascun iscritto**, singolarmente: nessuno vede gli indirizzi degli altri.
- Resta anche nella **bacheca «Avvisi»** dell'area soci per 45 giorni.
- Gli ospiti senza email ricevono l'avviso tramite il socio che li ospita.

## Limiti

- Al massimo 5 avvisi al giorno per attività.
- Per i corsi sono considerati gli iscritti attivi; per gli eventi, i prenotati delle date non ancora passate.

> Per scrivere a un gruppo più ampio (per esempio tutti i soci in regola) usa le [Comunicazioni a gruppi](guida:comunicazioni-a-gruppi).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Ingressi e comunicazioni', 'slug' => 'comunicazioni-a-gruppi',
        'title' => 'Scrivere a un gruppo di soci con le Comunicazioni',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Le Comunicazioni inviano un messaggio email a un gruppo, con anteprima dei destinatari e storico degli invii. Sono disponibili anche alla segreteria.

## Cosa fare

1. Vai in **Rubrica soci → Comunicazioni**.
2. Scegli il **gruppo**: soci in regola, tutti i soci, tessera in scadenza o scaduta, soci e volontari, consiglio direttivo, ospiti, chi non ha accettato il regolamento, iscritti a un corso o a un evento, prenotati a una data.
3. Scrivi oggetto e testo. Puoi usare `{nome}` e `{associazione}` per personalizzare.
4. Guarda l'**anteprima dei destinatari** (e di chi non ha email).
5. Fai una **prova solo a te**.
6. Premi **Invia**.

## Come partono

Ognuno riceve la **propria** email: nessun indirizzo è visibile agli altri. I primi 25 partono subito, gli altri poco dopo (circa 25 al minuto). Gli ospiti senza email la ricevono tramite il socio che li ospita.

## Dopo l'invio

Lo **storico** mostra chi l'ha ricevuta e chi no, con il pulsante **Riprova le non partite**. Se i dispositivi dei soci hanno le notifiche attive, il messaggio arriva anche come notifica.

> Puoi inviare al massimo 20 comunicazioni in 24 ore: così le tue email non finiscono nello spam.
MD,
    ],
];
