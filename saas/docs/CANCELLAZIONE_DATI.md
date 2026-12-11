# Conservazione e cancellazione dei dati di un'associazione

Decisioni del 13/11/2026, aggiornate il 10/12/2026: **dopo la fine del servizio i dati restano 12 mesi** (prima 180 giorni). Parole
del titolare: «le associazioni hanno 12 mesi per riattivare il servizio senza perdere i dati inseriti». Nel codice sono 366
giorni (`saas.portal.retention_days`), così non sono mai meno di 12 mesi, nemmeno con l'anno bisestile.

## 1. Le regole decise

1. **I 12 mesi partono dalla scadenza**: l'ultimo giorno pagato (`until`) è la data certa di ultimo accesso. Vale per
   chi non rinnova (sospesa il giorno dopo) e per chi dà disdetta (la disdetta ferma il rinnovo, il servizio dura fino a
   `until`).
2. **Un'associazione sospesa non esporta nulla**: vede solo la pagina del pagamento. Chi vuole i suoi dati li esporta
   **finché è attiva**, anche dopo aver dato disdetta e fino alla scadenza. Durante la prova non si esporta
   (`terms.trial.exports`).
3. **Dopo 12 mesi la cancellazione è automatica**, senza conferma di una persona dello staff.
4. **Registro delle azioni**: si tengono l'anno solare corrente e quello precedente (taglio al 1° gennaio, in UTC, non all'anno fiscale: il registro resta da uno a due anni). Il comando gira il 1° di ogni mese; la prima cancellazione reale in produzione è il 1° gennaio 2028, per il 2026 e prima. Dopo 12 mesi dalla scadenza si cancella
   anche quello dell'associazione.

## 2. Le date

| Quando | Cosa succede |
|---|---|
| Fino a `until` | L'associazione è attiva e può esportare, anche se ha disdetto. |
| 30 e 7 giorni prima di `until`, se ha disdetto o non ha un pagamento in corso | Avviso del portale (riguarda il pagamento): «dopo la scadenza non potrai più esportare i tuoi dati». Il gestionale non lo manda. |
| `until` + 1 | Sospensione. Si segna `suspended_at` e `purge_after` = `until` + 366 giorni. Accesso solo alla pagina del pagamento. Avviso a titolare e amministratori: cosa è successo, che i dati restano fino al `purge_after`, come riattivare. |
| 60, 30 e 7 giorni prima della cancellazione | Promemoria con i giorni che mancano. |
| Il giorno prima | Ultimo avviso: «domani si cancella». |
| Passati i 12 mesi | Cancellazione automatica (§4). |

Si riattiva in qualsiasi giorno fino alla cancellazione pagando: lo stato torna `active`, le date si azzerano e nulla è
perso (le esportazioni tornano disponibili). In questi 12 mesi non si cancella nemmeno un file: il giro dei documenti a fine conservazione
(`saas:documents:expire`) salta le associazioni con il servizio finito e azzera i lotti già avvisati. Dopo la riattivazione i file
già oltre la loro scadenza ricevono un avviso nuovo e restano almeno altri 7 giorni.

## 3. Cosa si cancella e cosa resta

**Si cancella (tutto, insieme):**
1. La chiave dati dell'associazione (`saas:keys:destroy`): da quel momento il servizio non apre più i campi cifrati e i
   file dell'associazione. **I backup già fatti no**: restano apribili fino alla loro scadenza, entro 30 giorni (§3 bis).
2. Le righe dell'associazione nelle tabelle dell'applicazione (soci, prima nota, attività, risorse, messaggi, ecc.).
3. I file allegati sul disco `org_files`.
4. Il database dedicato, se c'è (`DROP DATABASE`, dopo aver tolto la voce dal registro).
5. Il dominio personalizzato (voce in `core.org_domains` e sito su cPanel).
6. Il registro delle azioni dell'associazione.
7. Gli utenti che appartengono **solo** a quella associazione; chi ne ha altre resta e perde l'appartenenza.

