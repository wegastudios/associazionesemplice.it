<?php

// Guide del gestionale: corsi a lezioni, AssoCrediti, cancellazioni e fondi per i rimborsi.
// BOZZE: da pubblicare (seeder) SOLO quando l'Audit conferma che le funzioni sono accese in produzione.
return [
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-lezioni-annullate-e-corsi-a-lezioni',
        'title' => 'Lezioni annullate, giorni senza lezioni e corsi a lezioni',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

In questa guida la moneta interna si chiama AssoCrediti. Se l'associazione ha scelto un altro nome, è quello che leggi sullo schermo e nelle email.

Nella scheda di un corso, la parte **Date delle lezioni** mostra le lezioni dei prossimi 60 giorni. Da qui annulli o sposti una lezione. Il calendario e le presenze seguono da soli.

## Annullare o spostare una lezione

1. Accanto alla lezione premi **«Annulla o sposta»**.
2. Se vuoi, scrivi il motivo (per esempio maltempo). Con **«avvisa gli iscritti»** parte un'email a tutti.
3. Scegli:
   - **«Annulla solo questa lezione»**;
   - **«Annulla questa lezione e le successive»**, per chiudere il corso da quel giorno;
   - oppure scegli il giorno nuovo in **«Sposta a»** (con l'orario, se serve) e premi **«Sposta»**.

Le lezioni cambiate compaiono sotto, in **«Lezioni cambiate»**. Con **«Ripristina»** torni indietro. Fa eccezione la lezione che ha già un importo scalato da un rinnovo o restituito: quella resta annullata.

Una lezione di un anno fiscale chiuso non si cambia più.

## Giorni senza lezioni

In **Corsi ed eventi**, in fondo all'elenco, apri **«Giorni senza lezioni»**. Scrivi la **festa del patrono** (per esempio 29/06) e le **chiusure dell'associazione**, una per riga, per esempio «24/12/2026 - 06/01/2027 Vacanze di Natale». Le festività nazionali sono già comprese.

Valgono solo per i corsi che hanno la casella «Nessuna lezione nei giorni festivi e di chiusura». Un cambiamento vale da oggi: le lezioni già passate non cambiano. Nella scheda del corso questi giorni compaiono in **«Giorni festivi e di chiusura, senza lezione»**. Se vuoi fare lezione lo stesso, premi **«Tieni la lezione»**.

Le lezioni con le presenze già segnate restano sempre.

## I corsi a lezioni effettive

Nella scheda c'è la parte **Lezioni del mese**: per ogni mese il numero di lezioni e l'importo per chi paga il contributo base per tutto il mese. Accanto c'è «fissato» o «previsto, può cambiare».

- Un mese si **fissa** al primo incasso o il giorno 1. Da quel momento l'importo di ogni iscritto non cambia più, anche se cambiano il prezzo del corso o il tipo di socio.
- Finché il mese è previsto, annullare o spostare una lezione cambia il dovuto e basta.
- Se nel calendario è cambiato qualcosa e nessuno ha ancora versato per quel mese, puoi premere **«Ricalcola <mese>»**. A chi cambia il dovuto parte un'email «Lezioni del mese cambiate: <corso>» («Il contributo di <mese> scende/sale di <importo>»).

Chi si iscrive a mese iniziato paga dalla prima lezione vera.

## Lezione annullata in un mese già fissato

La lezione esce dal dovuto del mese di ogni iscritto per cui contava. Ogni iscritto riceve un'email «Lezione annullata: <corso>». Se non ha l'email, la riceve il tutore (per un minore) o il socio che lo ospita (per un ospite).

- **Chi non ha ancora pagato** paga una lezione in meno: «Il contributo di <mese> scende di <importo>».
- **Chi aveva già pagato** ha l'importo della lezione **a favore**. Lo trovi nella parte **Lezioni annullate** della scheda. Ci sono tre strade:
  - **si scala dal rinnovo** dello stesso corso, da solo, al prossimo incasso (mai su un altro corso);
  - **recupero**: scegli la data e premi **«Segna il recupero»**. La lezione allora resta dovuta. Con **«Togli il recupero»** torna l'importo a favore;
  - **restituzione**: scegli il conto e la data e premi **«Restituisci»**. In prima nota si scrive un'uscita «Restituzione quote». Per restituire servono anche i permessi degli incassi.

**Fino a quando vale.** Per un socio vale fino alla fine del primo mese dell'anno fiscale dopo quello della lezione. Per chi non è socio vale fino all'ultimo giorno dell'anno fiscale della lezione, senza proroghe. 30 giorni prima della scadenza parte un'email «Importo a favore in scadenza: <corso>».

**Dopo la scadenza.** L'importo resta all'associazione come contributo per le attività dell'associazione. In Bacheca compare «N importi a favore scaduti da chiudere». In fondo all'elenco di **Corsi ed eventi** trovi il riquadro **«Importi a favore scaduti da chiudere»**: spunta la conferma e premi **«Chiudi gli importi scaduti»**. In prima nota non si scrive nulla, perché l'incasso c'era già.

**Chiusura dell'anno fiscale.** Prima di emettere il rendiconto definitivo il gestionale ti avvisa se ci sono importi a favore ancora aperti. La chiusura non li tocca: continuano a valere fino alla loro scadenza. L'elenco entra nella fotografia dell'anno.

**Mese pagato in AssoCrediti** (piani {piano_media} e {piano_grande}). Se l'associazione restituisce in AssoCrediti, la quota della lezione torna sul saldo di chi ha pagato e non nasce un importo a favore in euro. Altrimenti nasce l'importo a favore in euro, come sopra. Un mese su cui è già stato scalato un importo a favore si completa in euro.

## Esportazione

Nella copia dei dati trovi `attivita/mesi-fissati.csv` (lezioni fissate per mese) e `attivita/importi-a-favore.csv` (ogni lezione annullata con importo, recupero, restituzione, scadenza e chiusura).

MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-assocrediti-la-moneta-interna',
        'title' => 'AssoCrediti, la moneta interna',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_media}, {piano_grande}

AssoCrediti è la moneta interna dell'associazione. Il socio la compra a pacchetti e la spende nelle attività e nelle risorse che la accettano. Non è denaro: serve solo dentro l'associazione. Serve l'area soci, per questo c'è solo nei piani che la comprendono.

Nel menu del gestionale trovi la voce della moneta, che ha il nome scelto dall'associazione (di partenza **AssoCrediti**). La vede chi può vedere i soci.

## Il nome della moneta

Di partenza si chiama **AssoCredito** (al plurale **AssoCrediti**). L'associazione può scegliere un altro nome, per esempio «Stella» e «Stelle». Il nome si legge nell'area soci, nelle email, nelle ricevute e nelle esportazioni.

1. Apri **AssoCrediti** e vai alla parte **Nome della moneta**.
2. Scrivi il **Singolare** e il **Plurale**. Se li lasci vuoti torna il nome di partenza.
3. Premi **«Salva»**.

I saldi non cambiano. Il nome ha al massimo 24 caratteri e deve contenere almeno una lettera. Non puoi usare il simbolo dell'euro né i caratteri < > { }. Se il nome somiglia a una valuta vera (per esempio «euro» o «dollaro») il gestionale ti avvisa: chi legge potrebbe pensare a denaro. Lo cambia chi può cambiare le impostazioni dell'associazione.

## I pacchetti in vendita

I pacchetti sono l'elenco di quello che il socio può comprare.

1. Nella parte **Pacchetti in vendita** scrivi un pacchetto per riga: quantità = prezzo in euro. Per esempio «10 = 10,00» e «50 = 45,00».
2. Premi **«Salva i pacchetti»**.

Al massimo 12 pacchetti. Ogni quantità può comparire una volta sola. Il prezzo è di almeno 0,50 €, il minimo dei pagamenti online: un pacchetto più basso non si salva. Il listino lo modifica un amministratore.

## Vendere un pacchetto in segreteria

1. Nella parte **Vendi un pacchetto in segreteria** scegli il **Socio**, il **Pacchetto**, il **Conto** e la **Modalità**.
2. Premi **«Vendi»**.

Il socio riceve subito la moneta. L'incasso entra in prima nota come «Altra entrata», con la ricevuta, come gli altri incassi. Quando il socio poi spende la moneta, la prima nota non cambia: l'entrata è già quella della vendita. Per vendere serve poter registrare gli incassi.

## L'acquisto online

Se ci sono pacchetti in vendita e i pagamenti online sono attivi, il socio compra da solo dall'area soci. In **Quote**, sotto la moneta, compare il pulsante **«Ricarica»**. Il socio:

1. preme **«Ricarica»**; si apre **Paga online**.
2. sceglie il pacchetto nel gruppo **Ricarica AssoCrediti**;
3. paga con **«Paga con carta»** o **«Paga con PayPal»**.

Senza pacchetti in vendita o senza pagamenti online il pulsante non c'è: il socio compra in segreteria. In **Quote** il socio vede anche il saldo e gli ultimi movimenti.

Per spendere serve la tessera valida. Se non lo è, il socio legge: «La tua tessera non è valida: per spendere AssoCrediti rinnova la quota associativa in segreteria o dalla tua area soci.»

## Rettifica a mano

Per un regalo, un errore o un rimborso:

1. Nella parte **Rettifica a mano** scegli il **Socio**.
2. In **± quantità** scrivi un numero, per esempio «10» o «-5».
3. In **Motivo (obbligatorio)** scrivi perché.
4. Premi **«Applica»**.

Il motivo resta nei movimenti. Il saldo non può scendere sotto zero: «Il saldo non può scendere sotto zero.» Serve poter modificare i soci.

In fondo alla pagina, **Ultimi movimenti** mostra data, socio, tipo, quantità e note.

## L'incasso dal vivo con il QR

Per un ingresso o una serata, lo staff addebita la moneta sul momento.

1. Premi **Incasso in AssoCrediti** (in alto nella pagina).
2. Scegli un'**Attività** (la quantità si compila da sola) oppure «— importo libero —» e scrivi la quantità. In **Per cosa** scrivi il motivo, per esempio «ingresso serata».
3. Premi **«Mostra il QR»**.
4. Il socio inquadra il QR con la fotocamera del telefono e conferma con **«Conferma e paga»**.

Il QR vale 5 minuti. Mentre aspetti vedi «In attesa del socio…». Poi compare «Incassato», con il nome di chi ha pagato. Se il QR scade vedi «Il QR è scaduto.» e il socio legge «Questo QR è scaduto: chiedi allo staff di mostrarne uno nuovo.». Puoi fermare l'addebito con **«Annulla addebito»**, e ricominciare con **«Nuovo addebito»**. Un addebito si incassa una volta sola.

Nell'elenco compaiono le attività che hanno un prezzo in AssoCrediti. L'incasso dal vivo non chiude le mensilità dei corsi: quelle si pagano come scritto qui sotto. Per incassare serve poter registrare gli incassi.

## I corsi pagati in AssoCrediti

Nella scheda di un corso, il campo con il nome della moneta indica il prezzo. «Vuoto o 0 = non si paga in AssoCrediti.» Nei corsi mensili è il prezzo di un mese pieno. Nei corsi a lezioni è il prezzo di una lezione (vedi [Lezioni annullate, giorni senza lezioni e corsi a lezioni](guida:gestionale-lezioni-annullate-e-corsi-a-lezioni)).

Il socio paga un mese da **Paga online**, nella parte **Oppure paga in AssoCrediti**: accanto al mese c'è **«Paga N AssoCrediti»**. Se il saldo non basta legge «Servono N AssoCrediti, saldo N». La segreteria può pagare per lui dalla scheda del corso, nell'elenco degli **Iscritti**: il link **«Paga <mese> con N AssoCrediti (saldo N)»**.

Come funziona:

- Si paga il **mese per intero**: o tutto in euro o tutto in moneta, non un po' e un po'.
- Il costo è il prezzo del corso in proporzione a quanto il socio deve per quel mese. Non è mai meno di 1.
- Il mese risulta pagato. In prima nota non si scrive niente: l'entrata è la vendita dei pacchetti.
- Il socio riceve un'email «Mese pagato in AssoCrediti: <corso>».
- Un mese di un anno fiscale chiuso non si paga più in moneta.
- Se il mese è già pagato in parte in euro, si completa in euro: «Questo mese è già pagato in parte in euro: si completa in euro, non in AssoCrediti.» Vale anche per un mese su cui è stato scalato un importo a favore di una lezione annullata.
- Se c'è un pagamento online appena aperto per quel mese, bisogna finirlo o aspettare 30 minuti.
- Il mese in corso si può pagare in moneta anche prima della sua prima lezione. Attenzione: per un corso mensile in cui chi si iscrive a mese iniziato paga in proporzione, prima della prima lezione il gestionale propone la quota intera del mese, non quella in proporzione. Se serve la quota ridotta, aspetta la prima lezione o incassa in euro.

Chi può pagare: il socio per sé; chi risulta pagante del mese di un altro socio che ha iscritto; il genitore o tutore per il figlio minorenne, se l'associazione lo permette (serve la data di nascita nell'anagrafica). Mai per un ospite.

