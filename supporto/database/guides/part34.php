<?php

// BOZZA: guide del gestionale per funzioni oggi SPENTE di partenza (verificate sul codice di main il 15/12/2026, non a schermo).
// Non unire finché Luca non decide di accendere la funzione ai clienti (vedi memoria «Funzioni accese ai clienti»).
return [
    [
        'topic' => 'gestionale', 'section' => 'Comunicazioni', 'slug' => 'gestionale-email-sms-e-newsletter',
        'title' => 'Email, SMS e newsletter ai soci',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza.

Nel gruppo **Comunicazioni** del menu trovi **«Email ai soci»**, **«SMS ai soci»** e **«Newsletter»**. Puoi guardare gli storici con il permesso di vedere i soci; per scrivere e mandare serve il permesso di modificarli. Prima di mandare qualsiasi comunicazione, in **Dati dell'ente** devono esserci l'**email e il telefono della segreteria**.

## Email ai soci
Sono **avvisi di servizio** (corsi, eventi, tessere): ognuno riceve la propria email senza vedere gli indirizzi degli altri. Per tutto il resto usa la newsletter.
1. Scegli **«A chi»**: tessera in regola, in scadenza o scaduta, soci e volontari, ospiti, chi non ha accettato il regolamento, iscritti a un corso, prenotati a un evento o a una lezione.
2. Scrivi **Oggetto** (fino a 120 caratteri) e **Messaggio** (fino a 5000): nel testo puoi usare `{nome}` e `{associazione}`. Solo testo, senza allegati.
3. **«Mandami una prova»** la manda a te; **«Manda al gruppo»** la manda a tutti, dopo una conferma.

Limiti: al massimo **20 comunicazioni nelle 24 ore** e lo stesso messaggio allo stesso gruppo non riparte per 10 minuti. Chi non ha un'email non la riceve. Nel dettaglio vedi quante sono partite, quante no e quante senza indirizzo, e **«Rimanda quelle non partite»**. «Partito» vuol dire consegnato al server di posta, non letto. Il testo e i destinatari si cancellano da soli **12 mesi dopo la chiusura dell'anno fiscale** dell'invio (24 mesi dall'invio se l'anno non è chiuso): restano i totali.

## SMS ai soci
Partono **solo a chi ha dato il consenso «Messaggi SMS»** (scheda del socio, **Consensi**) e ha un cellulare valido. Servono un tuo account **Brevo** o **Twilio**: i costi li paghi tu al fornitore. Inserisci le chiavi, premi **Salva** e **«Prova il collegamento»** (non manda messaggi); le chiavi non tornano mai sullo schermo. Il testo arriva a 480 caratteri (160 per SMS, 70 con certi accenti o emoji). C'è un **tetto mensile di pezzi**: avviso all'80%, blocco al tetto fino al primo del mese. Gli SMS non si rimandano.

## Newsletter
La newsletter **non si scrive né si manda dal gestionale**: ogni notte la lista del tuo fornitore (**Brevo** o **Mailchimp**) si allinea con i consensi **«Newsletter»**. Collega il fornitore con la chiave, scegli la lista con **«Mostra le mie liste»** e **«Usa questa lista»**. Entrano le persone con il consenso e un'email valida; escono chi revoca, cambia indirizzo o viene eliminato. Chi si disiscrive dal fornitore non viene reiscritto. Se cambi fornitore, riparti da una lista vuota.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Impostazioni', 'slug' => 'gestionale-app-dei-soci-notifiche-e-wallet',
        'title' => 'App dei soci, notifiche e tessera nel telefono',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza. Serve l'area soci.

Titolare e amministratore trovano **App dei soci** nel gruppo **Gestione**.

## L'app
Con **«I soci possono installare l'area soci come app sul telefono»** l'area soci propone l'installazione e mostra una pagina «Sei offline» senza connessione; le pagine con i dati personali non si salvano mai sul telefono. Puoi scegliere il **Nome dell'app** (45 lettere) e il **Nome corto** sotto l'icona (12).

## Notifiche
Con **«Notifiche sul telefono dei soci»** ogni socio le attiva dal suo **Profilo** (**«Attiva le notifiche»**, anche **«Invia una prova»**), fino a 10 dispositivi. Su iPhone prima va aggiunta l'app alla schermata Home. Le email continuano a partire come sempre: la notifica accompagna le email ai soci, i promemoria della tessera e gli avvisi ai prenotati. **«Rifai le chiavi delle notifiche»** fa smettere tutte le notifiche finché i soci non le riattivano.

## La tessera nel telefono
Con **«I soci possono aggiungere la tessera al telefono»** i soci in regola vedono **«Aggiungi ad Apple Wallet»** e **«Salva su Google Wallet»**. Per Apple non devi fare nulla. Per Google carichi l'**ID emittente** e la **chiave dell'account di servizio** (file .json): la chiave resta cifrata. Le tessere già nei telefoni **non si possono revocare né aggiornare**; il codice QR si verifica ogni volta.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Soci', 'slug' => 'gestionale-eliminare-sospendere-e-riattivare-un-socio',
        'title' => 'Eliminare una persona e sospendere un socio',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzioni spente di partenza. Serve il permesso di modificare i soci.

## Elimina persona
Nella scheda della persona, scheda **Altro**, riquadro **«Elimina persona»**, pulsante **Elimina**. In realtà **anonimizza**: nome, contatti, dati personali, accessi all'area soci e **certificati medici** si cancellano per sempre; movimenti e ricevute restano, senza il nome. Il libro soci degli anni fiscali chiusi resta com'è, e anche le descrizioni dei movimenti non più modificabili: l'esito te lo dice, con i numeri.

Prima il gestionale chiede di sistemare: ospiti collegati, accesso al gestionale, iscrizione a un corso, prenotazioni future (anche per altre persone), beni in prestito.

Con questa funzione accesa i **certificati medici** si cancellano da soli: **30 giorni dopo l'inizio di uno più recente**, oppure **12 mesi dopo la scadenza**. Nella pagina dei certificati vedi quelli in arrivo e **«Tienilo ancora 12 mesi»** li conserva più a lungo.

## Sospensione
Scheda del socio → **Altro** → **Sospensione**: **Sospendi** e **«Riattiva il socio»**. Un socio sospeso è inattivo: non si prenota, non si iscrive, non si incassa la sua quota e non ha la tessera nel telefono. Non vale per fondatori e ospiti.

Con la sospensione automatica, una volta per anno fiscale finito il gestionale sospende chi non ha rinnovato: senza presenze a lezione quell'anno subito, con presenze dopo un altro anno di attesa. **Alla prima accensione sospende tutti i soci senza tessera da più anni: controlla l'elenco prima.** La parte contabile è **da far controllare al commercialista**.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-preventivo-e-report-di-gestione',
        'title' => 'Bilancio preventivo e report di gestione',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza.

Nel gruppo **Cassa e conti**: **«Bilancio preventivo»** e **«Report di gestione»**. Si guarda con il permesso di vedere la contabilità, si scrive con quello di modificarla. I CSV non funzionano durante la prova.

## Il preventivo
**«Nuovo preventivo»**: scegli l'anno fiscale e il titolo, **«Crea il preventivo»**. Ce n'è **uno per anno**. Per ogni categoria di entrata e di uscita scrivi l'**importo** e una nota, poi **«Salva le voci»**. Con **«Parti dall'anno fiscale precedente»** copi il consuntivo o il preventivo, con una variazione %.

La tabella confronta ogni voce con il **consuntivo** (la prima nota per cassa, senza giroconti): «nei limiti», «quasi esaurita» (dal 90%), «oltre il preventivo», «non prevista». Quando l'assemblea lo approva, **«Segna come approvato»** con data e organo; un approvato non si elimina e per cambiarlo premi **«Riapri per modificarlo»**. Esporta in CSV o stampa. In un anno chiuso il preventivo si legge soltanto.

## Il report di gestione
Dice **dove sono i soldi oggi** (saldi dei conti, fondi accantonati, **disponibilità reale**) e come è andato l'anno **attività per attività**, con il confronto con il preventivo. Se la disponibilità è sotto zero è solo un avviso. Si stampa, non si esporta. È uno strumento per chi amministra: **il documento da depositare resta il rendiconto**.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-rendiconto-provvisorio',
        'title' => 'Il rendiconto provvisorio',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza.

In **Cassa e conti → Rendiconto provvisorio** vedi come sta andando l'anno fiscale in corso: la situazione a fine del mese scorso, il mese in corso e la **stima di fine anno** (proporzionale ai giorni trascorsi, poco affidabile nei primi mesi). Le somme sono per cassa, come nel rendiconto.

## Gli avvisi
- **Spese non coperte**: di questo passo l'anno si chiude con uscite superiori alle entrate oltre la soglia (di partenza **10%**).
- **Avanzo troppo alto**: oltre la soglia (di partenza **20%**).
Compaiono anche in Bacheca. Soglie, mesi trascorsi prima della stima (di partenza 3) e situazione mensile si cambiano da **«Salva le impostazioni»** (solo amministratori).

Dopo la fine di ogni mese si salva da sola una **situazione a fine mese** che non cambia più, anche se poi correggi i movimenti; si scarica in CSV. È uno strumento, non il documento da depositare.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-regime-l-398',
        'title' => 'Regime L. 398: prospetto e versamenti',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza, **da far controllare al commercialista** prima di accenderla. Serve la partita IVA nei Dati dell'ente.

In **Cassa e conti → Regime L.398**:
1. In **«In regime dal»** indica da quando vale l'opzione (si comunica all'Agenzia delle Entrate e vale almeno tre anni) e premi **Salva**.
2. Per ogni voce d'entrata scegli **«Non commerciale»**, **«Provento commerciale»**, **«Sponsorizzazione»** o **«Diritti radio-TV»**: le voci senza tipo non entrano nei proventi.

Il **prospetto dell'anno** mostra proventi e IVA per mese e il confronto con il limite di **400.000 €**. Gli avvisi partono dai **300.000 €** (si può chiudere per l'anno) e dai **380.000 €**; oltre il limite il regime cessa dal mese dopo. I valori si cambiano dalle [Regole fiscali](guida:gestionale-regole-fiscali). Per ogni trimestre finito segni la **data del versamento** con **Versato**: l'importo lo calcola il commercialista.

