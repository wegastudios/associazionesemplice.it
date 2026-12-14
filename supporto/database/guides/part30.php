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

Le durate di conservazione le decidono i professionisti che seguono la tua associazione; il programma ti dà gli strumenti.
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
- Le cancellazioni automatiche continuano: i destinatari si cancellano da soli dopo il tempo che scegli (vedi sotto).

## Quanto si conserva l'elenco dei destinatari
In **Comunicazioni**, sotto **«Cancella i destinatari delle comunicazioni finite»**, l'amministratore imposta **«Quanto si conserva l'elenco dei destinatari»**: **da 1 a 120 mesi**, di partenza **24**. Passati quei mesi dalla fine dell'invio, un lavoro notturno cancella **nomi, email e numeri**; il testo e i totali restano.

Se **riduci** i mesi, la notte dopo si cancellano anche gli elenchi che erano già più vecchi del nuovo tempo.

Le durate di conservazione le decidono i professionisti che seguono la tua associazione; il programma ti dà gli strumenti.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'eliminare-certificati-medici-scaduti',
        'title' => 'Eliminare i certificati medici scaduti o sostituiti',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Se vuoi fare pulizia senza aspettare la [cancellazione automatica](guida:certificati-medici-quanto-si-conservano), puoi eliminare in una volta i certificati medici scaduti o sostituiti. Lo può fare solo l'**amministratore**. Il certificato e il suo file si cancellano **per sempre**.

## Come fare
1. **Scarica prima una copia di sicurezza** (vedi sotto).
2. Vai in **Certificati medici → Impostazioni** e premi **Elimina certificati scaduti o sostituiti…**.
3. Scegli il filtro **«Con scadenza prima del»**.
4. Controlla l'elenco: le caselle **non sono mai già spuntate**, scegli tu quali eliminare.
5. Leggi il riepilogo e scrivi **ELIMINA** per confermare.

## Quali certificati compaiono
Un certificato scaduto o sostituito compare **subito se l'anno fiscale in cui ha smesso di servire è chiuso**, altrimenti **dopo 12 mesi**. Gli anni prima del primo anno fiscale del programma contano come chiusi.

## Cosa non compare tra quelli da eliminare
- I certificati di chi è **iscritto o prenotato ad attività che lo chiedono**, se non ne ha uno più recente.
- I certificati con **«Tienilo ancora 12 mesi»**.

## I certificati sostituiti
La nuova impostazione **«Certificati sostituiti»** dice **quanti giorni dopo l'inizio del certificato nuovo** si cancella quello vecchio. Di partenza sono **30 giorni**; puoi scegliere da **1 a 3650**. Nella cancellazione automatica questi giorni valgono solo negli anni chiusi: vedi [Certificati medici: quanto si conservano](guida:certificati-medici-quanto-si-conservano). I mesi dopo cui si cancellano i certificati scaduti si potevano già impostare.

La documentazione su infortuni, risarcimenti e simili la conserva l'ente, sotto la responsabilità di chi lo rappresenta.

## Cosa tenere presente
- **È definitivo**: riga e file non si recuperano.
- **Scarica prima una copia di sicurezza**: le copie già fatte contengono ancora i certificati.
- Nel **registro delle azioni** resta solo il **numero**, nessun nome.

Le durate di conservazione le decidono i professionisti che seguono la tua associazione; il programma ti dà gli strumenti.
MD,
    ],
    [
        'topic' => 'altro', 'section' => 'Privacy e dati personali', 'slug' => 'anonimizzare-gli-ex-soci-in-blocco',
        'title' => 'Anonimizzare più ex soci in una volta',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Per [anonimizzare un ex socio](guida:anonimizzare-un-ex-socio-e-scaricare-i-dati) non serve farlo una persona alla volta: lo puoi fare per più persone insieme, con gli stessi controlli dell'anonimizzazione singola.

## Come fare
1. **Scarica prima una copia di sicurezza** (vedi sotto).
2. Vai in **Impostazioni → Privacy e regolamento → «Ex soci da anonimizzare»**.
3. Spunta le caselle accanto ai nomi, oppure premi **«Seleziona tutte»**.
4. Premi **«Anonimizza le persone scelte…»**, leggi il riepilogo e scrivi **ELIMINA** per confermare.

## Cosa resta fuori
I **soci fondatori non usciti** non si scelgono qui: si anonimizzano **solo uno per uno**, dalla loro scheda.

## Chi non è ancora un ex socio
Chi ha una **tessera in un anno fiscale non chiuso** non è ancora un ex socio: **non si anonimizza**, né in blocco né dalla scheda. Il messaggio dice «potrai renderlo anonimo dopo la chiusura dell'anno». Gli anni prima del primo anno fiscale del programma contano come chiusi.

## Cosa succede al libro soci
Negli **anni fiscali chiusi** il nome nel libro soci **resta**. I **movimenti** e le **ricevute** restano.

Per un socio di un anno non chiuso vedi [Eliminare una persona](guida:eliminare-una-persona).

## Cosa tenere presente
- **È definitivo**: i dati personali non si recuperano.
- **Scarica prima una copia di sicurezza**: le copie già fatte contengono ancora i dati.
- Nel **registro delle azioni** non resta nessun nome.

Le durate di conservazione le decidono i professionisti che seguono la tua associazione; il programma ti dà gli strumenti.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-regole-fiscali',
        'title' => 'Regole fiscali: i limiti che puoi impostare nel plugin',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

In **Impostazioni → Contabilità → Regole fiscali** l'**amministratore** vede i limiti che il programma usa, e può cambiarli. I valori di partenza sono quelli di legge: **chiedi al commercialista** prima di cambiarli.

## Le regole

| Regola | Valore di partenza | Fonte | Quale data conta |
|---|---|---|---|
| Autocertificazione dei rimborsi ai volontari: massimo al giorno | 10 € | D.Lgs. 117/2017, art. 17 c. 4 | la data della spesa |
| Autocertificazione dei rimborsi ai volontari: massimo al mese | 150 € | D.Lgs. 117/2017, art. 17 c. 4 | la data della spesa |
| 5 per mille (con {piano_fiscale}): mesi dall'accredito per redigere il rendiconto | 12 | D.P.C.M. 23/7/2020, art. 16 c. 1 | la data dell'accredito |

## Cosa vedi per ogni regola
- il valore di oggi;
- il valore di legge con la sua fonte;
- lo **storico** dei cambi;
- il campo per il **nuovo valore**, con **«valido dal»**;
- **«Torna al valore di legge da oggi»**, quando il valore è stato cambiato.

## Da sapere
- I giorni degli **anni fiscali chiusi** non si possono scegliere.
- Ogni cambio finisce nel **registro delle azioni**.
- L'autocertificazione dei [rimborsi ai volontari](guida:rimborsi-ai-volontari) mostra i limiti che hai scelto, e la pagina del [5 per mille](guida:cinque-per-mille) mostra i mesi scelti.
MD,
    ],
];