## Le regole dell'associazione

La parte **Regole dei corsi in AssoCrediti** ha tre scelte, tutte accese di partenza:

- **Il mese di un corso si può pagare in AssoCrediti**
- **Lezioni annullate e iscrizioni cancellate restituiscono AssoCrediti**
- **Il genitore può pagare in AssoCrediti per il figlio minorenne**

Premi **«Salva le regole»**. Spegnere una scelta vale da quel momento: quanto è già stato pagato in moneta resta com'è. Le scelte le cambia chi può cambiare le impostazioni dell'associazione.

Sotto trovi **«Regolamento AssoCrediti (bozza)»**: un testo di partenza con il nome della moneta e le tue scelte. Copialo, adattalo e fallo approvare dal consiglio direttivo. Il gestionale non lo pubblica da solo.

## Quando si chiude un'iscrizione

Se un'iscrizione si chiude o si cancella, i mesi già pagati in moneta **dopo l'ultimo mese dovuto** non servono più:

- **Con la restituzione in moneta accesa**: la moneta torna sul saldo di chi l'aveva spesa. Arriva un'email «Iscrizione cancellata: <corso>» con «ti tornano N AssoCrediti».
- **Con la restituzione in moneta spenta**: la moneta non torna. La segreteria restituisce gli euro del mese. Il mese compare in **Da restituire in euro**, e in Bacheca come «N mesi pagati in AssoCrediti da restituire in euro».

