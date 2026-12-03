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

## Da fare ancora

Ricezione e conservazione delle passive, schermata «passive non ancora attive» (codice destinatario nel Cassetto
fiscale), contratto v3 con il portale.
