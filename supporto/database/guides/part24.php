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
Per ogni periodo finito e ancora da chiudere, la Bacheca mostra un promemoria: chiudi il periodo e passa i registri al commercialista, con la data di scadenza. È un promemoria, mai un allarme: non c'è un «versata» da segnare, perché il versamento non passa dal gestionale.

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

## Un esempio: il promemoria dell'IVA
Nell'area IVA trovi due regole sui [Registri IVA](guida:gestionale-registri-iva): il promemoria in Bacheca dei periodi da chiudere (Sì o No) e i giorni di anticipo con cui compare. Cambiale se il tuo commercialista preferisce un altro anticipo.
MD,
    ],
];