Per restituire in euro:

1. Apri **AssoCrediti**, parte **Da restituire in euro**.
2. Scegli **Conto**, **Data** e **Modalità** («Quella del conto» è la scelta di partenza).
3. Accanto al mese premi **«Restituisci»** e conferma «Registrare la restituzione in prima nota?».

In prima nota si scrive una spesa «Restituzione quote», per il valore in euro del mese (non il prezzo del pacchetto). Serve il permesso dei rimborsi.

**Restituzioni non riuscite.** Se la moneta non può tornare (per esempio la persona non è più socia) il mese resta pagato. In Bacheca compare «N restituzioni in AssoCrediti non riuscite: da sistemare a mano». La parte **Restituzioni non riuscite** della pagina elenca i casi. Sistemali con una **Rettifica a mano**, poi premi **«Sistemata»**.

## Lezione annullata in un mese pagato in AssoCrediti

Se l'associazione annulla una lezione di un corso a lezioni già pagato in moneta:

- **Con la restituzione in moneta accesa**: sul saldo di chi ha pagato torna la quota di quella lezione. Il mese pagato scende del prezzo della lezione. Arriva un'email «Lezione annullata: <corso>» con «ti tornano N AssoCrediti, la quota di quella lezione nel mese pagato in AssoCrediti».
- **Con la restituzione spenta**: la moneta non torna. Nasce un importo a favore in euro, come per chi ha pagato in euro.

Se per qualche motivo la moneta non può tornare, nasce comunque l'importo a favore in euro.

## L'IVA dei pacchetti

In **AssoCrediti → Regole → IVA dei pacchetti** l'associazione sceglie come vendere i pacchetti:

- **Pacchetti senza IVA**: è la scelta di partenza, anche per chi ha la partita IVA.
- **Pacchetti con IVA**: si sceglie l'aliquota tra quelle indicate in **Aspetto fiscale**, compresa «IVA esente».

Il prezzo del pacchetto è quello che il socio paga. Con l'IVA, l'IVA è compresa nel prezzo e la ricevuta mostra l'imponibile e l'IVA. La scelta vale per le vendite successive: quelle già registrate non cambiano. Senza partita IVA la scelta «con IVA» non è disponibile.

La parte fiscale e contrattuale è dell'associazione: il gestionale registra la scelta, non dà consigli fiscali.

## A fine anno sociale: la moneta resta valida o scade

In **AssoCrediti → Regole** l'associazione sceglie cosa succede alla moneta non usata alla fine dell'anno sociale, cioè alla fine dell'anno fiscale:

- **La moneta resta valida**: è la scelta di partenza.
- **La moneta non usata scade.**

La scelta vale per i saldi dei soci e per la moneta nei fondi degli istruttori. Non torna mai indietro: scadono solo gli anni sociali che finiscono dopo il giorno in cui la si accende.

### L'avviso ai soci

Trenta giorni prima della fine dell'anno sociale, ogni socio con un saldo riceve **una sola email**: «Il gg/mm/aaaa i tuoi N AssoCrediti non ancora usati scadono, come stabilito da [associazione].» Per un minorenne l'email va al genitore o tutore indicato come referente.

