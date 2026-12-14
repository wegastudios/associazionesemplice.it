<?php

// BOZZA (esce col plugin): funzioni del plugin prese dal gestionale (PR plugin 1935-1954). Da controllare quando le PR sono unite.
return [
    [
        'topic' => 'soci-e-tessere', 'section' => 'Soci', 'slug' => 'plugin-tessera-senza-incasso-e-sospensione',
        'title' => 'Tessera senza incasso e sospensione automatica',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

## Tessera senza incasso
In **Persone**, nella scheda della persona, sezione **Tessera**: per segnare una tessera senza incasso (un omaggio, o una quota pagata in altro modo) devi **scrivere il motivo**, che resta nel registro.

## Sospensione automatica
In **Impostazioni → Soci**. È **spenta di partenza**. Se la accendi, ogni notte chi non ha rinnovato passa a **«sospeso»** dopo i giorni che hai scelto.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'plugin-archiviare-corsi-ed-eventi',
        'title' => 'Archiviare un corso o un evento finito',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

In **Corsi** o **Eventi** usa **Archivia**. Un corso o evento archiviato **sparisce dagli elenchi di tutti i giorni** ma resta nei registri e nei rendiconti. Puoi **ripristinarlo**.
MD,
    ],
    [
        'topic' => 'installazione', 'section' => 'Manutenzione', 'slug' => 'plugin-copia-leggibile-per-anno',
        'title' => 'Scaricare una copia leggibile di un anno',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

In **Strumenti → Copia di sicurezza** puoi scaricare un archivio **ZIP** con i dati di un anno in file **CSV e PDF**, che si aprono senza il programma.

Non sostituisce la copia di sicurezza, che serve a ripristinare il sito.
MD,
    ],
    [
        'topic' => 'installazione', 'section' => 'Primi passi', 'slug' => 'plugin-collaboratori-sola-lettura-e-ruoli',
        'title' => 'Collaboratori: sola lettura e ruoli con nome',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

In **Impostazioni → Collaboratori**:

- un collaboratore può avere l'accesso in **sola lettura**;
- l'ente può creare **ruoli con un nome** (per esempio «Segreteria») con i permessi scelti.

I ruoli sono compresi nella copia di sicurezza.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'plugin-domande-sui-dati-con-ai',
        'title' => 'Fare domande sui dati con la tua AI',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

La funzione è **spenta di partenza**. Si usa **una chiave dell'ente** (Anthropic, OpenAI, Gemini o Mistral).

- All'AI va **solo la domanda**, non i dati delle persone: i numeri li calcola il plugin.
- I gruppi con **meno di 5 persone** si mostrano come «meno di 5».
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-trasparenza-contributi-pubblici',
        'title' => 'Trasparenza dei contributi pubblici',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

La funzione somma i **contributi pubblici dell'anno** nelle categorie che scegli. Sopra la soglia (di partenza **10.000 €**) ricorda la pubblicazione **entro il 30 giugno**. Soglia e scadenza sono [Regole fiscali](guida:plugin-regole-fiscali) dell'ente.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-relazione-di-missione',
        'title' => 'Relazione di missione (Mod. C)',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Trovi le **24 sezioni del Mod. C**, con suggerimenti per scriverle. La relazione di un **anno chiuso** non si modifica.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-prospetto-legge-398',
        'title' => 'Prospetto Legge 398',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Il prospetto conta i **proventi commerciali** rispetto al limite di **400.000 €**, avvisa quando ti avvicini e ricorda i **versamenti trimestrali**. Si esporta in CSV.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-registri-iva',
        'title' => 'Registri IVA e riepilogo periodico',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Ci sono i registri **vendite, corrispettivi e acquisti**, con un riepilogo **mensile o trimestrale indicativo**. **La liquidazione dell'IVA resta del commercialista.**
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'plugin-rimborsi-forfettari-volontari-sportivi',
        'title' => 'Rimborsi forfettari ai volontari sportivi',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Il registro tiene i rimborsi con **evento e delibera**. Quando il totale del mese di una persona supera il tetto (di partenza **400 €**) il programma **avvisa, ma non blocca**.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'plugin-lavoro-sportivo',
        'title' => 'Lavoro sportivo: rapporti e compensi',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

- I **rapporti**, con la scadenza della comunicazione al **RASD**.
- I **compensi**, con la base contributiva oltre i **5.000 €** e imponibile e ritenuta oltre i **15.000 €** (contando anche gli altri incarichi dichiarati).
- Il **riepilogo per persona**.

**Non calcola le aliquote INPS e non scrive in prima nota.**
MD,
    ],
];
