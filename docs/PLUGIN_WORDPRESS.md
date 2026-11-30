# Associazione Semplice per WordPress

Plugin WordPress per la gestione di un'associazione (cartella `wordpress/associazionesemplice/`). La vecchia app Android è stata rimossa dal repository (resta nella cronologia di git).

Obiettivo di lungo periodo: una PWA/area soci sopra lo stesso plugin, pagamenti online, ruoli diversi.
Per ora il plugin è **solo per amministratori** (capability `asem_manage`, assegnata al ruolo Amministratore).

## Figure

| Tipo | Chi è | Tessera | Email / utente WP |
|---|---|---|---|
| `founder` — Socio fondatore | socio storico | **sempre rinnovata**: una sola iscrizione con scadenza a 99 anni dall'ingresso (configurabile) | obbligatoria, utente WP |
| `ordinary` — Socio ordinario | socio | valida per **anno fiscale**, si rinnova pagando la "Quota associativa" | obbligatoria, utente WP |
| `volunteer` — Socio e volontario | socio che collabora | come l'ordinario | obbligatoria, utente WP |
| `guest` — Ospite di un socio | partecipa alle attività senza essere socio | nessuna | facoltativa, nessun utente WP; deve avere un socio ospitante |

Regole (in `Rules.php`, `MemberType.php`, verificate dai test):

- **Le attività possono essere tenute solo da "soci e volontari"** (il referente deve essere `volunteer`).
- Alle attività partecipano soci e ospiti; l'ospite paga solo le mensilità, **non** la quota associativa.
- Il fondatore non paga la quota (tessera sempre valida); l'ospite nemmeno (non è socio).
- Il numero tessera è assegnato a mano, **univoco** (senza distinzione maiuscole/minuscole), modificabile; gli ospiti non ne hanno.
- Un socio non può diventare ospite; un ospite può diventare socio (serve l'email, si crea l'utente).
- Un ospite deve avere come ospitante un socio (non un altro ospite).

## Tipi di attività

Tre tipi, tutti **gratuiti o con contributo**, con un **contributo ospiti** che può essere diverso da quello dei soci.

| Tipo | Come ci si partecipa | Contributo |
|---|---|---|
| **Corso** | iscrizione per mesi (da/fino a un mese), come prima | mensile, per socio e per ospite |
| **Evento una tantum** | **prenotazione obbligatoria** a una data (con orario, luogo, posti disponibili) | un contributo a persona |
| **Evento ricorrente** | molte date (aggiunte a mano o generate ogni settimana); **iscrizione obbligatoria al singolo evento** | un contributo per ogni evento prenotato |

- **Contributo soci** vuoto o 0 = gratuito. **Contributo ospiti**: vuoto = come i soci · 0 = gratuito per gli ospiti · un importo = diverso (anche gratuito per i soci e a pagamento per gli ospiti).
- Alla **prenotazione** il contributo dovuto viene fissato (socio o ospite): cambiare il prezzo dopo non altera le prenotazioni già fatte. Nei corsi la quota segue invece quella attuale.
- **Posti disponibili**: oltre il limite la prenotazione è rifiutata. Annullare una prenotazione libera il posto.
- Annullare una **data** non conta più le sue prenotazioni; gli eventuali pagamenti già ricevuti vanno rimborsati a mano (registrando una spesa).
- Il **tipo non si cambia** dopo la creazione. Anche gli eventi sono tenuti solo da "soci e volontari".
- All'**incasso**: per i corsi si propone il primo mese da pagare; per gli eventi si propone il contributo delle prenotazioni non ancora pagate ("+ Contributo evento…"), che resta collegato alla data e alla persona.
- REST: `/activities/{id}/sessions`, `/sessions/{id}/bookings` (i volontari vedono solo i nomi), `/me/bookings`.

## Cancellazioni e cambio di nominativo (eventi)

| Evento | Annullare la prenotazione | Cambiare nominativo |
|---|---|---|
| **Gratuito** (per quella persona) | **sempre**, fino all'inizio dell'evento | sì, fino all'inizio |
| **A pagamento**, non cancellabile (default) | **mai** | **sì**, fino all'inizio |
| **A pagamento**, creato come **cancellabile** | fino al termine scelto: **24 ore**, **48 ore** o **una settimana** prima | sì, fino all'inizio |

- Il termine si sceglie per ogni evento (o "predefinito", impostato in *Impostazioni → Eventi: cancellazioni*, default 48 ore).
- L'inizio è la data con l'orario; senza orario vale la mezzanotte di quel giorno.
- "Gratuito" si valuta sul contributo **dovuto da quella prenotazione**: un evento gratis per i soci ma a pagamento per gli ospiti è annullabile solo per i soci.
- **Cambio di nominativo**: la prenotazione (e quanto già pagato) passa a un'altra persona. Se il nuovo partecipante deve di più (es. un ospite con
  contributo ospiti maggiore) la **differenza resta da pagare**; se deve meno non c'è rimborso. I pagamenti già registrati vengono intestati al nuovo
  partecipante (con una nota «intestato da … a …» nella descrizione) e i posti occupati non cambiano. Il socio può intestare a sé stesso, a un proprio ospite
  già inserito o a un nuovo ospite (nome e cognome); l'amministratore a chiunque e anche a evento iniziato.
- **Amministratore**: può sempre annullare una prenotazione (i pagamenti già ricevuti restano registrati e vanno rimborsati a mano).

## Pagamenti online: configurazione (Stripe / PayPal in alternativa a WooCommerce)

*Impostazioni → Pagamenti online*: si sceglie **un** metodo — Nessuno (in sede), WooCommerce (non ancora collegato), Stripe o PayPal.
Per ora è solo la **configurazione** e la verifica; l'incasso online vero è il passo successivo.

- **Stripe**: modalità (prova/reale), chiave pubblicabile `pk_…`, chiave segreta `sk_…`/`rk_…`, segreto del webhook `whsec_…`.
- **PayPal**: modalità (sandbox/reale), Client ID, Client Secret.
- Le chiavi vengono **controllate** (prefissi, coerenza con la modalità: es. chiavi di prova con modalità reale = errore) e *Verifica connessione*
  fa una chiamata di prova (Stripe legge il saldo, PayPal chiede un token) **solo quando premi il pulsante**; non muove denaro.
- **Sicurezza**: le chiavi segrete si inseriscono **solo dal pannello** (nessun file da modificare), si salvano **cifrate** nel database,
  non vengono mai ristampate (solo `••••1234`) e non finiscono nel registro azioni. La cifratura è legata al sito: copiando il database su un altro
  sito (es. lo **staging**) le chiavi salvate **non sono leggibili lì** e il pannello avvisa di reinserirle. È voluto: lo staging non può usare per sbaglio le chiavi reali.

## Soci = utenti WordPress

- Creando un socio si **crea l'utente WordPress** con la stessa email (ruolo `asem_member`, che ha solo `read`: nessun accesso alla gestione). Non parte nessuna email.
- Se esiste già un utente WordPress con quell'email lo si **collega** senza cambiargli ruolo (un amministratore resta amministratore).
- Modificando nome/email del socio si aggiorna l'utente, **ma solo se è un utente "solo socio"**; gli altri non si toccano.
- Eliminare una persona è logico (`deleted_at`): libera tessera ed email, **non cancella l'utente WordPress**.

## Funzioni (le stesse dell'app)

Soci e ospiti (ricerca, tessera, import CSV, export) · attività con iscrizione/cancellazione per mese e **situazione pagamenti** ·
incasso multi-voce con **calcolo del resto** · spese e rimborsi · giroconti · prima nota (anno solare, filtro conto, annullamento tracciato) ·
conti con **verifica saldo** e rettifica · report anno solare (rendiconto per cassa) e anno fiscale · export CSV per il commercialista.

Regole contabili: importi in centesimi; saldo conto = calcolato (iniziale + movimenti); movimenti non modificabili, solo annullabili;
giroconto = due righe collegate; resto in contanti = solo aiuto.

## Architettura

```
associazionesemplice.php            intestazione plugin + autoload
includes/
  Money, SocialYear, MemberType, Rules, CashChange, PaymentCalc, PeopleCsv, Text, Labels   <- logica pura (testata con PHPUnit)
  Install, Settings, Db, Plugin                                                          <- schema (dbDelta), opzioni, contenitore servizi
  PeopleService, ActivityService, LedgerService, ReportService                           <- regole di business + database
  Admin/*                                                                                <- pagine wp-admin, gestori dei moduli, export CSV
assets/admin.js, admin.css
tests/unit (PHPUnit senza WordPress) · tests/smoke.php (dentro WordPress reale, via WP-CLI)
```

I **servizi** non sanno nulla dell'interfaccia: restituiscono array e lanciano `\InvalidArgumentException` con messaggi leggibili.
Per questo la stessa logica potrà essere esposta da una **REST API** (`associazionesemplice/v1`) e usata da una PWA senza riscriverla.

Tabelle (`{prefisso}asem_*`): `people`, `memberships`, `accounts`, `categories`, `activities`, `enrollments`, `transactions`, `cash_counts`.

## Installare