### Il giorno della scadenza

Il primo giorno del nuovo anno sociale scade il saldo che il socio aveva alla fine dell'anno, mai più di quello che ha in quel momento. Nel libro della moneta compare la voce «Scaduti a fine anno sociale AAAA». Nei fondi degli istruttori scade solo la parte in moneta: gli euro restano.

Non si scrive nulla in prima nota e nulla nel rendiconto, perché la moneta non è denaro.

### Riattivare la moneta scaduta

Accanto a ogni voce «Scaduti» c'è **Riattiva**:

- dalla pagina AssoCrediti per i soci;
- dalla pagina dei fondi per i fondi.

Si indicano quanto riattivare (tutto o una parte) e il motivo, che è obbligatorio. Si riattiva una volta sola. La moneta rinasce nel saldo come nuova, nell'anno in corso, senza incasso. La voce resta legata alla scadenza da cui viene.

Per un fondo già liquidato, la moneta riattivata va nel fondo aperto dello stesso referente e della stessa attività. Se non c'è, in un fondo nuovo con lo stesso nome.

### Nell'area soci

Accanto al saldo il socio vede la data di scadenza. Nei movimenti vede la voce «Scaduti».

## Le copie dei dati

Nella copia completa dei dati trovi la cartella `moneta-interna` con `movimenti.csv`, `pacchetti.csv` e `mesi-dei-corsi.csv`. Il nome della moneta è quello scelto dall'associazione.

MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-cancellare-iscrizioni-e-annullare-attivita',
        'title' => 'Cancellare un\'iscrizione o una prenotazione e annullare un\'attività',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

Quando una persona cambia idea, o un corso o un evento salta, puoi **cancellare** l'iscrizione o la prenotazione, oppure **annullare** tutta l'attività. Il gestionale ti fa decidere cosa fare dei soldi già incassati. Nessun dato si cancella: tutto resta nel registro delle azioni e nelle esportazioni.

I pulsanti li vede chi può modificare le attività. Per restituire o annullare gli incassi serve anche il permesso dei rimborsi: senza, leggi «Per restituire o annullare gli incassi serve anche il permesso dei rimborsi.»

## Cancellare un'iscrizione a un corso

1. Apri la scheda del corso e, nell'elenco degli **Iscritti**, premi **«Cancella l'iscrizione»** accanto alla persona.
2. Leggi la pagina: ti dice cosa è già stato frequentato e cosa no.
3. Scegli cosa fare delle somme incassate (vedi sotto).
4. Se vuoi che la persona sia avvisata, lascia la spunta su **«avvisa <nome> via email»**.
5. Premi **«Cancella l'iscrizione»**.

Il pulsante **«Chiudi l'iscrizione»**, che c'era già, chiude e basta: non tocca gli incassi. Con **«Cancella l'iscrizione»** si decide anche il denaro.

## Cancellare una prenotazione a una data

Dalla pagina della data premi **«Cancella e restituisci»** accanto alla prenotazione. La pagina è la stessa: si cancella la prenotazione e si decide cosa fare del pagamento di quella data.

## Cosa conta come «già fruito»

Il gestionale divide gli incassi in due:

- **Fruiti**: la data c'è già stata (oggi vale se l'orario di inizio è passato), oppure è un mese di corso in cui almeno una lezione è già stata fatta. Restano in prima nota così come sono: non si restituiscono né si annullano. Leggi: «Gli incassi del periodo già frequentato (…) restano in prima nota: non vengono restituiti né annullati.»
- **Non ancora fruiti**: li vedi in **«Incassi non ancora fruiti»** con data e importo. Sono quelli di cui decidi la sorte.

Se per il periodo già frequentato manca qualcosa leggi: «Per il periodo già frequentato mancano …: restano da incassare a parte.» Se invece è stato versato di più: «Per il periodo già frequentato sono stati versati … in più: restituiscili a mano.»

## Restituire o annullare

Hai due scelte, sotto **Cosa fare delle somme incassate**:

- **Restituisci**: in prima nota l'incasso resta e si registra oggi un'uscita «Restituzione quote», con lo stesso conto e lo stesso modo di pagamento dell'incasso. Il gestionale scrive l'uscita in prima nota: il pagamento vero lo fai tu, fuori dal gestionale.
- **Annulla gli incassi**: è come se l'incasso non fosse mai avvenuto. L'annullamento resta tra gli annullamenti e nel registro delle azioni.

Annullare non sempre si può. La scelta si spegne se l'anno fiscale dell'incasso è chiuso, se l'incasso è già stato in parte restituito, o se la ricevuta comprende anche altri incassi: «Non si può: anno fiscale chiuso, incasso già in parte restituito o ricevuta con altri incassi.» In quei casi scegli **Restituisci**: un anno chiuso non si cambia.

Se la persona aveva **importi a favore** di lezioni annullate in un corso a lezioni, si restituiscono sempre, insieme, anche quando annulli gli incassi o un'intera attività. Annullando un'attività compare «Importi a favore delle lezioni annullate: …. Si restituiscono insieme, in ogni caso.» (vedi [Lezioni annullate, giorni senza lezioni e corsi a lezioni](guida:gestionale-lezioni-annullate-e-corsi-a-lezioni)).

Se la cancellazione tocca mesi pagati in AssoCrediti o la quota già accantonata per il rimborso al volontario, il gestionale li sistema da solo (vedi [AssoCrediti, la moneta interna](guida:gestionale-assocrediti-la-moneta-interna) e [Fondi per i rimborsi ai volontari](guida:gestionale-fondi-per-i-rimborsi-ai-volontari)).

## Che cosa succede all'iscrizione

L'iscrizione si chiude all'ultimo mese frequentato. I mesi dopo non sono più dovuti. Se non è stato frequentato niente, l'iscrizione si segna cancellata. La prenotazione passa a «annullata».

