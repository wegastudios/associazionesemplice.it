<?php

// BOZZA (esce col plugin): partita doppia (PR plugin 1955) e «Cedi il posto» (PR 1975, 1978; gestionale 1977, 1985). Testi verificati sul codice di main il 15/12/2026, non a schermo.
return [
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-partita-doppia',
        'title' => 'Partita doppia: libro giornale, bilancio e prospetti',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** La accende l'amministratore. Prima di usarla fai controllare al commercialista il piano dei conti (sugli schemi del D.M. 5/3/2020) e il conto di partenza di ogni categoria. Le scritture si ricavano dalla prima nota, che resta la fonte: **si corregge lì**.

## Dove si trova e come si accende
Apri **Contabilità** e nel riquadro dell'anno fiscale premi **«Partita doppia (da far controllare) →»**. In cima alla pagina l'amministratore spunta **«Usa la partita doppia»** e preme **Salva**. Senza la spunta la segreteria legge «La partita doppia è spenta: la accende un amministratore.»

La pagina si legge con il permesso **«Vedere fondi, casse e conti»**. Accensione, piano dei conti, saldi di partenza e regole dei beni sono solo dell'amministratore.

## Le schede
Quasi tutte hanno la tendina **«Anno fiscale»** e il pulsante **Mostra**.
- **Libro giornale**: data, descrizione, conto, dare e avere. Si costruisce da solo dalla prima nota: non scrivi niente due volte.
- **Mastrini**: il movimento di ogni conto, con il saldo.
- **Bilancio di verifica**: dice «Dare e avere coincidono.» oppure «Dare e avere non coincidono: segnalalo all'assistenza.», con il risultato dell'anno (ricavi meno costi).
- **Assestamento**, **Beni e ammortamenti**: vedi [Ratei, risconti e quote da incassare](guida:plugin-partita-doppia-assestamento) e [Beni e ammortamenti](guida:plugin-partita-doppia-beni).
- **Stato patrimoniale e rendiconto gestionale**: «Stato patrimoniale (Mod. A)» e «Rendiconto gestionale (Mod. B)», con l'anno prima accanto. Finché l'anno è aperto sono una **bozza** e cambiano; alla chiusura dell'anno si salvano e non cambiano più.
- **Piano dei conti e partenza**.

Gli esiti si scaricano in **CSV** (libro giornale, bilancio di verifica, registro dei beni, prospetti). Non c'è l'esportazione in PDF.

## La partenza
Nella scheda **«Piano dei conti e partenza»**, riquadro **«Primo anno e saldi di partenza»**, l'amministratore indica il **primo anno in partita doppia** e inserisce crediti, debiti e patrimonio che il programma non conosce, poi preme **«Salva la partenza»**. Cassa, banca, fondi, rimborsi da pagare e beni entrano da soli; la differenza va nelle riserve di avanzi. L'anno di partenza non si cambia se un anno chiuso ne dipende o se ci sono beni nel registro.

Nella stessa scheda, **«Conto di ogni categoria della prima nota»** e un elenco dei conti, con la possibilità di aggiungere un **sottoconto**.

## Rimborsi ai volontari e fondi
- I **rimborsi spese approvati e non ancora pagati** a fine anno contano come costo dell'anno della spesa e come debito verso i volontari. Non devi fare niente: quando li paghi, il debito si chiude.
- Come compaiono i **fondi per i rimborsi** lo scegli in **Impostazioni → Contabilità → Regole fiscali** (tre scelte con «valido dal»): cambia solo dove compaiono le cifre, **non il risultato dell'anno**. Fai decidere al commercialista. Vedi [Regole fiscali](guida:plugin-regole-fiscali).

## Anni chiusi
In un anno chiuso si **legge soltanto**: i prospetti sono quelli salvati alla chiusura.

Quello che qui si calcola **non scrive niente in prima nota**.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-partita-doppia-assestamento',
        'title' => 'Partita doppia: ratei, risconti e quote da incassare',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare** dal commercialista. Vedi [Partita doppia](guida:plugin-partita-doppia).

Nella scheda **Assestamento** scrivi le operazioni che **non muovono denaro**, per esempio una fattura che arriva l'anno dopo o la parte di un'assicurazione che riguarda l'anno prossimo. Non toccano la prima nota.

## Risconti proposti
Il programma propone da solo i movimenti dell'anno con **mese di competenza nell'anno dopo**. Controlla le caselle e premi **«Registra i risconti scelti»**; quelli già fatti sono segnati «già registrato».

## Una scrittura da modello
In **«Nuova scrittura da modello»** scegli il **Modello** (Fattura da ricevere, Fattura da emettere, Rateo attivo, Rateo passivo, Risconto attivo, Risconto passivo), il conto del costo o ricavo, l'**Importo €** e la **Data**, poi **«Registra la scrittura»**.

## Una scrittura libera
In **«Scrittura libera»** compili data, descrizione e fino a 6 righe con conto, dare e avere. Dare e avere devono coincidere e servono almeno 2 righe. Con la casella **«Stornala il primo giorno dell'anno dopo»** la scrittura si annulla da sola all'inizio dell'anno successivo.

Una scrittura sbagliata non si cancella: nell'elenco **«Scritture registrate»** premi **annulla**, e poi rifalla.

## Quote dei soci da incassare
Nel riquadro **«Quote dei soci da incassare»** compaiono i soci con almeno una presenza nell'anno e senza la tessera di quell'anno. Scegli il **conto del ricavo**, le caselle e la **«Quota da incassare €»**, poi **«Registra le quote scelte»**. Ogni quota passa da «da incassare» a «incassata in parte» o «incassata»; se il socio viene **sospeso perché non rinnova**, diventa una **perdita** da sola.

La data deve stare nell'anno fiscale e in un anno chiuso non si registra.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-partita-doppia-beni',
        'title' => 'Partita doppia: beni e ammortamenti',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare** dal commercialista. Vedi [Partita doppia](guida:plugin-partita-doppia).

La scheda **«Beni e ammortamenti»** tiene l'elenco dei beni dell'associazione e calcola l'ammortamento di ogni anno. Nella tabella vedi bene, acquisto, costo, aliquota, **«Quota dell'anno»**, fondo e residuo.

## Aggiungere un bene
In **«Nuovo bene»** indica Nome, **Tipo** (con la percentuale di partenza), eventualmente un'**aliquota** tua, il **Piano** (quote costanti o decrescenti sul residuo) e se il primo anno vale **metà**. In **«Da dove viene»** scegli:
- **una spesa della prima nota**: scegli la spesa;
- **ricevuto in dono**, o **comprato prima del primo anno in partita doppia**: indica data, costo o valore e l'ammortamento già fatto.

Poi premi **«Aggiungi il bene»**.

## Quando un bene esce
Sulla riga premi **Dismetti** e scrivi la data (non futura). Con **«Togli la dismissione»** torni indietro; **togli** elimina un bene scritto per sbaglio.

## Regole dei beni
L'amministratore, in **«Regole dei beni»**, sceglie fino a quale costo un bene va a costo dell'anno senza entrare nel registro (di partenza **516,46 €**) e come contare l'anno della dismissione.

Si scarica il registro in CSV. In un anno chiuso la scheda si legge soltanto.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'cedere-il-posto-a-un-evento',
        'title' => 'Cedere il posto a un evento a un\'altra persona',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

## Il socio
Se non puoi più venire, dalla tua prenotazione scegli **«Cedi il posto a un'altra persona»**. In **«Intesta a»** metti te stesso o una persona che gestisci (un minore, un tuo ospite), oppure scrivi un **nuovo ospite** con nome, cognome e cellulare. Premi **«Cedi il posto»**.

- Puoi farlo **finché l'evento non è iniziato**, anche per eventi a pagamento e dopo il termine per annullare.
- Serve la tessera valida. Se la prenotazione l'ha fatta un altro socio, va prima confermata.
- Chi riceve il posto non deve avere già una prenotazione per quella data.
- Se chi prende il posto ha un contributo più alto (per esempio un ospite), **paga la differenza**; se più basso, non c'è rimborso.

Quello che hai già pagato **resta valido**, e **la ricevuta resta a chi ha pagato**.

## La segreteria
In **Corsi ed eventi** apri l'evento, la data e, nella riga della persona, **«Cedi il posto a un'altra persona»**: scegli chi lo riceve e premi **«Cedi il posto»**. Si può fare anche a evento iniziato. Serve il permesso dell'area Corsi o Eventi.

Il pagamento già fatto passa alla nuova prenotazione con una nota «[posto ceduto da … a …]», ma **ricevuta e attestazione annuale restano a chi ha pagato**: chi riceve il posto non apre la ricevuta. Se il posto era prenotato e pagato da un altro socio, il pagante resta lui.

## Se poi la prenotazione si cancella
La restituzione va a **chi ha pagato**, non a chi ha ricevuto il posto. Per le cessioni già registrate il programma sistema da solo i casi certi, negli anni ancora aperti.

## Anni chiusi
Se un incasso del posto è in un **anno fiscale chiuso**, la cessione non si fa.

Il plugin non manda nessuna email per la cessione.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Corsi ed eventi', 'slug' => 'gestionale-cedere-il-posto',
        'title' => 'Cedere il posto a un evento a un\'altra persona',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile in: {piano_media}, {piano_grande}

## Il socio
In **Eventi** (area soci), sulla prenotazione, tocca **«Cedi il posto a un'altra persona»**. In **«A chi»** scegli una persona del tuo gruppo, **«Un ospite nuovo»** (nome, cognome, cellulare, email facoltativa) oppure **«Un altro socio»** (cognome e numero di tessera). Si cede a **una persona sola**, finché l'evento non è iniziato.

- Non si cede una prenotazione fatta da un altro socio e non ancora confermata, né una presa con un pacchetto o un listino: in quei casi scrivi alla segreteria.
- **Quanto hai già pagato resta valido.** Se chi prende il posto ha un contributo più alto, resta da pagare la differenza, **a carico tuo** se lo cedi a un'altra persona.
- L'altro socio riceve un'email e può confermare o togliersi dall'area soci.

## La segreteria
Nella data dell'evento, sulla riga della prenotazione, premi **«Cedi il posto»** e scegli la persona. Si può fare anche a evento iniziato. **La prima nota non cambia: la ricevuta resta a chi ha pagato.** Il biglietto QR di chi cede non vale più.

Non si cede un posto con la **presenza già registrata**, con un **pagamento online in corso** (riprova dopo mezz'ora) o preso con un **pacchetto di ingressi**: in quei casi annulla la prenotazione e rifalla.

Se poi si cancella con restituzione, lo storno va a chi ha pagato.
MD,
    ],
];
