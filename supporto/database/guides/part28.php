<?php

// Guida del gestionale «Sito»: BOZZA, DA NON PUBBLICARE finché Luca non dà il sì (il Sito è in prova, non in vendita; nessuna data da promettere).
return [
    [
        'topic' => 'gestionale', 'section' => 'Sito', 'slug' => 'gestionale-sito-dell-associazione',
        'title' => 'Il sito dell\'associazione: crearlo, scriverlo con l\'AI e pubblicarlo',
        'body' => <<<'MD'
> Vale per il gestionale online. Il Sito è una funzione aggiunta a parte, accesa ente per ente: finché non è accesa per la tua associazione la voce **Sito** non compare e l'indirizzo del sito non risponde.

Con il Sito l'associazione ha una vetrina sul web scritta con l'aiuto dell'AI a partire da poche domande. Dopo, i testi e le immagini si modificano a mano. Gli eventi e i corsi pubblici del gestionale compaiono da soli.

## Dove si trova
Nel gestionale, menu **Sito**. Lo vede chi può modificare le impostazioni dell'ente.

## Dalla creazione alla pubblicazione
1. **Crea il sito**: nome interno, tipo di ente (APS, ASD, ODV) e nome dell'indirizzo, da 3 a 63 caratteri tra lettere minuscole, numeri e trattini. Quanti siti puoi avere dipende dal piano.
2. **Rispondi al questionario**: slogan, storia, cosa fate, a chi vi rivolgete, tono, più una o due domande del tipo di ente. Poi premi **Scrivi o riscrivi il sito**. Il lavoro parte in coda e richiede pochi minuti: l'editor mostra «Sto scrivendo…» e si aggiorna da solo. Si scrive un sito alla volta per ente; se qualcosa non va compare il motivo e la riscrittura non viene contata.
3. **Modifica a mano** testi e immagini. Con **Non riscrivere con l'AI** una sezione resta com'è anche alle riscritture successive.
4. **Pubblica**: il gestionale salva una copia numerata del sito (si tengono le ultime 30).
5. **Ritira dal pubblico** se vuoi toglierlo: il sito risponde «non trovato», ma bozza e versioni restano. Per tornare indietro **riporta in bozza** una versione vecchia e poi pubblica.

## Il percorso guidato (siti nuovi)
Sui siti creati dopo il rilascio, in cima all'editor compare la scheda **«Costruiamo il sito a tappe»**, con quattro tappe: 1. Colori, 2. Schema di prova, 3. Blocchi, 4. Materiali. I siti già esistenti non ce l'hanno. **«Preferisco l'editor completo»** la toglie, per quel sito, e resta l'editor di sempre.

1. **Colori e logo** (scheda **«Colori del sito»**): scegli una palette già controllata per la leggibilità (Mare, Bosco, Terra, Viola) oppure **«Colore ufficiale»**, con selettore o codice, e **«Usa questo colore»**. Se il colore è troppo chiaro per leggere il testo, viene scurito il minimo necessario e vedi il colore salvato; **«Torna ai colori della palette»** annulla. Con **«Logo dell'associazione»** carichi un'immagine (JPEG, PNG, GIF o WebP) che compare nell'intestazione; **«Togli il logo»** la toglie. Dal logo ti vengono proposti fino a 5 **«Colori trovati nel tuo logo»** (bianchi, neri e grigi esclusi): un clic e li usi. La riscrittura con l'AI non cambia colori né logo.
2. **Schema di prova**: **«Proponimi cinque schemi»** fa proporre all'AI cinque modi di organizzare le pagine (Home, Eventi e risorse, Diventa socio, Contatti), solo con i blocchi e senza testi. Ci vuole qualche minuto e puoi continuare a lavorare. Conta come **una** riscrittura; se l'AI non risponde non si consuma, e con la chiave propria non ne consuma. Per chiederne altri cinque (**«Proponimi altri cinque schemi»**) scegli prima la preferita e, se vuoi, scrivi cosa cambiare (massimo 300 caratteri) con **«Salva il commento (per un nuovo giro)»**: il commento non costa. **«Parto da questa»** trasforma le pagine della bozza in quelle dello schema, con testi segnaposto «Da scrivere».
3. **Blocchi a mano**: per ogni pagina puoi cambiare il **nome della pagina** e usare **«Aggiungi un blocco»** (l'elenco non include i blocchi che chiedono una foto né la Trasparenza) con **«Aggiungi»**. Su ogni blocco ci sono **«↑ Su»**, **«↓ Giù»**, **«Aspetto»** (1-3) e **«Togli»**, che chiede conferma. Una pagina non può restare senza blocchi. I testi si scrivono nei campi, e un testo scritto da te resta com'è anche alle riscritture (**«Non riscrivere con l'AI»**).
4. **Materiali e pagine vere** (scheda **«Ultima tappa»**): con **«Scegli le foto (anche più di una)»** e **«Carica queste foto»** le immagini grandi vengono ridotte nel tuo browser prima dell'invio (lato massimo 2000 px, WebP) e vedi «prima → dopo»; per ogni foto scrivi una descrizione per chi non la vede. **«Scrivi le pagine con l'AI»** scrive i testi dei blocchi (una riscrittura); poi **«Metti le foto nei posti vuoti»** abbina le foto non ancora usate nell'ordine di caricamento. Limiti: 200 immagini per sito, 8 MB per file dopo la riduzione, niente SVG.

Il percorso non pubblica niente: **Pubblica** resta un passo a parte. I blocchi non si trascinano con il mouse.

## L'indirizzo
Il sito è su `https://<nome>.associazionesemplice.it`; le pagine non hanno la barra finale (per esempio `/privacy`). Il nome si può cambiare **una volta ogni 12 mesi**.

Se l'associazione ha già collegato e verificato un indirizzo proprio per l'area soci, dall'editor, nella parte **Pubblicazione**, **Usa questo indirizzo** fa rispondere il sito anche lì. L'area soci resta su `/area`. Un indirizzo va a un solo sito; se la verifica dell'indirizzo salta, il sito torna a rispondere solo sul nome dell'associazione.

## La scrittura con l'AI
- Sono incluse **20 riscritture al mese** per associazione; non si accumulano. Finite, puoi comprare una ricarica.
- Oppure colleghi la **tua chiave** («AI con la tua chiave»): è gratuita, paga il fornitore dell'associazione, con un tetto tecnico di 50 al mese.
- Le **immagini create dall'AI** sono possibili solo con la chiave propria e finiscono nella libreria come le altre.
- All'AI arrivano **solo le risposte al questionario e la bozza del sito**, mai i dati dei soci.

## Le immagini
Puoi caricare JPEG, PNG, GIF e WebP fino a 8 MB. Il gestionale le ricodifica in WebP e toglie i dati nascosti come posizione e informazioni della fotocamera. Un'immagine in uso nella bozza o in una versione pubblicata non si può togliere: toglila prima da lì.

## Cosa fa il sito da solo
- La pagina **Privacy e note legali**, sempre presente, con i dati dell'ente. I testi vanno fatti verificare dal tuo commercialista.
- Per le ASD, la pagina **Tutela dei minori**: parte con un testo neutro d'impegno. Aggiungi tu il codice di condotta e il nome del responsabile; gli obblighi li stabilisce la tua federazione o il tuo ente di promozione.
- La sezione **Trasparenza** (L. 124/2017), da aggiungere a una pagina: la scrivi a mano (ente erogante, importo, data o periodo, causale), non è collegata alla contabilità e l'AI non la compila. Se e quando serva lo valuta il commercialista.
- **Statistiche senza cookie**: nell'editor, in **Pubblicazione**, c'è la spunta (spenta di partenza). Conta solo le visite per pagina e per giorno, senza indirizzi IP né cookie, e mostra gli ultimi 30 giorni.
- Nessun cookie, nessuno script e nessun modulo che raccoglie dati.

## Segnalare un sito
In fondo a ogni sito c'è **Segnala questo sito**: chiunque può scrivere una nota di 10-1000 caratteri, senza dati personali, con un massimo di 5 invii all'ora. Le segnalazioni arrivano al nostro staff, che può sospendere il sito (la pagina diventa «non disponibile»). Chi segnala riceve solo un grazie; il titolare del sito viene avvisato per email, con il motivo, solo se il sito viene sospeso.

## Se qualcosa non va
- **Il sito non si vede**: è in bozza o ritirato (pubblicalo), la funzione Sito non è accesa per la tua associazione, oppure lo staff lo ha sospeso.
- **Ho finito le riscritture**: aspetta il mese dopo, compra una ricarica o collega la tua chiave.
- **Non riesco a togliere un'immagine**: è ancora in uso, toglila prima dalla bozza o dalla versione.

## Se la funzione viene tolta
Il sito va fuori linea. I testi e le immagini restano per 12 mesi, poi si cancellano.
MD,
    ],
];
