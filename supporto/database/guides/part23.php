<?php

// Guida del gestionale «Spese documentate e fondi»: ferma finché la funzione (SAAS_FUND_WATCH) non è accesa in produzione.
return [
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-spese-documentate-e-fondi',
        'title' => 'Spese documentate e fondi: attribuzione e quadratura',
> Vale per il gestionale online. Disponibile con il pacchetto **Fiscale** («Spese ai fondi e quadratura»).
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
- **«Chiusura dell'anno con rimborsi non documentati»**, di partenza 3;
- **«Tolleranza nel confronto tra rimborsi e spese»**, 1,00 €;
- avviso in Bacheca;
- mesi dell'avviso di fine anno;
- promemoria email alla segreteria, spento di partenza.
MD,
    ],
];