Non calcola la detrazione forfettaria, l'IVA da versare né il reddito. Il prospetto si scarica in CSV.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-partita-doppia',
        'title' => 'Partita doppia: giornale, bilanci e assestamento',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza, **da far controllare al commercialista**: il piano dei conti e il conto di partenza di ogni categoria sono una proposta.

In **Cassa e conti → Partita doppia**, una pagina con le schede **«Mod. A e B»**, **«Libro giornale»**, **«Bilancio di verifica»**, **Mastrino**, **«Scritture e assestamento»**, **Cespiti** (vedi [Cespiti e ammortamenti](guida:gestionale-cespiti-e-ammortamenti)), **Apertura** e **«Piano dei conti»**. Le scritture di incassi, spese e giroconti **si ricavano dalla prima nota**: non si salvano e si correggono lì. Scegli l'**Anno** in alto; i CSV non funzionano durante la prova.

- **Mod. A e B**: stato patrimoniale e rendiconto gestionale con l'anno prima; «Bozza da confermare con il commercialista» finché l'anno non è chiuso, poi sono quelli salvati alla chiusura.
- **Scritture e assestamento** (solo anno aperto): **risconti proposti** (**«Registra i risconti scelti»**), **quote dei soci ancora da incassare**, e **«Nuova scrittura»** da modello (fattura da ricevere o emettere, ratei e risconti attivi e passivi) o libera con dare e avere uguali. Si stornano da sole il primo giorno dell'anno dopo; si **annullano**, non si cancellano.
- **Apertura**: il primo anno in partita doppia e crediti, debiti, fondi e patrimonio di partenza; cassa, banca e beni entrano da soli.
- **Piano dei conti**: il conto di ogni categoria e i sottoconti.

