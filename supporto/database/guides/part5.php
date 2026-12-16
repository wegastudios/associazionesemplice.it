<?php

// Guide: funzioni Pro e privacy.
return [
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'conti-fondi-e-giroconti',
        'title' => 'Conti, fondi e giroconti',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Con Pro puoi tenere più conti (cassa contanti, banca, carta, Stripe, PayPal…) e accantonare **fondi**, per esempio per il rimborso dei volontari.

## Gestire i conti

1. Vai in **Cassa → Conti e fondi**.
2. Per ogni conto puoi **rinominare**, cambiare tipo e saldo di partenza (il saldo attuale si ricalcola da solo). Se il conto ha movimenti in un anno fiscale chiuso, **nome e tipo non si cambiano**; commissione, chiusura e riapertura sì.
3. Per **chiudere** un conto il saldo deve essere zero: prima sposta i soldi con un giroconto. I conti chiusi non accettano movimenti, ma restano nei rendiconti dei periodi in cui hanno lavorato.
4. Puoi riaprire un conto chiuso.

## Se un conto va sotto zero

Un conto sotto zero non blocca mai una registrazione: il plugin ti avvisa e basta. Dopo il salvataggio compare un riquadro giallo, che puoi chiudere, con l'importo: «Il conto «X» (-1,00 €) è sotto zero: controlla se manca un incasso.» (con più conti: «I conti … sono sotto zero»). Lo vede chi ha registrato, anche senza il permesso sui saldi.

In **Bacheca** resta una voce per conto: «Il conto «X» è sotto zero — Controlla se manca un incasso». Sparisce quando il conto torna a zero o sopra. L'importo lo vede solo chi ha il permesso sui saldi.

Vale da ogni punto che scrive in prima nota: rimborsi, fondi, corsi, importazioni, restituzioni. Per i pagamenti online e i lavori notturni c'è solo la voce in Bacheca.

## Commissione di incasso

Su un conto, per esempio un POS fisico, puoi indicare la **commissione di incasso**: una cifra fissa più una percentuale. A ogni incasso la spesa va in prima nota. Per gli incassi online le tariffe sono in **Pagamenti online**.

## Spostare denaro tra conti

1. Vai in **Cassa → Giroconto**.
2. Scegli conto di partenza, conto di arrivo, importo e data.
3. Salva. Il giroconto crea due righe collegate.

Le commissioni e i trasferimenti dai fornitori di pagamento al conto corrente si registrano così: una spesa per la commissione e un giroconto per il trasferimento.

## Cassa per più persone

Con **Cassa per più persone** incassi in un'unica operazione quote e contributi di più persone, per esempio all'ingresso di un evento.

## Fondi

I fondi accantonano somme già incassate. Per ogni anno fiscale vedi quanto è stato accantonato, rimborsato o liberato e quanto resta da rimborsare: la tabella dei **fondi da rimborsare per anno** è nella pagina Anni fiscali della versione Pro. I fondi non rimborsati non fermano la chiusura: il saldo passa all'anno dopo (vedi [Fondi per anno fiscale](guida:fondi-per-anno-fiscale)). Per aprire e chiudere gli anni vedi [Aprire e chiudere gli anni fiscali](guida:aprire-e-chiudere-gli-anni-solari).

## Dettagli dei totali dei fondi

Sotto **Fondi per anno fiscale** si apre **«Dettagli: fondo per fondo»**: per ogni fondo vedi anno, fondo, stato, accantonato, rimborsato o liberato e quanto resta da rimborsare.

Se i totali non tornano con le schede dei fondi compare la riga **«Da rimborsare in tutto …»**: i fondi aperti sommano una cifra, un'altra parte è di fondi chiusi o eliminati, e una parte dipende da fondi aperti che sono sotto zero. Il motivo si legge nello stato del fondo:

- **eliminato**;
- **aperto, sotto zero**;
- **liquidato, ma il pagamento del rimborso è stato annullato in prima nota**;
- **liquidato, ma resta da rimborsare**.

Sotto **Fondi accantonati non documentati** e **Volontari in credito** trovi anche le spese che formano i totali. Le vedi solo nella pagina completa, non in Bacheca.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'rendiconto-per-cassa-e-report',
        'title' => 'Rendiconto per cassa e report dell\'anno',
        'body' => <<<'MD'
> Disponibile in: Report: {piano_contabile} e {piano_fiscale}. Rendiconto per cassa: {piano_fiscale}.

Questa parte serve a chi deve preparare i documenti per il commercialista. L'apertura e la chiusura degli anni fiscali sono invece disponibili in tutte le versioni: vedi [Aprire e chiudere gli anni fiscali](guida:aprire-e-chiudere-gli-anni-solari).

## Il rendiconto per cassa

1. Vai in **Contabilità → Rendiconto**.
2. Scegli l'anno: vedi entrate e uscite raggruppate per «voce di rendiconto», il confronto con l'anno precedente, l'avanzo o disavanzo, i saldi dei conti e i fondi accantonati.
3. Scrivi la relazione sull'andamento (testo libero per anno).
4. Scarica il PDF con le firme di tesoriere e presidente.

## Bozza e definitivo

Prima della chiusura dell'anno fiscale il rendiconto è una bozza: i numeri sono quelli di oggi e possono cambiare. Alla chiusura viene emesso il **rendiconto definitivo**, bloccato e con un PDF numerato («n. 1/2026»): non cambia più. Per gli anni già chiusi, nella pagina **Anni fiscali**, **«Emetti il rendiconto definitivo»** o **«Emetti i documenti definitivi degli anni già chiusi»** lo emettono ora; il documento porta la dicitura «Emesso il gg/mm/aaaa per un anno già chiuso: i dati sono quelli di quel giorno, non quelli della chiusura.»

> Il rendiconto è un documento di lavoro: fallo verificare dal commercialista prima dell'approvazione.

## Report

La scheda **Report** offre **Conti e liquidità** (saldi, fondi, disponibilità reale), la **valutazione dell'anno delle attività** e **Anno fiscale (commercialista)**. Quando l'anno delle attività attraversa più anni fiscali, entrate e uscite generali sono divise per ogni anno fiscale (blocchi come «Anno fiscale 2025 (set–dic)»).
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'iva-su-quote-e-incassi',
        'title' => 'IVA su quote, attività, incassi e spese',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

Se l'ente ha la partita IVA, il plugin gestisce l'IVA in modo essenziale: registra aliquote e importi, il resto lo completa il commercialista. Senza partita IVA non compare nulla di fiscale.

## Impostare i dati fiscali

1. Vai in **Impostazioni → Ente e fiscalità → Dati e fiscalità**.
2. Inserisci la **partita IVA** (11 cifre, anche con prefisso IT): viene controllata.
3. Scegli l'**aliquota** proposta (22, 10, 5, 4 o 0 %) e se gli importi si scrivono IVA compresa o esclusa. Il codice SDI è facoltativo.


## Come si applica

- **Attività**: nella scheda scegli l'aliquota (o «Fuori campo IVA» per i contributi che non sono operazioni commerciali) e se l'importo è IVA compresa o esclusa.
- **Quote associative**: un'unica aliquota, di norma fuori campo IVA.
- **Incassi e spese**: l'aliquota è automatica o scelta nel modulo; ogni riga registra aliquota e IVA contenuta.
- **Ricevute**: mostrano partita IVA, imponibile e IVA contenuta per ogni aliquota.
- **Prima nota**: l'importo resta quello lordo, con la nota «di cui IVA».

## Per il commercialista

L'esportazione CSV della prima nota aggiunge aliquota, imponibile e IVA. Imponibile e IVA, sommati, danno sempre l'importo esatto al centesimo.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'cinque-per-mille',
        'title' => 'Gestire il 5 per mille',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

Qui chiedi il 5 per mille ai soci, registri i contributi ricevuti e tieni d'occhio la scadenza del rendiconto. La funzione è spenta di partenza: la attiva un amministratore.

## Attivarlo

1. Vai in **Contabilità → Adempimenti**.
2. Attiva il **5 per mille**.
3. Controlla il messaggio standard (o personalizzalo con `{associazione}` e `{codice_fiscale}`).

## Chiedere la firma ai soci

- Inserisci lo shortcode `[associazionesemplice_cinquepermille]` (o il blocco omonimo) dove vuoi mostrare il messaggio, con il codice fiscale dell'associazione.
- Con un pulsante prepari il promemoria ai soci nelle **Comunicazioni**, già scritto.

## Registrare i contributi e il rendiconto

1. Nel registro dei **contributi ricevuti** inserisci anno di imposta, importo, scelte e data di accredito.
2. Il plugin calcola la scadenza del **rendiconto sull'utilizzo**, a 12 mesi dall'accredito (valore di legge e di partenza, modificabile dalle [Regole fiscali](guida:plugin-regole-fiscali)), e ti avvisa in Bacheca quando sta per scadere (60 giorni prima) o è scaduto.
3. Quando lo prepari, registra il rendiconto con data e descrizione dell'uso.
4. Dopo il rendiconto apri **«Trasmissione e pubblicazione»** e compila **«Trasmesso al Ministero il»**, **«Pubblicato sul sito il»** e **«alla pagina»** (l'indirizzo è obbligatorio se segni la pubblicazione). Le date vanno tra quella del rendiconto e oggi; vuota significa «non ancora».
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'assicurazioni-e-presenze',
        'title' => 'Assicurazioni dei volontari e registro delle presenze',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Nel menu **Registri** trovi gli elenchi da tenere in ordine. Gli elenchi si scaricano in PDF e CSV.

## Assicurazioni

Da **Registri → Assicurazioni** puoi accendere, separatamente:

- il **registro delle assicurazioni dei volontari**: per ogni volontario le polizze (compagnia, numero, periodo) e lo stato (in regola, in scadenza entro 30 giorni, scaduta, nessuna polizza). In Bacheca compare un avviso se qualcuno è scoperto;
- le **polizze dell'associazione**: responsabilità civile, infortuni e altre coperture, con premio e massimale. Se la responsabilità civile è scoperta, scaduta o in scadenza, compare un avviso.

## Presenze

1. In **Registri → Presenze** scegli la lezione di un corso o la data di un evento.
2. A lezione fatta, segna chi c'era: la prima volta sono tutti presenti, togli gli assenti.
3. Il riepilogo per periodo mostra presenze, lezioni e percentuale; il PDF ha una colonna per lezione (fino a 10 lezioni) oppure solo i totali.
4. C'è una **seconda vista a calendario**, con le **date in orizzontale** e le **persone in verticale**. Le lezioni annullate o spostate (vedi [Creare un corso](guida:creare-un-corso)) sono tenute in conto.

## Altri registri

Il libro soci e i **verbali** (assemblee e consiglio, con numerazione e firme) sono nello stesso menu e fanno parte anche della versione gratuita.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'livelli-di-socio-e-nucleo-familiare',
        'title' => 'Livelli di socio, quote differenziate e nucleo familiare',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Con il plugin gratuito c'è una sola quota (con l'opzione socio fondatore). Con Pro puoi avere più tipi di socio, ognuno con la sua quota.

## Creare i livelli

1. Vai in **Impostazioni → Soci e quote**, sezione **«Livelli di socio»**.
2. Aggiungi una riga per ogni livello e indica:
   - il **nome** (compare su tessera, elenchi ed esportazioni);
   - la **base**: fondatore, ordinario, socio o volontario, che decide il comportamento (tessera, attività, cariche);
   - una **quota propria** facoltativa: se vuota, vale la quota predefinita;
   - il **diritto di voto** («sì» o «no»): conta nelle votazioni, nel numero legale delle assemblee e nei [Dati per il RUNTS](guida:dati-per-il-runts). I minorenni non votano mai.
3. Salva.

Chi non ha un livello assegnato usa il nome della base e la quota predefinita: per i soci che hai già non devi cambiare nulla. Un livello con dei soci non si elimina: si disattiva. Nella scheda del socio, se il livello assegnato è stato disattivato, compare come **«Nome (non attivo)»** e resta valido per quel socio; agli altri soci si propongono solo i livelli attivi.

## Nucleo familiare

1. Nella scheda del socio scegli il **capofamiglia**.
2. Il capofamiglia paga la quota piena; i familiari pagano la quota del loro livello ridotta dello **sconto nucleo familiare** (in percentuale, nelle impostazioni).

Il capofamiglia deve essere un socio e non un familiare. Gli ospiti non hanno livello né nucleo.

La quota calcolata vale ovunque: incassi del tesoriere, pagamenti online, promemoria e Bacheca.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'App, Wallet e testi', 'slug' => 'app-installabile-e-notifiche',
        'title' => 'App installabile e notifiche sul telefono',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

L'area soci può diventare un'**app installabile** sul telefono, con notifiche. Non è un'app dello store: si installa dal browser.

## Requisiti

- Sito in **https**, permalink «carini» e l'estensione **openssl** di PHP (per le notifiche).
- Su iPhone: iOS 16.4 o successivo e app aggiunta alla schermata Home.

## Attivarla

1. Vai in **Impostazioni → Comunicazioni → App e notifiche**.
2. Attiva l'app e, se vuoi, le notifiche.
3. Scegli nome e icona (un'immagine quadrata di almeno 192 px, meglio 512). Senza immagine, l'icona mostra l'**iniziale dell'associazione** e si adatta alle forme di Android.

## Cosa fa il socio

1. Nell'area soci apre la sezione **App e notifiche**.
2. Preme **Installa l'app** (su iPhone segue le istruzioni per la schermata Home). L'invito a installarla compare anche **sotto la tessera**.
3. Attiva le notifiche con un tocco, su ogni dispositivo.

## Quando arrivano le notifiche

Insieme alle email, per comunicazioni a gruppi, avvisi dei volontari, promemoria e posti liberati dalla lista d'attesa. Chi non le ha attivate riceve solo l'email.

> Per la privacy l'app **non salva mai pagine con dati personali**: senza connessione mostra solo la pagina «Sei offline», con il pulsante **«Riprova»**. Non tocca l'amministrazione né la pagina di accesso del sito. Se spegni l'app, scompare da sola dai dispositivi.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'App, Wallet e testi', 'slug' => 'tessera-nel-wallet',
        'title' => 'La tessera in Apple Wallet e Google Wallet',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Il socio può salvare la tessera nel wallet del telefono. Il sito non contatta mai Apple o Google: la tessera Apple è un file firmato sul tuo sito, quella Google un indirizzo firmato.

## Cosa serve

- **Apple Wallet**: un account **Apple Developer** (a pagamento), un **Pass Type ID** con il certificato in formato `.p12` (con la sua password) e il certificato intermedio **WWDR**. Il certificato dura circa un anno e il plugin avvisa quando sta per scadere.
- **Google Wallet**: un account **Google Pay & Wallet Console** con l'ID emittente e un **account di servizio** Google Cloud, con la sua chiave in formato JSON. Finché l'emittente è in prova, il salvataggio è consentito solo agli utenti di test.

## Cosa fare

1. Vai in **Impostazioni → Soci e identità → Tessera, QR e Wallet**.
2. Carica le credenziali di Apple, di Google o di entrambi. Le chiavi private sono salvate cifrate e legate al sito: se copi il sito altrove vanno ricaricate.
3. Nella tessera digitale del socio compaiono **Aggiungi ad Apple Wallet** e/o **Salva su Google Wallet**.

## Da sapere

La tessera nel wallet mostra nome, tipo, numero e scadenza **al momento dell'emissione**: non si aggiorna da sola al rinnovo. Se è attivo il QR della tessera, anche il QR è presente e verifica sempre la validità in diretta. Gli ospiti non hanno tessera.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'App, Wallet e testi', 'slug' => 'personalizzare-testi-e-lingue',
        'title' => 'Personalizzare i testi, il tipo di ente e le lingue',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

Con Pro puoi cambiare i testi mostrati da pagine, email e PDF, scegliere come chiamare le cose («associazione» o «comitato», «socio» o «tesserato») e aggiungere altre lingue.

## Tipo di ente e termini

1. Vai in **Impostazioni → Ente e fiscalità → Testi e lingua** (in cima alla pagina).
2. Scegli il tipo di ente e i termini da usare. I testi si adeguano.

## Modificare un testo

1. Nella stessa pagina cerca il testo da cambiare.
2. Scrivi la tua versione e salva. La tua versione ha **sempre la precedenza** sul testo originale.
3. Se in futuro vuoi tornare all'originale, svuota il campo.

## Lingue

- Il pacchetto **inglese** è incluso.
- Per aggiungere una lingua, esporta i testi, compila le colonne «Originale» e «Traduzione» e ricarica il file (CSV, Excel o JSON) con un codice lingua (`fr`, `de`, `es`…) e un nome.
- Le parole singole e brevi («Salva», «Data») si traducono solo se sono il testo intero. Le frasi senza traduzione restano in italiano.

> Se la licenza non è in regola tornano i testi originali; le tue personalizzazioni restano salvate e riappaiono quando regolarizzi.
MD,
    ],
    [
        'topic' => 'altro', 'section' => 'Privacy e dati personali', 'slug' => 'informativa-privacy-e-consensi',
        'title' => 'Informativa privacy e consensi dei soci',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Il plugin compila da solo l'informativa sulla privacy con i dati della tua associazione. È un **modello**: fallo verificare dal tuo consulente.

## Generare l'informativa

1. Controlla i dati dell'ente in **Impostazioni → Ente e fiscalità → Dati e fiscalità** (denominazione, codice fiscale, sede, PEC) e l'email per la privacy in **Impostazioni → Ente e fiscalità → Privacy, regolamento e ricevute**.
2. Apri l'anteprima nelle impostazioni.
3. Scarica il PDF (con la firma di presa visione) oppure pubblicala come pagina del sito con lo shortcode `[associazionesemplice_privacy]`.

Il responsabile del trattamento è il presidente; in mancanza, il socio con il ruolo di segreteria. L'informativa cita Stripe, PayPal, Wallet e notifiche solo se sono attivi.

L'informativa dichiara anche l'accesso dei soci: il cookie tecnico **«asem_s»** (non richiede consenso; dura 30 giorni senza uso e al massimo 90), la password conservata solo come **impronta cifrata**, i link e i codici validi **12 ore** (impostabili) e il blocco crescente dopo i tentativi sbagliati.

In **Comunicazioni e privacy** trovi l'impostazione **«Altri cookie del sito»**: scrivi una riga per cookie nella forma «nome — a cosa serve» (al massimo 30) e compaiono nell'informativa. Ricorda che i cookie **non tecnici** richiedono il consenso dei visitatori (provvedimento 231 del 10 giugno 2021 del Garante).

## Registrare i consensi

- Nella **scheda persona** registri quando e come è stato dato il consenso: cartaceo, sul sito, a voce, importato.
- Nella Rubrica usi il filtro **Senza consenso privacy** per trovare chi manca.
- La scheda del socio ha anche la **liberatoria per foto e video**, che si chiede pure nel modulo di domanda online. Per i **minori** risponde il genitore o tutore che opera.
- Se indichi la pagina dell'informativa, chi attiva il proprio accesso deve accettarla e il consenso si registra da solo.

## Regolamento

Allo stesso modo puoi pubblicare il **regolamento** dell'associazione: chi attiva l'accesso deve accettarlo. Cambiando la **versione**, tutti devono accettare di nuovo.
MD,
    ],
    [
        'topic' => 'altro', 'section' => 'Privacy e dati personali', 'slug' => 'anonimizzare-un-ex-socio-e-scaricare-i-dati',
        'title' => 'Anonimizzare un ex socio e scaricare i dati di una persona',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

## Scaricare i dati di una persona

- **Il socio**: dal suo profilo nell'area soci scarica i propri dati in formato JSON.
- **L'amministratore**: dalla scheda persona scarica i dati di quel socio (il fascicolo con tutti i dati, a seguito di una richiesta di accesso). Serve anche il permesso di vedere i certificati medici.

## Anonimizzare una persona

Da questa versione **Elimina persona** e **Anonimizza** fanno la stessa cosa, tranne per i soci di un anno fiscale non chiuso (vedi sotto): vedi [Eliminare una persona](guida:eliminare-una-persona).

L'anonimizzazione toglie nome, contatti, codice fiscale, tessera e note, scollega (ed elimina, se è solo un socio) l'utente del sito e sostituisce il nome nelle descrizioni dei movimenti. **I movimenti contabili restano**, per l'obbligo di conservazione; le descrizioni dei movimenti di un anno fiscale chiuso non vengono riscritte.

1. Apri la scheda della persona.
2. Premi **Anonimizza** e conferma.

Non si può anonimizzare chi ha ospiti, iscrizioni a corsi, prenotazioni future o cariche, né un amministratore: prima risolvi queste situazioni.

Chi ha una tessera in un anno fiscale non chiuso non è ancora un ex socio: non si anonimizza finché l'anno non è chiuso («potrai renderlo anonimo dopo la chiusura dell'anno»). Nel frattempo **Elimina persona** lo disattiva: vedi [Eliminare una persona](guida:eliminare-una-persona).

## Ex soci da anonimizzare

L'elenco **Ex soci da anonimizzare** mostra chi è inattivo da più di N anni (5 di partenza, modificabile nelle impostazioni). La decisione è tua, caso per caso. Puoi anche farlo per più persone: vedi [Anonimizzare più ex soci in una volta](guida:anonimizzare-gli-ex-soci-in-blocco).

> Le persone anonimizzate spariscono dagli elenchi. L'operazione non si può annullare.
MD,
    ],
];
