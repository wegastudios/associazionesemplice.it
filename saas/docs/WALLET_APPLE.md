# Apple Wallet: certificato unico, rinnovi e copie di sicurezza

Decisione di Luca dell'11/12/2026: **un solo account sviluppatore Apple di Associazione Semplice**, con un solo certificato «Pass Type ID» per tutte le associazioni. Costo fisso a nostro carico; gli enti non caricano nulla (l'App dei soci dice solo se Apple è pronto). Resta per ente la chiave di Google Wallet. La funzione è **spenta** finché Luca non scrive il sì.

Nessun segreto in questo documento né nel repository né in chat: i file e le password stanno sul server e nelle copie cifrate.

## Dove sta il certificato
- File sul server, fuori dal repository, di solito in `~/saas/shared/wallet/` (cartella 700, file 600): il `.p12` (o certificato e chiave in PEM) e il certificato intermedio Apple **WWDR**.
- Solo i **percorsi** (e la password del `.p12`) nel file d'ambiente `~/saas/shared/.env`: `WALLET_APPLE_P12_PATH`, `WALLET_APPLE_P12_PASSWORD`, `WALLET_APPLE_WWDR_PATH`. In alternativa, senza password: `WALLET_APPLE_CERT_PATH` e `WALLET_APPLE_KEY_PATH`. Vedi `config/wallet.php`. Mai nel database.
- Identificativo del pass, Team ID e scadenza si leggono dal certificato: non si copiano da nessuna parte.
- Dopo ogni modifica: `php artisan optimize` e poi `php artisan saas:wallet:check`.

## Da annotare (nel registro dello staff, non qui)
Team ID, Pass Type ID, indirizzo email dell'account Apple Developer, chi lo gestisce e dove stanno le copie. Non sono segreti, ma servono a chi subentra.

## Controlli e promemoria (tutto automatico)
- `saas:wallet:check`, ogni giorno alle 07:40: email ai super amministratori a **60, 30, 14 e 7 giorni** dalla scadenza del certificato; ogni giorno da scaduto o se il file non si legge. Una sola email per tappa; al rinnovo (data nuova) si riparte.
- `saas:health` segnala come avviso («certificato di Apple Wallet») entro 30 giorni dalla scadenza o se non si legge.
- `saas:wallet:reminders`, ogni giorno alle 07:45:
  - **rinnovo annuale dell'iscrizione ad Apple Developer** a 60/30/14/7 giorni, poi ogni giorno finché la data non è aggiornata: serve `WALLET_APPLE_DEVELOPER_RENEWS_ON` (Y-m-d) e, per dire chi rinnova, `WALLET_APPLE_RENEWER`. Dopo ogni rinnovo si aggiorna la data nel `.env`;
  - **prova trimestrale di emissione**: la prima settimana di gennaio, aprile, luglio e ottobre.
- Se il certificato scade: i **nuovi soci** non possono aggiungere la tessera ad Apple Wallet (il pulsante scompare); le tessere **già nei telefoni restano** e mostrano ancora il codice, ma non si aggiornano. Dopo il rinnovo basta mettere il file nuovo: i pass già emessi con lo stesso Pass Type ID restano validi.

## Rinnovo annuale del certificato
1. Controlla che l'iscrizione ad Apple Developer sia attiva (`WALLET_APPLE_DEVELOPER_RENEWS_ON`).
2. Nel portale Apple Developer (Certificates, Identifiers & Profiles → Identifiers → Pass Type IDs) apri il Pass Type ID e crea un nuovo certificato: serve una richiesta di firma (CSR) generata sul tuo computer; la chiave privata resta lì.
3. Scarica il `.cer`, uniscilo alla chiave in un `.p12` con password lunga; scarica anche il WWDR aggiornato.
4. Copia i file sul server (cartella 700), aggiorna i percorsi e la password nel `.env`, `php artisan optimize`, `php artisan saas:wallet:check`: deve dire «ok» con la nuova scadenza.
5. Prova con un socio di prova: scarica la tessera da un iPhone e aggiungila ad Apple Wallet.
6. Rifai le **copie di sicurezza** (sotto) con i file nuovi e togli quelle vecchie.

## Copie di sicurezza del .p12 e della password
Come le altre chiavi della piattaforma (vedi `CHIAVE_REMOTA.md`: copia offline in due posti, frase segreta separata dal file):
- **Due copie del `.p12` cifrate** (per esempio un archivio cifrato con una frase lunga), in **due posti diversi fuori dal server**.
- La **password del `.p12`** e la **frase di cifratura** in un gestore di password, **mai insieme al file** e mai in chat o per email.
- La chiave privata del CSR (se separata) conservata allo stesso modo.
- Una volta all'anno, al rinnovo, e a ogni cambio di persona nello staff: controllare che almeno una copia si apra davvero.
- Se il server si perde: rimettere i file dalle copie, i percorsi nel `.env`, `saas:wallet:check`. Se si perdesse la chiave privata, si crea un nuovo certificato dal portale Apple (stesso Pass Type ID).

## Prova trimestrale
Il promemoria arriva da solo. La prova: con un socio di prova in regola, aprire l'area soci da un iPhone, aggiungere la tessera ad Apple Wallet, controllare nome, numero, scadenza e che il codice QR si apra sulla pagina di verifica. Annotare la data della prova nel registro dello staff.