La riga **non sparisce**: nell'esportazione `attivita/iscrizioni.csv` la trovi con la data nella colonna **«Cancellata il»**. Le prenotazioni annullate compaiono nelle esportazioni con lo stato «annullata».

## Un pagamento online appena aperto blocca

Se la persona ha un pagamento online appena aperto per quell'iscrizione leggi: «C'è un pagamento online appena aperto per questa iscrizione: aspetta che finisca (al massimo 30 minuti) prima di cancellarla.» Aspetta e riprova.

## L'email

Con la spunta su **«avvisa … via email»** la persona riceve «Iscrizione annullata: <corso>» o «Prenotazione annullata: <data>». Se avevi scelto **Restituisci** c'è anche «Il contributo che avevi versato ti verrà restituito: la segreteria ti contatterà.» Se la persona non ha un indirizzo email l'avviso non parte, e il gestionale non te lo segnala.

## Annullare un'attività

Quando salta tutto un corso o un evento:

1. Apri la scheda dell'attività e premi **«Annulla l'attività»** (rosso, in alto).
2. La pagina conta cosa succede: «Si annullano le date non ancora svolte (…) e le loro prenotazioni (…), si chiudono le iscrizioni (…) all'ultimo mese frequentato e l'attività viene archiviata. Nessun dato si cancella: la trovi tra le archiviate.»
3. Scegli cosa fare delle somme:
   - **Restituisci**: gli incassi non fruiti si restituiscono per intero, con uscite «Restituzione quote». Di un mese di corso **in parte svolto** si restituisce la quota delle lezioni non tenute: «Mesi in parte svolti: con la restituzione si rende la quota delle lezioni non tenute (…).» Questo calcolo c'è solo qui, non quando cancelli una singola iscrizione.
   - **Annulla gli incassi non fruiti**: come se non fossero mai avvenuti. Il già svolto resta com'è, anche il mese in parte svolto. Si spegne se l'anno fiscale è chiuso o se una ricevuta ha altri incassi.
4. Con **«Annulla anche le spese dell'attività»** si annullano anche le spese dell'attività, solo quelle negli anni aperti. La spunta compare solo se hai scelto di annullare.
5. Lascia la spunta su **«avvisa iscritti e prenotati via email»** per avvisare tutti. Arriva «Corso annullato: <nome>» o «Evento annullato: <nome>».
6. Premi **«Annulla l'attività»** e conferma: «Annullare «<nome>»? L'attività viene archiviata e non si può riaprire da qui.»

Alla fine leggi un riepilogo, per esempio «Attività annullata e archiviata: restituiti … in prima nota». L'attività non si cancella: va tra le archiviate. «Incassi del periodo già svolto: …. Restano in prima nota.»

Anche qui un pagamento online appena aperto blocca: «C'è un pagamento online appena aperto per questa attività: aspetta che finisca (al massimo 30 minuti) prima di annullarla.»

MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-fondi-per-i-rimborsi-ai-volontari',
        'title' => 'Fondi per i rimborsi ai volontari',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

Un corso o un evento può destinare una parte di ogni pagamento al rimborso del volontario che lo tiene. Il pagamento resta nel conto in cui è entrato. La parte per il rimborso sta in un **fondo**: una somma messa da parte, che non è più disponibile finché il fondo non si chiude o si libera.

Il fondo non sposta soldi tra i conti: segna quanto di quello che hai in cassa è già destinato a un rimborso.

La pagina si apre dal link **«Fondi per i rimborsi →»** in **Conti**. La vede chi può gestire i fondi.

## La disponibilità reale

In alto trovi la **Disponibilità reale dell'associazione**. È il totale dei conti meno i fondi accantonati: «Saldi dei conti … meno fondi accantonati ….» Così non spendi soldi che hai promesso di rimborsare.

## Una parte per il rimborso in un corso o in un evento

1. Apri la scheda dell'attività e indica il **Referente (socio volontario)**.
2. In **Parte per il rimborso** scegli **«Importo fisso per ogni pagamento»** o **«Percentuale di ogni pagamento»**, poi scrivi il valore. Con **«Nessun accantonamento»** non succede niente.
3. Salva.

Serve il referente: «Per accantonare il rimborso indica il referente (il volontario da rimborsare).» La percentuale non supera il 100%: «La percentuale per il rimborso non può superare il 100%.»

Da quel momento, a ogni incasso della quota la parte indicata va nel fondo **«Rimborso <nome del volontario> — <attività>»**. Il fondo si crea da solo al primo incasso. Se il referente cambia, il nome del fondo mostra il nome di oggi.

Non puoi cambiare referente finché il fondo ha dentro dei soldi: «Il fondo del referente ha ancora …: liquidalo o liberalo prima di cambiare referente.»

## Una parte degli incassi di una risorsa

Una risorsa (un campo, una sala, un posto barca) può mettere da parte una quota di ogni incasso delle sue prenotazioni. Serve quando la risorsa è data in gestione a terzi, oppure quando i suoi incassi sono destinati a qualcosa di preciso.

1. Apri **Risorse** e la scheda della risorsa.
2. In **Parte per un fondo** scegli «Importo fisso per ogni pagamento» o «Percentuale di ogni pagamento» e scrivi il valore.
3. In **nel fondo** scegli uno dei fondi aperti, oppure «+ Nuovo fondo». Il fondo nuovo prende il nome «Accantonamento «nome della risorsa»».
4. Salva.

Da quel momento, a ogni incasso di una prenotazione la quota entra nel fondo, nella stessa operazione dell'incasso. Se in prima nota annulli l'incasso, la quota sparisce con lui.

Cose da sapere:
- Le prenotazioni pagate in AssoCrediti non mettono da parte nessuna quota.
- Se il fondo scelto viene chiuso, la scheda della risorsa lo segnala in rosso e gli incassi smettono di accantonare. Per ricominciare scegli un altro fondo o creane uno nuovo.
- Senza la funzione dei fondi il campo non compare. La regola già salvata resta com'è.