1. Scarica `associazionesemplice.zip` dall'artefatto `associazionesemplice-plugin` dell'ultima esecuzione di *WordPress plugin* in GitHub Actions.
2. WordPress → Plugin → Aggiungi nuovo → Carica plugin → attiva.
3. Menu **Associazione Semplice** → Impostazioni (denominazione, mese di inizio dell'anno fiscale, quota associativa).

I dati restano nelle tabelle anche se disattivi/elimini il plugin.

## Verifiche automatiche (CI)

- `php -l` e PHPUnit su PHP 7.4, 8.1 e 8.3.
- Test di fumo in WordPress reale (wp-env): crea soci/utenti, attività, incassi, saldi, annullamenti, report e fa il render di tutte le pagine controllando che non ci siano warning PHP.

## Prossimi passi

La direzione di prodotto (area soci, volontari, comunicazioni, pagamenti, PWA) è in [VISIONE_E_STRUTTURA.md](VISIONE_E_STRUTTURA.md). In sintesi:

1. Prova su uno staging con dati reali; allineare le voci di rendiconto (`fiscal_group`) con il commercialista.
2. Ruoli oltre l'amministratore (tesoriere, operatore, sola lettura) tramite capability dedicate.
3. REST API + area soci/PWA (consultazione tessera e pagamenti, installabile).
4. Pagamenti online (quota associativa e mensilità) con riconciliazione automatica sulla prima nota.
5. Modifica dei movimenti con storico, backup/export completo, PDF.

## Tutto dal pannello
Ogni impostazione si cambia da **Associazione Semplice → Impostazioni**, senza modificare file né scrivere codice:
denominazione, mese di inizio dell'anno fiscale, quota associativa, durata della tessera del fondatore, pagina dell'area soci,
chiave di licenza, termine predefinito di cancellazione, **colore d'accento** del sito (selettore colore), **testo dell'invito al pagamento**,
**messaggio sui contenuti riservati**, gateway di pagamento e relative chiavi. Le pagine del sito si creano con un pulsante e si impaginano
con Gutenberg o Elementor. I dati stanno nel database di WordPress (tabelle `asem_*` e l'opzione `asem_settings`).

## Pagamenti online (Stripe / PayPal, pagina ospitata)

Dalle **Impostazioni** si sceglie il gateway e si incollano le chiavi (cifrate nel database, legate al sito). I dati della carta non passano mai dal sito: il socio paga su una pagina di Stripe Checkout o di PayPal.

1. Nell'area soci, sezione **Pagamenti** (shortcode `[associazionesemplice_pagamenti]`), il socio vede cosa deve: quota associativa, mensilità dei corsi, contributi degli eventi, anche per i propri ospiti. Importi e voci sono **sempre ricalcolati dal server**.
2. Il sito crea il pagamento sul gateway e porta il socio alla pagina ospitata.
3. La conferma arriva da tre strade, tutte idempotenti: ritorno del socio sul sito (verifica diretta col gateway), **webhook di Stripe** (`/wp-json/associazionesemplice/v1/webhooks/stripe`, firma verificata) e controllo orario (WP-Cron o pulsante in *Pagamenti online*). Sul webhook di Stripe vanno gli eventi `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.expired`, `charge.refunded` e `charge.dispute.created`: gli ultimi due non registrano nulla, mettono il pagamento «da controllare» (e un avviso in Bacheca) se un rimborso o una contestazione arrivano da Stripe. I pagamenti scaduti si ricontrollano col gestore una volta al giorno per 30 giorni.
4. L'incasso entra in prima nota sul conto **Stripe** o **PayPal** (creato in automatico), una ricevuta per persona, con metodo e riferimento del gateway; il socio riceve la ricevuta via email.
5. Se qualcosa non torna (importo diverso, prenotazione annullata nel frattempo) i soldi entrano comunque come "pagamento online non abbinato" e il pagamento è segnato **da controllare** in *Pagamenti online*.

Payout sul conto corrente e rimborsi si registrano a mano (giroconto e spesa); le commissioni si registrano da sole come spesa stimata, se lo scegli (vedi sotto); i rimborsi si fanno dal pannello del gateway.

### SumUp e commissioni di incasso

- **SumUp** è il terzo metodo diretto, accanto a Stripe e PayPal (anche insieme: «Stripe, PayPal e SumUp»). Si inserisce il **codice commerciante** e la **chiave API** (cifrata); il socio paga su una pagina ospitata da SumUp (checkout ospitato) e il pagamento si conferma al ritorno sul sito e con il controllo automatico ogni ora, senza webhook. L'incasso entra in prima nota sul conto «SumUp». «Verifica connessione» legge il profilo dell'account e controlla che il codice commerciante corrisponda alla chiave. SumUp non ha una modalità di prova sul sito: per provare serve un account di prova SumUp.
- **Commissioni**: per ogni metodo (Stripe, PayPal, SumUp) si indica quanto costa incassare: una commissione **fissa** e/o una **percentuale** sul totale addebitato. Con «Registra come spesa la commissione stimata», a ogni pagamento confermato il plugin scrive in prima nota la spesa «Commissione di incasso (stima)» sul conto del metodo usato; quando arriva l'estratto conto del gestore si corregge se la cifra vera è diversa. Non vale per le domande di adesione né per WooCommerce (ha le sue commissioni).
- **Ribaltare la commissione su chi paga** (spento di partenza, per metodo): il totale addebitato aumenta di quanto serve a coprire la commissione (calcolata sul totale pagato) e il socio la vede sotto il pulsante; in prima nota entra come entrata «commissione di incasso a carico di chi paga». **Attenzione alla legge**: in Italia e nell'UE è vietato far pagare un supplemento a chi paga con carta (e con alcuni bonifici e addebiti) se è un consumatore (PSD2, D.Lgs. 11/2010); la scelta e la responsabilità sono dell'associazione.


## Allegati alle spese (scontrini e fatture)

Nel modulo **Nuova spesa** si possono allegare uno o più PDF o foto (campo "Documenti"; dal telefono anche "Scatta una foto", che apre la fotocamera). Dalla **Prima nota** si aggiungono altri allegati a un movimento, si aprono e si tolgono dall'elenco.

- **Non finiscono nella libreria media**: stanno in `wp-content/uploads/associazionesemplice-private/`, con nome casuale e senza estensione, più un `.htaccess` che nega l'accesso diretto. Si aprono solo da un indirizzo del plugin con controllo dei permessi (solo chi gestisce il plugin).
- Si accettano PDF, JPG, PNG, WebP e HEIC, fino a 10 MB ciascuno e 10 per movimento. Il tipo è letto dal contenuto, non dall'estensione; i doppioni (stesso contenuto) sono rifiutati.
- Le foto vengono ridotte dal browser prima dell'invio (max 1600 px).
- Se un file non è ammesso la spesa **non viene registrata** e il modulo resta com'era.
- "Togli" non cancella: l'allegato esce dall'elenco ma il file resta sul disco e l'operazione è nel registro azioni.
- Su un server diverso da Apache (es. nginx) il `.htaccess` non vale: restano nomi casuali di 128 bit senza estensione e cartella non elencabile; per una protezione piena vietare l'accesso alla cartella dalla configurazione del server.

## Import da Excel o CSV (soci, ospiti, prima nota, anni passati)

**Soci → Importa da Excel/CSV.** Si carica un file **.xlsx** (Excel) o **.csv**. Se il file Excel ha più fogli (per esempio "Soci", "Ospiti", "Prima nota") li legge tutti e capisce da solo a cosa serve ognuno dalle intestazioni; i fogli non riconosciuti sono ignorati. L'intestazione può stare anche sotto qualche riga di titolo. I vecchi file `.xls` vanno salvati come `.xlsx` o CSV. Prima di scrivere si vede sempre un'anteprima; gli errori indicano il numero di riga del foglio.

- **Soci e ospiti** — colonne: *Numero tessera, Tipo, Nome, Cognome, Email, Telefono, Codice fiscale* (più, per gli anni di iscrizione effettivi, una colonna per anno con l'anno come titolo — 2023, 2024… — e una crocetta, un «sì» o un 1 dove il socio era iscritto) e, per gli ospiti, *Ospite di* (tessera, email o nome e cognome del socio, anche se il socio è nello stesso file). I soci già presenti si aggiornano (per tessera, email, codice fiscale o nome), gli ospiti già presenti dello stesso socio anche.
- **Prima nota** — colonne: *Data* e *Importo* (oppure *Entrata* e *Uscita*), più, se si vuole, *Tipo, Conto, Modalità, Voce, Descrizione, Riferimento, N. tessera, Persona, Attività, Competenza*. Legge anche il file che esporta il plugin. Date `15/01/2024` o `2024-01-15` (o vere date di Excel), importi `1.234,56` o `1234.56`. I conti che non esistono si creano; le voci non riconosciute usano "Altra entrata" / "Costo generale" e il nome originale resta nella descrizione; i giroconti (due righe: in uscita e in entrata) si accoppiano.
- **Doppioni**: un movimento uguale a uno già in prima nota (data, conto, tipo, importo, descrizione, riferimento) è saltato, quindi si può ricaricare lo stesso file senza duplicare.
- **Saldi**: per le annualità passate, l'opzione *Non cambiare i saldi attuali* (attiva di default) aggiusta il saldo iniziale dei conti già esistenti, così il saldo di oggi resta com'è e la storia si completa. I conti nuovi hanno il saldo che risulta dai movimenti.
- Le quote associative importate con un socio registrano anche l'iscrizione di quell'anno fiscale. I movimenti importati si annullano uno per uno dalla Prima nota.
- Limiti: 5000 righe per tipo e 20 MB per file; le formule di Excel si leggono col risultato salvato.

## Import con WP All Import (alternativa)

Soci, ospiti e prima nota non sono articoli, quindi il plugin mette a disposizione due "tipi di contenuto di appoggio" che WP All Import vede: **Movimenti Associazione Semplice (import)** e **Soci e ospiti Associazione Semplice (import)**. In WP All Import si sceglie uno dei due, e nei *Campi personalizzati* si trascinano i dati nei campi `asem_*` (elenco in *Soci → Import con WP All Import*). A importazione finita il plugin legge gli elementi, applica le stesse regole dell'import da file (compresi doppioni e saldi), li registra e toglie quelli riusciti; gli errori restano in elenco con il motivo, con i pulsanti *Riprova* ed *Elimina*. Funziona anche con le importazioni pianificate. Solo chi amministra il plugin può creare questi elementi.

## QR della tessera e biglietti QR degli eventi (facoltativi)

**QR della tessera** — *Tessera e Wallet → Attiva il QR sulla tessera digitale* (spento di default). Se attivo, nella tessera digitale del socio compare un QR: chi lo scansiona (anche senza accesso al sito) apre una pagina che dice se la tessera è **valida in questo momento** (nome, tipo, numero, scadenza: niente altro). La verifica è in diretta: il QR non cambia al rinnovo. Gli ospiti non hanno tessera. Il QR contiene solo un codice firmato (HMAC) legato al sito; "Rigenera tutti i QR" invalida tutti i codici in circolazione.

**Biglietto QR di una prenotazione** — nella scheda di un evento o evento ricorrente: *Biglietto QR → Genera un QR per ogni prenotazione* (spento di default, scelta per singolo evento; i corsi non hanno prenotazioni). Chi prenota trova il QR sotto la prenotazione, e il socio quelli dei propri ospiti; scansionandolo si vede se la prenotazione è valida, per quale data, se è stata annullata e se il contributo è versato. Con la licenza non in regola le verifiche sono sospese.

## Tessera nel wallet (Apple Wallet e Google Wallet)

Facoltativo: in *Tessera e Wallet* si caricano le credenziali dell'associazione; poi nella tessera digitale del socio compaiono "Aggiungi ad Apple Wallet" e/o "Salva su Google Wallet". Le chiavi private sono cifrate nel database (legate al sito: se il sito viene copiato altrove vanno ricaricate). Il sito non chiama mai Apple o Google: la tessera Apple è un file `.pkpass` firmato sul posto, quella Google un indirizzo con un JWT firmato.

**Apple Wallet** — servono un account **Apple Developer** (a pagamento), un **Pass Type ID** con il relativo certificato esportato in un file `.p12` (con password) e il certificato intermedio **WWDR** (`.cer`, scaricabile dal sito per sviluppatori Apple). Pass Type ID e Team ID si ricavano dal certificato. Il certificato Apple dura circa un anno: la pagina avvisa quando sta per scadere.

**Google Wallet** — servono un account **Google Pay & Wallet Console** con l'**ID emittente**, l'accesso ai pass "Generico" e un **account di servizio** Google Cloud con la sua chiave in formato JSON. Finché l'emittente è in prova, Google consente il salvataggio solo agli utenti di test.

La tessera nel wallet mostra nome, tipo, numero e scadenza **al momento dell'emissione** (non si aggiorna da sola al rinnovo) e, se è attivo il QR della tessera, anche quel QR, che verifica sempre la validità in diretta. Gli ospiti non hanno tessera.

## Gestione degli eventi: gestori, lista prenotati e registrazione degli ingressi

Per ogni evento o evento ricorrente, nella scheda in amministrazione c'è **Gestori dell'evento**: i soci o volontari indicati (oltre al referente e agli amministratori) possono, dall'**area soci** (shortcode `[associazionesemplice_ingressi]`, incluso in `[associazionesemplice_area_soci]`), solo per quell'evento:
- vedere l'elenco delle date e, aprendone una, la **lista dei prenotati** con tipo (socio/ospite e di chi), contributo (versato, da versare, gratuito), ora di ingresso e contatori (prenotati, presenti, da registrare, contributi da versare), con ricerca per nome e filtri. Non compaiono email o telefoni;
- **registrare l'ingresso** di ogni persona (o annullare la registrazione), **nel giorno dell'evento**. Gli amministratori possono farlo anche in un altro giorno, dalla scheda dell'evento in amministrazione (colonna "Ingresso");
- **scansionare il QR del biglietto** (se per l'evento è attivo il biglietto QR): dal pulsante "Scansiona", nei browser che sanno leggere i QR; altrimenti con la fotocamera del telefono, che apre la pagina del biglietto, dove chi gestisce l'evento (con l'accesso effettuato) trova il pulsante "Registra ingresso". Il biglietto già usato risulta "Ingresso già registrato", così una copia del QR non entra due volte, e se il contributo non è versato lo si vede subito.

Il permesso dei gestori nasce dai dati (non da un ruolo WordPress): toglierli dalla scheda dell'evento li esclude subito. Con la licenza non in regola i gestori sono sospesi come i soci. Ogni registrazione è nel registro azioni (senza dati personali).

## Ospiti: il conto delle partecipazioni (senza blocchi)

Ai non soci è consentito partecipare solo poche volte (di solito 1 o 2: oltre, anche per ragioni assicurative, dovrebbero iscriversi). Il plugin **non blocca nessuno**: tiene il conto e rende facile a chi gestisce accorgersene e decidere.

- **Cellulare obbligatorio** per ogni ospite (area soci, ingresso sul posto, scheda, import): è il dato migliore per riconoscerlo e per scrivergli su WhatsApp. Si confronta senza badare a come è scritto (`+39 333 123 4567`, `0039 333-1234567` e `3331234567` sono lo stesso numero).
- **Soglia di segnalazione** (*Impostazioni → Ospiti*, default 2; 0 = nessuna): quando le partecipazioni (prenotazioni a eventi non annullate e iscrizioni a corsi) la raggiungono, l'ospite è segnalato **"da invitare a iscriversi"**.
- **Chi si registra più volte** (da soci diversi, con nomi scritti in modo diverso) viene **intercettato**: due schede sono "gemelle" se hanno lo stesso cellulare, la stessa email o lo stesso nome; le loro partecipazioni si **sommano**, anche se ciascuna ne ha una sola. La scheda dice quali sono e perché.
- Dove si vede: **scheda dell'ospite** (a cosa è già venuto con data e se è venuto davvero, le schede gemelle, pulsante "💬 Scrivigli su WhatsApp" con un messaggio di invito già pronto, "Iscrivi come socio"), **elenco persone** (filtro "Solo ospiti da invitare a iscriversi"), **riepilogo** (lista degli ospiti da invitare), **pagina dell'evento** e **lista prenotati all'ingresso** (per chi gestisce l'evento: "2ª partecipazione come ospite", "risulta registrato anche come…", segnalazione). All'ingresso non si mostrano i cellulari.
- I soci vedono solo il conto dei propri ospiti, senza segnalazioni. L'unico rifiuto automatico è il doppione evidente: aggiungere tra i propri ospiti uno già presente (stesso nome o cellulare) o un cellulare che è già di un socio.
- **Iscrivi come socio** (nella scheda dell'ospite): serve l'email; la scheda resta la stessa, quindi eventi, corsi e pagamenti già registrati restano collegati. Si crea l'utente per l'area soci e, se vuoi, l'iscrizione all'anno fiscale.

## Avvisi dei volontari agli iscritti

Chi tiene un'attività (referente), chi gestisce un evento e gli amministratori possono inviare un **avviso** agli iscritti di quell'attività, dal modulo "Invia un avviso agli iscritti" sotto ogni attività nell'area volontari (o, per gli eventi, sotto la lista dei prenotati di una data, o dalla scheda in amministrazione).

- Arriva **per email a ciascun iscritto** (singolarmente: nessuno vede gli indirizzi degli altri) e resta nella **bacheca "Avvisi"** dell'area soci (45 giorni). Per i corsi sono gli iscritti attivi; per gli eventi i prenotati delle date non ancora passate (o di una sola data). Gli ospiti senza email ricevono l'avviso tramite il socio che li ospita, che lo vede anche in bacheca.
- Titolo fino a 120 caratteri, testo fino a 2000; al massimo 5 avvisi al giorno per attività. Con la licenza non in regola l'invio è sospeso. Nel registro azioni restano solo i conteggi, mai il testo.
- Le notifiche push sul telefono richiedono la PWA installata (service worker): non sono ancora attive.

## Primo accesso e soci senza email

Nella pagina di accesso e nell'area soci c'è il link **Primo accesso**: il socio indica nome, email e cellulare.

- **Email già di un socio** → gli arriva il link per scegliere la password.
- **Cellulare di un solo socio (con o senza accesso)** → nessuna modifica automatica: il cellulare non è un segreto e da solo non prova chi sei. La richiesta va in dashboard e la segreteria, dopo aver verificato la persona (per esempio su WhatsApp), sceglie *Approva e manda il link* (si crea l'utente o si cambia l'email e parte il link) oppure *rifiuta*.
- **Nessuno dei due** → la richiesta va in dashboard con il pulsante per scrivere su WhatsApp.

La risposta al socio è sempre la stessa, così non si scopre chi è socio. Limite: 10 tentativi l'ora per indirizzo IP.

## Domanda di adesione online

Per chi **non è ancora socio**. Si accende da *Impostazioni → Soci e quote → Domanda di adesione online* (spenta di default) e si inserisce nel sito con lo shortcode `[associazionesemplice_adesione]` (anche blocco e widget Elementor «Associazione Semplice → Pubblico · Domanda di adesione online»; la pagina «Diventa socio» si crea da *Pagine del sito*).

- **Il modulo** chiede nome, cognome, data di nascita, codice fiscale (controllato come forma e carattere di controllo), email, cellulare, tipo di socio (ordinario, e «socio e volontario» se acceso) e l'accettazione del regolamento (con la versione in vigore) e dell'informativa privacy. Chi risulta **minorenne** dalla data di nascita deve indicare anche il **genitore o tutore** (nome, cognome, email, cellulare; codice fiscale facoltativo) e dichiararsi tale; email e cellulare del minore diventano facoltativi.
- **La domanda** entra come persona con stato **«richiesta»**: non compare in rubrica, libro soci, esportazioni, tessere né nei conti, non ha tessera né utente WordPress e non può usare il «Primo accesso». Si vede nella **Bacheca** (riquadro *Domande di adesione*) e nel riquadro **Da fare** di WordPress. Alla segreteria arriva un'email (indirizzo in *Avviso alla segreteria*, altrimenti quello di amministrazione del sito) e a chi ha scritto una conferma. Le email passano dal registro della posta.
- **Approva**: la segreteria sceglie il numero di tessera (proposto il successivo libero, controllato che non sia già assegnato) e al richiedente parte l'email con il **link per scegliere email e password** (lo stesso dei soci registrati senza accesso, `ActivationToken`). **L'iscrizione all'anno fiscale non si registra all'approvazione**: la tessera diventa valida con l'incasso della quota, che resta tra le voci da pagare (in sede, o online dall'area soci); se la quota è stata già pagata online con la domanda, o non è prevista, vale subito. Per un minore: il genitore indicato viene cercato per email tra le persone già registrate (se c'è si collega, altrimenti si registra come «genitore o tutore»: un tipo di persona che **non è socio** — niente libro soci, tessera, quota, promemoria di rinnovo — ma può entrare nell'area soci per seguire i figli; se la sua email è già di un ospite l'approvazione si ferma, e il minore che ha scritto la stessa email del genitore la tiene solo il genitore), collegato come tutore, e l'email con il link va a lui; sul minore resta scritto che regolamento e privacy li ha accettati il genitore. Se la persona indicata nel genitore ha a sua volta una domanda in coda, va approvata prima.
- **Rifiuta**: la domanda sparisce (e a chi l'aveva inviata arriva un breve avviso); senza pagamento non resta alcun dato personale.
- **Quota con la domanda** (facoltativa, *Quota con la domanda*): con Stripe o PayPal attivi nei pagamenti online, la conferma contiene il link per pagare subito la quota (valido 7 giorni, una voce «Quota associativa» creata dal server). Il pagamento nasce **senza utente** e il ritorno dal gateway si verifica col codice del pagamento. **Non entra in prima nota finché la domanda non è approvata**: approvando si registra l'incasso (conto Stripe/PayPal, voce «Quota associativa») e l'iscrizione nasce da quell'incasso; **se la domanda viene rifiutata** il pagamento resta segnato **«da rimborsare»** in *Pagamenti online* (con il pulsante *Rimborsato* dopo che la restituzione è stata fatta dal pannello del gateway). Con WooCommerce come metodo di pagamento, o senza pagamenti online, la domanda dice di **pagare in sede**.
- **Protezioni**: massimo 5 domande l'ora per connessione (*Limiti e soglie → Accessi*), tetto di 200 domande in attesa, campo esca invisibile, tempo minimo di compilazione, gettone firmato al posto del nonce (la pagina può stare in cache); doppioni controllati anche per codice fiscale (in coda e in anagrafica); i controlli sui dati dicono solo se sono scritti bene. **La risposta è sempre la stessa** («Domanda ricevuta…») qualunque cosa succeda: email già di un socio o già in coda, campo esca compilato, coda piena. Nessun dato personale nel registro azioni.

## Minori e genitori/tutori

- **Data di nascita** (facoltativa) nella scheda, nell'importazione (colonna *Data di nascita*), nel libro soci, nelle esportazioni e nell'esportazione dei dati personali. È obbligatoria per chi ha un tutore.
- **Tutori**: uno o due per persona (due genitori, oppure un tutore legale): tutti censiti (libro soci, ricevute, consensi), ma sul sito opera uno solo (colonna `is_operative`), che si prende la responsabilità verso l'altro genitore di tutto, liberatorie e consensi compresi (tabella `asem_guardians`), scelti nella scheda del minore tra le persone con email già registrate; il tutore deve essere maggiorenne se la sua data è nota. Il tutore deve poter entrare nell'area soci: un socio o una persona di tipo «genitore o tutore» (un ospite no). Un minore può non avere né email né utente WordPress.
- **Area soci del tutore**: nuova sezione **«I miei figli»** (shortcode `[associazionesemplice_minori]`, anche nell'area soci) con, per ogni minore, tessera, attività e le caselle per accettare **regolamento e privacy a suo nome** (resta registrato chi ha accettato, anche nella scheda e nelle esportazioni). In *Pagamenti* compaiono le voci del minore (anche la quota associativa) e il tutore paga per lui; le **prenotazioni** agli eventi si fanno per il minore **con la tessera del minore** (anche se quella del tutore è scaduta), il regolamento da accettare è quello del minore; avvisi dei corsi del minore nella bacheca del tutore.
- **Email del minore**: promemoria, avvisi delle attività e ricevute arrivano anche (o solo, se non ha email) ai tutori.
- **Diciottesimo compleanno**: nella Bacheca e in *Da fare* compare **«Maggiorenni da invitare»**; compaiono i ragazzi che non hanno ancora un accesso; aggiungendo la loro email nella scheda gli arriva da solo l'invito a scegliere la password. Il collegamento con il tutore **resta** (il tutore continua a vedere i dati) finché l'amministratore non lo toglie dalla scheda.
- **Importazione** (Excel/CSV): colonne facoltative *Data di nascita* (31/12/2010) e *Tutore* (numero di tessera, email o nome e cognome; per indicarlo serve la data di nascita). Il tutore può essere nello stesso file; un tutore non trovato o ambiguo è segnalato senza fermare le altre righe; l'annullamento dell'import toglie anche i collegamenti.
- **Libro soci e esportazione**: il libro riporta numero, nome, codice fiscale, data e luogo di nascita, residenza, email e telefono, data della domanda, data della delibera del consiglio (si compila all'approvazione di una domanda online, o a mano nella scheda), ingresso, ultima quota versata (importo e anno), data di recesso o esclusione e, per un minore, il genitore o tutore firmatario (PDF a tre righe per socio e CSV completo). Il CSV dei soci ha *Data di nascita* e *Tutore*.
- **Database v42**: su `people` le colonne `birth_date`, `application_status` (`requested`/`rejected`), `application_at`, `application_data`, `rules_accepted_by`, `privacy_consent_by`; la tabella `guardians` (minore, tutore); nei pagamenti online (Pro) la colonna `refund_due`. Tutto è incluso nella copia di sicurezza.

## Conti e chiusura

In *Conti e cassa* ogni conto si può **rinominare**, cambiare di tipo e di **saldo di partenza** (il saldo attuale si ricalcola da solo), **chiudere** (solo a saldo zero: prima sposta i soldi con un giroconto) e riaprire. I conti chiusi non accettano movimenti ma restano nei rendiconti dei periodi in cui hanno lavorato.

## Fondi per il rimborso dei volontari

Nella scheda di un corso o di un evento a pagamento si può impostare la **quota per il rimborso**: un importo fisso o una percentuale di *ogni* pagamento ricevuto (mai oltre il pagamento stesso). Serve indicare il referente.

- Il pagamento entra per intero nel conto usato (la cassa torna con il contante contato) e conta come entrata.
- La quota è **accantonata** nel fondo "Rimborso *volontario* — *attività*", creato al primo pagamento. Se il pagamento viene annullato in prima nota, si annulla anche la sua quota.
- **Disponibilità reale dell'associazione = saldi dei conti meno i fondi.** È sempre riportata in dashboard, in *Conti e cassa* e nel rendiconto (anche nell'esportazione CSV).
- Da un fondo si può **liberare** una quota (torna nella disponibilità, nessun movimento di cassa) oppure **estinguerlo**: registra in prima nota l'uscita del rimborso dal conto scelto e chiude il fondo.

### Listini e ospiti (eventi e corsi a date)

Un evento può avere più **listini** (nome, prezzo, ingressi): ad esempio Individuale, Di gruppo, Pacchetto 4 individuale, Pacchetto 4 di gruppo. In prenotazione si sceglie il listino e il contributo dovuto è quello del listino. Con più ingressi (pacchetto) il prezzo si paga sulla prima prenotazione; le date successive si prenotano con «usa pacchetto» e non hanno altro da pagare, finché gli ingressi non finiscono. I soci in area soci scelgono solo il listino.

La segreteria può prenotare un **ospite dell’associazione** (non paga la parte che resta all’associazione: versa solo la quota del volontario, che va tutta al suo fondo) o un **ospite del volontario** (non paga la quota del volontario e il suo fondo non si alimenta: versa la parte dell’associazione). Le due parti vengono dalla quota per il rimborso dell’attività; senza referente e senza quota l’ospite dell’associazione non paga nulla. Il contributo dovuto è già al netto, quindi in cassa si incassa l’importo giusto senza calcoli.

I conti sono sempre conti reali: non si trasformano in fondi né viceversa. Di un conto si possono cambiare nome, tipo e saldo di partenza; si chiude solo a saldo zero.

## Menu e impostazioni

Il menu di amministrazione ha sei voci: **Bacheca** (cassa rapida per incassi e spese semplici, richieste di accesso, soci da rinnovare, ospiti attesi che dovrebbero iscriversi), **Rubrica** (soci e ospiti con i link per scrivere via email o WhatsApp; import da Excel/CSV), **Corsi ed eventi**, **Contabilità** (prima nota, incassi, spese, giroconti, conti e fondi, report, rendiconto), **Registri** (libro soci, verbali, volontari e assicurazione, presenze) e **Impostazioni**.

Le **Impostazioni** hanno le schede *Generale*, *Pagamenti online*, *Tessera, QR e Wallet* e *Registro azioni*. QR della tessera, biglietti QR delle prenotazioni, Apple/Google Wallet e pagamenti online sono **spenti di default**: se non servono restano invisibili ai soci e nelle schede degli eventi.

## Conti, sconti e iscrizione a fine anno

- **Si sceglie solo il conto**, non "come si paga": la modalità deriva dal tipo di conto (cassa = contanti, conto corrente = bonifico, POS = carta). Con un conto di tipo cassa l'incasso mostra il calcolo del resto.
- **Sconto / promozione / arrotondamento**: in ogni voce dell'incasso c'è il campo *sconto* (con il motivo, es. "open day") e il pulsante *Gratis*. La voce conta come pagata per intero, ma nel rendiconto entra solo ciò che è stato davvero incassato.
- **Iscrizione a fine anno**: nella quota associativa dell'anno successivo si può spuntare "anno in corso gratis": il socio risulta iscritto subito, per l'anno in corso senza pagare e per il prossimo con la quota versata.
- La **Bacheca** ha l'iscrizione rapida a un corso o la prenotazione a un evento; il giroconto sta solo in Contabilità.

## Corsi: rinnovo automatico

Un corso si **rinnova da solo ogni mese** finché l'iscritto non viene "disdetto" (la scheda del corso indica l'ultimo mese dovuto; i mesi successivi non sono più dovuti e i pagamenti restano registrati). Nei dati del corso si indica il **giorno della lezione**: ogni mensilità è dovuta **dalla prima lezione del mese**; prima di quel giorno il mese risulta "in arrivo" e dopo diventa da pagare. Senza giorno indicato la mensilità è dovuta dal 1° del mese. La Bacheca elenca le mensilità già dovute con il pulsante *Incassa* (che apre l'incasso con la persona già scelta).

## Corsi: pagamento unico, date e calendario

- **Come si paga**: *rinnovo mensile automatico* (il contributo si intende al mese) oppure *pagamento unico* (una tantum) (es. "Scrittura creativa, 10 incontri a 120 €": la quota è il totale, dovuta all'iscrizione e versabile anche a rate; se l'iscrizione viene cancellata prima di qualunque pagamento non è dovuto nulla).
- Un corso può avere **giorno, orario, luogo e date di inizio e fine**; con la data di fine le mensilità non sono più dovute dopo quel mese.
- **Calendario** (scheda *Corsi ed eventi › Calendario*): vista mensile con le lezioni settimanali dei corsi e le date degli eventi.
- **Google Calendar**: nella stessa pagina si può pubblicare il calendario con un **indirizzo segreto** (spento di default, rigenerabile). In Google Calendar: *Altri calendari › Da URL*. Il collegamento è in sola lettura e contiene solo nomi, giorni, orari e luoghi.

- Un corso può avere **più giorni a settimana** (es. lunedì alle 20 e giovedì alle 19): la mensilità è dovuta dalla prima lezione del mese tra tutti i giorni.
- Nella scheda del corso gli iscritti stanno nella prima colonna, sotto il modulo di iscrizione, e ci sono i link al calendario del corso e a quello di tutte le attività (Google Calendar, Apple, Outlook).

## Tessera associativa

La tessera dura l'anno solare e **scade sempre il 31 dicembre**, per tutti tranne i soci fondatori (tessera sempre rinnovata). Chi si iscrive a fine anno può pagare la tessera dell'anno dopo e avere gratis quella in corso.

- **Calendario nel sito**: lo shortcode `[associazionesemplice_calendario]` (blocco/widget "Calendario") mostra ai soci il mese con lezioni ed eventi, evidenziando le loro attività; è anche una sezione dell'area soci. Se il collegamento calendario è acceso, ci sono i link per aggiungerlo a Google Calendar, Apple o Outlook.
- **Fine anno**: "anno in corso gratis" vale solo quando si compra la tessera dell'anno prossimo e il socio non ha già quella in corso.

## Programma di eventi e corsi

- **Eventi** (nuova attività o scheda dell evento ricorrente): costruttore dinamico con *+ Data unica* (giorno, dalle, alle) e *+ Giorni ricorrenti, con data di fine* (giorni della settimana, orario, da quando e fino a quando). Esempi: *20 settembre dalle 15 alle 20* (open day); *tutti i martedì e venerdì dalle 19 alle 20 fino al 31 luglio*. Le date già presenti non si duplicano. Un evento una tantum ha una sola data; per più date si usa l evento ricorrente.
- **Corsi**: le lezioni settimanali si indicano con caselle dei giorni, anche *tutti i giorni* o *lun-ven*, e un orario per riga.
- Le date degli eventi hanno anche l orario di fine, che compare nel calendario e nel file per Google Calendar.
- **Calcolatrice del resto**: nella Bacheca (cassa rapida), nell incasso e nell ingresso sul posto, quando il conto è di tipo cassa contanti si scrive quanto si è ricevuto e il programma dice il resto (con i tagli).

- **Programma a righe dinamiche** (corsi ed eventi): ogni riga ha giorno e orario; con la spunta *ricorrente* si ripete ogni settimana (o tutti i giorni / lun-ven) fino alla data di fine, senza spunta è una data unica. Si possono aggiungere righe senza limiti: ad esempio martedì e giovedì alle 15 (due righe ricorrenti) e un solo venerdì (una riga senza spunta).
- **Come si paga** dei corsi: *Una tantum* (predefinito) oppure *Rinnovo mensile*.
- Il pulsante **Incassa** della Bacheca apre l'incasso già compilato con le mensilità dovute (importi mancanti) e i contributi degli eventi non ancora pagati.
- La calcolatrice del resto della cassa rapida compare solo quando si incassa in contanti e c'è un importo.

## Anni solari, quota automatica e soci sospesi

- **Anni solari** (nel gratuito in Cassa › Anni solari; con il Pro anche in Contabilità › Anni solari): si **crea** un anno (ad esempio a novembre l'anno dopo) e si **chiude** a fine anno. Si può incassare, spendere e girare denaro solo negli anni **aperti**; un anno chiuso (o non creato) rifiuta nuovi movimenti e non permette di annullare i suoi, finché non lo si riapre a mano. L'anno in corso esiste sempre.
- **Quota associativa automatica**: la quota va all'anno solare **più recente creato**. Se non è quello in corso: un socio che ha già l'anno in corso rinnova in anticipo; un **nuovo socio** paga il più recente e ha l'anno in corso **in omaggio**; un socio che aveva la tessera l'anno scorso ma **non ha rinnovato l'anno in corso** paga prima l'anno in corso (poi la segreteria gestisce il resto a mano). Annullando l'incasso salta anche l'omaggio. Non c'è più nessuna spunta "promozione".
- **Incassi**: scegliendo un socio con la tessera non valida, la quota associativa si inserisce da sola in qualunque incasso. Dal pulsante **Incassa** della Bacheca si precaricano anche mensilità e contributi dovuti.
- **Fondi per anno solare**: per ogni anno si vede quanto è stato accantonato, quanto già rimborsato o liberato e quanto resta da rimborsare. Rimborsi e liberazioni coprono prima gli accantonamenti più vecchi. **Un anno con fondi non rimborsati non si chiude.**
- **Report**: schede *Conti e liquidità* (saldi, fondi, disponibilità reale), *Anno sociale* e *Anno solare (commercialista)*. Nell'anno solare i fondi accantonati contano come **uscite dell'anno in cui si accantonano**, anche se non ancora rimborsati; il pagamento del rimborso non si conta una seconda volta.
- **Soci da rinnovare** (Bacheca): tessera scaduta o in scadenza, con i pulsanti *Incassa* e *Sospendi*. **Sospendere** rende il socio **inattivo**: non compare più in Bacheca, non si può prenotare né iscrivere né incassargli la quota finché non lo si **riattiva a mano** dalla sua scheda. Nell'elenco soci il pulsante *Sospendi soci scaduti da oltre 8 mesi* li sospende in blocco (i fondatori e chi non ha mai pagato restano fuori). Dal sito, un socio con la tessera non valida non può prenotare nessun evento, nemmeno gratuito.
- **Pagamenti da incassare** (Bacheca): quote dei nuovi soci o con la tessera non valida, mensilità e contributi dovuti, un solo elenco per persona.

- **Iscrizione e incasso in un passaggio**: dopo aver iscritto o prenotato qualcuno (dalla Bacheca, dalla scheda del corso o da quella dell evento), se c e qualcosa da incassare (tessera non valida, mensilità dovuta, contributo non versato) si apre subito l incasso con quella persona e le voci già compilate; altrimenti si resta dove si era.

- **Cassa per più persone** (Contabilità › Cassa per più persone, e pulsante in Bacheca): una persona paga eventi, corsi e quote per sé e per altri (familiari, altri soci, amici ospiti, anche nuovi ospiti creati lì). Un solo incasso con un solo totale e un solo resto; ogni voce resta intestata al beneficiario e in prima nota si legge "pagato da". Un evento si può pagare anche per un socio sospeso o con la tessera non in regola (e viene prenotato); per i corsi la tessera deve essere in regola (oppure si aggiunge la quota nello stesso incasso). Tutto o niente: se una voce non va, non resta scritto nulla. La cassa rapida resta com era.

- **Anno in corso**: non si chiude (si chiude solo dopo la fine dell anno) e si apre da solo il primo giorno dell anno, o al primo movimento se non lo è; un anno non ancora iniziato non si chiude.

- **Solo rimborsi**: per soci e volontari esistono solo rimborsi (mai compensi) e gli istruttori non sono un ruolo: c e un unica voce, *Rimborso spese socio/volontario*, e chi tiene un attività è il *referente*. Le vecchie voci "compenso / rimborso istruttore" si uniscono da sole a quella dei rimborsi.
- **Tesoriere**: dall area soci può solo registrare spese con la foto dello scontrino; incassi, casse e anni solari restano agli amministratori.

## Staff degli eventi: ingressi, incasso sul posto e posti

- Per ogni evento si indica lo **staff** (soci o volontari): controllano gli ingressi dall'area soci, solo per quell'evento.
- Per ogni membro dello staff c'è la spunta **"può incassare sul posto"**. Se attiva, nella schermata degli ingressi compare il modulo **"Ingresso sul posto"**: chi si presenta senza prenotare (un amico dell'ultimo minuto, un socio dimenticato) viene prenotato **solo se c'è posto**, paga il biglietto in **cassa contanti** (il primo conto di tipo contanti) e il suo ingresso è registrato subito. Il nuovo ospite richiede il socio che lo ospita. Tutto in un colpo solo: se i posti sono finiti o manca il conto non resta scritto nulla.
- Il referente e gli amministratori possono sempre incassare sul posto (gli amministratori anche dalla pagina dell'evento, con qualunque conto). L'ingresso sul posto dello staff si registra solo nel giorno dell'evento.
- **Contatore dei posti**: nella schermata degli ingressi "Posti liberi: N (x prenotati su y)" o "Posti esauriti"; nella pagina evento accanto a ogni data "x / y posti (n liberi)". Le prenotazioni (anche dall'area soci) si fermano a capienza raggiunta.

## Staff (solo soci), tesoriere che incassa e consiglio direttivo

- **Ingresso sul posto dello staff**: solo per **soci** (mai ospiti, nemmeno nuovi: li gestisce la segreteria) e solo in **contanti o POS** (si sceglie il conto tra quelli di quel tipo). Referente e amministratori da pagina evento restano senza questo limite.
- **Tesoriere**: oltre alle spese può **incassare tutto** dall'area soci (pagina `[associazionesemplice_spese]`, riquadro "Incassa"): persona, conto e fino a tre voci tra quota associativa (l'anno si calcola da solo), eventi e altre entrate. Capability `asem_collect`.
- **Consiglio direttivo**: tre cariche, assegnabili solo a soci **fondatori o ordinari in regola** con la tessera: **1 presidente**, **1 vicepresidente** e **consiglieri** (7 di default, il numero si cambia in Impostazioni → "Consiglio direttivo"). Si assegnano dalla scheda del socio; l'elenco compare in cima a "Soci e ospiti", con avviso se la tessera di qualcuno non è più in regola.

## Sicurezza: due correzioni

- **Primo accesso col solo cellulare**: non crea più nessun accesso da solo (prima chi conosceva il cellulare di un socio senza utente poteva farsi mandare il link con una email propria e prendere la sua identità). Ora la richiesta aspetta l'approvazione della segreteria.
- **Esportazioni CSV**: le celle di testo che iniziano con `=`, `+`, `-`, `@` (o tabulazione) hanno un apice davanti, così Excel e LibreOffice non le eseguono come formule (un nome ospite o una descrizione malevola non può più colpire chi apre il file). Gli importi numerici restano numeri.

## Revisione di sicurezza e bug (ottobre)

Controllo di accessi, permessi, query, pagamenti, allegati, token dei QR, calendario condiviso, importazioni, output delle pagine e logica delle prenotazioni. Corretto:

- **Messaggi di esito firmati** (`Flash`): una pagina mostra solo i messaggi scritti dal sito; un testo messo in un link (`?asemf_err=…`) non compare più come avviso ufficiale (phishing/inganno sul tuo dominio). Vale per area soci e amministrazione.
- **Ingresso sul posto e incassi del tesoriere**: un socio con la tessera scaduta non si prenota più da qui (come dal sito): deve rinnovare (il tesoriere può farlo nello stesso incasso).
- **Posti degli eventi**: il controllo della capienza e la prenotazione avvengono sotto blocco; due richieste insieme non superano più i posti né creano doppie prenotazioni.
- **Cambio di nominativo**: usa la stessa transazione della prima nota (prima, dentro un'operazione unica, poteva confermarla a metà).
- **Contenuti riservati**: gli shortcode dentro un riquadro riservato non vengono più eseguiti per chi non ha diritto (prima si eseguivano e l'esito veniva scartato).
- **Pagine di verifica e moduli di ingresso**: non si possono più incorniciare in un altro sito (clickjacking). Le viste con dati personali dichiarano alla cache di pagina di non essere memorizzate.
- **Importi**: un valore oltre il miliardo di euro (errore di battitura o tentativo di far traboccare il numero) è rifiutato.
- **Importazione Excel**: rifiutati i file con XML in UTF-16 (potevano nascondere un DOCTYPE al controllo).
- **Elenco eventi pubblico**: il numero massimo di righe è limitato a 50.

## Cassa per più persone e corsi: tesoriere e staff

- **Tesoriere**: nel riquadro "Incassa" ora ci sono anche i **corsi** (iscrive da solo e incassa il mese in corso, con le stesse regole sulla tessera). Sotto c'è **"Cassa per più persone"**: chi paga salda quote, eventi e corsi per sé e per altri (righe con persona o nuovo ospite); importo vuoto = importo standard; un solo incasso intestato a chi paga. La logica è la stessa degli amministratori (`GroupCash`).
- **Staff con incasso abilitato**: nella schermata degli ingressi, **"Un socio paga per più soci"**: un socio paga il biglietto per sé e per altri soci. Limiti: solo soci con la tessera in regola, solo l'evento dello staff e solo nel giorno dell'evento, solo contanti o POS, importi calcolati dal sito; ingresso registrato per tutti. Se uno solo non va bene non resta scritto nulla.

## Promemoria, privacy e ricevute

Si configurano in **Impostazioni → Promemoria, privacy e ricevute**.

**Promemoria per email** (spenti di default; uno al giorno, ognuno si manda una sola volta)
- tessera in scadenza (N giorni prima, impostabile) e tessera scaduta da meno di una settimana;
- corsi con rinnovo mensile: **dopo l'ultima lezione del mese** si ricorda a chi non ha ancora pagato il mese dopo (i corsi si rinnovano a inizio mese); un messaggio per persona, corso e mese; senza orari di lezione, dal 25 del mese;
- evento il giorno dopo, per chi è prenotato.
Chi non ha email (un ospite) riceve il messaggio tramite il socio che lo ospita ("per Nome Cognome"). La pagina mostra quanti ne partirebbero oggi e permette l'invio manuale.

**Privacy (GDPR)**
- *Consenso*: nella scheda persona si registra quando e come (cartaceo, sul sito, a voce, importato); filtro "Senza consenso privacy" nella Rubrica. Se indichi la pagina dell'informativa, chi attiva il proprio accesso deve accettarla e il consenso si registra da solo.
- *Accesso ai dati*: ogni socio scarica i propri dati in JSON dal suo profilo; l'amministratore dalla scheda persona.
- *Cancellazione*: **Anonimizza** toglie nome, contatti, codice fiscale, tessera e note, scollega (ed elimina, se è solo un socio) l'utente del sito e sostituisce il nome nelle descrizioni dei movimenti; i **movimenti contabili restano** (obbligo di conservazione). Non si può se ha ospiti, iscrizioni a corsi, prenotazioni future, cariche o è amministratore. Le persone anonimizzate spariscono dagli elenchi.
- *Ex soci da anonimizzare*: elenco di chi è inattivo da più di N anni (impostabile, 5 di default); decidi tu caso per caso.

**Ricevute in PDF**
- Ogni incasso ha una **ricevuta** (Prima nota → "Ricevuta PDF", "invia per email" a chi ha pagato). Numero progressivo **N/AAAA** assegnato alla prima emissione e fisso; titolo "Ricevuta di erogazione liberale" se sono solo donazioni; firma "Per l'associazione" con il nome del Presidente (se assegnato) e una riga finale a tua scelta (es. riferimento normativo). Un incasso annullato non ha ricevuta.
- **Attestazione annuale** dei versamenti di una persona (quote, contributi, erogazioni liberali con i totali): scheda persona e area soci.
- Nell'area soci: shortcode `[associazionesemplice_ricevute]` (incluso in `[associazionesemplice_area_soci]`) con l'elenco e i download. Le vede solo chi ha pagato (o il socio che ospita chi ha pagato) e gli amministratori.
- Il PDF è generato dal plugin senza librerie esterne; in CI si controlla con `pdfinfo`/`pdftotext`.

## Testi personalizzati (Impostazioni → Testi personalizzati)

Tutti i testi che il plugin mostra si possono cambiare: pagine dei soci, email e promemoria, ricevute e attestazioni in PDF, messaggi di conferma ed errore, etichette, amministrazione.

- **Come funziona**: l'elenco dei testi si ricava dal codice (ogni frase scritta nei file) e si divide in gruppi (Area soci e pagine pubbliche, Email e promemoria, Ricevute e attestazioni PDF, Etichette e messaggi comuni, Messaggi di sistema, Amministrazione). Quello che scrivi nella colonna **Personalizzato** sostituisce l'originale ovunque compaia (testo delle pagine, segnaposto e title dei campi, messaggi, oggetto e corpo delle email, PDF). Il nuovo testo è protetto: niente HTML.
- **Modifica rapida**: **Esporta tutti i testi (CSV)** (si apre in Excel: Gruppo ; Originale ; Personalizzato), cambia la colonna Personalizzato, **importa** il file (CSV o Excel). Personalizzato vuoto = torna all'originale. Si può esportare anche solo ciò che hai personalizzato.
- **Pezzi mancanti**: i testi composti da più parti (nomi, date, importi) si cambiano pezzo per pezzo; se un pezzo non è nell'elenco lo aggiungi con «Aggiungi una sostituzione» (compare nel file come gruppo "Aggiunte a mano").
- **Limiti**: la sostituzione vale per tutte le occorrenze di quel testo (anche dentro frasi più lunghe); i testi scritti negli script delle pagine (es. «Resto da dare» della calcolatrice) e le voci del menu di WordPress non passano da qui.

## Tipo di ente e termini (Impostazioni → Testi personalizzati, in cima)

- **Tipo di ente**: di serie *associazione* (femminile); si può scegliere *ente no profit*, *onlus*, *comitato*, *circolo* o aggiungerne altri a piacere (una riga `nome;f` oppure `nome;m`, es. `fondazione;f`). Il genere serve per gli articoli: «l'associazione» → «il comitato», «dell'associazione» → «del comitato», «un'associazione» → «un comitato», «la onlus»…
- **Chi partecipa**: di serie *soci*; si può scegliere *iscritti*, *sostenitori*, *componenti* o aggiungere un termine (`singolare;plurale;f|m`, es. `tesserato;tesserati;m`). Gli articoli seguono (il socio → l'iscritto, ai soci → agli iscritti, dei soci → delle associate…).
- I testi si adattano da soli in pagine, email, PDF, messaggi e amministrazione. Si sostituiscono **parole intere** (mai «soci» dentro «sociale» o «associazione») e gli indirizzi web e email non si toccano. Aggettivi e participi collegati possono restare al genere originale: si correggono nei testi personalizzati. C'è un'anteprima in pagina.

## Segreteria, regolamento e lista d'attesa

- **Segreteria** (ruolo WordPress «Segreteria»): un socio con accesso al sito che lavora nell'amministrazione senza essere amministratore del sito. Si assegna dalla scheda del socio (riquadro «Segreteria», solo amministratori). Può gestire soci e ospiti, corsi ed eventi, prima nota (incassi, spese, giroconti, conti e fondi), importazioni e report, ricevute ed esportazioni. **Non** vede Impostazioni (pagamenti online, tessera e QR, promemoria/privacy/regolamento, testi personalizzati, registro azioni), gli anni solari, né i comandi per tesoriere, cariche e anonimizzazione.
- **Regolamento** (Impostazioni → Promemoria, privacy, regolamento e ricevute): testo e/o pagina, titolo, versione. Se attivo, chi attiva il proprio accesso deve accettarlo; i soci già iscritti lo trovano in cima alla loro area e finché non lo accettano non possono prenotare (si può disattivare il blocco). Si registra data, versione e modalità (sito, modulo cartaceo, a voce); l'amministrazione lo registra dalla scheda del socio. Cambiando la **versione** tutti devono accettare di nuovo. Filtro «Regolamento non accettato» nella Rubrica. Shortcode `[associazionesemplice_regolamento]`.
- **Lista d'attesa**: a posti finiti il socio (o chi ospita) mette sé stesso o un ospite in coda dall'elenco eventi, con la posizione e il pulsante per uscire. Se qualcuno annulla, o si aumentano i posti, entra automaticamente il primo della lista e riceve una email (agli ospiti senza email arriva al socio che li ospita). Chi nel frattempo ha la tessera scaduta, è sospeso o non ha accettato il regolamento viene saltato. La coda è visibile e modificabile nella scheda dell'evento.

## Comunicazioni a gruppi e copia di sicurezza

- **Comunicazioni** (Rubrica → Comunicazioni, anche per la segreteria): un messaggio email a un gruppo — soci in regola, tutti i soci, tessera in scadenza o scaduta, scaduti, soci e volontari, consiglio direttivo, ospiti, chi non ha accettato il regolamento, iscritti a un corso o a un evento, prenotati a una data. Anteprima dei destinatari (e di chi non ha email), prova solo a te, poi invio. Ognuno riceve la **propria** email (nessun indirizzo visibile agli altri); nel testo si usano `{nome}` e `{associazione}`. Gli ospiti senza email ricevono tramite il socio che li ospita. I primi 25 partono subito, il resto continua **in background** (WP-Cron, 25 al minuto circa). Lo **storico** mostra chi l'ha ricevuta e chi no, con «Riprova le non partite». Limite di 20 comunicazioni nelle 24 ore.
- **Copia di sicurezza** (Strumenti → Copia di sicurezza, solo amministratori): un file ZIP con tutte le tabelle del plugin (una riga JSON per record), le impostazioni (senza le chiavi segrete dei pagamenti) e, a scelta, gli allegati. Avviso in Bacheca se l'ultima copia ha più di 30 giorni.
- **Ripristino**: dallo stesso file, sullo stesso sito. Sostituisce i dati del plugin con quelli della copia, **tutto o niente**, dopo aver salvato sul sito una copia dello stato precedente (se ne tengono 3, scaricabili). Gli utenti WordPress non fanno parte della copia.

## Livelli di socio, quote differenziate e nucleo familiare

- **Livelli** (Impostazioni → «Livelli di socio»): righe dinamiche, come i giorni dei corsi. Ogni livello ha un **nome** (quello che compare su tessera, elenchi ed esportazioni), una **base** (fondatore, ordinario, socio e volontario) che decide il comportamento (tessera sempre rinnovata, attività, cariche) e una **quota propria** facoltativa: se vuota vale la quota proposta di Impostazioni. All'inizio c'è un livello per base.
- Chi non ha un livello assegnato usa il nome della base e la quota predefinita: nessuna migrazione dei soci esistenti.
- Un livello con dei soci non si cancella: resta disattivato e non si può più assegnare. Serve sempre almeno un livello attivo per ogni base; la base di un livello in uso non si cambia.
- **Nucleo familiare**: nella scheda del socio si sceglie il *capofamiglia*. Il capofamiglia paga la quota piena, i familiari la quota del loro livello ridotta dello **sconto nucleo familiare** (Impostazioni, in percentuale). Il capofamiglia deve essere un socio e non un familiare; gli ospiti non hanno livello né nucleo.
- La quota calcolata (`Levels::fee_for`) è usata ovunque: incassi dal tesoriere, cassa per più persone, pagamenti online, promemoria e Bacheca.
- La copia di sicurezza include i livelli.

## Registri: libro soci, verbali, volontari e assicurazione, presenze, rendiconto

Nuova voce di menu **Registri** (accessibile anche alla segreteria) e scheda **Rendiconto** in Contabilità. Gli elenchi si scaricano in PDF e CSV (l'esportazione segue la licenza), il PDF è generato dal plugin.

- **Libro soci**: l'elenco progressivo dei soci con data di ingresso e di cessazione, livello e codice fiscale; filtri «in carica» e «cessati». La cessazione (recesso, esclusione, decesso, con motivo) si registra dalla scheda del socio e il socio resta nel libro. Gli ospiti non compaiono.
- **Verbali**: assemblee dei soci e riunioni del consiglio, con data, luogo, presenti, ordine del giorno, deliberazioni e data di approvazione. Numerazione progressiva per tipo e anno (1/2026…), PDF con firme di segretario e presidente.
- **Volontari e assicurazione**: i soci volontari non cessati con le loro polizze (compagnia, numero, periodo). Stato: in regola, in scadenza (entro 30 giorni), scaduta, nessuna polizza. In Bacheca compare un avviso se qualcuno è scoperto o in scadenza.
- **Presenze**: per ogni lezione di un corso (le lezioni vengono dal programma) o data di un evento si segna chi c'era, a lezione fatta; la prima volta sono tutti presenti e si tolgono gli assenti. Riepilogo per periodo con presenze, lezioni e percentuale; PDF a matrice (fino a 10 lezioni) o riepilogativo.
- **Rendiconto per cassa**: dall'anno solare della prima nota, entrate e uscite raggruppate per «voce di rendiconto» delle categorie, confronto con l'anno precedente, avanzo o disavanzo, saldi iniziali e finali dei conti, fondi accantonati, relazione sull'andamento (testo libero per anno) e firme di tesoriere e presidente. È un documento di lavoro: va verificato dal commercialista prima dell'approvazione.
- Database v28: tabelle `minutes`, `insurance`, `attendance`; colonne `left_on` e `left_reason` su `people`. Tutto è incluso nella copia di sicurezza.

### Assicurazioni (Impostazioni → «Assicurazioni»)

Due interruttori, entrambi spenti di default; la scheda **Assicurazioni** in Registri mostra solo le sezioni attive.

- **Registro delle assicurazioni dei volontari**: come sopra (polizze per volontario, stato e avviso in Bacheca).
- **Polizze dell'associazione**: responsabilità civile verso terzi, infortuni dei soci e altre coperture. Per ogni polizza: compagnia, numero, periodo, premio e massimale/descrizione. Per ogni tipo vale la polizza che copre di più; se la responsabilità civile è scoperta, scaduta o in scadenza (30 giorni) compare un avviso in Bacheca.
- Database v29: tabella `assoc_policies`; impostazioni `insurance_volunteers` e `insurance_association`.

## 5x1000, guida iniziale e lingue

- **5x1000** (Contabilità → Adempimenti, spento di default; lo attiva un amministratore): il messaggio per chiedere la firma ai soci con il codice fiscale dell'associazione (testo standard o personalizzato con `{associazione}` e `{codice_fiscale}`), visibile dove inserisci lo shortcode `[associazionesemplice_cinquepermille]` o il blocco omonimo; un pulsante prepara il promemoria ai soci nelle Comunicazioni, già scritto. Il registro dei **contributi ricevuti** (anno di imposta, importo, scelte, data di accredito) calcola la scadenza del **rendiconto sull'utilizzo** a 12 mesi dall'accredito e avvisa in Bacheca quando è scaduto o sta per scadere (60 giorni); il rendiconto si registra con data e descrizione dell'uso.
- **Guida iniziale** (Impostazioni → Guida iniziale): sette passi controllati sullo stato reale dei dati (denominazione e codice fiscale, quota, soci, presidente, area soci, primo corso o evento, copia di sicurezza), le funzioni facoltative con il loro stato (attive/spente) e le risposte alle domande più comuni. In Bacheca compare un avviso finché mancano passi; si può nascondere (per utente).
- **Lingue** (Impostazioni → Testi personalizzati, in cima): i testi sono scritti in italiano; un **pacchetto di traduzione** è una tabella «testo italiano → traduzione» applicata a pagine, email e PDF prima delle personalizzazioni (che hanno sempre la precedenza). Il pacchetto **inglese** è incluso (`includes/languages/en.json` (Pro)). Si possono caricare altre lingue (CSV, Excel o JSON con colonne «Originale» e «Traduzione», partendo dall'esportazione dei testi) con un codice (`fr`, `de`, `es`…) e un nome. Le parole singole e brevi («Salva», «Data») si traducono solo se sono il testo intero. Le frasi senza traduzione restano in italiano; la pagina dei testi resta sempre in italiano.
- Database v30: tabella `fivepm`; impostazioni `fivepm_enabled`, `fivepm_text`, `language`.

## Impostazioni in sezioni e WooCommerce

**Impostazioni** ha tre sezioni, ognuna con le sue schede:

- **Ente e funzioni**: Generale (denominazione, anno fiscale, quota, livelli, sconto familiare e l'elenco delle **funzioni attive**: tessera digitale, QR della tessera, biglietti QR, Wallet, calendario pubblicato, regolamento, promemoria, assicurazioni, 5x1000), promemoria/privacy/regolamento/ricevute, testi e lingua, guida iniziale.
- **Tecniche** (solo amministratori): Integrazioni (WooCommerce, collegamenti con gli altri servizi), Pagamenti online (Stripe e PayPal), Tessera/QR/Wallet (credenziali e rigenerazione), Copia di sicurezza, Registro azioni.
- **Contabilità**: opzioni contabili (interruttore per **Report e rendiconto**: spento, le schede spariscono ma la prima nota resta) con i rimandi a quota, anni solari, conti e fondi, ricevute.

**Ruoli**: il plugin lavora solo sul ruolo «Amministratore» di WordPress e sui suoi tre ruoli (Socio, Segreteria, Dipendente). I ruoli standard di WordPress (Editore, Autore, Collaboratore, Sottoscrittore) e quelli di altri plugin non ricevono né perdono permessi: chi non è amministratore entra nel pannello solo con il ruolo Segreteria o Dipendente (si assegnano dalla scheda del socio e da Rubrica soci → Dipendenti) o come presidente o vicepresidente in regola. Tesoriere e staff degli eventi restano ruoli sulle persone.

**WooCommerce** (Impostazioni → Tecniche → Integrazioni, spento di default): la compatibilità si attiva con «Usa WooCommerce per i pagamenti online» e sostituisce Stripe e PayPal come gateway.
- Ogni **quota associativa** (per livello di socio) e ogni **corso o evento** si collega a un prodotto semplice (meglio se virtuale); un **prodotto generico** copre le voci senza un prodotto proprio, come le mensilità.
- Il socio sceglie le voci da «Pagamenti» nell'area soci e va al checkout del negozio: nel carrello il **prezzo è quello calcolato dal server** (quota del livello, sconto familiare, mensilità dovute), non quello di listino.
- Quando l'ordine passa a «in lavorazione» o «completato» l'incasso entra in prima nota (conto «WooCommerce», ricevuta e tessera rinnovata) **una sola volta**; se l'importo pagato è diverso da quello atteso entra come «non abbinato» e il pagamento va controllato. Ordini annullati o falliti chiudono il pagamento in attesa. Gli ordini senza voci Associazione Semplice non vengono toccati; i rimborsi si registrano a mano.
- Database v31: tabella `woo_links`; impostazioni `woo_default_product`, `card_enabled`, `reports_enabled`.

**Importa da WooCommerce** (Impostazioni → Pagamenti online, solo amministratore): per chi ha usato il negozio e vuole incassare direttamente, senza la compatibilità.
- `WooImport` legge le chiavi già salvate dai plugin ufficiali del negozio: WooCommerce Stripe Gateway (`woocommerce_stripe_settings`, chiavi della modalità in uso), WooCommerce PayPal Payments (`woocommerce-ppcp-data-common`, prima `woocommerce-ppcp-settings`), SumUp Payment Gateway for WooCommerce (`woocommerce_sumup_settings`). Nomi verificati sul sorgente dei plugin il 20/11/2026: se un plugin cambia dove salva le chiavi, il riquadro non le trova più e basta.
- Il riquadro compare solo se trova qualcosa (anche con WooCommerce spento: le opzioni restano). Mostra plugin di provenienza, modalità e chiavi mascherate; l'azione `asem_import_woo_payments` copia solo i metodi spuntati che superano `PaymentConfig::validate_gateway()`, cifra i segreti come sempre e scrive `payments.woo_imported` nel registro azioni (mai le chiavi).
- **Non cambia** il metodo scelto in «Come incassare online» e **non importa** il segreto del webhook di Stripe (vale solo per l'indirizzo del negozio: va creato nuovo).
- Non importabili, con spiegazione a schermo: Stripe collegato come app (chiave che scade dopo un'ora), WooPayments (nessuna chiave sul sito), PayPal Standard (solo email). Le chiavi nate dal collegamento «Connetti» si importano con un avviso: possono smettere di funzionare scollegando il negozio.

## App installabile (PWA) e notifiche push

Impostazioni → Tecniche → **App e notifiche** (spenta di default; gli interruttori sono anche nell'elenco delle funzioni di «Generale»).

- **App installabile**: manifest, service worker e icone sono serviti dalla radice del sito (`/asem-manifest.webmanifest`, `/asem-sw.js`, `/asem-offline.html`, `/asem-icon-192.png`) senza regole di riscrittura; il sito aggiunge ai suoi `<head>` manifest, colore del tema (colore d'accento) e icona per iPhone. Nome e nome breve si scelgono qui (vuoto = denominazione); l'icona è un PNG quadrato (≥192 px, meglio 512) caricato nella libreria media, altrimenti l'icona del sito o un quadrato del colore d'accento. La sezione «App e notifiche» dell'area soci (anche shortcode `[associazionesemplice_app]`) mostra «Installa l'app» e, su iPhone, le istruzioni per la schermata Home.
- Il **service worker non salva mai le pagine**: i dati personali restano solo in rete. Offre soltanto una pagina «Sei offline», la cache degli stili e degli script del plugin e le notifiche. Spegnendo l'app il service worker si rimuove da solo dai dispositivi.
- **Notifiche push** (Web Push, RFC 8291 con cifratura aes128gcm e firma VAPID ES256, in puro PHP con openssl): il socio le attiva con un tocco dall'area soci su ogni dispositivo (al massimo 10 per utente). Partono insieme alle email per: **comunicazioni a gruppi**, **avvisi dei volontari** agli iscritti, **promemoria** e **posti liberati dalla lista d'attesa**; chi non le ha attivate riceve solo l'email. Gli indirizzi delle sottoscrizioni devono essere https e di un servizio di push noto (Google, Mozilla, Apple, Microsoft): niente richieste verso indirizzi arbitrari. Le sottoscrizioni scadute (404/410) o con 5 errori di seguito vengono tolte. Le chiavi VAPID sono create alla prima accensione (la privata è cifrata nel database) e si possono rigenerare.
- Requisiti: sito in https, permalink «carini», estensione openssl di PHP per le notifiche. Su iPhone servono iOS 16.4+ e l'app aggiunta alla Home.
- Database v32: tabella `push_subs`; impostazioni `pwa_enabled`, `push_enabled`, `pwa_name`, `pwa_short_name`, `pwa_icon_id`.

## Controllo di sicurezza di tutto il codice (ottobre, terzo giro)

Corretto:
- **Copie di sicurezza**: i file salvati prima di un ripristino avevano un nome prevedibile (data e ora) in una cartella che su server diversi da Apache (dove `.htaccess` non vale) può essere raggiungibile da web, e contengono tutti i dati. Ora il nome ha un suffisso casuale di 16 caratteri esadecimali e le copie con il vecchio nome vengono rinominate alla prima apertura dell'elenco.
- **Ripristino**: le impostazioni lette da una copia ora passano dai controlli delle impostazioni (come se le avesse salvate un amministratore), invece di essere scritte così come sono.
- **Traduzioni**: una parola breve tradotta (corrispondenza sul testo intero) veniva inserita senza escape nell'HTML; ora è trattata come testo, anche negli attributi.
- **Comunicazioni**: l'oggetto è sempre su una riga; due passaggi insieme (cron e pagina) non mandano più due volte la stessa email (ogni destinatario viene preso in carico prima dell'invio).
- **Notifiche push**: tempo massimo per ogni invio (8 secondi) per non rallentare le email; chi resta indietro riceve comunque l'email.
- **Privacy**: l'anonimizzazione toglie anche polizze, dispositivi con le notifiche, destinatari delle comunicazioni, motivo di uscita e legami del nucleo familiare; l'esportazione dei dati comprende polizze, presenze e data di uscita.

Verificato senza trovare problemi: query SQL (tutte preparate o con valori fissi), permessi e nonce di ogni azione, escape dell'output delle pagine nuove, lettura dei file Excel (nessun DOCTYPE né entità), accesso alle ricevute, gli indirizzi dei servizi di push (solo https e servizi noti), ordini WooCommerce (il prezzo viene sempre dal server e l'ordine si registra una sola volta).

## Revisione riga per riga dei file letti solo di sfuggita (ottobre, quarto giro)

Rilette per intero le pagine di amministrazione, l'importazione, le tessere per il wallet, la licenza, i fondi, i registri, i promemoria, le azioni del sito e gli script.

Corretto:
- **Importazione da file**: il codice dell'anteprima veniva salvato con le maiuscole e poi cercato in minuscolo, quindi l'anteprima risultava sempre «scaduta» e non si poteva importare dal pannello. Ora il codice è sempre in minuscolo.
- **Soci usciti**: chi lascia l'associazione risulta sospeso (non prenota, non riceve promemoria né comunicazioni ai soci, non compare tra i soci da rinnovare). Per i fondatori la tessera termina alla data di uscita. Togliendo la cessazione il socio torna in carica; finché c'è la cessazione non si può riattivare. Il QR della tessera e la tessera nell'area soci non risultano più valide per un socio sospeso o uscito.
- **Prenotazioni e rimborsi**: la prenotazione di un posto fallisce con «riprova» se il blocco non si ottiene (prima proseguiva senza); l'estinzione di un fondo avviene sotto blocco e in un'unica transazione (uscita, voce del fondo e chiusura insieme: un doppio clic non paga due volte); i promemoria si prenotano prima di essere spediti (cron e «Invia ora» insieme non mandano due email).
- **Licenza**: avvisi, comunicazioni, app installabile e notifiche push ora si fermano con la licenza non in regola, come descritto in `LICENZE.md` (prima era controllato solo l'invio dei promemoria).
- **Privacy**: l'anonimizzazione toglie il nome anche dalle voci dei pagamenti online, dal nome dei fondi, dalla firma degli avvisi e dai dati precedenti salvati dagli import; il registro delle azioni non scrive più il nome dei fondi.
- **Pagamenti online**: l'elenco mostra «WooCommerce» per gli ordini del negozio (prima li indicava come Stripe).
- **Controlli sui dati**: lunghezza di nome, cognome, email, cellulare e codice fiscale, data di ingresso reale, anno della tessera di un incasso, mese del registro presenze, periodo dell'attestato presenze, data nel contesto dell'incasso, nome del file scaricato, attributi dei blocchi, valori non testuali nei pacchetti di traduzione.
- **Troncamenti**: i testi lunghi si accorciano per caratteri e non per byte (niente lettere accentate spezzate).
- **Varie**: segno di spunta «può incassare» con un carattere rovinato, filtri del registro azioni completati, dati dei blocchi nell'editor protetti da `</script>`, descrizioni di alcune funzioni.

Verificato senza trovare problemi: esportazioni CSV (le celle che iniziano con `=`, `+`, `-`, `@` vengono neutralizzate), importazione di prima nota e soci, firma e contenuto delle tessere Apple e Google, caricamento dell'icona dell'app, caricamento delle credenziali del wallet, script del sito e dell'amministrazione (nessun HTML costruito con dati dell'utente), controllo dei biglietti QR.

Limiti noti: i nomi scritti a mano nei verbali (elenco dei presenti) non vengono anonimizzati; l'invio degli avvisi ai partecipanti di un'attività avviene in un solo passaggio (le comunicazioni a gruppi invece a gruppi di 25).

## Verifica da attaccante: pagamenti e dati personali (ottobre, quinto giro)

Controllato il codice cercando di intercettare i pagamenti e di rubare dati personali. Corretto:

**Pagamenti**
- **Incasso non perso**: un pagamento annullato sul sito (o scaduto) ma poi riuscito al gateway veniva ignorato dal webhook e dal controllo periodico, quindi i soldi arrivavano senza comparire in prima nota. Ora un pagamento si registra anche da «annullato», «scaduto» o «non riuscito» se il gateway conferma l'incasso; l'indirizzo di annullo, prima di chiudere un pagamento, interroga il gateway.
- **Valuta**: si contano solo gli euro (Stripe, PayPal e ordini del negozio). Una valuta diversa non entra come euro: il pagamento va «da controllare».
- **Modalità**: un evento di Stripe di prova non registra incassi su un sito in modalità reale, e viceversa. La modalità reale di Stripe e di PayPal non si accetta su un sito http.
- **WooCommerce**: con i metodi fuori linea (bonifico, assegno, contrassegno; altri metodi, come il pagamento in sede, si aggiungono con il filtro `asem_woo_offline_methods`) l'ordine nasce «in attesa» o «in lavorazione» senza che sia entrato denaro. Ora la quota si registra solo a ordine completato; con carta e PayPal basta «in lavorazione». Il negozio deve usare l'euro.
- **Registrazione interrotta**: un pagamento rimasto «in registrazione» (server fermato a metà) viene segnalato «da controllare» dopo 15 minuti; non si riprova da soli per non registrare due volte una parte.
- **Abusi**: al massimo qualche pagamento avviato all'ora per utente; negli avvisi dei volontari non si possono scrivere indirizzi web né IBAN (il modo più comune per dirottare i pagamenti dei soci); ogni cambio di IBAN avvisa gli amministratori.

**Dati personali**
- **Scoperta dei soci**: aggiungere un ospite con un cellulare già di un socio ora dà un messaggio che non rivela nulla (prima diceva che il numero era di un socio, e si potevano provare numeri a tappeto).
- **QR e tessera**: un socio sospeso o uscito non risulta valido (prima il QR diceva «valida» finché non scadeva).
- **Primo accesso**: non più di qualche email all'ora allo stesso socio (nessuno può inondare la casella di un socio); l'attivazione dal link chiede anche il codice fiscale, che deve coincidere con quello registrato dalla segreteria (un link ricevuto per errore non basta più per attivare l'accesso di un altro).
- **Privacy**: l'anonimizzazione toglie anche indirizzo, CAP e comune.

Verificato senza trovare problemi: firma e tolleranza del webhook di Stripe, conferma diretta col gateway al ritorno del socio, chi può vedere un pagamento (solo chi lo ha avviato), prezzi sempre calcolati dal server, ricevute e allegati (permessi e codici), copie di sicurezza (nessuna chiave segreta, tabelle e file riconosciuti), tipi di contenuto di appoggio di WP All Import (non pubblici), pagine con dati personali fuori dalla cache.

Resta un rischio accettato: la risposta del «Primo accesso» è sempre la stessa, ma l'invio dell'email richiede un po' più di tempo di un rifiuto; con il limite per connessione e per indirizzo è impraticabile da sfruttare in massa.

## Limiti, gruppi e comportamenti configurabili (Impostazioni → Tecniche → Limiti e soglie)

Tutti i limiti operativi mantengono il valore predefinito di sempre ma si possono cambiare dal pannello (solo amministratori), ognuno con minimo e massimo di sicurezza e con una spiegazione di cosa succede se lo si alza o lo si abbassa. Sono raccolti in `Limits.php` (una voce per limite: gruppo, valore predefinito, intervallo, descrizione e rischi) e salvati nelle impostazioni; un ripristino riporta tutto ai valori predefiniti.

- **Comunicazioni**: comunicazioni a gruppi nelle 24 ore (20), email per gruppo di invio (25), avvisi per attività nelle 24 ore (5), durata degli avvisi in bacheca (45 giorni), link e IBAN negli avvisi dei volontari (non consentiti), tempo massimo per le notifiche push (8 s), dispositivi per utente (10).
- **Accessi**: richieste di primo accesso per connessione (10/ora) e per email (3/ora), domande di adesione per connessione (5/ora) e in attesa (200), tentativi di attivazione (15/ora), validità del link (30 giorni), durata dell'accesso dei soci senza «Ricordami» (12 ore), coda delle richieste (200), indirizzo e codice fiscale obbligatori all'attivazione (sì), blocco di prenotazioni e pagamenti con profilo incompleto (sì).
- **Pagamenti**: importo minimo (0,50 €), attesa prima di ricontrollare (10 minuti), scadenza dei pagamenti non confermati (3 giorni), pagamenti avviati per utente all'ora (10), invii delle coordinate per email all'ora (3).
- **Dati**: righe e dimensione dei file di importazione (5000 righe, 20 MB), allegati per movimento e peso (10, 10 MB), copie di sicurezza conservate (3).
- **Soci**: mesi di tessera scaduta prima di proporre la sospensione (8), giorni di promemoria dopo la scadenza (7).

## Dati obbligatori per chi attiva l'accesso dal sito

- Chi attiva il proprio accesso dal link ricevuto deve indicare **codice fiscale** (controllato: forma e carattere di controllo, anche con l'omocodia), **indirizzo, CAP e comune** (la provincia è facoltativa). Se la segreteria aveva già registrato il codice fiscale, quello scritto deve coincidere: è un secondo controllo oltre al link.
- Chi si attiva dal «Primo accesso» (link per la password via email) trova nell'area un riquadro «Completa i tuoi dati»; finché mancano non può prenotare né pagare online (si può spegnere).
- L'iscrizione fatta dalla segreteria resta snella: indirizzo e codice fiscale sono facoltativi. Gli stessi dati si leggono dall'importazione (colonne Indirizzo, CAP, Comune, Provincia), si esportano in CSV, compaiono nell'esportazione dei dati della persona e si tolgono con l'anonimizzazione.
- Tutto questo si può disattivare da Limiti e soglie.

## Pagamenti: più metodi insieme e bonifico

- **Stripe e PayPal insieme**: nuova scelta «Stripe e PayPal insieme». Nell'area soci compare un pulsante per metodo, con la **dicitura** e la **nota** che scegli (ad esempio «Paga a rate con PayPal»); se la configurazione di uno dei due è incompleta resta attivo l'altro. WooCommerce resta alternativo. Anche le diciture del negozio si personalizzano.
- **Pagamenti online disattivabili**: con «Nessuno» i soci vedono cosa devono e l'invito a pagare in sede, oppure il bonifico.
- **Bonifico** (spento di default): uno o più IBAN (fino a 5, controllati con la cifra di controllo) mostrati nell'area soci accanto a ciò che si deve pagare, con la causale già pronta («Cognome Nome - voci») e il pulsante «Copia»; il socio se li fa mandare per email (sempre e solo al suo indirizzo, con un limite all'ora); si possono aggiungere ai promemoria di pagamento; lo shortcode `[associazionesemplice_bonifico]` li mostra anche a chi non è socio (donazioni). Le coordinate si modificano solo da Impostazioni → Pagamenti online (amministratori): ogni cambio finisce nel registro azioni con l'IBAN mascherato e avvisa per email tutti gli amministratori.
- **Donazioni con PayPal** (spente di default, Cassa → Donazioni): le donazioni sono disponibili **solo se PayPal è configurato** (conto PayPal Business, email o ID commerciante, e raccolta accesa); senza, i moduli non compaiono ai visitatori e chi gestisce vede un avviso. Il donatore paga sul sito di PayPal (nessun dato di pagamento passa dal sito). La **raccolta generale** ha lo shortcode `[associazionesemplice_donazioni]`; ogni **raccolta** creata nella pagina (nome, titolo e causale, testo, importi, attiva/spenta) ha il suo shortcode `[associazionesemplice_donazioni id="N"]`, con il pulsante «Copia» nell'elenco. I numeri delle raccolte eliminate non si riusano. Limite: `donate_max_campaigns` (default 20) in Limiti e soglie. Le donazioni ricevute si registrano in prima nota come «Erogazione liberale».

## Configurazione guidata

Al primo avvio (e a richiesta da Strumenti → Configurazione guidata) una procedura a domande, riservata agli amministratori, porta alla configurazione. È pensata per **non spaventare**: poche domande indispensabili; i dettagli stanno in «Più dettagli» (a scomparsa) o in domande che compaiono solo se servono. Un indicatore dice in quale **sezione** ci si trova (Ente: ente e partita IVA · Gestione: cosa ti serve · Pagamenti: quota e pagamenti · Aspetto: pagine e privacy) senza contare le schermate; l'elenco dei soci, facoltativo, non si conta. Senza JavaScript le schermate compaiono tutte insieme.

1. **Il tuo ente**: nome, tipo, come si chiama chi partecipa, se si accettano ospiti, chi può iscriversi (chiunque può chiedere / solo su presentazione). *Più dettagli*: codice fiscale, inizio dell'anno fiscale, sede.
2. **Partita IVA** (sì/no): se sì, numero e regime. *Più dettagli*: aliquota, importi IVA compresa o esclusa, IVA sulle quote, codice SDI.
3. **Cosa ti serve** (sì/no): corsi ed eventi, soldi e prima nota (se sì: riga in fondo alle ricevute), conti e fondi, contabilità (se sì: 5x1000), bilanci e rendiconto, libro soci e verbali, comunicazioni via email. *Più dettagli*: le altre funzioni facoltative, tutte spente. Una parte spenta sparisce dal menu; i dati non si toccano.
4. **Quota associativa**. *Più dettagli*: altri tipi di socio e sconto per il nucleo familiare.
5. **Pagamenti dei soci** (solo con la prima nota): nessuno, Stripe, PayPal, Stripe e PayPal insieme, WooCommerce (con il collegamento o la creazione dei prodotti), bonifico; guide dei fornitori in una nuova finestra.
6. **Pagine del sito**: la pagina dell'informativa privacy si sceglie tra le pagine già presenti su WordPress; le pagine con gli shortcode si propongono per area in base alle risposte.
7. **Elenco dei soci**: «Vuoi importare ora l'elenco dei soci e degli ospiti?» (le importazioni sono sempre disponibili dagli Strumenti).

Il tempo di inattività prima di proporre l'anonimizzazione (5 anni di default) si cambia solo dalle impostazioni. Le chiavi dei fornitori e gli IBAN non passano dalla procedura: dopo l'applicazione si viene portati in Pagamenti online. Il primo avvio apre la procedura una sola volta; sui siti già in uso resta disponibile dagli Strumenti. «Salta per ora» la rimanda senza cambiare nulla. Se un passo non è presente nei dati inviati, ciò che era già impostato non cambia.

**Ospiti**: se l'ente non li accetta (anche da Impostazioni → Soci e quote) non se ne registrano di nuovi, il pulsante «Nuovo ospite» sparisce e la sezione «I miei ospiti» non compare nell'area soci; gli ospiti già registrati restano.

## Impostazioni per ambito e dati fiscali dell'ente

Le Impostazioni sono raggruppate per ambito: **Ente e fiscalità** (dati e fiscalità, privacy/regolamento/ricevute, testi e lingua), **Soci e identità** (soci e quote, tessera/QR/Wallet, ruoli e accessi), **Soldi** (pagamenti online), **Contabilità**, **Comunicazioni** (app e notifiche), **Sistema** (limiti, integrazioni, copia, registro azioni, guida).

La scheda **Dati e fiscalità** raccoglie denominazione, tipo di ente, codice fiscale (11 cifre con cifra di controllo, oppure 16 caratteri), iscrizione (RUNTS o altro), mese di inizio dell'anno fiscale, sede, PEC e la **partita IVA**. L'IVA è un livello minimo, pensato per chi ha un commercialista che completa i quadri:
- senza partita IVA non compare nulla di fiscale (niente aliquote né importi IVA);
- con la partita IVA (controllata: 11 cifre e cifra di controllo, anche con il prefisso IT) si sceglie il regime, l'aliquota proposta (22, 10, 5, 4, 0 %) e se gli importi si inseriscono IVA compresa o esclusa; il codice destinatario SDI è facoltativo;
- in regime forfettario l'IVA non si applica;
- lo scorporo (`Fiscal::split`) calcola imponibile, IVA e totale in centesimi, mantenendo sempre la somma esatta.

## Strumenti

La voce di menu **Strumenti** raccoglie in un unico posto ciò che riguarda importare, esportare, copiare e collegare, ognuno con la sua funzione (l'organizzazione interna si potrà riordinare in seguito):
- **Panoramica**: i riquadri Importare, Esportare, Calendari, Copie e collegamenti, con solo ciò che serve (le parti spente nella configurazione guidata non compaiono; le voci riservate agli amministratori sono nascoste alla segreteria).
- **Importa da Excel/CSV** e **WP All Import**.
- **Esporta**: soci e ospiti, prima nota e rendiconto per cassa (anno solare), report delle attività (anno fiscale), in CSV con punto e virgola e virgola decimale.
- **Calendari**: calendario interno di tutte le attività e indirizzo del calendario pubblicato; il calendario della singola attività resta nella sua scheda. Il calendario è raggiungibile anche dalla Bacheca.
- **Copia di sicurezza** e **Integrazioni** (prima nelle Impostazioni).

## IVA su quote, attività, incassi e spese

Solo se l'ente ha la partita IVA (e non è in regime forfettario); altrimenti non compare nulla di fiscale. Gli importi si memorizzano sempre **IVA compresa** (quello che paga o incassa chi partecipa): l'IVA è un'informazione contenuta nell'importo.
- **Attività**: nella scheda si sceglie l'aliquota (o «Fuori campo IVA», per i contributi che non sono operazioni commerciali) e se gli importi scritti sono IVA compresa o esclusa; se esclusa, il contributo viene salvato con l'IVA aggiunta. Per le nuove attività si propone l'aliquota e la modalità dell'ente.
- **Quote associative**: un'unica aliquota (di norma fuori campo IVA) in Dati e fiscalità.
- **Incassi**: l'aliquota è automatica (quota associativa o attività) oppure scelta nel modulo; gli importi si possono scrivere IVA compresa o esclusa. Ogni riga della prima nota registra aliquota e IVA contenuta; gli incassi online e alla porta usano l'aliquota della voce.
- **Spese**: aliquota e modalità nel modulo; la spesa registra l'importo con l'IVA e l'IVA contenuta.
- **Ricevute**: mostrano la partita IVA dell'ente e, per ogni aliquota, imponibile e IVA contenuta.
- **Prima nota**: l'importo di ogni riga resta quello lordo, con la nota «di cui IVA»; l'esportazione CSV aggiunge aliquota, imponibile e IVA, per il commercialista.

## Cassa e Contabilità

Due voci di menu separate sulla **stessa prima nota** (che è unica e si usa in modo diverso):
- **Cassa** — la cassa di tutti i giorni, per cassa e per anno fiscale: scheda *Cassa* (disponibilità reale = saldi dei conti meno i fondi accantonati, entrate e uscite dell'anno fiscale, ultimi movimenti), *Prima nota*, *Nuovo incasso*, *Cassa per più persone*, *Nuova spesa*, *Giroconto*, *Conti e fondi*.
- **Contabilità** — per anno solare e per gli adempimenti: *Anno solare* (stato dell'anno, prima nota dell'anno, rendiconto e report), *Anni solari* (apertura e chiusura), *Report*, *Rendiconto*, *Adempimenti* (5x1000; con la partita IVA anche l'indicazione per esportare la prima nota con aliquota e IVA per il commercialista).

Nella configurazione guidata le parti sono indipendenti: «Cassa e prima nota», «Conti e fondi», «Contabilità» (dipende dalla prima nota) e «Bilanci e rendiconto» (dipende dalla contabilità). Se la contabilità la tiene un altro, si risponde no e resta solo la prima nota con incassi, spese e conti: il resto non si vede e non si configura. Spegnere una parte non cancella nulla.

## Ruoli e permessi

I permessi derivano dai dati della persona, non solo dai ruoli di WordPress. Ruoli dell'ente:
- **Amministratore** del sito: tutto, comprese impostazioni, pagamenti online e copia di sicurezza.
- **Segreteria** (ruolo «Segreteria», si assegna dalla scheda del socio): gestisce soci, attività, incassi, contabilità, registri e comunicazioni dall'amministrazione, senza essere amministratore del sito e senza impostazioni.
- **Presidente e vicepresidente** (cariche del consiglio, in regola con la tessera): agiscono come la segreteria su tutto; se la carica o la tessera finiscono, i permessi finiscono con esse. Entrano nell'amministrazione come la segreteria.
- **Dipendente** (ruolo `asem_employee`, Rubrica soci → Dipendenti; nel plugin gratuito, quindi in tutte le edizioni): utente WordPress a parte, **non è un socio** (nessuna scheda nel libro soci, nessuna tessera, non conta per le assemblee). Parte con le capability della segreteria. Amministratori del sito, presidente e vicepresidente possono togliergli, uno per uno, solo questi sei permessi: corsi; eventi; incassi; registrazione delle spese; emissione dei rimborsi; visualizzazione di fondi, casse e conti. Il controllo è unico (`Employees::gate()` su `admin_init`, per pagine, admin-post, ajax ed esportazioni; `Access::user_can()` per area soci e REST; gli elenchi mostrano solo ciò che resta permesso) e la tabella di cosa dipende da cosa è in `EmployeeRules`. Ogni cambio di permessi è nel registro azioni (`employee.permission_removed` / `employee.permission_restored`). Ha un primo e un ultimo giorno di servizio facoltativi: fuori dal periodo non opera e non conta tra i lavoratori del RUNTS (filtro `asem_runts_workers_count`). Se è anche socio i due accessi sono separati: da dipendente l'utente WordPress, da socio l'accesso personale all'area soci (nessun flusso li collega: `PeopleService::ensure_wp_user()` non collega mai un socio a un dipendente).
- **Tesoriere** (scheda del socio, solo amministratori): dall'area soci incassa, registra le spese, **iscrive nuovi soci** (solo ordinari, bastano nome e cognome) e **vende gli eventi** (incasso sul posto); non vede comunicazioni né impostazioni.
- **Volontario**: non gestisce soldi; per le attività di cui è referente gestisce comunicazioni agli iscritti, staff e ingressi.
- **Staff dell'ente** (scheda del socio, assegnabile anche dalla segreteria): verifica gli ingressi di tutti gli eventi; non incassa e non gestisce soldi né comunicazioni.
- **Staff dell'evento** (scheda dell'attività): verifica gli ingressi di quell'evento e, se l'incasso è abilitato per lui, incassa il biglietto sul posto.
- **Socio**: i propri dati, tessera, prenotazioni e pagamenti.

La matrice «chi può fare cosa» qui sopra riassume i ruoli dell'ente; i permessi si assegnano dalla scheda della persona (Rubrica soci).

## Aree del sito, blocchi e widget

Le viste (shortcode, blocco Gutenberg «Associazione Semplice», widget Elementor «Associazione Semplice») sono raggruppate per area e nei selettori compaiono nominate e ordinate così («Soci · Tessera digitale»):
- **Soci**: area soci, tessera, le mie attività, pagamenti, ricevute, regolamento, ospiti, profilo, avvisi, calendario, app.
- **Segreteria**: `[associazionesemplice_segreteria]` — richieste di accesso da evadere e collegamenti alla gestione (visibile a segreteria, presidente e vicepresidente; agli altri compare un avviso).
- **Tesoriere**: `[associazionesemplice_tesoriere]` — incassi, cassa per più persone, spese con foto dello scontrino, nuove iscrizioni e vendita degli eventi (il vecchio `[associazionesemplice_spese]` continua a funzionare).
- **Eventi**: area volontari (le attività che gestisci, avvisi, iscritti) e ingressi agli eventi (prenotati, QR, registrazione per responsabili e staff).
- **Pubblico**: elenco attività, prossimi eventi, coordinate per il bonifico, 5x1000, accesso.

La configurazione guidata propone e crea le pagine per area, solo quelle che servono (tesoriere con la prima nota, ingressi con i corsi e gli eventi, bonifico con le coordinate, 5x1000 se attivo); le pagine già create non si duplicano. Le pagine che mostrano contenuti riservati controllano i permessi di chi le apre.

L'ultimo passo della procedura chiede se si vuole importare subito l'**elenco di soci e ospiti** (un unico file Excel o CSV: i soci prima, poi gli ospiti con il socio ospitante); alla conferma, a fine configurazione, si apre l'importazione con anteprima e conferma prima di salvare. La procedura si riapre da Strumenti → Configurazione guidata; la Bacheca la propone solo finché non è stata fatta o rimandata.

## Eventi: anno fiscale, partecipanti ed eliminazione

- **Stesso anno fiscale**: un corso e ogni evento iniziano e finiscono nello stesso anno fiscale. Le date di un evento (nuova, spostata, generata o ricorrente) e le date di inizio e fine di un corso devono cadere nell'anno fiscale dell'attività; altrimenti il salvataggio è rifiutato e non resta nulla a metà.
- **Partecipanti attesi**: nell'elenco di tutte le attività (la prossima data di ciascun evento, o gli iscritti in corso) e nella scheda dell'evento una lista a scomparsa (una voce per ciascuna delle prossime date, o gli iscritti in corso per un corso) con il collegamento WhatsApp per chi ha lasciato il cellulare.
- **Eliminazione completa dell'evento** (solo amministratori, da «Elimina l'evento» nella scheda): cancella date, prenotazioni, iscrizioni, lista d'attesa, staff, presenze, avvisi, quote accantonate per il referente e collegamenti. Due passaggi: 1) si sceglie cosa fare delle somme incassate; 2) riepilogo con il messaggio sulla prima nota e conferma doppia (spunta e nome dell'evento scritto).
  - **Restituisci le somme**: gli incassi restano in prima nota e per ciascuno si registra, a oggi, un'uscita «Restituzione quote» sullo stesso conto e con la stessa modalità (anche l'IVA contenuta viene stornata). Il denaro va restituito davvero; per i pagamenti online il rimborso va fatto dal pannello del fornitore.
  - **Annulla gli incassi, come se non fossero mai avvenuti**: gli incassi vengono annullati (spariscono da saldi, report, rendiconto e ricevute; restano tra gli annullamenti e nel registro azioni); facoltativamente anche le spese collegate. Nessuna restituzione viene registrata, tranne quella degli importi a favore (vedi sotto).
  - **Importi a favore, sempre restituiti**: con entrambe le scelte, per ogni mese di corso già cominciato si registra, a oggi, l'uscita «Restituzione quote» della parte versata per lezioni non tenute (comprese le lezioni annullate dall'associazione nei mesi già fissati), alla persona che ha pagato. Senza il corso nessuno li scalerebbe più. Non si restituisce due volte: si tolgono gli importi a favore di quel mese già restituiti, chiusi come scaduti, scalati da un mese poi frequentato o recuperati con una lezione già tenuta, e niente per chi ha già avuto l'iscrizione cancellata o per gli incassi già sistemati con la cancellazione della singola iscrizione. I mesi pagati in moneta interna seguono la stessa regola: la parte non goduta torna in moneta con entrambe le scelte. La pagina di conferma mostra l'importo in tutti e due i casi; il registro azioni («activity.deleted») riporta `favor_cents` e il dettaglio per persona.
  - **Solo il non fruito**: restituzione e annullamento valgono solo per ciò che non è ancora stato svolto. Un incasso collegato a una data già passata, relativo a un mese in cui si è tenuta almeno una lezione (o, senza data né mese, di un evento già cominciato) resta in prima nota senza restituzione. Una data di oggi conta come svolta solo se l'orario di inizio è passato. Gli eventi ricorrenti si annullano per singola data o «questa e le successive» (le passate non si toccano). Vale anche per la cancellazione di una singola iscrizione: il fruito resta, con il residuo (da incassare o da restituire a mano) mostrato nella pagina. Se un mese di corso è in parte svolto, eliminando il corso si rende la quota delle lezioni non tenute, con qualunque scelta. «Non rinnova»: l'iscritto che smette resta nel corso fino alla fine del periodo pagato e non deve più nulla (niente restituzione: il mese è fruito).
  - I movimenti che restano non sono più collegati all'evento e riportano «[Evento eliminato: nome]». Si può avvisare per email chi era prenotato o iscritto.
  - Non si procede se ci sono movimenti in un anno solare chiuso (o l'anno della restituzione è chiuso) o un pagamento online in corso; tutto avviene in un'unica transazione.
- **Cancellazione di una singola iscrizione** (solo amministratori, dal collegamento accanto al partecipante): stesso criterio e stessa doppia conferma, con il nome della persona da scrivere. Per gli eventi vale per la singola data, per i corsi per l'iscrizione e le presenze.

**Lista degli iscritti a un corso**: accanto a ogni iscritto con importi da versare c'è «Paga», che apre l'incasso già impostato su quella persona con gli importi dovuti; gli amministratori hanno «Cancella» (con la scelta sulle somme e la doppia conferma). Sopra l'elenco, per gli iscritti con l'iscrizione già finita (non confermati o disdetti), il pulsante «Togli dall'elenco» li rimuove in un colpo solo con una spunta di conferma: si tolgono solo quelli senza incassi registrati (la prima nota non cambia); chi ha incassi resta e si cancella uno per uno.

**Cancellazioni senza effetto sulla prima nota**: se un'iscrizione o un evento non ha nessun incasso, spesa o restituzione collegati, la cancellazione non chiede né la scelta sulle somme né il nome da scrivere: basta una sola conferma (dalla lista, una finestra di conferma del browser; dalla pagina, il pulsante). La doppia conferma resta per tutto ciò che tocca la prima nota. Il controllo lo fa il server al momento dell'operazione.

## Azzeramento dei dati

Impostazioni → Sistema → **Azzeramento dati** (solo amministratori) per ripartire da zero, in due passaggi:
1. Scelta e anteprima di ciò che c'è: **solo i dati** (soci, ospiti, attività, prima nota, registri, pagamenti, comunicazioni, ricevute con la loro numerazione e allegati; restano impostazioni, testi, pagine e registro azioni; si ricreano conti, voci, livelli e anno solare predefiniti) oppure **ripristino di fabbrica** (cancella anche impostazioni, testi, elenco delle pagine create, richieste di accesso e registro azioni, e riapre la configurazione guidata). A scelta si eliminano anche gli accessi dei soci, cioè gli utenti WordPress con il solo ruolo «Socio» (mai amministratori, segreteria o altri utenti).
2. Riepilogo con il messaggio sulla prima nota e conferma tripla: spunta, frase «AZZERA TUTTO» e la password dell'amministratore che opera.

Per rispetto della privacy sul sito non resta nessuna copia dei dati cancellati: prima di azzerare l'amministratore deve **scaricare una copia completa con gli allegati** (valida un'ora; senza lo scarico non parte) e conservarla lui. Insieme ai dati vengono eliminate anche le copie salvate in precedenza sul sito. Le copie fatte prima di un ripristino restano sul sito al massimo 24 ore (limite configurabile) e poi si cancellano da sole. Le tabelle si svuotano in un'unica transazione e la numerazione riparte da 1. Il registro azioni registra l'azzeramento.

**Dopo le prove sul sito vero**: l'elenco dei partecipanti attesi dei corsi è chiuso di default (si apre con un clic); nella procedura guidata la pagina privacy di WordPress si propone solo alla prima configurazione (su un sito già in uso non si cambia da sola l'accettazione dell'informativa); la Bacheca segnala agli amministratori il nome dell'ente mancante, con il collegamento a «Dati e fiscalità».

## Tolleranza per il pagamento e lista d'attesa

Negli eventi con posti limitati e un contributo, alla creazione si può indicare la **tolleranza per il pagamento** in ore (0 = nessun limite, massimo 720). Chi prenota e paga con bonifico o contanti ha quel tempo per versare: scaduto il termine senza alcun pagamento il posto si libera, la persona riceve una email e subentra il primo della lista d'attesa. Il controllo gira ogni ora e anche al momento di ogni nuova prenotazione.

Non si libera mai il posto di chi ha già versato (anche in parte), di chi sta pagando online, di chi ha già l'ingresso registrato o di una data passata. Quando i posti sono esauriti l'evento mostra «Posti esauriti · lista d'attesa».

## Edizioni: gratuita e Pro, e licenza scaduta

Associazione Semplice (gratuito) contiene il nucleo; **Associazione Semplice Pro** è un plugin a parte che si aggiunge e richiede l'altro attivo. Le due edizioni condividono dati e classi: una funzione avanzata esiste se il suo file è presente (`Edition::has`).

- **Nel gratuito**: libro soci con una sola quota (più l'opzione socio fondatore), tessera con QR, ospiti, eventi e corsi, prima nota con una cassa unica, privacy, verbali, copia di sicurezza, area soci minima, ruoli, configurazione guidata, donazioni con PayPal, WP All Import ed Elementor. Esportazioni: solo libro soci e prima nota.
- **Nel Pro**: pagamenti online, conti multipli e fondi, contabilità e report, 5 per mille, assicurazioni e presenze, comunicazioni di massa, app e notifiche, Wallet, ricevute PDF, incasso sul posto, risorse prenotabili (campi, sale, posti auto, armadietti, posti barca: [docs/RISORSE.md](RISORSE.md)), crediti prepagati con addebito dal vivo tramite QR ([docs/CREDITI.md](CREDITI.md)), IVA, più livelli di socio, personalizzazione dei testi (testi, lingue, tipo di ente e termini), licenza.
- **Licenza non in regola** (pagamento mancante o dominio non più associato): Associazione Semplice Pro **torna alle funzioni di base**. Le funzioni avanzate spariscono da menu e schede e, a chi prova a usarle, un messaggio spiega che la licenza va regolarizzata (con il collegamento per farlo); in cima alle pagine c'è un avviso, ma niente copre i dati. Le quote diverse dei soci non si applicano più (vale la quota sola), la scelta del tipo di socio sparisce e i soci con un livello proprio pagano la quota generale. Soci, volontari ed esportazioni di base non si bloccano mai. I pagamenti online già avviati si chiudono comunque (webhook, ritorno dal gateway, controllo periodico), così gli incassi in arrivo si registrano. Regolarizzata la licenza, tutto torna come prima: i dati non si toccano.
- I pacchetti si costruiscono con `wordpress/build.sh`; l'elenco dei file avanzati è in `associazionesemplice/tests/pro-files.txt`.

## Livelli di licenza del Pro e pagina «Scopri il Pro»

- **Pro Lite**: pagamenti online, quote diverse, comunicazioni, app e Wallet, incasso sul posto, risorse prenotabili, assicurazioni e presenze, personalizzazione dei testi.
- **Pro Full**: in più la contabilità (conti e fondi, report, ricevute: `Edition::ACCOUNTING`) e le funzioni fiscali (IVA, 5 per mille, anni solari e rendiconto, più avanti la fatturazione elettronica: `Edition::FISCAL`). Il vecchio livello «contabile» (tutto tranne le fiscali) resta riconosciuto.
- Il livello lo comunica il servizio delle licenze (`License::sync()` verifica la chiave, vedi `docs/LICENZE.md`; `License::set_state( stato, dal, indirizzo, livello )` lo scrive). Finché la verifica non è attiva (standby) il Pro vale come **completo**. Licenza gratuita o nessuna chiave con la verifica attiva: nessuna funzione Pro. Con la licenza scaduta si torna alle funzioni di base. La licenza esiste anche nel gratuito (chiave gratuita facoltativa) e non blocca mai le funzioni di base.
- Nel gratuito (e con Pro Lite) la voce di menu **Scopri il Pro** apre una pagina solo informativa con le funzioni dei due livelli (nessuna funzione finta); in Soldi c'è un'unica riga discreta. L'indirizzo del sito è modificabile con il filtro `asem_pro_url`.

## Colori

Il colore d'accento (tessera, pulsanti) è quello scelto in Impostazioni → Aspetto; se non è scelto si prende dal sito: il colore «Primario» di Elementor (kit attivo), poi il «primary» dei temi a blocchi, poi un blu neutro.

**Aspetto** (Impostazioni → Soci e identità → Aspetto): logo (dalla libreria media), colore principale e colore secondario. Di default si prendono dal sito: logo di Elementor, poi del tema, poi l'icona del sito; colori «Primario» e «Secondario» del kit di Elementor, poi la tavolozza dei temi a blocchi. Ogni voce si può personalizzare con la spunta «Personalizza» e si torna al sito togliendola. Valgono per tessera (bianca, stampabile, con logo e testi nel colore principale e un filetto nel secondario), pulsanti e pagine di verifica/attivazione.

**Tessera su immagine propria** (Aspetto → Tessera): al posto della tessera standard bianca si carica il disegno della tessera dalla libreria media e si trascinano sopra nome e cognome, numero di tessera, data di scadenza e QR; per ogni dato si scelgono se mostrarlo, la dimensione e il colore (anche con i numeri x e y in percentuale). Le misure sono in percentuale della larghezza, quindi la tessera si ridimensiona da sola ed è uguale a schermo e in stampa («Stampa la tessera»). Nello stesso modulo l'anteprima della tessera standard mostra numero e scadenza.

## Personalizzazione dei testi (Pro)

Testi modificabili, lingue aggiuntive e tipo di ente con i termini («associazione/comitato», «socio/tesserato») sono una funzione di **Associazione Semplice Pro** (`TextsEngine.php`, `Terms.php`, `Languages.php`, `Admin/TextsPage.php`). Nel gratuito resta `Texts.php`, una facciata (`mail`, `plain`, `html`, `flush`) che lascia i testi originali. Con la licenza scaduta tornano i testi originali; le personalizzazioni restano salvate. L'elenco dei testi non comincia mai con la punteggiatura che separa un frammento da ciò che lo precede.

## Informativa privacy (GDPR)

`PrivacyNotice.php` compila da sola l'informativa (artt. 13 e 14 GDPR) con i dati dell'ente (Dati e fiscalità: denominazione, codice fiscale, sede, PEC; Impostazioni → Privacy: email per la privacy). Il **responsabile del trattamento** è il presidente (Consiglio direttivo); in mancanza, il socio con il ruolo di segreteria. Dichiara: comunicazione a terzi solo per le finalità connesse agli eventi cui si partecipa, nessuna cessione per scopi commerciali, trattamento con strumenti informatici e nessuna profilazione commerciale. Cita Stripe/PayPal, Wallet e notifiche solo se attivi. Si vede in anteprima nelle impostazioni, si scarica in PDF (con la firma di presa visione) e diventa una pagina del sito (shortcode `[associazionesemplice_privacy]`), collegata all'informativa richiesta a chi attiva l'accesso se non ne c'era una. È un modello: va fatto verificare dal consulente.

## Area soci con menu laterale

`[associazionesemplice_area_soci]` mostra «Il mio spazio» (tessera, attività, pagamenti, ospiti, profilo, avvisi, calendario) e, a chi ha il ruolo, un piccolo menu laterale con **Segreteria**, **Gestione corsi** e **Gestione eventi** (`?asemf_vista=`). Con l'attributo `sezioni` si torna all'elenco piatto. La voce «Area soci» si aggiunge al menu di navigazione del sito quando si crea la pagina «Area soci».

## Tessera personalizzata

Aspetto → Tessera: misure in centimetri (orizzontale 8,56 × 5,4, verticale, quadrata o propria), immagine di sfondo facoltativa (senza, è la tessera generata dal sito con i colori scelti) e logo, nome, numero, scadenza e QR da trascinare. In stampa la tessera ha le misure scelte.

## Ricerca dei luoghi con Google

Strumenti → Integrazioni: con la chiave API di Google Maps dell'ente (spenta di default) i campi «Luogo» di corsi ed eventi suggeriscono i luoghi. Il collegamento con Google parte solo nell'amministrazione.

## Versioni

Associazione Semplice e Associazione Semplice Pro hanno numerazione indipendente (da 1.1.1 a 1.1.20, poi 1.2); il numero cambia solo del plugin modificato e non per soli testi o link. Si parlano per livello di compatibilità (`ASEM_API` / `ASEM_PRO_API`). `wordpress/bump.sh` aggiorna intestazione, costante e readme.

## Votazioni, inventario e archivio documenti (gratuito, database v43)

Tre funzioni nuove, nel gruppo **Registri** del menu (schede **Votazioni**, **Inventario**, **Documenti**). Sono incluse nel plugin gratuito, senza blocchi di licenza. Le gestiscono la segreteria, il presidente e il vicepresidente (permesso `asem_operate`) e gli amministratori.

### Votazioni e sondaggi

- La segreteria crea una **votazione** o un **sondaggio**: titolo, domanda, da 2 a 20 risposte, data e ora di apertura e di chiusura, scelta singola o multipla (con un massimo), voto **segreto** o palese.
- Chi può votare: tutti i soci in regola, oppure gli iscritti di un'attività. Non votano i genitori e i tutori che non sono soci (`MemberType::is_member()`), gli ospiti, i soci sospesi o usciti e chi ha la tessera scaduta.
- I soci votano dall'area soci (sezione «Votazioni e sondaggi», o con lo shortcode `[associazionesemplice_votazioni]`). Un voto per persona: lo garantisce il database (chiave unica su votazione e persona).
- Voto segreto: si registra **chi** ha votato (tabella `poll_voters`) ma non **cosa** (`poll_votes.person_id` resta vuoto). Dopo il primo voto non si cambiano più risposte, tipo di scelta, segretezza e chi può votare.
- Risultati: la segreteria li vede sempre; i soci solo dopo la chiusura e se la segreteria lo ha scelto. Esportazione CSV e **verbale dei risultati in PDF** (con le firme di segretario e presidente), come i verbali.
- Avvisi: con «Avvisa i soci per email» e i promemoria attivi, ogni giorno parte l'avviso di apertura e, nelle ultime 48 ore, un promemoria a chi non ha ancora votato (una sola volta per persona, tabella `reminders`). Il pulsante «Avvisa i soci ora» lo manda subito.
- Tabelle: `polls`, `poll_options`, `poll_voters`, `poll_votes`.

### Inventario e prestiti

- Registro dei beni: nome, categoria, codice (unico), quantità, stato (buono, usurato, da riparare, perso, dismesso), ubicazione, valore e data d'acquisto facoltativi, foto o allegato. **Non** sono le Risorse prenotabili del Pro: qui si tiene l'elenco di ciò che l'associazione possiede.
- Prestito a un socio o volontario con data di uscita e di rientro previsto e note sullo stato; non si presta più di quanto è disponibile né un bene da riparare, perso o dismesso. Il rientro si registra con data, note e, se serve, il nuovo stato del bene. Storico per bene e per persona.
- Un prestito non rientrato è **scaduto** dal giorno dopo il rientro previsto: compare nel riquadro «Prestiti da recuperare» della Bacheca e nel widget «Da fare» di WordPress, e parte un promemoria per email a chi ha il bene (una volta per prestito; Impostazioni → Privacy e regolamento → Prestiti).
- Esportazione CSV di beni e prestiti.
- Privacy: l'esportazione dei dati di una persona comprende i suoi prestiti e le votazioni a cui ha partecipato (con la scelta solo nel voto palese); chi ha beni in prestito non si può anonimizzare finché non li riporta.
- Tabelle: `items`, `loans`.

### Archivio documenti

- Statuto, regolamenti, verbali firmati, moduli: titolo, categoria (libera, con suggerimenti), data, descrizione e file (PDF, foto, Word, Excel, LibreOffice, testo; fino al limite «Peso massimo di un allegato»). Visibilità: **solo segreteria**, **soci** (in regola) o **pubblico**.
- I file stanno nella cartella privata di `uploads` (nome casuale, senza estensione) e **non hanno un indirizzo diretto**: il download passa da `admin-post.php?action=asem_document`, che controlla il permesso con `Access::can_read_document()`. Il tipo del file si decide dall'estensione controllata, con `nosniff` e senza esecuzione nel browser.
- I soci trovano l'elenco nell'area soci (sezione «Documenti» o `[associazionesemplice_documenti_soci]`); l'elenco pubblico si inserisce con `[associazionesemplice_documenti]` (facoltativo `categoria="Moduli"`) o con il blocco Associazione Semplice. Un documento eliminato esce dagli elenchi; il file resta sul disco, come gli allegati dei movimenti.
- Tabella: `documents`. Copia di sicurezza e azzeramento includono tabelle e file.

## Convenzioni per i soci (gratuito, database v44)

Funzione del plugin gratuito, senza blocchi di licenza, nel gruppo **Registri** del menu (scheda **Convenzioni**) (permesso `asem_operate`: segreteria, presidente e vicepresidente, amministratori).

- **Admin**: elenco con filtro per categoria e stato, aggiunta, modifica, archiviazione, eliminazione (logica: `deleted_at`). Campi: esercente o ente, categoria, vantaggio, condizioni d'uso, validità dal/al (l'ultimo giorno è compreso), indirizzo, telefono, email, sito (si accettano solo http/https), logo scelto dalla libreria media (`logo_id`), destinatari (tutti i soci in regola oppure solo alcuni tipi: fondatore, ordinario, volontario), «visibile anche al pubblico», codice convenzione facoltativo. Le categorie sono un elenco libero gestibile nella stessa pagina (opzione `asem_convention_categories`, inclusa nella copia di sicurezza) più quelle già in uso.
- **Stato** (`ConventionRules::status`): in corso, non ancora valida, scaduta, archiviata. Una convenzione che non è «in corso» sparisce dall'area soci e dall'elenco pubblico ma resta in admin.
- **Area soci**: sezione «Convenzioni» (o `[associazionesemplice_convenzioni_soci]`). Vede le convenzioni valide oggi chi è `MemberType::is_member()` con tessera valida (`PeopleService::is_active_member`, quindi non sospeso) e del tipo previsto. Gli ospiti e i genitori o tutori che non sono soci non le vedono (nessuna visualizzazione «da accompagnatore»). Filtro per categoria con un modulo GET (`conv_cat`). Il dettaglio («Come usarla») ha codice, condizioni e la riga per farsi riconoscere: nome del socio, numero di tessera e scadenza del tesseramento.
- **Elenco pubblico**: `[associazionesemplice_convenzioni]`, attributo facoltativo `categoria`. Solo le convenzioni «pubbliche» in corso: nome, logo, categoria e vantaggio; niente codice, condizioni né contatti. Entrambi gli shortcode chiamano `Views::no_cache()` (funzionano fuori dalla cache di pagina come gli elenchi di attività ed eventi).
- **Avviso ai soci**: pulsante «Avvisa i soci della nuova convenzione» nella scheda: email ai soci a cui spetta, con `Reminders::notify` (tipo `convention_new`, riferimento = id). Una sola volta per convenzione (`announced_at`) e per persona. Serve una convenzione in corso. Parte subito, non dipende dal flag dei promemoria automatici.
- **Bacheca**: riquadro «Convenzioni in scadenza» (prossimi 30 giorni).
- **CSV**: `admin-post.php?action=asem_conventions_csv` (con nonce), tutte le convenzioni.
- Regole pure e test: `ConventionRules` (`tests/unit/BlockFRulesTest.php`). Tabella: `conventions`. Classi: `Conventions`, `Admin\ConventionsPage`, `Admin\BlockFActions`, `Frontend\BlockFViews`.

## Certificato medico e affiliazioni agli enti (solo Pro, schema Pro v4)

Due funzioni nuove del Pro, nel gruppo **Registri** (schede **Certificati medici** e **Affiliazioni**). Sono classi dell'edizione Pro (elenco in `tests/pro-files.txt`): senza Pro o con la licenza non in regola le pagine, le azioni e i lavori periodici spariscono senza errori. Le regole pure stanno in `ExpiryRules`, `CertificateRules` e `AffiliationRules` (test in `BlockCRulesTest`); i servizi in `Certificates` e `Affiliations`; il collegamento con il gratuito in `ProBlockC`.

### Certificato medico sportivo (funzione `medical`)

- Più certificati per persona: tipo (non agonistico, agonistico, altro), rilascio, scadenza, medico o struttura, file allegato. Solo i soci (`MemberType::is_member()`): il tutore e l'ospite sono esclusi.
- Stato: valido, in scadenza (giorni di preavviso in `cert_warn_days`, predefinito 30), scaduto, mancante. Conta il certificato già rilasciato che scade più tardi.
- Flag «richiede il certificato» sulle attività (riga nel modulo dell'attività, tabella `cert_activities`). L'elenco predefinito sono gli iscritti a quelle attività (corsi: iscrizione in corso; eventi: prenotazione attiva); con «tutti i soci attivi» si guarda l'intera anagrafica. Filtri per stato e attività, esportazione CSV.
- **Dato sanitario**: lo vedono e lo gestiscono solo lo staff (`Access::is_admin_user()`, cioè `asem_operate`). Il file sta nella cartella privata di `uploads` (come i documenti) e si scarica solo da `admin-post.php?action=asem_cert_file` con nonce, con nome generico (`certificato-ID`). Il registro azioni (`Audit`) riceve solo l'azione (`medical.added`, `medical.deleted`, `medical.file_opened`, `medical.exported`) con l'id opaco: mai date, tipo, medico o nomi.
- Promemoria (impostazione `cert_reminders`, spenta di default): una volta al giorno, al socio (o al tutore se minorenne) con `Reminders::notify` e alla segreteria con un'unica email d'elenco (indirizzo degli avvisi di nuova adesione). Una sola volta per tipo e certificato (`cert_soon`, `cert_expired` fino a 30 giorni dopo la scadenza, `cert_staff`).
- Bacheca: riquadro con scaduti, mancanti e in scadenza. Scheda «Certificato medico» nella persona.
- Area soci (facoltativa, `cert_show_member`): il socio vede stato e scadenza, mai file né medico.
- Privacy: `certificati_medici` nell'esportazione dei dati; l'anonimizzazione cancella certificati e file.
- Tabelle: `medical_certs`, `cert_activities`.

### Affiliazioni agli enti (funzione `affiliations`)

- **Affiliazione dell'associazione**: ente (CONI/RAS, UISP, CSEN, ACSI, AICS, altro con nome libero), codice, stagione (`2026` o `2025/2026`), scadenza, costo. Una per ente e stagione.
- **Tessere dei soci**: numero, tipo tessera, ente, stagione, data, scadenza, costo; una per socio, ente e stagione. Inserimento singolo (anche dalla scheda persona) e **in blocco** per tutti i soci attivi o per gli iscritti a un'attività (il numero si aggiunge dopo dall'elenco).
- Elenco con filtri (ente, stagione, stato, attività) ed esportazione CSV: «Esporta l'elenco» e **«File per il portale dell'ente»** con le colonne Nome, Cognome, Codice fiscale, Data di nascita, Luogo di nascita (codice catastale), Sesso, Indirizzo, Email, Telefono, Tipo tessera. L'anagrafica non conserva luogo di nascita né sesso: si ricavano dal codice fiscale (sesso dal giorno, luogo come codice catastale, omocodie comprese); vanno controllati prima del caricamento.
- Promemoria (`aff_reminders`, spenti di default, preavviso `aff_warn_days`, predefinito 30): al socio per la sua tessera, e alla segreteria un'unica email con affiliazioni e tessere. Una sola volta per tipo e scadenza. Riquadro in Bacheca (le scadenze oltre 30 giorni fa non contano).
- Privacy: `tessere_enti` nell'esportazione; l'anonimizzazione cancella le tessere.
- Tabelle: `affiliations`, `body_cards`.

## Assemblee, bilancio preventivo e rimborsi ai volontari (solo Pro, schema Pro v8)

Tre funzioni nuove, tutte del **Pro** (classi dell'edizione Pro, elenco in `tests/pro-files.txt`): senza Pro o con la licenza non in regola le pagine, le azioni, le sezioni dell'area soci e gli shortcode spariscono senza errori e i dati restano. Il gratuito non contiene nulla di questo blocco (nessun riferimento diretto alle classi: tutto passa dai punti di estensione registrati da `ProBlockD`). **Assemblee e deleghe** (`assemblies`) e **rimborsi** (`refunds`) valgono per tutti i piani Pro; il **preventivo** (`budget`) è in `ProBoot::ACCOUNTING`, quindi solo Pro Contabile e Pro Fiscale. Con il preventivo senza le assemblee il collegamento all'assemblea non compare e resta la data di approvazione. Testo per le guide di supporto: `blocco-D-assemblee-preventivo-rimborsi.md` alla radice.

### Assemblee e deleghe (Pro)

- Classi: `AssemblyRules` (regole pure), `Assemblies` (servizio), `Admin\AssembliesPage`, `Admin\BlockDActions`, `Frontend\AssembliesFront`. Tabelle `assemblies`, `assembly_attendees`, `assembly_proxies` (in `ProSchema`). Download del foglio presenze: `asem_assembly_csv` (`AdminBlockDExports`).
- Stati: bozza → convocata → svolta (oppure annullata). Si convoca solo con l'ordine del giorno; l'avviso parte per email a ogni socio con diritto di intervenire, una sola volta per persona (`Reminders::notify`, tipo `assembly_call`). Se la prima convocazione è fra meno di otto giorni compare un avviso (non un blocco).
- Chi interviene: stesse regole delle votazioni (`Polls::is_eligible`): socio in regola, non sospeso, non uscito; `MemberType::is_member()` esclude tutori e ospiti.
- Numero legale: percentuale degli aventi diritto per la prima e la seconda convocazione, scritta assemblea per assemblea. Valori di partenza: ordinaria 50% e 0%, straordinaria 75% e 50%. Il 50% vale «metà più uno»; le altre percentuali si arrotondano per eccesso. Contano i presenti e le deleghe di chi è presente; chi delega ma viene di persona non conta due volte. Alla chiusura («Svolta») si fotografa il numero degli aventi diritto e non si chiude senza presenze e numero legale.
- Deleghe (art. 24 c. 3 CTS): tra soci in regola, una per socio e per assemblea, al massimo 3 per delegato (5 da 500 soci), niente catene (chi riceve non delega e chi ha delegato non riceve). Le dà il socio dall'area soci o la segreteria (delega scritta ricevuta).
- Verbale collegato: «Crea il verbale» genera un verbale (Registri → Verbali, tipo assemblea) già compilato con convocazione, presenti, rappresentati per delega, numero legale e ordine del giorno; ne esiste uno solo per assemblea. Foglio presenze in CSV (`Docs`, `what=assembly`).
- Area soci: sezione «Assemblee» con le assemblee convocate e il modulo di delega; shortcode `[associazionesemplice_assemblee]`. L'esportazione privacy comprende presenze e deleghe.

### Bilancio preventivo (Pro)

- Classi: `BudgetRules`, `Budget`, `Admin\BudgetPage`, `Admin\BlockDProActions`, `Admin\BlockDExports`. Tabelle `budgets`, `budget_lines`. Pagina in **Contabilità → Preventivo** (`asem-budget`).
- Un preventivo per anno solare, con voci per categoria (entrate e uscite; niente rettifiche di cassa). Il consuntivo è la somma dei movimenti non annullati dell'anno per categoria (i giroconti non contano). La differenza è «a favore»: per le entrate quanto in più si è incassato, per le uscite quanto resta; stato «nei limiti», «quasi esaurita» (dal 90%), «oltre il preventivo», «non prevista».
- Si può partire dall'anno prima (dal suo preventivo o dal suo consuntivo, con una variazione in percentuale). Approvazione con data e assemblea di riferimento; approvato non si modifica finché non lo si riapre. Esportazione CSV. Riquadro in Bacheca se una spesa supera il preventivo approvato.

### Rimborsi ai volontari (Pro)

- Classi: `RefundRules`, `Refunds`, `Admin\RefundsPage`, `Frontend\RefundsFront`. Tabella `refunds`. Pagina in **Cassa → Rimborsi** (`asem-refunds`).
- Richiesta dal volontario (area soci, sezione «Rimborsi spese», shortcode `[associazionesemplice_rimborsi]`) o dalla segreteria. Tre tipi: spesa documentata (scontrino o fattura obbligatori, nella cartella privata degli allegati), autocertificazione (tetto di 10 € al giorno e 150 € al mese per volontario) e chilometrico (solo se nelle impostazioni dei rimborsi c'è la tariffa al chilometro).
- Stati: da approvare → approvato → pagato (oppure rifiutato con motivo o annullato). Chi approva o paga non può farlo per un rimborso a proprio nome, salvo l'opzione «Chi ha chiesto il rimborso può anche approvarlo e pagarlo». Il volontario riceve un'email a ogni decisione.
- Il pagamento registra in prima nota (`LedgerService::record_expense`) un'uscita nella categoria «Rimborso spese socio/volontario» dal conto scelto, con `document_ref` `RIMB-n`, e salva il numero del movimento nella richiesta. Il blocco su ogni richiesta impedisce il doppio pagamento.
- **Opzione fiscale «eventi e corsi dei soci come erogazione liberale»** (`member_events_donation`, spenta di default, Dati dell'ente → Erogazioni liberali). `LedgerService::record_receipt` sposta nella categoria «Erogazione liberale» le righe con attività (evento o corso) quando chi paga è un socio (`MemberType::is_member`); i non soci restano «Contributi», le quote associative non cambiano, le righe restano fuori campo IVA, i movimenti già scritti non si toccano. Ricevuta (`Receipts::describe`: «Erogazione liberale per l'evento…»), rendiconto e prima nota seguono la categoria. Con PayPal le voci così classificate portano `purchase_units[].items[].category = DONATION` (Orders v2); le altre non hanno il campo. Le donazioni del modulo Donazioni passano dal pulsante «Dona» di PayPal e non da questi ordini.
- Privacy: l'esportazione dei dati comprende i rimborsi; l'anonimizzazione cancella i giustificativi e i testi, mentre importi e collegamento alla prima nota restano.

## SMS, newsletter, Satispay e Klarna (solo Pro, schema Pro v9)

Funzioni `sms` e `newsletter` (tutti i piani Pro) e, nella funzione `payments`, Satispay e Klarna. Nessun file del gratuito cambia comportamento: gli unici ritocchi sono quattro punti di estensione neutri (filtri `asem_payment_methods`, `asem_online_account_names`, `asem_online_methods`, usati da `Labels`, `LedgerService`, `ActivityReset` e dalla vista dei pagamenti), che senza il Pro non fanno nulla.

### Consensi (`Consents`, `ConsentRules`)
Tabella `consents` (persona, canale `sms` o `newsletter`, dato il, revocato il, modalità). Il consenso lo registra la segreteria dalla scheda della persona o lo dà il socio dall'area («Le mie comunicazioni»). Senza consenso non parte nessun SMS e nessun dato va alla newsletter. L'anonimizzazione cancella i consensi; l'esportazione privacy li include.

### SMS (`Sms`, `SmsRules`, interfaccia `SmsProvider`)
- Fornitori: `BrevoSms` e `TwilioSms`; se ne aggiungono altri con il filtro `asem_sms_providers`. Si scelgono in Strumenti → Integrazioni; le chiavi sono cifrate (`Secrets`).
- Numeri in E.164 tramite `Phone`. Le comunicazioni (`Broadcasts::create(..., $channels)`) usano email, SMS o entrambi con le stesse platee; per gli SMS contano solo numero valido e consenso.
- Coda `sms_queue` = registro: stato, tentativi (3, dopo 15 e 120 minuti; subito «non partito» per errori definitivi), «Riprova». Lavoro orario `asem_sms_queue`. Conteggio mensile e crediti del fornitore in Integrazioni; numeri sempre mascherati.
- Promemoria: facoltativi (impostazione `sms_reminders`), agganciati all'azione `asem_notify_email` dei promemoria, solo a chi ha il consenso.

### Newsletter (`Newsletter`, `NewsletterRules`, interfaccia `NewsletterProvider`)
- Servizi: Brevo, Mailchimp, MailPoet (API PHP, se attivo). Si sceglie la lista; sincronizzazione a mano e lavoro giornaliero `asem_newsletter_sync`, a gruppi, saltando chi non è cambiato (tabella `newsletter_sync`).
- Si iscrive solo chi ha il consenso e un'email valida; chi revoca è disiscritto subito, chi cambia indirizzo toglie il vecchio, chi è anonimizzato esce. Chi si è disiscritto dal servizio non viene mai reiscritto.

### Satispay (`SatispayApi`, `SatispayRules`)
GBusiness API con richieste firmate (RSA-SHA256: metodo e percorso, host, data, impronta del corpo). Il collegamento crea la coppia di chiavi e registra la pubblica con il codice di attivazione; la privata è cifrata. L'esito si conferma con la callback `/webhooks/satispay` (che serve solo a indicare quale pagamento ricontrollare) e rileggendo lo stato firmato; c'è anche il controllo orario. La prova in `Gateways::test` usa il punto di prova della firma. Le scelte multiple di gateway sono ora generate da `PaymentConfig::DIRECT`.

### Klarna tramite Stripe (`KlarnaRules`)
Interruttore `stripe_klarna` (elenca a mano `card` e `klarna`, quindi disattiva i metodi dinamici del pannello Stripe): la Checkout Session elenca `card` e `klarna` solo se l'importo è in euro, tra 35 € e 10.000 € e c'è l'email di chi paga. Gli esiti differiti arrivano dal webhook (`async_payment_succeeded` / `async_payment_failed`).

## Pro Fiscale: controllo di bilancio, fondi documentati e inizio dell'anno fiscale (schema Pro v11)

Funzione `watch` (file `BalanceWatch.php`), **solo per il livello Pro Fiscale** (è in `ProBoot::FISCAL`; pagina `asem-watch`, azioni `asem_expense_fund_attach`, `asem_expense_fund_undo`, `asem_watch_snapshot`, download `asem_watch_csv`). Classi Pro: `BalanceWatchRules` (regole pure, `tests/unit/BalanceWatchRulesTest.php`), `BalanceWatch`, `ExpenseFunds`, `ProWatch` (impostazioni, limiti, aggancio), `Admin\WatchPage`, `Admin\WatchActions`, `Admin\WatchExports`. Tabelle Pro `expense_funds` e `balance_snaps` (azzerate dall'azzeramento dati, comprese nella copia di sicurezza). Nel gratuito: solo punti di aggancio vuoti e `FiscalYears` (vedi sotto); nessun codice Pro.

### Inizio dell'anno fiscale (esercizio)
- Impostazione `fiscal_start_month` (Impostazioni → Dati e fiscalità, e nella procedura guidata dentro «Più dettagli»), di partenza **gennaio** = anno solare, comportamento di prima. È distinta da `social_year_start_month` (anno fiscale). Vale solo con il Pro Fiscale: il Pro la espone al gratuito con il filtro `asem_fiscal_start_month`; senza licenza fiscale gli anni tornano solari.
- Un anno fiscale si indica con l'anno in cui inizia: con inizio a luglio il 2025 va dal 1 luglio 2025 al 30 giugno 2026 (`FiscalYears::range()`, `year_of()`, `label()`, regole pure `range_for()` / `year_for()`). Seguono l'esercizio: apertura e chiusura degli anni, controllo «anno aperto» per data, prima nota e CSV, report «Anno» (commercialista), rendiconto, preventivo (`BudgetRules::period`), fondi per anno, esportazioni, importazione di anni passati e promemoria «apri il nuovo anno». Cambiando il mese si ricreano gli anni che contengono movimenti (`FiscalYears::seed()`): farlo a inizio esercizio.
- **Non seguono l'esercizio**: le tessere dei soci (restano per anno solare, scadono il 31 dicembre), l'anno fiscale e il 5x1000 (anno di imposta, per legge solare).

### Spese attribuite ai fondi
- Tabella `expense_funds` (spesa ↔ fondo con importi; `fund_id` 0 = «nessun fondo»; `source` auto|manual; `undone_at` per l'annullamento). Una riga annullata resta: la spesa non viene riattribuita da sola.
- Agganci nel gratuito: azione `asem_expense_recorded` (`LedgerService::record_expense`, riceve anche la scelta del modulo `fund_choice`), azione `asem_attachments_added` (`Attachments::add`), `asem_expense_form_rows` nel modulo «Nuova spesa». Il pagamento di un rimborso (`Refunds::pay`) chiama `ExpenseFunds::on_attachments()`: il file della richiesta è il documento.
- Regola automatica (`ExpenseFunds::auto`): spesa non annullata, non il pagamento di un fondo estinto, **documentata** (allegato attivo o file del rimborso), mai trattata; si divide tra i fondi del volontario beneficiario (aperti **o già liquidati**, quelli della stessa attività prima, poi i più vecchi: `BalanceWatchRules::order_funds()`), ognuno al massimo per quanto gli manca (accantonato − liberato − già documentato: `split()`), anche su due fondi. Senza volontario identificabile si usano i fondi della stessa attività. Con scelta a mano alla registrazione («fondo», «nessun fondo») vale la scelta; dall'elenco si può attribuire a mano o annullare.
- Elenchi (Bacheca in breve; Cassa → Conti e fondi per intero, con CSV): **spese documentate non rimborsate** (con beneficiario, documentate, con una parte non attribuita; guardano indietro `watch_lookback_months`) e **fondi accantonati non documentati** (aperti o liquidati con quota da documentare). Esportazione privacy: chiave `spese_attribuite_ai_fondi`; le righe non contengono dati personali (solo id e importi), l'anonimizzazione dei nomi dei fondi la fa già `Privacy`.

### Rendiconto provvisorio, avvisi e istantanee mensili
- `BalanceWatch::totals()`: consuntivo della prima nota senza giroconti né movimenti annullati; i fondi accantonati (al netto dei liberati) contano come uscite e il pagamento del rimborso non si conta due volte (come in `ReportService`).
- `BalanceWatch::status()` (ricalcolato a ogni apertura): anno fiscale in corso; bilancio **aggiornato al mese concluso** con il preventivo in proporzione ai mesi conclusi (`planned_share`); **mese in corso** a oggi; stima di fine anno proporzionale ai giorni trascorsi. Visibile in Bacheca, Contabilità, Report, Preventivo e nella pagina Contabilità → Rendiconto provvisorio (voce per voce contro il preventivo e storico).
- Avvisi (riga chiudibile in Bacheca, riquadro nelle pagine): *spese non coperte* (stima delle uscite oltre le entrate di più della soglia, di partenza **10%** delle entrate) e *utile eccessivo* (entrate oltre le uscite di più di **20%** delle uscite), con il messaggio che dice cosa fare; non scattano prima di `watch_min_months` (3) mesi dall'inizio.
- Lavoro giornaliero `asem_watch_month_end` (senza email): salva in `balance_snaps` l'istantanea di ogni mese concluso mancante (mese, dall'inizio dell'anno, preventivo annuale; non si ricalcola più; `rebuilt` se fatta oltre otto giorni dopo la fine del mese). Storico per anno fiscale e CSV; pulsante per salvare a mano le mancanti.
- Limiti (gruppo «Preventivo, avvisi e fondi», ognuno con spiegazione di rischi): `watch_alerts`, `watch_over_pct`, `watch_surplus_pct`, `watch_min_months`, `watch_snapshots`, `watch_auto_attribute`, `watch_lookback_months`.

### Attribuzione per consiglieri e quadratura rimborsi↔spese (Pro Fiscale)
- Attribuzione automatica: un **volontario** (chi ha anticipato la spesa) solo sui suoi fondi, mai su quelli di altri: oltre quanto accantonato la spesa resta comunque attribuita a lui, che va in **credito** (normale, ad esempio per eventi che incasseranno più avanti): si sana da solo con i futuri incassi dei suoi corsi o versando una somma nel suo fondo (Accantona); per distribuirla su altri fondi si annulla e si riattribuisce a mano (elenco «Volontari in credito» in Cassa → Conti e fondi; è una discrepanza da approvare a mano per portarla al nuovo anno); chi non è volontario (consigliere, socio, nessun beneficiario): se ha un fondo con documentazione da coprire la spesa è sua e va ai suoi fondi, altrimenti si distribuisce tra i fondi con documentazione scoperta, quelli dell'attività della spesa prima, poi i più vecchi (anche liquidati, divisa su più fondi se serve). Un beneficiario scelto esplicitamente vale sempre; nell'area soci (tesoriere) il beneficiario non si sceglie e l'attribuzione è sempre automatica. La spunta nel modulo è accesa di partenza (limite `watch_auto_default`). Le inesattezze si correggono a mano da Cassa → Conti e fondi → Attribuzioni recenti (tracciate nel registro azioni).
- `FundReconciliation`: prospetto per persona e anno fiscale (rimborsato dai fondi, spese documentate attribuite, differenza), nella pagina Rendiconto provvisorio, con CSV e PDF. Avviso non bloccante in Bacheca (si ricalcola a ogni apertura, quindi anche a fine mese; limite `watch_recon_alerts`).
- Chiusura dell'anno: `FiscalYears::blockers()` ha il filtro `asem_year_close_blockers`, `close()` il filtro `asem_year_close_confirm` e il parametro di conferma. Limite `watch_close_mode`: 3 blocca (di partenza), 2 chiede conferma con l'elenco, 1 solo avviso, 0 spento; tolleranza `watch_recon_tolerance_cents` (100 = 1,00 €).

### Verifiche di fine anno fiscale (Pro Fiscale)
- `YearEndCheck` (due fasi, solo con discrepanze): **preavviso** chiudibile (limite `watch_yearend_notice_months`, 3, da 0 a 11; 0 = nessuno; la chiusura vale fino al lunedì ed è memorizzata per utente da `AdminDismiss`) e poi **avviso fisso**. Quest'ultimo: dal primo giorno del mese che precede di `watch_yearend_lead_months` (1, da 1 a 3) l'ultimo mese dell'anno fiscale (da gennaio: 1° novembre; da settembre: 1° luglio; `BalanceWatchRules::year_end_window()`) un avviso **fisso**, non chiudibile, compare a chi opera sulla contabilità (amministratori, segreteria, presidente e vicepresidente: capability `asem_operate`) in Bacheca e nelle pagine Cassa, Contabilità, Report, Preventivo e Rendiconto provvisorio. Elenca, con il link alla correzione: fondi non documentati, spese documentate non rimborsate, rimborsi senza documentazione, spese documentate oltre i rimborsi, spese con beneficiario non attribuite, sbilancio oltre le soglie, voci fuori preventivo, movimenti senza categoria vera. Senza discrepanze non si mostra niente (nessun messaggio «tutto a posto»); lo stesso vale per gli altri avvisi di bilancio.
- Promemoria email facoltativo (`watch_yearend_email`, spento di partenza): una email all'inizio del preavviso e una all'inizio della fase fissa, ad amministratori, segreteria, tesorieri, presidente e vicepresidente, solo se ci sono discrepanze (lavoro giornaliero `asem_watch_month_end`).

### Approvazione delle discrepanze (Pro Fiscale, schema Pro v12)
- `Discrepancies`: ogni discrepanza di fine anno (fondo non documentato, spesa documentata non rimborsata, **volontario in credito**, rimborsi senza documenti, spese oltre i rimborsi, spesa non attribuita, sbilancio oltre le soglie, voce fuori preventivo, movimento senza categoria) è un elemento a sé (tipo, voce, importo) e si può **approvare a mano** per portarla al nuovo anno (azione `asem_discrepancy_approve`, con nota; `asem_discrepancy_revoke` per toglierla; tabella `discrepancy_approvals`, tracciata nel registro azioni). L'approvazione vale solo per quell'importo: se la discrepanza cambia torna da verificare. Le approvate non fanno avvisi (Bacheca, avviso di fine anno, avviso rimborsi) e non fermano la chiusura dell'anno, ma restano elencate in Contabilità → Rendiconto provvisorio → «Discrepanze da verificare». Non c'è approvazione automatica.
- Il credito di un volontario (spese anticipate oltre i suoi fondi) è quindi una discrepanza da segnalare e approvare, anche se è uno stato normale.

- **Donazioni dal pagamento del sito** (Pro, decisione del titolare 20/11/2026): con un metodo attivo (Stripe, PayPal, SumUp, Satispay; non il checkout WooCommerce) lo shortcode `[associazionesemplice_donazioni]` mostra un modulo **aperto anche ai non soci** (`Frontend/DonationPage`): importo tra i proposti o libero (1–1.000 €), nome, cognome ed email obbligatori, codice fiscale e indirizzo facoltativi, metodo. `Donations::mode()` = `checkout` | `paypal` (il vecchio pulsante «Dona», solo senza metodi attivi) | vuoto. Chi dona senza essere nel gestionale diventa un contatto `guest` (non socio) solo per la ricevuta; se l'email è di un socio la donazione si lega alla sua scheda, che non si tocca. `PaymentService::donation_checkout` crea il pagamento senza utente (`payer_user_id` 0, come la quota di una domanda), voce `donation` con `public`, PayPal categoria DONATION, nessuna commissione ribaltata; a conferma `PaymentService::finalize` registra «Erogazione liberale» con la sua ricevuta e `PaymentDonation::thank` manda il ringraziamento con la ricevuta in allegato. Difese: campo esca, gettone firmato (troppo rapido = programma), limiti `donate_per_ip` e `donate_per_email` all'ora, importo 1–1.000 €. Il modulo rimanda all'informativa privacy (da far coprire i donatori non soci).
