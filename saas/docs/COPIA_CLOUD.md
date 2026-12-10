# Copia dei documenti nel cloud dell'associazione

Decisione del titolare del 9/12/2026: i documenti restano nel gestionale; in più l'associazione può averne una copia sul
suo cloud. **Spenta** (`SAAS_CLOUD_COPY`, funzione `cloud_copy`), senza pacchetto né prezzo finché il titolare non decide.

## Regole

- Solo in uscita: il gestionale è la fonte. Non legge e **non cancella mai** niente nel cloud, nemmeno quando un documento
  scade o viene tolto qui (l'interfaccia delle destinazioni non ha un metodo per cancellare).
- Cartelle: `Associazione Semplice / Anno fiscale 2026 / Ricevute`; senza anno fiscale, `Senza anno fiscale`.
- Permessi minimi: Google `drive.file`, Microsoft `Files.ReadWrite.AppFolder`, Dropbox «App folder».
- Dati sensibili (certificati medici) esclusi di partenza: servono la spunta `include_sensitive` e una fonte che li offra.
  Oggi nessuna fonte li offre.
- Token cifrato con la chiave dell'associazione, legato alla riga; non torna mai al browser.
- Non è conservazione a norma e non sostituisce le copie di sicurezza.

## Come funziona

- `Core\Contracts\CopyableDocuments` (tag `saas.cloud-documents`): ogni modulo offre i suoi documenti. Oggi la Contabilità:
  allegati della prima nota, giustificativi dei rimborsi, PDF delle ricevute, archivi ZIP degli anni chiusi.
- `CopiaCloud\Destinations\CloudDestination` (tag `saas.cloud-destinations`): un servizio cloud. Oggi nessuno.
- `CloudCopier`: confronta documenti e registro (`app.cloud_copies`) e carica i nuovi e i cambiati, al massimo 100 per
  associazione a giro. `saas:cloud:copy`, ogni ora al minuto 37; nella demo non gira.
- Errori: file rifiutato, si riprova dopo 1, 2, 4… fino a 24 ore; servizio che non risponde, al giro dopo; spazio finito,
  una volta al giorno; permesso scaduto, fermo finché l'associazione non ricollega.

## Da fare

1. Google Drive: collegamento OAuth, caricamento, pagina «Collega» per titolare e amministratore.
2. OneDrive e SharePoint, poi Dropbox; WebDAV più avanti.
3. Avviso per email e in Home quando il collegamento è da rifare o lo spazio è finito.
4. Documenti della vita associativa e fatture: li offrono i rispettivi moduli.