Un **anno chiuso** si legge soltanto; per correggerlo si riapre l'ultimo anno chiuso. L'**anno prima** non si tocca. Chi può vedere la contabilità legge, chi può modificarla scrive.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Cassa e conti', 'slug' => 'gestionale-relazione-di-missione',
        'title' => 'La relazione di missione (Mod. C)',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza, **da far controllare al commercialista**. Richiede la partita doppia.

In **Cassa e conti → Relazione di missione** trovi i **24 punti** del Mod. C, ognuno con un suggerimento e una casella di testo (fino a 20.000 caratteri), per anno fiscale. Scrivi solo i punti che riguardano l'associazione, **«Salva la relazione»** e fai rileggere tutto al commercialista prima dell'assemblea. I numeri restano nello stato patrimoniale e nel rendiconto gestionale.

Non precompila niente e non ha stampa né PDF: entra nell'esportazione completa. In un anno chiuso si legge soltanto.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Impostazioni', 'slug' => 'gestionale-ai-con-la-tua-chiave-e-domande-sui-dati',
        'title' => 'AI con la tua chiave e domande sui dati',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione gratuita, spenta di partenza.

## AI con la tua chiave
In **Gestione → AI con la tua chiave** (titolare e amministratore) scegli il **Fornitore** (Anthropic, OpenAI, Google Gemini, Mistral), il **Modello** e incolla la **Chiave**; **«Prova il collegamento»** controlla che funzioni. Paghi direttamente al fornitore. La chiave resta cifrata e non si mostra più. Per evitare abusi c'è un **tetto tecnico di richieste al mese** per ogni funzione, che si azzera ogni mese.
Per salvare la chiave confermi con la password. Se colleghi anche il **Sito**, le pagine si scrivono con l'AI solo se la chiave c'è: senza chiave non si consuma nessuna riscrittura.