**Resta (senza dati personali):**
- Una riga «lapide» in `core.orgs`: identificatore, nome, data di creazione, scadenza e cancellazione. Serve a non
  riusare lo stesso indirizzo e a dimostrare quando è stata fatta.
- Il registro dello staff (`core.platform_audit`): chi ha fatto cosa su quale identificatore, mai dati dei soci.
- Le nostre fatture e i pagamenti dell'abbonamento: stanno nel portale, con la nostra contabilità.

## 3 bis. Cosa succede ai backup (decisione del titolare, 20/11/2026)

La distruzione della chiave non rende illeggibili i backup già fatti. Le regole, da usare in ogni testo che parla di
cancellazione:

- Le **chiavi** dell'associazione si distruggono **subito**, alla cancellazione.
- I **backup già fatti** restano apribili fino alla loro scadenza, **entro 30 giorni** (dump orari delle ultime 48 ore,
  poi uno al giorno per 30 giorni; il JetBackup del fornitore è a parte, 30 giorni). Un dump contiene la chiave
  dell'associazione avvolta con la chiave principale, che non cambia: chi ha il dump, la chiave privata dei backup e
  l'accesso al servizio chiavi lo riapre fino a quando il dump esiste.
- **Nomi, email e contabilità non sono cifrati per campo**: nei backup restano leggibili fino alla scadenza anche senza
  la chiave.
- La chiave già sbloccata può restare **in memoria fino a 5 minuti** (`saas.crypto.cache_ttl`, 300 secondi) dopo la
  distruzione.
- L'**elenco delle associazioni distrutte**, con cui il servizio chiavi rifiuterebbe l'apertura anche dai backup, **non è
  stato ancora costruito**. Se lo si costruisce, l'elenco si distrugge dopo la scadenza dell'ultimo backup che precede la
  cancellazione, cioè entro 30 giorni; non ha effetto su ciò che non è cifrato per campo.
- Non si promette quindi «illeggibili subito»: si promette che le chiavi sono distrutte subito e che le copie scadono da
  sole entro 30 giorni.

## 3 quater. Copia esterna su SFTP (decisione del titolare, 4/12/2026)

Quando la copia esterna è attiva (Gestisci SaaS → Impostazioni → Copia esterna), ogni ora i dump cifrati vanno anche su
un server SFTP **nell'Unione europea**. Sulla destinazione vale la **stessa scadenza del server**: 48 ore di dump orari,
poi uno al giorno per 30 giorni; oltre i 30 giorni si cancellano (`saas:backup:external`). Restano valide le avvertenze
del §3 bis. Due condizioni per poter dire ancora «entro 30 giorni»:

- l'utente SFTP deve poter **cancellare** nella sua cartella (la prova del pannello scrive e cancella un file);
- la destinazione **non deve tenere istantanee o un cestino** che allunghino la conservazione. Se li tiene, vanno spenti
  oppure la frase ai clienti va cambiata, come per il cestino di OneDrive (§3 ter).

Nella copia esterna ci sono i database e, dal 10/12/2026 per decisione del titolare, gli **archivi mensili dei conteggi
d'uso** (numeri aggregati, senza persone né associazioni). Gli archivi stanno in una cartella a parte (`conteggi-uso`) e si
cancellano a 48 mesi, come sul server: 24 nel database più 24 in CSV (`saas:usage:archive`). I 30 giorni valgono per i dump.

**I file delle associazioni** (allegati, scansioni, documenti caricati)
**non sono in nessuna copia automatica**: la loro conservazione è a carico dell'associazione, che li scarica con
«Copie di sicurezza» (decisione del titolare del 4/12/2026). Le **chiavi** restano fuori: stanno nella copia di
recupero offline ([CHIAVE_REMOTA.md](CHIAVE_REMOTA.md)).

## 3 ter. Seconda copia dei dump (decisione del titolare, 24/11/2026)

Dal momento in cui si attiva la seconda copia ([COPIA_ONEDRIVE.md](COPIA_ONEDRIVE.md)) i dump cifrati stanno anche sul PC
del titolare, in una cartella di destinazione che sceglie lui: **A. una cartella in OneDrive**, oppure **B. una cartella
locale o un disco esterno fuori dal cloud**. La catena di conservazione si allunga così:

| Dove | Cifrato | Scadenza | Note |
|---|---|---|---|
| Server (`shared/storage/app/backups`) | sì, con la chiave pubblica dei backup | 30 giorni (48 ore orarie, poi uno al giorno) | `saas:backup:prune` |
| JetBackup del fornitore | a cura del fornitore | 30 giorni | a parte |
| Seconda copia sul PC, variante A o B | sì, gli stessi file | 30 giorni, potati dallo script a ogni giro | `Scarica-Backup.ps1`; **la potatura è sospesa se in quel giro non c'è un dump nuovo verificato**: in quel caso la copia resta oltre i 30 giorni finché il titolare non decide |
| Solo variante A: cestino online e cronologia versioni di OneDrive | sì, gli stessi file | fino a 30 giorni dopo la potatura (account personale; fino a 93 per lavoro o scuola) | da svuotare a mano ogni settimana, oppure da dichiarare |
| Solo variante A: server di Microsoft | sì | secondo i loro termini | account Microsoft del titolare, con verifica in due passaggi |

Cosa vale:

- I dump della seconda copia sono **cifrati** con la chiave pubblica dei backup; la chiave **privata**
  (`SAAS_BACKUP_SECRET_KEY`) non sta mai nella cartella di destinazione né sul PC che scarica (lo script rifiuta di partire
  se trova file che sembrano chiavi). Chi ha solo la copia vede file illeggibili. Valgono le stesse avvertenze del §3 bis:
  nomi, email e contabilità non sono cifrati per campo, quindi chi avesse dump e chiave privata li leggerebbe fino alla
  scadenza. Senza la chiave privata le copie non si aprono: la prova di apertura va fatta almeno una volta.
- La copia sul PC è potata a 30 giorni al massimo, come sul server, salvo la sospensione sopra.
- **Solo variante A:** il cestino e la cronologia versioni di OneDrive possono tenere i file potati oltre i 30 giorni (fino a
  60 in tutto con il cestino personale). Per mantenere la promessa di 30 giorni il titolare svuota il cestino online
  della cartella ogni settimana; se non lo fa, il testo ai clienti deve dire «fino a 60 giorni».
- La cancellazione di un'associazione **non può** cancellare i dump già scaricati sul PC: scadono con la potatura, entro 30
  giorni, come quelli sul server. Non c'è, né si costruisce, una cancellazione sul PC.
- La scelta della destinazione e il testo ai clienti sono del titolare; l'informativa del portale non è toccata da questo
  documento. Se la destinazione è un servizio di terzi (variante A), quel fornitore va nominato nell'informativa e
  nell'elenco dei responsabili del trattamento, come gli altri.

