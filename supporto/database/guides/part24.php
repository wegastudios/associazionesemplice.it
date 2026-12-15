<?php

// Guide del gestionale «Registri IVA» e «Regole fiscali»: BOZZA. Ferme finché la funzione Regole fiscali (fiscal_rules) non è accesa in produzione.
return [
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-registri-iva',
        'title' => 'Registri IVA e prospetto per il commercialista',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile con il pacchetto **Fiscale**, e solo se l'associazione ha la partita IVA tra i dati dell'ente.

I registri IVA raccolgono, periodo per periodo, quello che la prima nota già contiene: vendite, corrispettivi, acquisti e reverse charge. Niente viene mandato all'Agenzia delle Entrate da qui. La liquidazione e il versamento li segue il commercialista: il gestionale gli prepara i numeri.

Si apre da **Cassa e conti → Registri IVA**.

## Le impostazioni dell'anno
In alto scegli l'anno e, per quell'anno:
- **Liquidazione**: mensile o trimestrale. La trimestrale si comunica nella dichiarazione IVA e ha i suoi limiti: chiedi al commercialista.
- **Credito IVA di inizio anno**: si propone da solo dall'ultima liquidazione chiusa dell'anno prima, e lo puoi correggere.
- **Pro-rata dell'anno**: lascialo vuoto se non ne hai uno. Si applica all'IVA degli acquisti.

Quando l'anno ha una liquidazione chiusa, periodicità e credito non si cambiano più.

## I registri
Quattro schede, con il numero di righe di ogni periodo:
- **Vendite**: le fatture emesse dalla Fatturazione e le loro note di credito;
- **Corrispettivi**: gli altri incassi con l'aliquota, sommati per giorno e per aliquota, meno le restituzioni;
- **Acquisti**: le spese con l'aliquota. Conta l'IVA detraibile: tutta, oppure la percentuale scritta sulla spesa e il pro-rata;
- **Reverse charge**: le spese in reverse charge.

Le date sono quelle dei movimenti della prima nota. Ogni scheda si scarica in **CSV del periodo** o **CSV dell'anno**, e la pagina si stampa.

## Il prospetto per il commercialista
Sotto le impostazioni trovi **Prospetto per il commercialista**, una riga per periodo: IVA di vendite e corrispettivi, IVA degli acquisti, quanto arriva dal periodo prima e il saldo del periodo. Il saldo è un riepilogo da passare al commercialista, non un importo da versare: lo stesso vale per il file CSV.

**Chiudi** fissa i numeri del periodo, che restano com'erano anche se poi correggi dei movimenti (la riga ti avvisa che i movimenti sono cambiati). Si chiudono i periodi nell'ordine. **riapri** vale solo per l'ultimo periodo chiuso e ricalcola dai movimenti di oggi.

## Il promemoria in Bacheca
Per ogni periodo finito e ancora da chiudere, la Bacheca mostra un promemoria: chiudi il periodo e passa i registri al commercialista, con la data di scadenza. È un promemoria, mai un allarme: non c'è un «versata» da segnare, perché il versamento non passa dal gestionale. I periodi finiti prima del primo movimento con IVA dicono «nessun movimento con IVA»: niente promemoria e niente da chiudere. Se parti con un credito dall'anno prima, si comincia da gennaio.

Il promemoria si può spegnere, e si può cambiare quanti giorni prima della scadenza compare, dalla pagina [Regole fiscali](guida:gestionale-regole-fiscali).

## Il reverse charge a fine anno
Una spesa in reverse charge si registra senza IVA esposta: la sua IVA non è in prima nota. La trovi nell'elenco **Reverse charge**. Prima di chiudere il bilancio, registra a mano in prima nota l'IVA di quelle fatture, d'accordo con il commercialista. Alla chiusura dell'anno il gestionale te lo ricorda con un avviso.

## Se non vedi la pagina
- Senza partita IVA nei dati dell'ente la pagina dice che non ci sono registri da tenere.
- Senza il pacchetto Fiscale la voce non c'è nel menu.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-regole-fiscali',
        'title' => 'Regole fiscali: cosa puoi impostare e da quando',
        'body' => <<<'MD'
> Vale per il gestionale online.

Le leggi fiscali cambiano. Per questo soglie, percentuali, termini e regimi che il gestionale usa nei calcoli non sono scritti nel programma: li imposta l'associazione, da una data. La pagina **Regole fiscali** li raccoglie, per area (per esempio IVA, fatture, sport, secondo le funzioni che usi).

Si apre da **Cassa e conti → Regole fiscali**.

## Chi può cambiarle
- **Vedere** la pagina: chi vede la contabilità.
- **Cambiare** le regole: Titolare, Amministratore e Commercialista.

Chi presiede l'associazione le cambia con l'utenza di Titolare o Amministratore.

## Come si legge una regola
Per ogni regola vedi:
- il nome e **Oggi**, il valore che vale adesso;
- se è stato cambiato, anche il valore di legge di partenza («di legge …»);
- la **Fonte**, cioè la norma o la scelta del gestionale da cui parte il valore;
- lo storico delle scelte dell'associazione: «Dal 01/01/2027: …», con chi l'ha fatta e quando.

I valori di partenza sono quelli di legge alla data della fonte. Prima di cambiarli chiedi al commercialista.

## Cambiare una regola
1. Scrivi il **Nuovo valore** (un importo, una percentuale, un numero di giorni o di mesi, oppure Sì/No, secondo la regola).
2. Indica **Valido dal**: la data da cui vale.
3. Premi **Salva**.

Un cambio vale dalla data indicata e non tocca gli anni fiscali già chiusi: restano come sono stati fotografati. Puoi inserire anche una data futura, che compare come «da venire».

## Tornare al valore di legge
**Togli** sulla riga dello storico cancella quella scelta: da quel giorno torna a valere la regola precedente, e se non ce n'erano il valore di legge. Il gestionale chiede conferma.

## Il registro delle azioni
Ogni cambio resta nel registro delle azioni, con la regola, la data da cui vale e il nuovo valore, e con chi l'ha fatto e quando. Per i dati dei clienti che escono dal gestionale le scelte sono anche nel file **regole-fiscali.csv**.

## Il conto dei fondi per i rimborsi ai volontari
> Riguarda solo chi usa la partita doppia (Contabilità avanzata).

Un corso o un evento può destinare una parte di ogni pagamento al rimborso del volontario. A fine anno il gestionale registra in contabilità la parte messa da parte nell'anno, meno quella liberata. Nell'area **Fondi** della pagina Regole fiscali scegli in quale conto dello stato patrimoniale vanno:
- **Fondo**: B.3 Altri fondi per rischi e oneri, quella di partenza;
- **Debito**: D.12 Altri debiti;
- **Risconto**: E Ratei e risconti passivi.

Come funziona:
- Se non tocchi niente resti sul fondo (B.3), con le stesse scritture di prima.
- La scelta vale per gli **anni fiscali che finiscono dal giorno «Valido dal» in poi**. Con l'anno solare, «Valido dal» 1/6/2026 vale già per tutto il 2026; 1/1/2027 vale dal 2027.
- Se il conto cambia da un anno all'altro, **il saldo passa da solo al conto nuovo il primo giorno dell'anno**.
- **Gli anni chiusi non cambiano.**
- Cambia solo il conto: il risultato dell'anno resta uguale.
- La cambiano il titolare, l'amministratore e il commercialista; chi può solo vedere la contabilità la legge e basta.

Il valore di partenza è ancora da far controllare ai nostri consulenti: decidi con il tuo commercialista quale conto usare.

## Il costo e la parte liberata dei fondi
> Riguarda solo chi usa la partita doppia (Contabilità avanzata).

Sempre nell'area **Fondi** ci sono altre due scelte, che dicono in quale voce del rendiconto gestionale (Mod. B) vanno le somme dei fondi.

**Costo della parte messa da parte**
- **A.6 Accantonamenti per rischi ed oneri**: quella di partenza.
- **In meno dai proventi da cui viene la somma**: per esempio, per la parte di una quota di corso si riduce il provento del corso. Le somme messe da parte a mano non vengono da un incasso: restano in A.6.

**Parte liberata** (per esempio quando un socio disdice e la sua parte torna disponibile)
- **In meno dalla voce usata per metterla da parte**: quella di partenza.
- **A.10 Altri ricavi, rendite e proventi**.

Come funziona:
- Se non tocchi niente le scritture restano quelle di prima.
- Come per il conto, la scelta vale per gli **anni fiscali che finiscono dal giorno «Valido dal» in poi**, e **gli anni chiusi non cambiano**.
- Cambia solo la voce del rendiconto: il saldo dei fondi e il risultato dell'anno restano uguali.
- I rimborsi pagati oltre la somma messa da parte sono un costo vero e restano in A.6.
- Le cambiano il titolare, l'amministratore e il commercialista.

Anche questi valori di partenza sono da far controllare ai nostri consulenti: decidi con il tuo commercialista.

## Regime L. 398: il limite e gli avvisi
> Riguarda solo chi usa la pagina **Regime L.398**.

Nella pagina Regole fiscali, area **Regime L.398**, ci sono tre importi:
- **Limite dei proventi commerciali dell'anno**: di partenza 400.000 € (L. 398/1991 art. 1 c. 1). Superato il limite, il gestionale avvisa che il regime cessa dal mese dopo: la decisione resta del commercialista.
- **Avviso che si può chiudere**: di partenza dai 300.000 €. È una scelta del gestionale, non di legge.
- **Avviso che resta fino a fine anno**: di partenza dai 380.000 €. Anche questa è una scelta del gestionale.

Per ogni anno solare vale la scelta in vigore al 31 dicembre: se cambi il limite a metà anno, conta per tutto quell'anno. L'anno prima resta con le sue soglie. Gli avvisi della Bacheca e la pagina Regime L.398 mostrano gli importi scelti.

## Un esempio: il promemoria dell'IVA
Nell'area IVA trovi due regole sui [Registri IVA](guida:gestionale-registri-iva): il promemoria in Bacheca dei periodi da chiudere (Sì o No) e i giorni di anticipo con cui compare. Cambiale se il tuo commercialista preferisce un altro anticipo.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-cinque-per-mille',
        'title' => 'Il 5 per mille: contributi, rendiconto, trasmissione e pubblicazione',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile con il pacchetto **Fiscale**.

La pagina **5 per mille** tiene insieme il messaggio per chiedere la firma ai soci, i contributi ricevuti e le scadenze del rendiconto sull'utilizzo. Si apre da **Cassa e conti → 5 per mille**.

## Chiedere il 5 per mille ai soci
In alto trovi il testo da dare ai soci, con la denominazione e il codice fiscale dell'associazione: **Copia il testo** e incollalo dove ti serve. Chi può cambiare le impostazioni dell'ente può scrivere un **proprio messaggio** (vuoto vuol dire quello standard; si possono usare {associazione} e {codice_fiscale}).

Se nei dati dell'ente manca il codice fiscale, la pagina lo segnala: senza, non si può chiedere il 5 per mille.

## Registrare un contributo
In **Registra un contributo** indica l'anno di imposta, l'importo, le scelte (se le conosci) e la data di accredito. L'incasso va registrato anche in prima nota, come entrata.

## Rendiconto, trasmissione, pubblicazione
Ogni contributo ha la sua scheda con le date da rispettare:
1. **Rendiconto**: la scheda indica entro quando redigerlo. Con **Registra il rendiconto** scrivi la data e come è stato usato il contributo.
2. **Trasmissione**, quando è dovuta: si fa dalla piattaforma **servizi.lavoro.gov.it**, non dal gestionale. Qui la segni con **Segna come trasmesso**, indicando il giorno.
3. **Pubblicazione** sul sito dell'associazione: con **Segna come pubblicato** scrivi la data e, se vuoi, l'indirizzo della pagina.

La scheda mostra lo stato e le date limite di ogni passo.

## I promemoria in Bacheca
La Bacheca ricorda il rendiconto da fare, la trasmissione (e dove farla) e la pubblicazione. I promemoria sono accesi di partenza; chi può cambiare le impostazioni dell'ente li spegne con **Promemoria delle scadenze in Bacheca**, per esempio se l'associazione non aderisce al 5 per mille.

## Cosa puoi impostare dalle Regole fiscali
Nella pagina [Regole fiscali](guida:gestionale-regole-fiscali), area **5 per mille**, l'associazione può adeguare, da una data:
- i mesi dall'accredito per redigere il rendiconto;
- il contributo da cui il rendiconto si trasmette;
- i giorni dopo la scadenza del rendiconto per trasmetterlo;
- se pubblicare il rendiconto sul sito (lo decide il commercialista);
- i giorni dopo la trasmissione per pubblicarlo.

Se spegni la pubblicazione, spariscono i promemoria di pubblicazione e il modulo **Pubblicato il**: dal momento in cui la regola è spenta, quel passo non compare più.

Prima di cambiare una regola chiedi al commercialista.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-cespiti-e-ammortamenti',
        'title' => 'Cespiti e ammortamenti: beni, dono e dismissione',
        'body' => <<<'MD'
> Vale per il gestionale online. Disponibile con il pacchetto **Contabilità avanzata**, nella partita doppia.

I cespiti sono i beni che durano più anni: un computer, un'attrezzatura, un arredo. La spesa va sul conto del bene e il costo entra un po' per anno, con la quota di ammortamento che il gestionale scrive da sola all'ultimo giorno dell'anno. Le aliquote proposte vengono dai coefficienti ministeriali: fai controllare le scelte al commercialista.

Si apre da **Cassa e conti → Partita doppia**, scheda **Cespiti**.

## Aggiungere un bene
Con **Aggiungi un bene** indichi nome, tipo (l'aliquota si propone da sola e si può cambiare), se la metà quota vale per il primo anno, il piano di ammortamento (quote costanti o decrescenti) e il conto degli ammortamenti. Poi scegli come è arrivato il bene:
- **Comprato da quando usi il gestionale**: scegli la spesa della prima nota con cui l'hai comprato. Il costo è quello della spesa.
- **Comprato prima di usare il gestionale**: scrivi data d'acquisto, costo e l'ammortamento già fatto.
- **Ricevuto in dono**: spunta «Ricevuto in dono». Non c'è una spesa: il bene entra al **valore normale**, nel giorno in cui l'hai ricevuto, e il provento corrispondente va tra le erogazioni liberali. Scrivi il valore normale al posto del costo. Un bene ricevuto in dono prima di usare il gestionale si scrive come bene di prima, con l'ammortamento già fatto.

Nel registro il bene ricevuto in dono è indicato con «ricevuto in dono».

## Quando un bene viene dismesso
Sulla riga del bene scrivi la data e premi **Dismetti**. Nell'anno della dismissione la quota di ammortamento arriva fino alla data indicata; poi il valore residuo esce dal registro tra gli oneri. **togli la dismissione** annulla l'operazione.

Se il bene è venduto, registra l'incasso in prima nota. La plusvalenza o la minusvalenza le indica il commercialista e si scrivono a mano con una scrittura libera.

Se l'associazione, d'accordo con il commercialista, preferisce non fare la quota nell'anno della dismissione, lo imposta nella pagina [Regole fiscali](guida:gestionale-regole-fiscali), area **Beni e ammortamenti**. Quando la regola è spenta, la riga del bene lo ricorda: «Anno della dismissione: niente quota di ammortamento».

## Quando non serve il registro
I beni di piccolo valore vanno tutti a costo dell'anno e non entrano nel registro: la soglia si legge e si cambia nella parte **Beni di piccolo valore** della stessa scheda, solo se te lo indica il commercialista.

## Anni chiusi
Le scelte si fanno nell'anno aperto: in un anno fiscale chiuso il registro non si modifica.
MD,
    ],
];