## Cosa vedi in ogni fondo

Ogni fondo ha il nome, la somma e, aprendo **Movimenti**, la lista con data, tipo e importo: **Accantonato**, **Liberato** o **Liquidato**. Le voci non si modificano: ogni operazione è una voce nuova. Se un incasso viene annullato, la sua quota esce da sola dal fondo e la voce compare come «(incasso annullato)».

## Accantonare e liberare a mano

- **Accantona una somma**: aggiunge soldi al fondo. Si sottraggono dalla disponibilità reale.
- **Libera una parte del fondo**: restituisce una parte all'associazione. Torna nella disponibilità reale. Non muove contanti né conti. Puoi liberare da zero fino alla somma presente: «Puoi liberare da zero fino a ….»

## Creare un fondo a mano

Per mettere da parte una somma che hai in cassa ma non è tua (una gita, un rimborso, una raccolta…):

1. In **Nuovo fondo** scrivi il **Nome**, per esempio «Rimborso Mario — Gita».
2. Se vuoi, indica la **Somma già accantonata**.
3. In **Da rimborsare a** scegli una persona, se serve (è facoltativo).
4. Premi **«Crea il fondo»**.

## Pagare il rimborso e chiudere il fondo

1. Nel fondo, nella parte **Chiudi il fondo e paga il rimborso**, scegli il conto in **Pagato da**, la modalità e la data.
2. Metti la spunta su **«Confermo il rimborso senza documenti di spesa allegati: resta scritto nel registro delle azioni.»** Senza questa conferma il pulsante non si attiva.
3. Premi **«Chiudi il fondo e paga il rimborso»** e conferma «Registrare il rimborso e chiudere il fondo?».

In prima nota si scrive l'uscita di tutta la somma: «Rimborso spese socio/volontario» se il fondo ha una persona, una spesa generale altrimenti. Il fondo si chiude. Leggi «Rimborso registrato in prima nota e fondo chiuso.» Un fondo a zero si chiude senza uscita: «Fondo a zero: chiuso.»

Per pagare servono i permessi dei rimborsi e delle spese.