**Frase base per i clienti** (la scrive l'audit): «Le chiavi si distruggono subito. Le copie di sicurezza, cifrate, scadono
da sole entro 30 giorni» (variante A con cestino non svuotato: «entro 60 giorni»; variante B: aggiungere che esiste anche
una copia su un disco in nostro possesso con la stessa scadenza).

## 4. Come si cancella

1. Ogni notte `saas:orgs:purge` prende le associazioni con `purge_after` raggiunto e non riattivate.
2. Prima di cancellare **ricontrolla** che lo stato sia ancora sospeso o chiuso e che non sia arrivato un pagamento.
3. Esegue i passi §3 in quest'ordine: blocco (nessun accesso), file, righe, database dedicato, registro, per ultima la
   chiave. Se un passo fallisce si ferma e lo segnala allo staff; la notte dopo riprende dal passo fermo.
4. Ogni passo scrive nel registro dello staff solo l'identificatore e il passo.
5. A fine lavoro email di conferma a titolare e amministratori.

Una guardia semplice contro gli incidenti: se in una notte i candidati sono più di un numero impostato (per esempio 5),
la cancellazione **non parte** e avvisa lo staff. Un errore di data non cancella tutto in una volta.

## 5. Il registro delle azioni: anno corrente e precedente

Il registro è «solo in aggiunta» con catena sigillata: ogni riga contiene il sigillo della precedente
([DATABASE.md](DATABASE.md) §7). Per tenere solo due anni si cancellano le **partizioni mensili** più vecchie
(`audit.log_AAAA_MM`), ogni gennaio quelle dell'anno prima del precedente. Cancellare l'inizio spezza il punto di
partenza della catena, quindi prima di eliminare una partizione si salva il suo ultimo sigillo come **ancora** (numero
progressivo e sigillo, senza dati personali) e `saas:audit:verify` parte da quell'ancora. Il trigger che oggi vieta ogni
cancellazione deve ammettere questa sola operazione, solo al ruolo proprietario e solo sulle partizioni.

### Registri di sicurezza (accessi)

I registri di sicurezza, cioè gli accessi falliti o bloccati e il registro degli accessi dello staff
(`core.security_events`, `core.staff_audit`), si conservano **18 mesi** (minimo 12) e poi si cancellano da soli, ogni
settimana (`saas:audit:prune-security`). Prima non avevano scadenza. Il registro delle azioni del gestionale per
associazione (`audit.log`) resta con la sua regola: anno in corso e precedente (sopra).

L'email scritta in questi registri si conserva solo se ha la forma di un indirizzo valido; altrimenti resta soltanto
una sigla (impronta con chiave dell'applicazione), così una password digitata per errore nel campo email non finisce
nel registro.

## 6. Cosa serve costruire

| Pezzo | Dove |
|---|---|
| Colonne `suspended_at`, `purge_after`, avvisi inviati su `core.orgs`; si registra la data di sospensione | migrazione centrale, `PortalSync` |
| Accesso limitato a un'associazione sospesa: solo pagamento, nessuna esportazione né lettura | applicazione («Sviluppo SaaS in locale») |
| `saas:orgs:lifecycle` (avvisi) e le email | Piattaforma |
| `saas:orgs:purge` con guardia e ripresa dei passi | Core |
| Un servizio di cancellazione per modulo, registrato nel contratto del Core (come le esportazioni `*DataExport`) | tutti i moduli |
| Scadenza del registro per anno con ancora della catena | Audit |
| Test: la riattivazione azzera le date; una cancellazione non tocca altre associazioni (RLS); il pagamento arrivato all'ultimo momento ferma la cancellazione; dopo la distruzione della chiave l'associazione non si apre più dal servizio; i backup già fatti restano apribili fino alla scadenza (§3 bis) | tutti |

## 7. Ancora aperto

1. **Conservazione per legge.** Il progetto dice che la contabilità l'associazione la deve conservare per i tempi di
   legge e che, se la perde dopo 12 mesi dalla scadenza, la responsabilità è sua. Quali tempi e quali articoli valgono
   per un'associazione (e quali per una iscritta al RUNTS) li deve dire il commercialista: va scritto nei termini e
   nell'informativa, con l'esportazione prima della scadenza come strada indicata.
2. **Avvisi sull'esportazione prima della scadenza:** la regola 2 funziona solo se chi sta per scadere lo sa. I testi dei
   due avvisi (30 e 7 giorni prima) li scrive l'audit.
3. **Backup:** le copie esistenti scadono da sole, entro 30 giorni; fino ad allora restano apribili (§3 bis). Da provare
   con `saas:backup:restore-test` su un'associazione di prova.
4. **Termini e informativa** (portale): regola dei 12 mesi dalla scadenza, nessuna esportazione dopo la scadenza,
   cancellazione automatica e non recuperabile dal gestionale; chiavi distrutte subito e copie di sicurezza che scadono da sole entro 30 giorni (§3 bis).

## 8. Fine della prova senza un piano (decisione della titolare, 13/11/2026)

Chi non sceglie un piano alla fine dei 30 giorni di prova non ha avuto un abbonamento: i dati della prova si
cancellano **7 giorni dopo la fine della prova** (`terms.lifecycle.trial_purge_days`, dalla configurazione del gestionale), non dopo 12 mesi. Prima partono email di avviso,
con una proposta scontata che dà il portale (`terms.trial.end_discount_percent`, partenza 0), perché solo il portale conosce il codice sconto: gli avvisi del gestionale non nominano lo sconto. Non si
esporta (la prova non esporta). La cancellazione usa gli stessi passi di §3–4 con la scadenza della prova al posto di
`until`; chi sceglie un piano prima, la ferma. Sequenza degli avvisi da definire con l'audit (per esempio al giorno
−7, −2 della fine prova, alla fine, +3 e +6).

## 9. Decisioni del 13/11/2026 (titolare, via audit)

- Lo sconto di fine prova si imposta in Condizioni (`terms.trial.end_discount_percent`, partenza 0). Con 0 le email non hanno il paragrafo dell'offerta. Vale sul primo pagamento, dalla fine della prova fino alla cancellazione dei dati.
- Nei 7 giorni dopo la prova il gestionale è in **sola lettura** e si può acquistare un piano (realizzazione nell'app: «Sviluppo SaaS in locale»).
- Commercialista: i termini di legge di conservazione non sono un problema nostro. Backup legati al servizio: distrutta la chiave, il servizio non apre più i dati; i backup già fatti scadono da soli entro 30 giorni e fino ad allora restano apribili (correzione del 20/11/2026, §3 bis).
- Pacchetti di soci (decisione definitiva 13/11): «500 soci in più» 17 €/mese (170 €/anno) e «1.000 soci in più» 30 €/mese (300 €/anno), IVA esclusa, solo sopra il piano Grande, nascosti finché la titolare non li mette in vendita. Piccola e Media non li hanno. Da chiederle: si sommano e si comprano più volte? Cosa succede se si supera il limite senza cambiare piano?

## 10. Le condizioni della cancellazione automatica (16/11/2026)

La cancellazione notturna parte solo se, insieme: la scadenza più i giorni di conservazione è passata; la sospensione (`core.orgs.suspended_at`) più i giorni di conservazione è passata; l'ultimo avviso risulta inviato da almeno un giorno. Una scadenza che arretra di oltre 30 giorni resta segnata nel registro (`until_back_days`) ma da sola non basta mai a far cancellare. Con `ops.sh spegni-cancellazione` si spegne tutto per la notte.

**Chi manda gli avvisi (decisione del 19/11/2026, titolare via Audit; sostituisce quella del 13/11).** Ogni avviso ha un solo mittente. Il gestionale manda quelli su dati e accesso, perché è lui a eseguire sospensione e cancellazione: fine della prova, sospensione, promemoria prima dell'eliminazione, ultimo avviso (`SendLifecycleNoticesCommand::KINDS`, registrati in `core.org_notices`). Il portale manda quelli sui soldi: benvenuto, rinnovo, pagamento non riuscito, scadenza vicina del piano a pagamento, fattura, disdetta registrata. La cancellazione automatica guarda gli avvisi registrati nel gestionale: finché `SAAS_NOTICES_ENABLED` è spento non ce ne sono e la cancellazione non cancella mai (voluto). Ordine di lancio: prima il portale smette di mandare i suoi avvisi su dati e accesso, poi si accende `SAAS_NOTICES_ENABLED`, così nessun avviso parte due volte.

**Come partono gli avvisi.** Il comando mette in coda un lavoro per associazione e per avviso (`SendLifecycleNotice`, posta massiva). La riga in `core.org_notices` si scrive al momento dell'invio, nella stessa transazione dell'invio a tutti i titolari e amministratori: se l'invio non riesce la riga non resta e il lavoro (o il giro del giorno dopo) ci riprova. Limite noto: la riga è una per associazione, non per destinatario, perché è quella che la cancellazione automatica legge; se l'invio si ferma a metà, il nuovo tentativo riscrive anche a chi l'aveva già ricevuto. Con uno o due destinatari per associazione il caso è raro; una riga per destinatario richiederebbe di cambiare la tabella e la regola della cancellazione.

**I numeri hanno una sola fonte**: `saas.portal.retention_days` (366, cioè 12 mesi, dalla scadenza) e `saas.portal.trial_purge_days` (7, dalla fine della prova). Le email dicono la data esatta: l'ultimo giorno in cui i dati ci sono è la scadenza più i giorni di conservazione; l'eliminazione avviene dopo.

## 11. Cancellazione automatica di dati mentre l'associazione è attiva (20/11/2026)

- **Domande di adesione online**: le non confermate si cancellano dopo 30 giorni, le respinte dopo 90 giorni (decisione del titolare, 20/11/2026); le accolte restano come scheda del socio. Lo fa `saas:applications:prune`, ogni notte, per ogni associazione attiva.
- **«Elimina persona» e certificati medici** (dal plugin, decisioni del 1/12/2026; spento con `SAAS_PERSON_DELETE`): eliminare una persona la rende anonima (nome «Persona anonimizzata #…», dati personali, tessera, matricola e accessi azzerati; tutori, link, sessioni e verifica dell'area soci cancellati; certificati medici e giustificativi dei rimborsi cancellati con i file; nome tolto dai fondi e dalle voci dei pagamenti online). Nelle descrizioni dei suoi movimenti degli anni fiscali aperti (intestati a lei o pagati da lei) il nome, anche scritto «Cognome Nome», diventa «[anonimizzato]», e così anche nei movimenti di altre persone (per esempio la restituzione intestata al genitore) se il nome è lungo almeno 5 caratteri; negli anni chiusi e nei movimenti con una ricevuta emessa la descrizione resta, e il messaggio dopo l'eliminazione dice quanti sono (nel registro solo il conteggio). Restano movimenti, ricevute, domande accolte e libri soci degli anni chiusi. Un certificato medico sostituito da uno più recente si cancella 30 giorni dopo l'inizio del nuovo; uno scaduto senza seguito dopo i mesi scelti in «Certificati scaduti» (di partenza 12). Del certificato resta solo una traccia vuota (id, persona, data e motivo: decisione D1 di Audit, senza permessi DELETE). Lo fa `saas:people:purge`, ogni notte alle 04:37, che anonimizza anche le persone eliminate e rimaste con i dati (al massimo 50 per notte).
- **Copie di sicurezza complete** (decisione di Audit sulla PR 1166, 23/11/2026): la copia preparata in coda resta sul server cifrata con la chiave dell'associazione, nel formato degli allegati; la scarica solo chi l'ha chiesta, decifrata da PHP mentre la manda (nessun file in chiaro servito dal web server). Dopo 6 ore (`SAAS_EXPORT_KEEP_HOURS`) il file cifrato si cancella (`saas:tmp:purge`, ogni 15 minuti); resta solo la riga con lo stato (chi, quando, quanti file), senza dati dei soci. Una copia nuova cancella subito le precedenti della stessa persona. L'archivio in chiaro esiste solo mentre il lavoro lo costruisce; quello di un lavoro interrotto si toglie dopo 35 minuti.
- **Comunicazioni a gruppi, email e SMS** (decisione del titolare, 10/12/2026): oggetto, testo ed elenco dei destinatari si cancellano 12 mesi dopo la chiusura dell'anno fiscale in cui sono stati inviati (o dopo la fine dell'anno, se è chiuso prima); se l'anno non è chiuso, o non c'è, 24 mesi dopo l'invio (nel plugin i destinatari restano 24 mesi: i dati stanno nello spazio dell'associazione). Restano gruppo, date, chi l'ha creata e totali. Lo fa `saas:broadcasts:purge`, ogni notte, per ogni associazione attiva.
- **Conteggi mensili di rigenerazioni del sito e uso dell'AI** (decisione del titolare, 10/12/2026): si cancellano quelli dei mesi più vecchi di 12; le ricariche di rigenerazioni 12 mesi dopo la loro scadenza. Lo fanno `saas:site:purge-usage` e `saas:ai:purge-questions`, ogni notte, per ogni associazione attiva. Tolto l'add-on Sito, i suoi contatori e le ricariche si cancellano con gli altri dati, dopo 12 mesi.
- In un'associazione **sospesa** queste pulizie si fermano, perché chi riattiva entro 12 mesi ritrova tutto: i dati si cancellano alla riattivazione, se scaduti, o con l'associazione.
