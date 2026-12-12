# Fattura elettronica (add-on `einvoice`)

Modulo `app/Modules/Fatturazione`. Funzione spenta di partenza (`SAAS_EINVOICE`). Le regole fiscali qui sotto vanno
**fatte controllare dai consulenti prima di accendere**.

## Come funziona

1. **Bozza** → **emessa**: `EInvoiceService::issue` controlla i dati (`Rules\InvoiceRules`), assegna il numero
   (`n/AAAA`, note di credito `NCn/AAAA`, progressivo per associazione, anno e tipo), genera l'XML FatturaPA 1.2.2
   (`Xml\FatturaPaBuilder`, formato FPR12) e lo valida con lo schema ufficiale (`Resources/schema`, scaricato
   dall'Agenzia delle Entrate; lo schema delle firme è un sostituto minimo locale). Da qui la fattura non cambia più:
   si corregge con una nota di credito (TD04).
2. **Invio**: `send` consegna l'XML al ponte (`Contracts\SdiBridge`). Oltre la quota si blocca con l'invito alla
   ricarica; se il ponte non risponde la fattura resta «emessa» e si riprova (l'invio è idempotente sull'id della
   fattura). La ricezione delle passive non si blocca mai.
3. **Notifiche**: `refresh` legge lo stato dal ponte (queued → sent → delivered/undelivered → accepted/refused;
   rejected = scarto, impossible = impossibilità di recapito). Una fattura scartata non è mai stata emessa: la quota
   si restituisce.

## Quota

Fatture comprese nel pacchetto per anno solare (`Entitlements`, `einvoice.yearly`, oggi 50), poi le ricariche dalla più
vecchia. Ogni ricarica vale 12 mesi dall'acquisto (correzione dei consulenti, 2/12/2026). Senza il pacchetto le
ricariche restanti non si usano. Il consumo dell'anno va al portale con `EInvoiceUsage::sentThisYear`.

## Ponte SDI

Il gestionale non conosce il fornitore né le sue credenziali: parla solo con il ponte del portale (un account nostro,
un sotto-conto per associazione). `saas.einvoice_bridge` = `fake` (di partenza: nessun invio esce) o `portal`.
Chiamate firmate con `PortalSigner` (token `typ` = `sdi`, una firma per chiamata, claim `org`, `op`, e `sha256` del
corpo per l'invio):

| Chiamata | Corpo / query | Risposta |
|---|---|---|
| `POST /api/saas/v1/sdi/invia` | `{file_name, xml, client_ref}` (idempotente su `client_ref`) | `{bridge_id}` |
| `GET /api/saas/v1/sdi/stato` | `bridge_id` | `{bridge_id, state, notice, updated_at}` |
| `GET /api/saas/v1/sdi/passive` | `after`, `limit` (max 50) | `{items: [{id, file_name, received_at, xml}]}` |

Errori: HTTP 4xx/5xx con `{message, code}`; 5xx e 429 si riprovano, 4xx sono definitivi. Il ponte non conserva l'XML:
la conservazione è del gestionale. Lo stato `declined` del ponte è `refused` da noi (`declined` è anche una regola
di validazione di Laravel).

## Interfaccia e prima nota

Pagine in `/gestionale/fatture` (elenco con la quota, nuova bozza, dettaglio con i passaggi, scarico dell'XML), dietro
l'add-on e i permessi di contabilità. Il bollo da 2 € si indica da solo quando le righe senza IVA superano 77,47 €.

**Prima nota** (`Services\InvoiceLedger`, tramite `Contabilita\Contracts\Ledger`): la fattura emessa e non scartata si
registra a mano, quando i soldi sono arrivati, scegliendo conto, data, modalità e voce d'entrata. Una riga per aliquota
IVA, lordo, `receipt: false` (il documento fiscale è la fattura), riferimento «FE n. …», senza la commissione del conto.
Gli id dei movimenti restano su `app.einvoices.ledger_ids`. La nota di credito è lo storno dell'entrata della fattura
che corregge, e solo se questa è in prima nota con un solo movimento (una sola aliquota): altrimenti lo storno si fa a
mano. «Togli dalla prima nota» storna i movimenti; non si toglie una fattura finché la sua nota è registrata.

## Fatture ricevute (passive)

`saas:einvoice:fetch` (ogni 30 minuti, solo per chi ha la funzione accesa; spento nella demo) scarica dal ponte le
fatture passive con `InboxService::fetch` e le tiene in `app.einvoice_inbox`: l'XML com'è arrivato più fornitore,
numero, data e totale letti da `Xml\PassiveParser` (un file che non si legge, per esempio `.p7m`, resta con l'avviso).
Il cursore (ultimo identificativo del ponte) è in `OrgSettings` `einvoice.inbox_cursor`; due scarichi dello stesso
file non fanno due righe. La ricezione non passa mai dalla quota.

Pagine in `/gestionale/fatture-ricevute` («Controlla ora» scarica subito). Finché `SAAS_EINVOICE_DESTINATION_CODE`
(il codice destinatario della piattaforma, che dà il portale) è vuoto, la pagina dice «la ricezione non è ancora
attiva»; con il codice indica di registrarlo nel Cassetto fiscale e di comunicarlo ai fornitori. Registrazione come
spesa (`Services\InboxLedger`) solo su conferma: conto, data, modalità e tipo di costo (generale o di un'attività);
si registra il totale lordo, senza IVA scorporata: i calcoli fiscali sono del commercialista. Le note di credito
ricevute e i file che non si leggono si registrano a mano. Per i tipi di documento diversi da fattura, nota di
debito, parcella e acconto la pagina avvisa (mai blocca). Da far controllare ai consulenti: testo sul Cassetto
fiscale, trattamento dei tipi di documento particolari.

## Conservazione e Archivio documenti

Gli XML (emessi e ricevuti, così come sono) e le ricevute dello SDI restano nel database dell'associazione e vanno nell'esportazione
completa (`Export\EInvoiceDataExport`, cartella `fatture-elettroniche/`: `emesse/`, `ricevute/`, `elenco-emesse.csv`,
`elenco-ricevute.csv`, `ricevute-sdi.csv`, `indice-impronte.csv` con l'impronta SHA-256 di ogni XML, quella registrata e il
controllo). **L'esportazione non dipende da nessun add-on** (Luca, 3/12/2026): c'è sempre, anche con la fattura elettronica spenta.

Add-on **Archivio documenti** (`einvoice_archive`, nascosto, spento, prezzo da decidere; strada A): la conservazione di legge dell’associazione la fa il
servizio gratuito dell'Agenzia delle Entrate, a cui aderisce l'associazione; noi teniamo il registro delle impronte, il pacchetto con
l'indice e la pagina in sola lettura `/gestionale/fatture-archivio` (emesse e ricevute con scarico degli XML, anche con la Fattura spenta).

**Dati a pacchetto tolto** (`Services\EInvoiceAddOnData`, decisione di Luca 4/12/2026: gli adempimenti legali sono dell'associazione):
oggi, nel codice, dopo 12 mesi dal ritiro di `einvoice` si cancellano bozze, emesse, ricevute e ricevute SDI (con l'Archivio rinnovato
restano le fatture). **Regola più larga di Luca, 9/12/2026** (vale per tutti i documenti del gestionale, non solo le fatture): senza
l'Archivio attivo e pagato i documenti si scaricano per 12 mesi dalla chiusura dell'anno fiscale a cui appartengono, poi si cancellano;
alla disdetta dell'Archivio, per i documenti senza data di chiusura, i 12 mesi partono dall'emissione/caricamento, quindi i più vecchi di
12 mesi si cancellano al primo controllo programmato (non 12 mesi dopo la disdetta), e va spiegato molto chiaramente. Per i **file XML** la regola la applica il motore del Portale (`DocumentRetention`, sotto; `SAAS_ADDON_PURGE` acceso dal 9/12/2026). La pulizia per pacchetto di `EInvoiceAddOnData` (righe, dal ritiro) resta com.è. Una fattura richiamata da una nota
di credito che resta non si cancella. La conservazione degli obblighi di legge è dell'associazione: lo diciamo chiaro. Nessun pulsante
di conferma: gli avvisi (Portale, `AddOnDataNotice`) indicano l'esportazione. Le impronte e la prima nota non si toccano. La cancellazione
parte solo con `SAAS_ADDON_PURGE`. Nelle pagine delle fatture, senza l'Archivio, un avviso fisso ricorda la conservazione.

## Registro delle impronte (Archivio documenti, strada A)

`app.einvoice_digests` (solo in aggiunta, trigger che rifiuta update e delete): SHA-256 di XML emessi, XML ricevuti e ricevute SDI. `saas:einvoice:digest` ogni notte alle 02:17 registra le mancanti e segnala i file cambiati. La conservazione di legge dell’associazione resta al servizio gratuito dell Agenzia delle Entrate (adesione dell ente); l esportazione completa non dipende da nessun add-on (decisione di Luca, 3/12/2026).

## Da fare ancora

Contratto v3 con il portale (e il codice destinatario della piattaforma per le
passive).

Fatto: il PDF di cortesia (dal dettaglio della fattura emessa; il documento
valido ai fini fiscali resta l'XML). Il regime fiscale è scelto dall'ente: l'ultimo
usato su una fattura (`fatturazione.regime`) è quello di partenza della successiva,
sempre modificabile sulla singola fattura.

## Fine conservazione dei file XML (9/12/2026)

`Retention\EInvoiceFilesRetention` implementa `Core\Contracts\DocumentRetention` (tag `DocumentRetention::TAG`) per i file XML delle
fatture emesse e ricevute: `documents()` li elenca (id «emessa:UUID» o «ricevuta:UUID», data = emissione o ricezione, byte), `forget()`
toglie solo il contenuto (`xml` = NULL) e scrive `file_expired_at` come traccia. Restano la riga con i dati, le ricevute SDI, le
impronte e la prima nota; pagine, esportazione e registro delle impronte saltano i file tolti. Le regole (10 anni con l'Archivio
documenti; senza, 12 mesi dopo la chiusura dell'anno fiscale; avvisi a 60, 30 e 7 giorni) le applica il motore del Portale, non questo modulo.
`SAAS_ADDON_PURGE` è acceso dal 9/12/2026 (dopo la prova a vuoto). Dopo la cancellazione le pagine lo dicono e una fattura senza file non si può inviare.