**Chi paga non rimborsa sé stesso.** L'operatore non paga un rimborso a una persona con la sua stessa email: «Non puoi pagare un rimborso a tuo nome: deve farlo un'altra persona della segreteria o del direttivo.» Se chi paga e chi riceve hanno la stessa email, il gestionale si ferma. Le due email restano nel registro delle azioni. Se vuoi permetterlo, nella pagina dei fondi attiva **«Permetti di pagare un rimborso a chi è intestatario del fondo (di partenza no: deve farlo un'altra persona della segreteria o del direttivo).»** L'opzione la cambia chi può cambiare le impostazioni.

## I fondi e l'anno fiscale

- La quota accantonata è un costo dell'anno in cui la metti da parte (competenza), anche se il rimborso lo paghi l'anno dopo.
- **Un anno non si chiude finché ci sono fondi da rimborsare.** Il gestionale ti dice: «Ci sono fondi accantonati non ancora rimborsati (…): rimborsali o libera le somme prima di chiudere l'anno fiscale.» Sono i fondi accantonati fino a quell'anno.
- In un anno fiscale chiuso non si scrive nei fondi: «L'anno fiscale … è chiuso: per modificarlo va riaperto.»
- Nel **Rendiconto** la quota accantonata conta come uscita nell'anno in cui la accantoni (accantonato meno liberato). Il rimborso pagato non si conta una seconda volta. Sotto l'avanzo leggi la frase «Le uscite comprendono i fondi accantonati nell'anno (…)» con la **nota per il commercialista**: nel rendiconto per cassa (Mod. D) le somme accantonate vanno considerate uscite solo quando il rimborso viene pagato.
- Il Rendiconto ha la tabella **Fondi per anno fiscale**, con **Anno fiscale**, **Accantonato**, **Già rimborsato o liberato** e **Ancora da rimborsare**.
- Alla chiusura dell'anno i fondi restano registrati con quell'anno. Se riapri e richiudi, nasce una registrazione nuova: la precedente resta, come superata.

Vedi anche [Chiudere l'anno fiscale e leggere il rendiconto](guida:gestionale-chiudere-l-esercizio-e-leggere-il-rendiconto).

## Lezioni annullate e cancellazioni

Se una lezione si annulla e a chi aveva pagato resta un importo a favore, dal fondo si riprende la quota di quella lezione. Lo stesso succede quando restituisci un incasso con una cancellazione o con l'annullamento di un'attività. Nei movimenti la nota comincia sempre con **«Annullo dell'accantonamento: …»**, seguita dal motivo: «lezione annullata», «recupero tolto», «iscrizione cancellata», «attività annullata».

Se la lezione torna, si recupera o si scala dal rinnovo, la quota ripresa si rimette nel fondo aperto. Se invece il fondo è già stato liquidato la quota non si può riprendere: nella parte **Lezioni annullate** della scheda del corso leggi «quota istruttore già liquidata: … non ripresi» e tieni conto della differenza a mano. Quando invece annulli un'attività, la quota del già svolto resta nel fondo.

Quando si annulla un incasso, la quota esce da sola. Per un incasso restituito, la parte restituita cade dal fondo.

## Quando i mesi sono pagati in AssoCrediti

Per i corsi pagati nella moneta interna, la quota del volontario si accantona **in moneta**, non in euro. Nel fondo vedi la moneta accanto alla somma. Non è denaro: non entra nei saldi dei conti né nel rendiconto, e non conta per la disponibilità reale.

Hai due strade per liquidarla:

- **Converti AssoCrediti in euro**: scrivi la quantità e quanto vale in euro. La moneta esce dal fondo e l'importo entra, con due movimenti. Poi liquidi in euro come sempre.
- **Accredita AssoCrediti al volontario**: la quantità va sul saldo del volontario e il fondo scende. Si può fare solo se il fondo ha una persona e se è socio: «AssoCrediti si accreditano solo a un volontario socio.»

Finché nel fondo c'è moneta non puoi chiuderlo: «Nel fondo restano … AssoCrediti: prima convertili in euro o accreditali al volontario, poi chiudi il fondo.» Alla chiusura dell'anno la moneta nei fondi **non** blocca: compare un avviso «Nei fondi restano … AssoCrediti: non entrano nel rendiconto e non fermano la chiusura.»

Se un mese pagato in moneta viene restituito (iscrizione cancellata o lezione annullata), la quota in moneta del fondo si riprende in proporzione, mai oltre quella presente.

MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-rimborsi-spese-dei-volontari',
        'title' => 'Rimborsi spese dei volontari',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

Un volontario che anticipa una spesa per l'associazione può chiederne il rimborso. La segreteria la approva o la rifiuta e poi la paga. Il pagamento si registra da solo in prima nota.

## Chi può chiedere il rimborso
- Dall'**area soci**: i soci volontari («Socio e volontario»), nella sezione **Rimborsi spese**.
- Dalla **segreteria**: qualunque socio, con «Registra una richiesta per un volontario».

## I tre tipi di rimborso
- **Spesa documentata.** Lo scontrino o la fattura (PDF o foto) è obbligatorio.
- **Autocertificazione.** È senza documenti e ha i limiti di legge, che non si possono cambiare: 10 € al giorno e 150 € al mese per volontario. Il giorno e il mese sono quelli della spesa, non della richiesta. Contano le richieste da approvare, approvate e pagate. Oltre il limite il gestionale rifiuta la richiesta con il messaggio «L'autocertificazione vale fino a 10 € al giorno per volontario: con questa richiesta si supera il limite.» (o il messaggio uguale per i 150 € al mese).
- **Rimborso chilometrico.** C'è solo se l'associazione ha impostato una tariffa al chilometro. L'importo è chilometri × tariffa.

## Gli stati
«Da approvare» → «Approvato, da pagare» → «Pagato».
Una richiesta può anche finire «Rifiutato» (il motivo è obbligatorio) o «Annullato». Si annulla solo finché è da approvare; il volontario può ritirare soltanto le sue richieste.

## Approvare, rifiutare, pagare
1. Apri **Contabilità → Rimborsi ai volontari**. I filtri in alto mostrano quante richieste ci sono in ogni stato.
2. Apri la richiesta. Da qui puoi scaricare lo scontrino; ogni apertura del file resta scritta nel registro delle azioni.
3. **Approva** o **Rifiuta** (con il motivo). Per l'autocertificazione i limiti si ricontrollano anche al momento dell'approvazione.
4. Per pagare scegli il conto e la data, poi **Segna come pagato e registra in prima nota**. In prima nota nasce un'uscita «Rimborso spese socio/volontario», con descrizione «Rimborso n. N: …» e riferimento «RIMB-N». Non si emette nessuna ricevuta.

## Nessuno si rimborsa da solo
Chi è collegato al gestionale con la stessa email del volontario non può approvare, rifiutare né pagare il suo rimborso: deve farlo un'altra persona della segreteria o del direttivo. Il confronto tra le email non tiene conto di maiuscole e minuscole. L'associazione può permetterlo con l'opzione nelle impostazioni dei rimborsi, che di partenza è spenta.

## Se il conto va sotto zero

Il pagamento di un rimborso non si blocca mai per il saldo del conto. Se il conto scende sotto zero compare un riquadro giallo, chiudibile, con l'importo, e in **Bacheca** resta la voce «Il conto «X» è sotto zero — Controlla se manca un incasso» finché il conto non torna a zero o sopra. Vedi [Creare i conti (cassa, banca, PayPal) e fare un giroconto](guida:gestionale-conti-e-giroconti).

## Se annulli il pagamento in prima nota
Se annulli in prima nota l'uscita di un rimborso pagato, il rimborso torna «Approvato, da pagare» e il passaggio resta nel registro delle azioni. Così non resta mai un «Pagato» senza il suo movimento.

## Impostazioni
- **Tariffa al chilometro.** 0 vuol dire niente rimborso chilometrico.
- **Permetti di approvare o pagare un rimborso a proprio nome.** Di partenza è spenta.

## Dall'area soci (solo per i volontari)
Nell'area soci, il socio volontario («Socio e volontario») trova la voce **Rimborsi spese**:
- **Chiedi un rimborso:** sceglie il tipo, la data della spesa, «A cosa si riferisce» e l'importo. Per il rimborso chilometrico indica invece i chilometri, se l'associazione ha una tariffa. Per le spese documentate allega lo scontrino o la fattura (PDF o foto). Poi preme «Invia la richiesta».
- **Le sue richieste:** vede lo stato di ognuna. Di quelle rifiutate vede il motivo («Motivo: …»). Finché una richiesta è da approvare può ritirarla con «Ritira la richiesta».
- **Lo scontrino:** può riaprire solo il proprio.

Gli altri soci non vedono la voce. Se ci provano leggono: «I rimborsi spese sono riservati ai volontari: per le altre spese rivolgiti alla segreteria.» (dalle prove)

## Le email al volontario
Il volontario riceve un'email in tre momenti:
- quando il rimborso è **approvato**;
- quando è **rifiutato**, con il motivo;
- quando è **pagato**.

Ognuna parte una volta sola. Se il volontario è minorenne, l'email va al genitore o tutore indicato come referente. Dopo l'approvazione la segreteria legge: «Rimborso approvato. Il volontario è stato avvisato per email.»

## Bacheca ed esportazioni
- In **Bacheca**, per chi gestisce i rimborsi: «Rimborsi ai volontari: N da approvare e M da pagare.», con il collegamento «Apri i rimborsi».
- Il pulsante **Esporta (CSV)** scarica le colonne N., Volontario, Data spesa, Tipo, Descrizione, Km, Importo, Stato, Pagato il, Movimento di prima nota.
- Nelle **Copie dei dati** c'è anche il file dei rimborsi ai volontari.

## Se la persona viene eliminata
Lo scontrino si cancella e la descrizione diventa «Dato cancellato». Importi e stati restano.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-allegati-in-prima-nota',
        'title' => 'Allegati in prima nota',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

A ogni movimento di prima nota (incasso o spesa) puoi allegare scontrini, fatture e ricevute. Restano cifrati e li apre solo chi vede la contabilità.

## Allegare un file
- **Mentre registri una spesa:** usa il campo dei file in «Registra una spesa». La spesa e i suoi file si salvano insieme.
- **Su un movimento già registrato:** aprilo e usa la sezione **Allegati**.

Si accettano PDF e foto (JPG, PNG, WebP, HEIC), fino a 10 MB per file e 10 file per movimento. Lo stesso file non si allega due volte. I file contano nello spazio del piano. Nell'elenco dei movimenti una graffetta indica quanti file ci sono.

## Quando non si può allegare
- Ai **giroconti** non si allegano file.
- Ai **movimenti annullati** non se ne aggiungono, ma si possono togliere quelli già presenti.
- In un **anno fiscale chiuso** non si aggiunge né si toglie nulla: «L'anno fiscale N è chiuso: per modificarlo va riaperto.»

## Togliere un file
Premi «Togli». Il file si cancella davvero. Restano solo la traccia (nome, data, chi l'ha tolto) e la riga nel registro delle azioni. Ogni apertura di un file finisce nel registro delle azioni.

## Copie dei dati
- Nelle **Copie dei dati** c'è l'elenco degli allegati, compresi quelli tolti.
- Nella **copia leggibile** ci sono anche i file veri, nella cartella «Allegati della prima nota» dell'anno fiscale.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-spese-documentate-e-fondi',
        'title' => 'Spese documentate e fondi: attribuzione e quadratura',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_piccola}, {piano_media}, {piano_grande}

Un fondo mette da parte una quota dei pagamenti di un corso per rimborsare il volontario. Le spese che il volontario sostiene, quando sono documentate, dimostrano a cosa servono quelle somme. Questa pagina tiene il conto.

Si apre da **Conti → Fondi per i rimborsi → Spese e fondi**.

## Quando una spesa è «documentata»
Una spesa è documentata se ha un allegato in prima nota, oppure se è il pagamento di un rimborso ai volontari con lo scontrino.

## L'attribuzione automatica
Una spesa con documenti si attribuisce da sola se ha un beneficiario, cioè chi ha anticipato i soldi.
- Va ai fondi di quella persona ancora da documentare. Si parte da quelli della stessa attività, poi dai più vecchi.
- Se la persona non ha fondi e non è un volontario, va agli altri fondi ancora da documentare.
- Per un volontario, ciò che avanza va in un suo fondo «Rimborso Nome Cognome — spese anticipate»: risulta così in credito.

Senza beneficiario la spesa non si attribuisce da sola. Compare in **Spese senza attribuzione**, con il motivo: da lì scegli il fondo oppure «Nessun fondo».

Esempio dalla demo: pagando un rimborso con scontrino di 23,40 € a Davide Rossi, la spesa va da sola nel suo fondo di Acquagym. «Da documentare» passa da 129,60 € a 106,20 €.

## Scegliere a mano o annullare
- **Registrando una spesa:** togli la spunta «Attribuzione automatica», poi indica chi ha anticipato e il fondo («Automatico», «Nessun fondo» o un fondo).
- **Dopo:** dagli elenchi puoi attribuire una spesa a un fondo.
- **Annullare:** «Annulla» in «Attribuzioni recenti». La spesa torna nell'elenco e non si riattribuisce più da sola.
- In un anno fiscale chiuso non si attribuisce e non si annulla.

## Gli elenchi
Quattro elenchi, i primi due anche da scaricare per Excel:
- Spese documentate non rimborsate;
- Fondi accantonati non documentati;
- Volontari in credito;
- Attribuzioni recenti.

Il pagamento di un fondo chiuso e gli storni delle quote non sono spese da attribuire.

## Rimborsi e spese documentate per persona (quadratura)
Per ogni anno fiscale confronta quanto ogni persona ha ricevuto dai fondi con le spese documentate a lei attribuite. Le situazioni sono tre:
- «in pari»;
- «rimborsato senza documenti: da regolarizzare»;
- «documentato e non rimborsato: da rimborsare».

Una tolleranza (di partenza 1,00 €) assorbe gli arrotondamenti. Il prospetto si scarica per Excel e in PDF per il rendiconto. Se qualcuno non torna, la Bacheca lo segnala.

## Discrepanze
Ogni cosa che non torna compare in «Discrepanze da verificare»: un fondo non documentato, una spesa senza attribuzione, un credito, una quadratura. Si corregge dal collegamento, oppure si **approva** con una nota per portarla al nuovo anno. L'approvazione vale solo finché l'importo resta quello; togliendola si scrive la data e la riga resta.

## Alla chiusura dell'anno
L'impostazione «Chiusura dell'anno con rimborsi non documentati» decide cosa succede, se qualcuno ha rimborsi senza documenti a copertura:
- **3** (di partenza): la chiusura si ferma e mostra l'elenco;
- **2**: chiede la conferma «Chiudo anche se qualcuno ha rimborsi non documentati.»;
- **1**: chiude, con un avviso;
- **0**: nessun controllo.

Le discrepanze approvate non contano.

## Impostazioni
Nella stessa pagina:
- attribuzione automatica, accesa;
- spunta «Attribuzione automatica» già messa nel modulo delle spese;
- mesi da guardare indietro, 24;
- modalità di chiusura, 3;
- tolleranza, 1,00 €;
- avviso in Bacheca;
- mesi dell'avviso di fine anno;
- promemoria email alla segreteria, spento di partenza.
MD,
    ],
];
