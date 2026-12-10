<?php

// BOZZA, DA NON UNIRE finché il plugin con la pulizia manuale non è pubblicato (PR 1820 del plugin, in main ma non ancora uscita): avvisa la sessione Plugin.
return [
    [
        'topic' => 'altro', 'section' => 'Registri', 'slug' => 'eliminare-documenti-di-un-anno',
        'title' => 'Eliminare in blocco i documenti di un anno',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Se vuoi fare pulizia, puoi eliminare i documenti di un anno in una volta sola da **Registri → Documenti**. Ogni documento scelto viene cancellato **per sempre**, insieme al suo file.

## Trovare i documenti di un anno
In **Registri → Documenti** c'è il filtro per **anno**, che vedono tutti. Scegli l'anno e l'elenco si restringe ai documenti di quell'anno.

## Eliminare i documenti scelti
Solo l'**amministratore** vede le caselle di selezione e il pulsante **Elimina i documenti scelti…**.

1. **Scarica prima una copia di sicurezza** (vedi sotto).
2. Spunta i documenti da eliminare.
3. Premi **Elimina i documenti scelti…**: vedi l'elenco e il numero dei documenti.
4. Scrivi **ELIMINA** per confermare.

## Quello che non si sceglie in blocco
Alcuni documenti sono protetti: **verbali, assemblee, rendiconti e bilanci, libri sociali, prima nota, ricevute, fatture, scontrini e giustificativi**. Il programma li riconosce dalle parole che compaiono nella **categoria** o nel **titolo**, e non ti lascia sceglierli per l'eliminazione in blocco. Se un documento di questo tipo ha una categoria o un titolo diversi, non viene riconosciuto: guarda con attenzione l'elenco prima di confermare.

L'eliminazione di **un solo documento** dalla sua scheda funziona come prima.

## Cosa tenere presente
- **È definitivo**: documento e file non si recuperano.
- **Scarica prima una copia di sicurezza**: le copie già fatte contengono ancora i documenti, e sono l'unico modo per riaverli.
- Nel **registro delle azioni** resta solo il **numero** dei documenti eliminati.
- Le cancellazioni automatiche non cambiano.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Ingressi e comunicazioni', 'slug' => 'eliminare-destinatari-comunicazioni',
        'title' => 'Eliminare i destinatari delle comunicazioni vecchie',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Di ogni [comunicazione](guida:comunicazioni-a-gruppi) il programma conserva chi l'ha ricevuta. Se vuoi, puoi cancellare questi dati per le comunicazioni vecchie, **senza eliminare le comunicazioni**. Lo può fare solo l'**amministratore**, dalla pagina **Comunicazioni**, sotto lo storico.

## Come fare
1. **Scarica prima una copia di sicurezza** (vedi sotto).
2. In **Comunicazioni**, sotto lo storico, scegli la data in **«Finite prima del»**.
3. Guarda l'elenco delle comunicazioni interessate e i numeri.
4. Scrivi **ELIMINA** per confermare.

## Cosa si cancella e cosa resta
- **Si cancellano** i **nomi e le email** dei destinatari e, per gli SMS collegati, **nomi, numeri e testi**.
- **Restano** il testo della comunicazione e i totali.
- Le comunicazioni con **invii in corso o in coda** sono escluse.

Dopo la cancellazione **non vedi più chi ha ricevuto** quella comunicazione e **gli invii falliti non si possono riprovare**.

## Cosa tenere presente
- **È definitivo**: i dati cancellati non si recuperano.
- **Scarica prima una copia di sicurezza**: le copie già fatte contengono ancora i destinatari.
- Nel **registro delle azioni** resta solo il **numero**.
- Le cancellazioni automatiche non cambiano: i destinatari si cancellano da soli dopo **24 mesi**.
MD,
    ],
];
