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
- `CopiaCloud\Destinations\CloudDestination` (tag `saas.cloud-destinations`): un servizio cloud. Oggi Google Drive e OneDrive
  (personale o di Microsoft 365), con la parte comune in `OAuthDestination`. Servono le app registrate dal titolare:
  `SAAS_CLOUD_GOOGLE_CLIENT_ID`, `SAAS_CLOUD_GOOGLE_CLIENT_SECRET` e le stesse due con `MICROSOFT`. Provati solo con risposte finte.
- Niente doppioni: su Google ogni file porta la sua chiave nelle proprietà dell'app; su OneDrive il nome contiene un pezzo
  dell'impronta e un file che c'è già non si sovrascrive. Un documento cambiato diventa un secondo file.
- `CloudCopier`: confronta documenti e registro (`app.cloud_copies`) e carica i nuovi e i cambiati, al massimo 100 per
  associazione a giro. `saas:cloud:copy`, ogni ora al minuto 37; nella demo non gira.
- Errori: file rifiutato, si riprova dopo 1, 2, 4… fino a 24 ore; servizio che non risponde, al giro dopo; spazio finito,
  una volta al giorno; permesso scaduto, fermo finché l'associazione non ricollega.

## Pagina «Copia nel cloud»

- `/gestionale/copia-nel-cloud`, per titolare e amministratore; collegare e scollegare chiedono la password. Si vedono solo i
  servizi con l'app registrata.
- Tre dichiarazioni obbligatorie (titolare 10/12/2026): account intestato all'associazione; dati nell'Unione europea, ne risponde
  l'associazione; le copie non seguono le nostre cancellazioni e l'associazione garantisce i tempi di conservazione di legge. Nel registro azioni `cloud.declarations_accepted`, con data,
  utente e versione del testo: se il testo cambia si alza `CloudConnector::DECLARATIONS_VERSION`.
- Permesso con `state` e PKCE, validi una volta e per 15 minuti, per la stessa sessione e la stessa associazione. Indirizzi di
  ritorno da registrare, con `APP_URL` davanti: `/gestionale/copia-nel-cloud/ritorno/google` e `…/ritorno/microsoft`.
- Ricollegare crea una riga nuova e svuota il registro delle copie, perché l'account può essere un altro: le copie già
  presenti si riconoscono e non si caricano di nuovo, quelle che l'associazione ha cancellato tornano.
- Scollegare cancella permesso e registro, non i file.

## Da fare

1. Prova con account veri: cartelle create da sole da OneDrive, file grandi, account di Microsoft 365. Dropbox, SharePoint e
   WebDAV più avanti.
2. Avviso per email (in Home c'è già) quando il collegamento è da rifare o lo spazio è finito.
3. Documenti della vita associativa e fatture: li offrono i rispettivi moduli.
