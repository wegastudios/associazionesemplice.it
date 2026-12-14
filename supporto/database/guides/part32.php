<?php

// BOZZA (esce col plugin): funzioni del plugin prese dal gestionale (PR plugin 1935-1954), testi verificati sul codice di main il 14/12/2026.
// I percorsi di menu di queste sei pagine sono quelli della PR 1970 del plugin (in main).
return [
    [
        'topic' => 'soci-e-tessere', 'section' => 'Soci', 'slug' => 'plugin-tessera-senza-incasso-e-sospensione',
        'title' => 'Tessera senza incasso e sospensione automatica',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

## Tessera senza incasso
In **Rubrica soci** apri la scheda del socio, riquadro **Tessera e iscrizione**. Scegli l'**Anno della tessera**, scrivi il **«Motivo (per attivarla senza incasso)»** e premi **Attiva la tessera**. Il motivo è obbligatorio e finisce nel registro delle azioni. Per **Togli la tessera** non serve.

Serve il permesso sui soci. Se invece i soldi sono arrivati, registra l'incasso: la tessera si attiva da sola e il movimento entra in prima nota.

## Sospensione automatica
In **Impostazioni → Limiti e soglie**, gruppo **Soci e scadenze** (solo amministratori): **«Sospendere da soli, ogni notte, i soci che non rinnovano»**. È **spenta di partenza**.

Sospende chi ha la tessera scaduta da più dei mesi indicati in **«Mesi di tessera scaduta prima di proporre la sospensione»** (di partenza **8**). I soci fondatori sono esclusi, e chi non ha mai avuto una tessera non viene sospeso. Per riattivare usa **«Riattiva il socio»**.
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'plugin-archiviare-corsi-ed-eventi',
        'title' => 'Archiviare un corso o un evento finito',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Apri l'attività da **Corsi ed eventi**, riquadro **Archivia**, e premi **«Archivia l'attività»**. Per tornare indietro: **«Riporta attiva»**. Serve il permesso Corsi o Eventi, secondo il tipo.

L'attività archiviata va in fondo all'elenco con la scritta **«(archiviata)»** e resta consultabile con iscritti, prenotazioni e incassi: le quote già dovute si possono ancora incassare. Non accetta nuove iscrizioni né prenotazioni e non compare nelle pagine pubbliche, nel calendario e nei promemoria delle prenotazioni.
MD,
    ],
    [
        'topic' => 'installazione', 'section' => 'Manutenzione', 'slug' => 'plugin-copia-leggibile-per-anno',
        'title' => 'Scaricare una copia leggibile di un anno',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Apri **Anni fiscali** (nella versione gratuita sotto **Cassa**, con il Pro sotto **Contabilità**) e sulla riga dell'anno premi **«Copia completa (ZIP)»**. Solo amministratori.

Dentro trovi:
- la prima nota in CSV e gli allegati dei movimenti;
- i documenti e i verbali dell'anno, con le copie firmate;
- il file **LEGGIMI.txt**, che elenca anche i file che non si sono potuti leggere;
- con {piano_contabile} e {piano_fiscale} le ricevute; con {piano_fiscale} anche il rendiconto in PDF.

Non contiene il libro soci e **i file non sono cifrati**: conservali in un posto sicuro. Non sostituisce la copia di sicurezza.
MD,
    ],
    [
        'topic' => 'installazione', 'section' => 'Primi passi', 'slug' => 'plugin-collaboratori-sola-lettura-e-ruoli',
        'title' => 'Dipendenti: sola lettura e ruoli con nome',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

In **Rubrica soci → Dipendenti** (amministratori, presidente e vicepresidente), nella scheda del dipendente scegli il **Ruolo** oppure spunta **Sola lettura**: la persona apre e scarica quello che le sue aree permettono, ma non salva niente.

In **«Ruoli dell'associazione»** puoi creare fino a 30 ruoli con un nome (per esempio «Istruttore»). C'è già **«Commercialista o revisore (sola lettura)»**, che non si modifica. Se assegni un ruolo valgono le sue aree e la sua sola lettura, non le caselle della scheda. I ruoli creati sono nella copia di sicurezza.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'plugin-domande-sui-dati-con-ai',
        'title' => 'Fare domande sui dati con la tua AI',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

La funzione è **spenta di partenza**.

1. Apri **Strumenti → Domande sui dati**.
2. Un amministratore, nel riquadro **«Chiave dell'associazione»**, spunta **Accese**, sceglie il **Fornitore** (Anthropic, OpenAI, Gemini o Mistral), inserisce la **Chiave** e salva. Con **«Togli la chiave»** le spegni.

Gli eventuali costi li paga l'associazione al fornitore. All'AI vanno la tua domanda e l'elenco dei dati che il programma sa calcolare, **mai i dati**: non scrivere nomi di persone nella domanda.

Puoi chiedere di soci (attivi, nuovi, per tipo), entrate e uscite (totali e per voce) e numero di corsi ed eventi, secondo i tuoi permessi. Nella suddivisione dei soci per tipo i valori da 1 a 4 si leggono «meno di 5». Le domande arrivano a 300 caratteri; restano le ultime 30 per 90 giorni, visibili solo a te.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-trasparenza-contributi-pubblici',
        'title' => 'Trasparenza dei contributi pubblici',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** La accende l'amministratore. Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Si apre da **Contabilità → Riepilogo**, riquadro **«Adempimenti»**: da spenta c'è la scritta «Spenta: si accende dalla sua pagina.»; clicca il nome, e nella pagina metti la spunta. Il collegamento lo vedono amministratori e dipendenti con l'area Fondi.

1. Spunta **«Accendi il promemoria della trasparenza»**.
2. Scegli le **«Voci d'entrata dei contributi pubblici»** e salva.

Il totale è per **anno solare**, per cassa, al netto delle restituzioni. Dalla soglia (di partenza **10.000 €**) il termine per pubblicare è il **30 giugno dell'anno dopo**: l'avviso compare 60 giorni prima e diventa rosso dopo la scadenza. A pubblicazione fatta scrivi la data in **«Pubblicato sul sito il»** e salva.

Le soglie si cambiano in [Regole fiscali](guida:plugin-regole-fiscali).
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-relazione-di-missione',
        'title' => 'Relazione di missione (Mod. C)',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** La accende l'amministratore. Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Si apre da **Contabilità → Riepilogo**, riquadro **«Adempimenti»**: da spenta c'è la scritta «Spenta: si accende dalla sua pagina.»; clicca il nome, e nella pagina metti la spunta. Il collegamento lo vedono amministratori e dipendenti con l'area Fondi.

Serve agli enti del Terzo settore con bilancio per competenza. Spunta **«Usa la relazione di missione»**: trovi i **24 punti del Mod. C**, con un testo per ogni punto e per ogni anno fiscale. Salva con **«Salva la relazione»**. La relazione di un anno chiuso non si modifica. Non c'è esportazione né PDF.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-prospetto-legge-398',
        'title' => 'Prospetto Legge 398',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** La accende l'amministratore. Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Si apre da **Contabilità → Riepilogo**, riquadro **«Adempimenti»**: da spenta c'è la scritta «Spenta: si accende dalla sua pagina.»; clicca il nome, e nella pagina metti la spunta. Il collegamento lo vedono amministratori e dipendenti con l'area Fondi.

1. Spunta **«Accendi il prospetto della L. 398»** e indica **«In regime dal»** (serve la partita IVA).
2. Scegli il **Tipo di provento** di ogni voce d'entrata (commerciale, sponsorizzazione, diritti radio-TV): **senza, il totale resta zero**.

Gli importi sono per **anno solare**, al netto dell'IVA. Ci sono avvisi a **300.000 €** (si può chiudere per l'anno), a **380.000 €** e oltre i **400.000 €** (il regime cessa dal mese dopo): sono solo avvisi. Per ogni trimestre segni **«Versato il»**. Con **«Esporta CSV»** scarichi il prospetto. Non calcola la detrazione forfettaria, l'IVA da versare né il reddito.

Le soglie si cambiano in [Regole fiscali](guida:plugin-regole-fiscali).
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'plugin-registri-iva',
        'title' => 'Registri IVA e riepilogo periodico',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** La accende l'amministratore. Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

Si apre da **Contabilità → Riepilogo**, riquadro **«Adempimenti»**: da spenta c'è la scritta «Spenta: si accende dalla sua pagina.»; clicca il nome, e nella pagina metti la spunta. Il collegamento lo vedono amministratori e dipendenti con l'area Fondi.

Servono a chi ha la partita IVA (va indicata nelle impostazioni). Spunta **«Usa i registri IVA»** e imposta **Periodicità**, **credito di partenza** e **pro-rata**.

- Si leggono solo i movimenti con un'aliquota.
- Un incasso è **fattura emessa** se il riferimento del documento comincia con «FE» o «Fatt»; gli altri sono corrispettivi. Una spesa che comincia con «FE» è una nota di credito.
- Le liquidazioni si chiudono in ordine, a periodo finito; si può riaprire solo l'ultima, e si segna la data **«versato il»**.
- Con **«Esporta CSV»** scarichi i dati.

Non gestisce l'inversione contabile né le spese a uso promiscuo. **La liquidazione dell'IVA resta del commercialista.**
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'plugin-rimborsi-forfettari-volontari-sportivi',
        'title' => 'Rimborsi forfettari ai volontari sportivi',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

> **Funzione spenta di partenza, da far controllare.** La accende l'amministratore. Prima di usarla chiedi al commercialista o al consulente che segue la tua associazione.

La pagina si apre da **Affiliazioni**, con il collegamento in cima. Lo vedono amministratori e dipendenti con l'area Rimborsi.

Spunta **«Usa il registro dei rimborsi forfettari»**. Serve il permesso sui rimborsi. Per ogni rimborso l'**evento è obbligatorio**, la delibera è facoltativa. Quando il totale del mese di una persona supera il tetto (di partenza **400 €**) il programma **avvisa, ma non blocca**.

Questi rimborsi **non entrano in prima nota**. Se elimini o anonimizzi la persona, si cancellano. Le soglie si cambiano in [Regole fiscali](guida:plugin-regole-fiscali).
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'plugin-lavoro-sportivo',
        'title' => 'Lavoro sportivo: rapporti e compensi',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

> **Funzione spenta di partenza, da far controllare** dal consulente del lavoro e dal commercialista. La accende l'amministratore con **«Usa il lavoro sportivo»**. Serve il permesso sui rimborsi.

La pagina si apre da **Affiliazioni**, con il collegamento in cima. Lo vedono amministratori e dipendenti con l'area Rimborsi.

- I **rapporti**, con la comunicazione al **RASD** entro il 30 del mese successivo (o l'ultimo giorno, se il mese è più corto): poi premi **«Segna fatta»**.
- I **compensi**, con la base contributiva oltre i **5.000 €** e la **ritenuta del 20% solo sulla parte oltre i 15.000 €**, con il netto.
- L'**autodichiarazione** degli altri incarichi, con la data della firma.
- Il **riepilogo per persona**.

**Non calcola le aliquote INPS e non scrive in prima nota.** I dati si cancellano insieme alla persona. Le soglie si cambiano in [Regole fiscali](guida:plugin-regole-fiscali).
MD,
    ],
];
