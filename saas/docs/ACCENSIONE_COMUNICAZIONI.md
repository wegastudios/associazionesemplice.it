# Comunicazioni, app dei soci e pagamenti SumUp: come si accendono

Regola ferma: tutto spento. Si accende **una funzione alla volta**, solo con il sì scritto di Luca per quella funzione. Questo documento non accende nulla.

## Come funziona l'interruttore

Una funzione lavora per un'associazione solo se è acceso il suo **interruttore di rilascio** e l'associazione **ha il pacchetto** (oppure l'interruttore è «acceso anche fuori piano», per l'associazione di prova). Dettagli in [ADDON.md](ADDON.md).

L'interruttore si accende per una sola associazione dal pannello «Gestisci SaaS», oppure per tutte con la variabile d'ambiente sul server (dopo la modifica: `php artisan optimize`). **Si comincia sempre dall'associazione di prova.**

| Funzione | Interruttore | Serve prima |
|---|---|---|
| App dei soci | `SAAS_MEMBER_APP` | indirizzo dell'area soci in HTTPS |
| Notifiche push | (stesso dell'app dei soci) | app dei soci accesa |
| Email a gruppi, SMS, newsletter | `SAAS_COMMUNICATIONS` (le tre insieme) | posta della piattaforma funzionante; per SMS e newsletter le chiavi dell'associazione |
| Tessera nel Wallet | app dei soci + «Tessera nel telefono» nelle impostazioni dell'associazione | certificato Apple della piattaforma ([WALLET_APPLE.md](WALLET_APPLE.md)) e/o chiave Google dell'associazione |
| Pagamenti con SumUp | **nessun interruttore suo** (vedi sotto) | pacchetto area soci e chiavi SumUp dell'associazione |

I pacchetti `communications` e `member_app` non sono in vendita (nascosti nel catalogo): finché non lo diventano, l'unica strada è «acceso anche fuori piano».

## Ordine consigliato e controlli

Dal meno rischioso al più rischioso. Ogni passo si chiude prima di aprire il successivo.

### 1. App dei soci
1. Accendi `member_app` per l'associazione di prova.
2. Da un Android e da un iPhone: apri l'area soci, installa l'app sulla schermata Home, entra, esci.
3. Controlla che con la funzione spenta l'app non si installi più.

### 2. Notifiche push
Le chiavi (VAPID) le crea il sistema, una coppia per associazione: non serve nessun account esterno.
1. Da un telefono con l'app installata attiva le notifiche.
2. Premi «Invia una prova»: la notifica arriva e il tocco apre l'area soci.
3. Esci dall'area soci: su quel telefono non arriva più nulla.
4. Oggi nessun evento del gestionale manda notifiche da solo: prima di proporle ai clienti va deciso quali.

### 3. Email a gruppi
Partono con la posta della piattaforma. Sono **solo avvisi di servizio** (non pubblicità).
1. Premi «Mandami una prova» e controlla mittente, rispondi-a e testo.
2. Manda a un gruppo piccolo di soci di prova; controlla lo storico e, se un invio non riesce, il nuovo tentativo dal dettaglio.
3. Limiti: 20 comunicazioni in 24 ore per associazione; lo stesso messaggio allo stesso gruppo non riparte per 10 minuti.

### 4. SMS
Fornitore e chiave li mette l'associazione (Brevo o Twilio): il costo è suo.
1. Salva le chiavi (chiede la password) e usa «Prova il collegamento».
2. Manda a un solo socio di prova con il consenso SMS; controlla che senza consenso non parta.
3. Limiti: 20 comunicazioni in 24 ore e 500 pezzi al mese per associazione, avviso all'80%.
4. Aperto: il tetto mensile diverso per pacchetto (`sms_monthly`) aspetta il catalogo (Gestionale).

### 5. Newsletter
Con Brevo o Mailchimp, account e lista dell'associazione. La disiscrizione la gestisce il fornitore.
1. Salva la chiave, scegli la lista, «Prova il collegamento».
2. Dai il consenso newsletter a un socio di prova: compare nella lista. Toglilo: viene tolto.
3. Disiscrivilo dal fornitore: il gestionale non lo reiscrive. La sincronizzazione gira ogni notte (`saas:newsletter:sync`).

### 6. Pagamenti con SumUp
**Attenzione:** SumUp non ha un interruttore di rilascio. Un'associazione con il pacchetto area soci lo attiva da sola inserendo le sue chiavi in «Pagamenti online». Per tenerlo fermo finché non c'è il sì serve un interruttore nel codice (da decidere).
1. Con le chiavi di prova dell'associazione di prova: «Prova di nuovo la connessione», poi un pagamento di prova.
2. Controlla che il pagamento sia registrato **una sola volta** e la ricevuta esca.
3. Chiudi la pagina di SumUp prima di tornare: entro 15 minuti il controllo automatico (`saas:sumup:check-pending`) registra comunque l'incasso.

### 7. Tessera nel Wallet
1. Certificato Apple sul server e `php artisan saas:wallet:check` che dice «ok» ([WALLET_APPLE.md](WALLET_APPLE.md)); per Google la chiave dell'associazione.
2. Nelle impostazioni dell'associazione di prova accendi «Tessera nel telefono».
3. Da un iPhone e da un Android aggiungi la tessera; controlla nome, numero, scadenza e codice QR.
4. Le tessere già nei telefoni **non si revocano**.

## Per spegnere
Si spegne l'interruttore (o si toglie la variabile e `php artisan optimize`): pagine e rotte spariscono. I dati restano; per gli add-on tolti vale la regola di [ADDON.md](ADDON.md) (12 mesi, poi cancellazione solo con `SAAS_ADDON_PURGE`).

## Controllo veloce
`php artisan saas:communications:status` dice per ogni funzione se è PRONTA, SPENTA o DA COMPLETARE (cosa manca) sugli interruttori globali; con `--org=indirizzo` per una sola associazione. È in sola lettura: non accende, non invia, non chiama i fornitori e non mostra chiavi.