## Domande sui dati
In **Cassa e conti → Domande sui dati** scrivi in italiano (fino a 300 caratteri), per esempio «quanti soci avevamo negli ultimi due anni?». **L'AI sceglie il calcolo, i numeri li calcola il gestionale.** **Non scrivere nomi o dati di persone**: la domanda va al fornitore, i dati no. Ognuno vede solo i dati dei propri permessi e solo la propria cronologia, che resta 90 giorni (**«Cancella»** per toglierla prima). Si può chiedere di soci, corsi ed eventi, entrate e uscite, saldi dei conti, quote, erogazioni liberali, risultato per attività e, con il preventivo acceso, preventivo e consuntivo.
MD,
    ],
    [
        'topic' => 'gestionale', 'section' => 'Sport', 'slug' => 'gestionale-sport-e-discipline-sulle-attivita',
        'title' => 'Sport e disciplina sulle attività',
        'body' => <<<'MD'
> Vale per il gestionale online. Funzione aggiuntiva, spenta di partenza.

Con la funzione accesa, nella scheda di un corso o evento compaiono dopo **Luogo** i campi **Sport** (da un elenco) e **Disciplina** (testo libero). Servono per le tessere degli enti sportivi: il **file per i portali degli enti** usa sport e disciplina delle attività a cui ogni persona partecipa. I valori si copiano quando riproponi l'attività.

In **Sport → «Sport e discipline»** trovi l'elenco di base del CONI (delibera n. 1730 del 23 febbraio 2023): puoi aggiungere sport (uno per riga), toglierli con **togli**, o tornare all'elenco di base. Togliere uno sport non lo toglie dalle attività che già lo usano. Vedi anche [Sport: affiliazioni, tessere degli enti e assicurazioni](guida:gestionale-sport).
MD,
    ],
];
