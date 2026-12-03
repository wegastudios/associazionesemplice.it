# Novità di Associazione Semplice

Qui trovi, versione per versione, cosa cambia. Testi semplici, pensati per chi usa il programma ogni giorno.

## 1.3.48 – 2026-12-03
- Altro: aggiunto ciò che serve ai nuovi dettagli dei fondi di Associazione Semplice Pro 1.3.31.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.47 – 2026-12-03
- Nuovo: nel riepilogo di corsi ed eventi, sotto «Ancora da incassare», si apre l'elenco di chi deve ancora pagare, con i mesi o le date e l'importo di ciascuno.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.46 – 2026-12-01
- Nuovo: un conto sotto zero non blocca più nulla: dopo il salvataggio compare un avviso con l'importo e in Bacheca resta una voce finché il conto non torna a zero o sopra.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.45 – 2026-12-01
- Altro: cancellando un'iscrizione o eliminando un corso prima della prima lezione del mese, una lezione annullata già restituita non si restituisce una seconda volta.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.44 – 2026-12-01
- Sicurezza: «Elimina persona» cancella davvero i dati personali (nome, contatti, codice fiscale, indirizzo, note, accessi); i movimenti restano, e negli anni aperti il nome sparisce da tutte le descrizioni, anche dei movimenti intestati ad altri. Non si elimina chi ha una carica, ospiti, un corso aperto, beni in prestito o prenotazioni future: il pannello dice cosa sistemare. Le persone eliminate con le versioni precedenti si anonimizzano da sole, un po' ogni notte.
- Sicurezza: «Togli» un allegato di prima nota cancella davvero il file e il suo nome; resta la traccia. Anche gli allegati tolti in passato si ripuliscono da soli.
- Altro: restituire una quota o un contributo già incassato è uno storno dell'entrata. In prima nota l'uscita va sulla stessa voce dell'incasso, con «Storno»; nel rendiconto la voce compare al netto. Le restituzioni già registrate negli anni aperti si spostano da sole; gli anni chiusi non cambiano.
- Altro: l'iscrizione di un non socio non pagata nel termine libera il posto anche se la prima lezione del mese non è ancora tenuta.
Da fare dopo l'aggiornamento:
- Se usi il Pro, aggiorna anche quello.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.43 – 2026-11-30
- Altro: eliminando un corso con «Annulla gli incassi», gli importi a favore (lezioni pagate e non tenute, comprese quelle annullate) si restituiscono come con «Restituisci».
- Altro: nella cassa per più persone dell'area soci, un corso a lezioni lasciato senza importo propone il dovuto del mese (al netto delle lezioni annullate e di quanto già versato), non il prezzo di una lezione.
- Altro: eliminando un corso, l'email agli iscritti dice «Corso annullato» e «il corso … è stato annullato».
- Ottimizzazione: nel pannello da telefono la scheda della persona e le impostazioni delle comunicazioni non scorrono più di lato.
Da fare dopo l'aggiornamento:
- Se usi il Pro, aggiorna anche quello.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.42 – 2026-11-30
- Sicurezza: verifica in due passaggi, spenta di partenza: ognuno la accende per sé con un'app di codici e riceve 10 codici di riserva. Vale per i soci nell'area soci e per gli utenti WordPress (amministratori, segreteria, dipendenti). Con la verifica accesa, password per le applicazioni e XML-RPC sono rifiutate.
- Sicurezza: in Limiti e soglie l'associazione può richiederla, con due scelte separate: dipendenti e segreteria, soci. Chi non l'ha accesa la attiva al primo ingresso. L'amministratore la spegne dalla scheda della persona; il socio può spegnerla anche con un codice di riserva o con un link via email.
- Nuovo: la prova gratuita di chi non è socio si registra solo dopo la presa visione dell'avviso «Chi non è socio non è coperto dall'assicurazione dell'associazione» (per un minore la dà chi ne è responsabile).
- Nuovo: l'importo a favore di una lezione annullata scade anche per chi non è socio, l'ultimo giorno dell'anno fiscale della lezione, con un avviso prima; per i soci nulla cambia.
- Altro: chi prenota o iscrive un altro socio vede nome e cognome della persona nel riepilogo e nelle email, dopo la conferma (le ricevute restano con il numero di tessera). Se la segreteria cede il posto a un'altra persona, il pagante resta lo stesso.
- Altro: nei movimenti del fondo la quota tolta si chiama «Annullo dell'accantonamento».
Da fare dopo l'aggiornamento:
- Se usi il Pro, aggiorna anche quello.
- Se vuoi la verifica in due passaggi per tutti, attivala in Limiti e soglie (prima accendila sul tuo utente e conserva i codici di riserva).
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.41 – 2026-11-26
- Nuovo: dall'area soci si chiede l'iscrizione a un corso per più persone in un solo modulo: per sé, ospiti (anche nuovi), figli minori e altri soci con cognome e numero di tessera. Accanto a ognuno si vede il contributo.
- Nuovo: la segreteria vede le richieste arrivate insieme e chi le ha mandate, e le approva una per una o tutte con «Approva tutte». Gli ospiti nuovi restano anche se la richiesta non è accolta.
- Nuovo: chi iscrive un altro socio paga il primo mese; dal mese dopo paga la persona iscritta, che riceve un'email e può ritirarsi dalla sua area soci. Ricevute a chi paga quel mese, con l'altro socio indicato solo col numero di tessera.
- Altro: nel profilo la scelta «Altri soci possono prenotarmi agli eventi e iscrivermi ai corsi» vale anche per i corsi.
Da fare dopo l'aggiornamento:
- Se usi il Pro, aggiorna anche quello.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.40 – 2026-11-26
- Nuovo: giorni di prova gratuiti per i corsi. La prova si registra dalla scheda del corso; in Bacheca chi l'ha fatta e non si è ancora iscritto. Chi si iscrive nello stesso mese paga dal giorno della prova.
- Nuovo: primo mese in proporzione, dalla prima lezione vera dell'iscritto. Vale per tutti i corsi mensili, anche quelli già creati, per chi si iscrive da ora; le iscrizioni già fatte non cambiano.
- Nuovo: corsi a lezioni. Il contributo è per lezione e il mese costa le lezioni effettive del calendario. Le lezioni del mese si fissano a inizio mese, o prima al primo incasso o al promemoria di quel mese, e si vedono nella scheda del corso; nell'area soci il socio vede lezioni e importo di questo mese e del prossimo.
- Nuovo: giorni rossi. Festività nazionali (anche il 4 ottobre dal 2026), festa del patrono e chiusure dell'associazione. Il corso sceglie se saltarli; la scelta vale dal giorno in cui si fa, le lezioni passate non cambiano.
- Nuovo: lezione annullata in un mese già pagato. Chi aveva pagato ha un importo a favore, che si scala dal rinnovo oppure si restituisce dalla scheda del corso, con conto e data. Si può segnare un recupero. Per i soci l'importo vale fino alla fine del primo mese dell'anno fiscale dopo, con un avviso prima; poi si chiude dalla Bacheca come contributo per le attività.
- Ottimizzazione: un solo calendario per lezioni, presenze, quote e cassa; la quota del mese in corso si conta dalla prima lezione vera, anche nei corsi mensili (gli importi non cambiano).
- Altro: la quota dell'istruttore su una lezione annullata torna all'associazione; se il fondo è già stato liquidato la differenza resta scritta sulla lezione.
- Altro: i promemoria dei corsi tengono conto della variante del contributo; i lavori lunghi avanzano dalla pagina e si fermano con «Annulla»; la Bacheca e l'area soci sul telefono restano dentro lo schermo.
Da fare dopo l'aggiornamento:
- Se usi il Pro, aggiorna anche quello.
- Se un corso deve far pagare il mese intero a chi si iscrive a mese iniziato, aprilo e scegli «Paga il mese intero».
- In Impostazioni, «Giorni senza lezioni», scrivi la festa del patrono e le chiusure; nei corsi che devono saltarli spunta «Nessuna lezione nei giorni festivi e di chiusura».
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.39 – 2026-11-25
- Nuovo: dall'area soci si prenota un evento per più persone in un solo modulo: per sé, ospiti (anche nuovi), minori e altri soci con cognome e numero di tessera. Prima di confermare si vede il totale; si prenotano tutti o nessuno.
- Nuovo: se un altro socio prenota per te ricevi un'email e puoi confermare o toglierti fino all'inizio; dal profilo scegli se permetterlo. Il contributo è a carico di chi prenota.
- Sicurezza: i tentativi di prenotare altri soci hanno un limite, modificabile in Limiti e soglie.
- Altro: in «Nuovo incasso» e negli elenchi si vede a carico di chi è il contributo.
Da fare dopo l'aggiornamento:
- Se usi il Pro, aggiorna anche quello: fino ad allora la prenotazione per altri soci non si offre.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.38 – 2026-11-25
- Altro: nelle pagine di segreteria e tesoriere chi non ha fatto l'accesso trova l'accesso dello staff e poi torna alla pagina di partenza.
- Altro: nel modulo di accesso dei soci c'è il collegamento «Segreteria e staff».
- Altro: origine della tessera in italiano, «1 partecipante» al singolare, spazio nel pulsante «Dettagli e prenotazione».
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.37 – 2026-11-24
- Altro: nelle pagine delle attività e degli eventi le locandine non diventano più enormi nei siti con WordPress 6.7 o successivo.
- Ottimizzazione: le schede delle attività sono uniformi: immagine della stessa misura, fascia colorata con l'icona se manca la locandina, date e posti in evidenza, pulsante in fondo.
- Ottimizzazione: in Corsi ed eventi gli importi e i pulsanti delle schede sono allineati.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.36 – 2026-11-23
- Nuovo: scheda «Stato del server» negli Strumenti, con i consigli per l'hosting, e cinque controlli in Salute del sito.
- Nuovo: in Bacheca «Ospiti appena entrati», con l'avviso «da invitare ad associarsi» da togliere con «Fatto».
- Nuovo: tetto orario delle email in Limiti e soglie; le email singole rifiutate dal server di posta si riprovano da sole.
- Ottimizzazione: molto più veloce con tanti dati: pagine degli eventi in cache, ricerca delle persone al posto delle tendine, copia di sicurezza ed esportazioni a tappe, libro soci e tessere a pagine, meno richieste al database.
- Altro: conversione delle tabelle a InnoDB dal pannello della copia di sicurezza; aggiornamenti del database a tappe.
Da fare dopo l'aggiornamento:
- Apri «Stato del server» e guarda le righe «Da sistemare».
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.35 – 2026-11-21
- Nuovo: «Rigenera il codice» della tessera QR, per il socio nell'area soci e per la segreteria dalla scheda. Il codice vecchio, anche stampato o nel Wallet, smette subito di valere.
- Sicurezza: limiti di frequenza per socio su richieste, annullamenti, profilo, ricevute e rigenerazione del codice. I valori si cambiano in Limiti e soglie.
- Altro: controlli contro gli errori di digitazione: note fino a 2.000 caratteri, date tra il 1900 e il 2100, al massimo 10.000.000 € e 200 voci per incasso.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.34 – 2026-11-20
- Sicurezza: la domanda di adesione fatta dal sito si conferma dall'email: arriva alla segreteria solo dopo il clic sul link (vale 48 ore; un invio all'ora per indirizzo).
- Altro: le domande mai confermate si cancellano dopo 30 giorni; di una domanda respinta con quota pagata, dopo 90 giorni restano solo nome e cognome (i movimenti contabili restano).
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.33 – 2026-11-20
- Sicurezza: chi è sospeso o ha lasciato l'associazione non entra più nell'area soci. Un ex socio tutore di un minorenne ancora socio entra solo per il figlio: lo vede, prenota e paga per lui.
- Sicurezza: nuovo permesso dei dipendenti «Vedere dati riservati ed esportare»: senza, non si vedono codice fiscale e note dei soci e non si esporta. I dipendenti già presenti restano come sono.
- Sicurezza: un incasso registrato a mano non può superare quanto resta da pagare, e un doppio clic non lo registra due volte.
- Altro: «Quota attività / corso» ora si chiama «Contributo attività / corso».
Da fare dopo l'aggiornamento:
- I dipendenti che aggiungi da ora partono senza il permesso «Vedere dati riservati ed esportare»: dallo a chi deve vedere i codici fiscali o esportare.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.32 – 2026-11-20
- Nuovo: invito a donare («Non puoi partecipare? Sostienici con una donazione»), da accendere dove serve: pagina dell'evento o del corso, conferma dell'iscrizione, area soci, email ai soci.
- Altro: la pagina Donazioni spiega meglio come ricevere le donazioni con PayPal, mandare la ricevuta e registrarle in Prima nota.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.31 – 2026-11-19
- Ottimizzazione: rivisti tutti i testi del plugin, più chiari e coerenti: «area soci», messaggi di errore che dicono cosa fare, singolare e plurale giusti, un solo formato per l'oggetto delle email, «rendiconto» al posto di «bilancio».
- Altro: corretto un errore che bloccava il salvataggio dei dati dell'ente quando si conferma il cambio del mese dell'anno fiscale.
- Altro: «Controlla di nuovo» in Bacheca → Aggiornamenti ricontrolla subito anche il portale.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.30 – 2026-11-18
- Nuovo: la tessera dei soci, le quote e gli incassi seguono l'anno fiscale; l'«anno delle attività» vale solo per corsi ed eventi. Le tessere già emesse con un pagamento si riallineano da sole (mai accorciate, anni chiusi intatti); se cambi il mese dell'anno fiscale vedi prima cosa succede alle tessere.
- Nuovo: le pagine in bozza di eventi e corsi, anche quelle importate, si pubblicano tutte insieme.
- Ottimizzazione: il report delle attività divide entrate e uscite generali per anno fiscale.
- Altro: nella finestra «Visualizza i dettagli» di WordPress il changelog compare sempre, anche dopo l'aggiornamento.
Da fare dopo l'aggiornamento:
- In Bacheca controlla l'esito del riallineamento delle tessere
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.29 – 2026-11-18
- Nuovo: gli eventi su più giorni compaiono in ognuno dei loro giorni nei calendari, nella Bacheca e nel calendario dei soci, e l'importazione da The Events Calendar porta anche la data di fine.
- Altro: passando l'anno sociale a gennaio, i corsi e gli eventi creati con l'anno a cavallo (per esempio 2025/2026) restano nell'elenco.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.28 – 2026-11-18
- Nuovo: eventi su più giorni (una regata, un torneo) o che finiscono dopo mezzanotte, con il campo «fino al» nella data. Online si prenotano fino al giorno prima, poi ci pensa la segreteria; gli eventi di un giorno restano come prima.
- Nuovo: l'elenco degli eventi si sfoglia mese per mese, anche all'indietro, e gli eventi già svolti restano visibili con le loro date.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.27 – 2026-11-17
- Ottimizzazione: Bacheca, elenco e schede di corsi ed eventi, rendiconto, calendario, elenco soci, Prima nota ed esportazioni molto più rapidi, con gli stessi risultati di prima
- Ottimizzazione: «Soci e ospiti» a 50 righe per pagina e Prima nota a 100, con i totali sempre dell'anno intero
- Ottimizzazione: le pagine pubbliche degli eventi restano in memoria per i visitatori e si aggiornano a ogni prenotazione o modifica
- Nuovo: l'importazione di file grandi procede a piccoli giri, con avanzamento e pulsanti per riprendere o fermare
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.26 – 2026-11-17
- Nuovo: permessi dei dipendenti per area. I certificati medici hanno un permesso a parte, e chi non ha l'anagrafica cerca i soci per nome o tessera
- Nuovo: negli eventi su richiesta prenota solo la segreteria; la lista d'attesa ricorda la tariffa scelta
- Nuovo: l'adesione di un minore aspetta la conferma del genitore già registrato
- Nuovo: limiti alle richieste dei non soci, regolabili in Limiti e soglie
- Sicurezza: password per scaricare le copie di sicurezza, aggiornamenti solo firmati, chiave di licenza cifrata
- Sicurezza: dopo un ripristino i soci scelgono una nuova password; i ruoli standard di WordPress non danno più accesso al plugin
- Sicurezza: i contenuti riservati non compaiono più in ricerca, commenti e anteprime
- Altro: con bonifico, assegno o contrassegno la quota risulta pagata a ordine «completato»; gli errori imprevisti mostrano un codice per il supporto
Da fare dopo l'aggiornamento:
- Stripe: aggiungi al webhook gli eventi charge.refunded e charge.dispute.created
- Se sposti il sito, reinserisci la chiave di licenza in Impostazioni → Licenza
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

## 1.3.25
- Prima di aggiornare fai una copia di sicurezza. Dopo l'aggiornamento: 1) inserisci email e telefono della segreteria e i dati dell'associazione che la banda gialla in alto ti chiede (forma, codice fiscale, sede, RUNTS, PEC, partita IVA: se l'associazione non ce l'ha, spunta «non ce l'ha»); 2) in Impostazioni → Copia di sicurezza premi «Cifra i file già caricati»: i file nuovi si salvano già cifrati, quelli vecchi si cifrano da quel momento; 3) nella stessa pagina trovi la frase che riapre i documenti: conservala fuori dal sito.
- Quota doppia: la prima nota rifiuta una seconda quota dello stesso anno e lo spiega; due incassi insieme non registrano due volte; annullando un incasso la tessera si toglie solo se non ce ne sono altri validi
- Contatti della segreteria obbligatori: email e telefono vanno inseriti; finché mancano, la segreteria non può inviare messaggi ai soci a mano (gli invii automatici, come il link di accesso, partono lo stesso); i messaggi riportano i contatti e le risposte arrivano alla segreteria
- Dati dell'associazione obbligatori: forma, codice fiscale, sede, numero RUNTS, PEC e partita IVA, ognuno con la casella «non ce l'ha»; il legale rappresentante è la persona con la carica di presidente; una banda gialla in alto elenca cosa manca, con il pulsante «Completali ora»
- File riservati cifrati (documenti e scansioni, allegati dei movimenti, foto dell'inventario) con una frase per riaprirli e il foglio stampabile; la copia di sicurezza porta i file cifrati. Protegge da chi porta via la sola cartella dei file; per una protezione più alta scegli una frase tua e lunga
- Cartella dei file riservati: ogni settimana il programma controlla che non sia raggiungibile da internet e avvisa l'amministratore; la cartella si può tenere fuori dalla parte pubblica del sito e «Sposta i file» copia e controlla prima di cancellare
- Ripristino della copia più sicuro: le copie sono firmate e una copia modificata viene rifiutata; una copia fatta su un altro sito si ripristina solo con una conferma scritta e la password; soci e prima nota si ripristinano anche se manca la frase; le password dei soci non fanno parte del ripristino (i soci rientrano con il link). Dopo un cambio dei codici di sicurezza le copie fatte prima chiedono la conferma per altro sito
- Le pagine riservate ai soci non vengono salvate dalla cache delle pagine
- Più sicurezza su file temporanei e lavori simultanei (chiavi, numerazione)
- Le copie di sicurezza e i file CSV si aprono bene in Excel (accenti corretti)
- Più messaggi e frasi con numeri anche in inglese
- Il rendiconto e la prima nota non cambiano: nessuna modifica ai dati contabili.

## 1.3.24
- La tessera segue l'anno sociale: l'etichetta è «2026» oppure «2026/2027», e negli ultimi giorni prima della scadenza si può rinnovare in anticipo; se cambi il mese, vale solo per le tessere nuove
- Anno sociale e anno fiscale si scelgono subito all'installazione, al primo passo della procedura guidata
- Il mese dell'anno fiscale si blocca alla prima chiusura, anche se poi l'anno viene riaperto
- I verbali hanno un numero fisso che non cambia mai
- Assemblee, votazioni e verbali di un anno fiscale chiuso non si modificano più
- Il nome e il tipo di un conto con movimenti in un anno fiscale chiuso non si cambiano
- La pagina «Esercizi» si chiama ora «Anni fiscali» e i testi parlano di «anno fiscale», «bozza» e «definitivo»
- Quando un anno fiscale è chiuso i messaggi sono più chiari: si riapre dalla pagina «Anni fiscali», ma solo l'ultimo

## 1.3.23
- Libro soci per esercizio: segue l'esercizio e alla chiusura viene fotografato, così da quel momento non cambia più
- Ogni socio ha una matricola fissa e ogni riga un numero; «Fotografa gli anni già chiusi» ricostruisce i libri passati con la dicitura «ricostruito il…»
- Il libro soci di ogni esercizio si scarica in PDF e in CSV
- Un esercizio chiuso si può riaprire solo se è l'ultimo, scrivendo il motivo; resta una traccia permanente di chiusure e riaperture; gli esercizi si chiudono in ordine
- Il mese di inizio dell'esercizio si sceglie in tutte le edizioni; le tessere di un esercizio chiuso non si modificano
- L'esportazione dei dati personali di un socio comprende anche i libri soci chiusi
- Nuova voce Registri → «Dati per il RUNTS»: numeri al 31 dicembre, soci che sono enti, avviso se si scende sotto il minimo di soci per ODV e APS, promemoria del 30 giugno
- Diritto di voto: votano i soci maggiorenni
- Soci che sono enti: scheda dedicata, importazione da CSV e colonna «Tipo» nel libro soci
- Nuovo tipo di utente «Dipendente»: permessi che si possono togliere, periodo di servizio e conteggio dei lavoratori per il RUNTS
- Trasparenza: è scritto cosa il programma invia al sito associazionesemplice.it per gli aggiornamenti (solo prodotto e versione); si spegne da Impostazioni → Tecniche → Limiti e soglie, e il testo è in Strumenti → Privacy

## 1.3.22
- Informativa privacy: ora si parla di «Referente per la privacy», con una frase più chiara su a chi rivolgersi per i propri dati
- Parole più semplici: «non si può annullare», «Cedi il posto a un'altra persona», «Non è ancora entrato nell'area soci», «Scarica per Excel», «Scarica i dati», «la domanda viene cancellata»; il prezzo a fasce si legge «all'ora» o «per turno»
- Tessera non valida: ogni messaggio spiega dove e come rinnovare; il socio trova il link per rinnovare online, oppure l'indicazione di andare in segreteria, e la segreteria viene mandata alla scheda del socio
- Bacheca da telefono: «Incassa» e «Sospendi» sono più grandi e facili da toccare, e «Sospendi» sta dentro «Altro» così non si preme per sbaglio
- Tessera: la frase sotto il codice QR è in un blocco ordinato e «Apri la verifica» va a capo

## 1.3.21
- Area soci: le sezioni lunghe (attività, calendario, avvisi, pagamenti, ospiti, profilo) si aprono e si chiudono toccando il titolo; da telefono si parte con una sola sezione aperta e la barra in basso apre quella scelta
- Area soci: c'è il pulsante «Esci» accanto al saluto
- Area soci: parole più chiare («Scarica i miei dati», «sei iscritto» nel calendario, «puoi portare 2 ospiti») e, da telefono, «Stampa la tessera» e «Scarica il PDF» a tutta larghezza
- Moduli «Diventa socio» e prenotazione: Cellulare, Data di nascita e gli altri campi hanno lo stesso aspetto e testo da 16 px, così sull'iPhone la pagina non si ingrandisce da sola; le caselle di consenso sono più grandi
- «Diventa socio»: la parte per il genitore compare solo se dalla data di nascita risulta un minorenne; email e cellulare sono segnati con l'asterisco
- Da telefono il pulsante WhatsApp non finisce più sotto la barra in basso; filtri, calendario e comandi «apri e chiudi» sono più facili da toccare
- Le locandine si vedono sempre intere e, nella pagina dell'evento, un tocco le apre a grandezza intera in un'altra scheda
- Bacheca: «Da fare» sta in cima e gli avvisi stanno sotto, raccolti in «N cose da sistemare» quando sono più d'uno
- Da telefono le schede in alto mostrano una freccia quando ce ne sono altre di lato, e Rubrica soci, Prima nota e Corsi ed eventi mostrano 20 righe alla volta con «Mostra altri»
- Impostazioni: la pagina è divisa in sezioni che si aprono e si chiudono, con un solo «Salva»; il sito ricorda quali hai lasciato aperte
- «Anno solare» e «Anni solari» diventano «Riepilogo» ed «Esercizi» (l'anno contabile); creare un esercizio in anticipo chiede conferma
- Se un socio ha già pagato anche l'anno dopo, la tessera mostra e usa la scadenza più lontana (fine di quell'anno); nelle schermate l'anno della tessera non si chiama più «anno sociale»
- I nomi dei piani non sono più scritti nel plugin: si vede il nome che arriva dalla licenza
- Scheda socio, riquadro Tesoriere: testo e pulsante «Nomina tesoriere» dicono chiaramente che può incassare, registrare spese e iscrivere soci, e chiedono conferma
- L'invito «Collega la licenza gratuita» lo vede solo l'amministratore e, una volta chiuso, non ricompare per tre mesi
- Rendiconto: avviso per il commercialista sulle somme accantonate nei fondi
- Guida: le domande frequenti mostrano solo ciò che la tua versione ha davvero, e la copia di sicurezza è indicata in Strumenti; i rimandi «Impostazioni → Tecniche → …» ora portano alla scheda giusta
- Email di prenotazione per i non soci: la data è scritta per esteso e i passi per il bonifico sono numerati, con la scadenza e a chi mandare la ricevuta; se il posto torna libero per un pagamento non arrivato, l'email lo dice e invita a scrivere se hai già pagato
- Con la tessera non valida il messaggio dice come rinnovare la quota e dove; nell'accesso dei soci errore di password e blocco per troppi tentativi hanno messaggi diversi
- «Elimina una data» diventa «Annulla una data»; parole uniformi: «contributo», «tariffa» e «importo» al posto di prezzo, biglietto e listino, «quota» solo per la quota associativa
- Privacy: «Titolare del trattamento» al posto di «Responsabile del trattamento» nella pagina delle impostazioni
- Il «5x1000» ora si chiama «5 per mille» nei testi (menu, pagina pubblica, avvisi e procedura guidata), senza modifiche ai dati e ai collegamenti esistenti

## 1.3.20
- Chi non è socio può prenotarsi a un evento dal sito: compila un modulo breve, conferma l'indirizzo dall'email e la segreteria vede la richiesta; per gli eventi a pagamento versa in anticipo con bonifico istantaneo e manda la ricevuta
- Per ogni evento scegli se la prenotazione è automatica o solo su richiesta, quanti posti si possono chiedere per volta, se ammettere gli ospiti e cosa succede se l'evento viene annullato
- Ricorrenze: gli eventi che si ripetono ogni settimana compaiono nell'elenco con una sola scheda («Tutti i giovedì»)
- Pagina dell'evento rifatta: «Tutti gli eventi», dove si svolge con collegamento alla mappa, contatti con WhatsApp ed email, evento precedente e successivo, locandina e pulsanti per condividere
- I corsi compaiono nel calendario del sito con le loro lezioni; dalla pagina del corso si chiede l'iscrizione (il socio con un clic, chi non è socio dal modulo, con bonifico anticipato) e la segreteria approva
- WhatsApp della segreteria: scrivi il numero nelle impostazioni e sul sito compare un pulsante fisso «Scrivici su WhatsApp»; finché non lo imposti, in amministrazione c'è un promemoria
- Nuovi blocchi, shortcode e widget Elementor: elenco a schede, calendario, prossimi eventi e i pezzi della pagina evento (locandina, dati, prenotazione, dove, precedente e successivo, condividi); scegli tu il titolo, il messaggio senza eventi e il testo del pulsante, e componi la pagina dell'evento come vuoi
- I pulsanti Elenco e Calendario funzionano anche nelle pagine che mostrano una sola vista
- Elenco delle attività: schede in ordine e il pulsante di accesso non c'è più, perché confondeva (chi è socio accede dalla pagina dell'evento)
- Importando gli eventi da The Events Calendar si compilano anche le pagine pubbliche: descrizione, immagine, categoria, organizzatore, luogo e sito dell'evento; le pagine restano in bozza (puoi scegliere di pubblicare subito quelle degli eventi futuri); ogni evento diventa un'attività a sé, senza raggruppamenti, e quelli senza data sono elencati per titolo. Scegli tu quali categorie sono corsi e quali eventi prima di importare
- Ogni import si può annullare: vale per soci, prima nota, WP All Import e The Events Calendar (restano gli eventi che hanno già prenotazioni o movimenti)
- Puoi selezionare ed eliminare più corsi o eventi insieme dall'elenco delle attività (restano escluse quelle con incassi o spese in prima nota)
- Per ogni evento puoi indicare email e telefono per le informazioni (di partenza quelli di chi lo crea e della segreteria); gli avvisi di prenotazione arrivano anche al contatto dell'evento

## 1.3.19
- Eventi e corsi hanno una pagina pubblica sul sito, collegata all'attività e creata da sola: scrivi la descrizione e scegli la locandina, data, luogo, contributo e posti li prende dall'attività
- Dalla pagina dell'evento i soci si prenotano e possono salvare le date nel proprio calendario
- Nuovo elenco degli eventi a schede, per mese, con data in evidenza e locandina: inseriscilo con lo shortcode [associazionesemplice_eventi], con il blocco «Associazione Semplice» o con Elementor
- La segreteria può modificare le pagine degli eventi e caricare le locandine senza toccare gli altri contenuti del sito
- Calendario mensile degli eventi (modo="mese") e filtri per categoria: chi visita passa dall'elenco al calendario e sceglie la categoria

## 1.3.18
- Accesso soci più semplice: una sola schermata con password o link via email
- Con la password puoi spuntare «Ricordami» e restare entrato 30 giorni
- Con il link o il codice l'accesso dura meno (12 ore, si cambia dai Limiti)
- La vecchia grafica è stata tolta: resta solo il nuovo aspetto e l'opzione «Torna alla grafica precedente» non c'è più
- Il programma si aggiorna da Bacheca → Aggiornamenti: con «Visualizza i dettagli» vedi in italiano cosa cambia prima di installare

## 1.3.17
- Più sicurezza dopo una revisione: collegamenti tra tutore e minore più rigorosi, il modulo del profilo accetta solo l'invio normale, la protezione della cartella degli allegati viene controllata, negli elenchi esportati le formule non vengono eseguite.

## 1.3.16
- Nuovo aspetto: elenchi a righe sul telefono, scheda socio a sezioni, foglio «Altro» nell'elenco soci, prima nota e incasso più leggibili, tessera a carta e barra in basso nell'area soci.
- Anche la Bacheca e le schermate vuote hanno il nuovo stile, con il carattere Montserrat incluso nel programma (niente richieste a siti esterni).
- Il link di attivazione abilita l'accesso ma non fa entrare da solo: il socio torna all'area riservata e accede.
- Più sicurezza: contenuti filtrati, link dei documenti protetti, copie di sicurezza più ordinate.
- Tolti gli shortcode brevi [convenzioni] e [convenzioni_soci]: usa quelli con il prefisso associazionesemplice_.

## 1.3.15
- Nel modulo «Prenota» di un evento, scelto il socio, la casella del pacchetto dice quale pacchetto ha e quanti ingressi gli restano. L'ingresso si scala già alla prenotazione.
- Eventi e corsi: i prezzi non sono più quattro fissi, ne aggiungi quanti servono (uno o più, senza limite).
- Da telefono i moduli nelle schede (conti, attività) vanno su una colonna e non escono più dalla scheda.
- Negli eventi ricorrenti la scheda diventa «Aggiungi o elimina date»: se un giorno è di festa, elimini quella data dall'elenco. Il pulsante «Annulla solo questa data» resta anche nella riga della data.
- Nella pagina di un evento il riepilogo sta prima del calendario. Il calendario ha due viste, mese (di partenza) e giorno; nella vista giorno scegli la data con il selettore, scritta come 06/11/2026. La vista settimana è tolta.

## 1.3.14
- Testi più chiari nel calendario dell'evento, nei pacchetti e nella commissione di incasso dei conti.

## 1.3.13
- Nella pagina di un evento c'è un calendario con le date, da vedere per mese o per giorno. Toccando una data si aprono le sue prenotazioni.
- La segreteria vede chi ha un pacchetto con ingressi ancora da usare, e quanti ne restano: nella pagina dell'evento e, per la persona scelta, in Cassa → Prenota.
- Su un conto (per esempio un POS fisico) puoi indicare la commissione di incasso, fissa e in percentuale: a ogni incasso la spesa va in prima nota.
- Se non c'è nessun pagamento online, una risorsa da pagare in anticipo si prenota lo stesso e il contributo si salda in segreteria.
- Nel menu del sito la voce «Area riservata» non compare più due volte.

## 1.3.12
- Da telefono, nell'area soci la tabella delle attività diventa una scheda per riga (i pagamenti non restano fuori schermo) e il pulsante secondario ha il contorno

## 1.3.11
- Da telefono le schede in cima alle pagine di amministrazione stanno su una riga che scorre

## 1.3.10
- Nei corsi si può annullare una lezione e tutte le successive dello stesso giorno (le passate restano)

## 1.3.9
- Da telefono: la Cassa non ripete più i pulsanti e l'avviso di fine anno sta dopo le cifre; la Rubrica soci è a schede compatte

## 1.3.8
- Corretta la barra per saltare alle sezioni dell'area soci: non finisce più sotto l'intestazione fissa del tema

## 1.3.7
- Corretta la barra per saltare alle sezioni dell'area soci: da telefono non allarga più la pagina

## 1.3.6
- Area soci e app da telefono più comode: icona con l'iniziale, pagina offline con «Riprova», invito a installare l'app sotto la tessera, barra per saltare alle sezioni, pulsanti più grandi, pulsante «Vai alla tua area»

## 1.3.5
- Se un corso viene eliminato a metà mese, del mese già pagato si restituisce la quota delle lezioni non ancora tenute
- Nuovo pulsante «Non rinnova» nell'iscrizione a un corso: resta iscritto fino alla fine del periodo pagato e poi non deve più nulla, senza restituzioni

## 1.3.4
- Cancellando una singola iscrizione si restituisce o annulla solo il non fruito: gli incassi già fruiti restano in prima nota
- Per il fruito la pagina e il messaggio finale mostrano quanto manca (da incassare) o quanto avanza (da restituire a mano)

## 1.3.3
- Corretto l'ultimo avviso di Plugin Check (lettura del cookie di sessione dei soci): nessun cambiamento per chi usa il programma

## 1.3.2
- Se elimini un evento o un corso, le somme si restituiscono o si annullano solo per ciò che non è ancora stato fatto: le date e i mesi già svolti restano incassati
- Negli eventi ricorrenti puoi annullare solo una data oppure quella e le successive (le passate restano)

## 1.3.1
- Nella pagina di accesso di WordPress i soci vengono indirizzati all'area soci, senza proporre il primo accesso

## 1.3.0
- Versione 1.3: l'accesso dei soci senza utente WordPress è completo. I soci entrano con email e password (obbligatoria alla prima entrata), con recupero tramite link e, se preferiscono, con un link o un codice senza password. Gratuito e Pro escono insieme alla 1.3.0.
- Più sicurezza nell'accesso dei soci: i tentativi si contano senza che richieste in parallelo li aggirino, i codici sbagliati hanno un tetto per persona anche chiedendone di nuovi, il tempo di risposta non rivela più se un'email è di un socio (l'email parte dopo la risposta), per cambiare la password serve quella attuale, le password enormi sono rifiutate e chi richiede più volte il link non fa scadere quello già arrivato.
- Un testo iniettato per errore nelle pagine non può più dirottare un modulo né mandare il visitatore su un altro sito.
- Le pagine riservate ai soci e i dati «io» dell'applicazione riconoscono anche chi è entrato con l'accesso proprio.
- Lo staff di un evento con l'incasso abilitato può addebitare crediti con il QR anche se non ha un utente WordPress.
- Se un secondo ordine del negozio risulta pagato per lo stesso pagamento, la segreteria lo vede tra i pagamenti da controllare e il riferimento del primo incasso non viene perso.
- Più veloce: l'anagrafica ha un indice sull'email e la ricerca per cellulare non carica più tutto l'elenco dei soci.

## 1.2.52
- I soci entrano con email e password: la password si sceglie alla prima entrata ed è obbligatoria (finché non c'è, l'area riservata resta chiusa). Il modulo dell'area soci è quello con email e password.
- «Password dimenticata»: arriva per email un link che fa entrare ma obbliga a scegliere una nuova password prima di navigare. Cambiata la password, gli altri dispositivi devono rientrare.
- Chi preferisce può ancora entrare con un link o un codice via email, senza password.
- All'attivazione dal link della segreteria la password si sceglie subito.
- L'informativa privacy dichiara l'accesso all'area riservata e il cookie tecnico «asem_s»; nelle impostazioni (Comunicazioni e privacy) si possono elencare altri cookie del sito, che compaiono nell'informativa.

## 1.2.51
- L'accesso dei soci con un link o un codice via email (password facoltativa) è acceso di default: i nuovi soci non hanno più un utente WordPress. L'utente WordPress nasce solo quando a un socio si dà un potere (segreteria, tesoriere, staff). Chi ha già un utente WordPress continua a entrare da WordPress.
- Gli amministratori possono scegliere di creare comunque anche un utente WordPress per ogni socio (Impostazioni → Accesso dei soci, oppure la configurazione guidata, dove la scelta è spiegata con vantaggi e svantaggi e con una nota se c'è WooCommerce). A WordPress e a WooCommerce passano solo nome, cognome ed email.
- Quando a un socio si toglie l'ultimo potere, la sua scheda propone di farlo passare all'accesso con link: l'amministratore decide caso per caso e l'utente WordPress viene eliminato solo se non ha contenuti né ordini nel negozio.
- Le pagine dei soci, i moduli, i download (ricevute, tessera PDF, wallet), i pagamenti e le notifiche funzionano anche per chi entra con l'accesso proprio. Resta spento: finché non lo accendi dai Limiti non cambia nulla.

## 1.2.50
- Predisposto l'accesso dei soci senza bisogno di un utente WordPress: entrano con un link o un codice che arriva per email, oppure con una password facoltativa. È spento: finché l'amministratore non lo accende dai Limiti («Accesso dei soci indipendente da WordPress») non cambia nulla e i soci entrano come prima.
- Quando sarà acceso, il sito userà un cookie tecnico di sessione («asem_s») e scriverà ai soci per mandare il link di accesso.

## 1.2.49
- Nel modulo della nuova spesa il beneficiario si sceglie con più facilità e il programma può proporre l'attribuzione ai fondi.

## 1.2.48
- Gli sport del menu delle attività li gestisce l'amministratore: aggiunge, importa un elenco (uno per riga), toglie dal menu e ripristina l'elenco di base.
- Un'attività accetta qualsiasi sport scritto in modo sensato, non solo quelli dell'elenco.

## 1.2.47
- Il mese di inizio dell'anno fiscale si può scegliere separato da quello dell'anno sociale (Pro Fiscale).

## 1.2.46
- Nell'elenco degli sport sono stati aggiunti Scacchi, Tiro dinamico sportivo e Turismo equestre.

## 1.2.45
- Le attività hanno lo sport (elenco CONI) e la disciplina dell'ente, a testo libero.
- L'elenco degli enti per le affiliazioni comprende CONI/RAS e tutti gli enti di promozione riconosciuti dal CONI.

## 1.2.44
- Varianti del contributo dei corsi: descrivi le varianti (nome e prezzo, ad esempio «Secondo corso», «Famiglia», «Solo il sabato») nel corso e assegnale all'iscrizione con una nota libera: la quota dell'iscritto segue la variante.
- Chi si iscrive da solo paga la quota base.

## 1.2.43
- Le singole lezioni di un corso si possono annullare o spostare (festività, maltempo), con avviso agli iscritti.
- Nuovo pagamento del corso trimestrale: i promemoria mensili saltano i corsi trimestrali.

## 1.2.42
- Liberatoria per foto e video nella scheda e nel modulo di domanda online (per i minori risponde il tutore che opera).
- Tipo di tesseramento (atleta, istruttore, dirigente…) nella scheda e nell'esportazione dei soci.
- Nuovo avviso alla segreteria «Schede da completare» in Bacheca e in «Da lavorare» di WordPress.

## 1.2.41
- Il libro soci è completo: data della domanda e della delibera, luogo di nascita, residenza, contatti, ultima quota, recesso e tutore (PDF e CSV).
- Fino a due genitori o tutori per ogni minore, anche non soci e senza email: sul sito opera uno solo, il primo.
- Il modulo di domanda online chiede anche luogo di nascita e residenza.
- Nei corsi: «Salva e prossimo inserimento» e «Iscrivi e vai alla cassa».
- Nell'elenco delle attività c'è il collegamento «Riproponi».

## 1.2.40
- Pulizia interna del codice dei pagamenti per la revisione di WordPress.org: nessun cambiamento d'uso.

## 1.2.39
- Pulizia interna del codice per la revisione di WordPress.org: le pagine si comportano come prima.

## 1.2.38
- A 18 anni i permessi del tutore si spengono da soli, anche se il ragazzo non ha ancora un accesso suo: il tutore non lo vede più, non paga per lui e non riceve più le sue email.

## 1.2.37
- L'indirizzo del visitatore dietro Cloudflare si legge solo se la richiesta arriva davvero da Cloudflare.
- Il link «torna alla pagina» dopo il login usa sempre l'indirizzo del sito.
- La ricevuta mandata per email non lascia più un PDF dal nome prevedibile.
- Il rendiconto di un ospite lo vedono l'ospite, il suo tutore e la segreteria, non chi lo ospita.
- Lo staff dell'ente manda avvisi solo agli eventi di cui è staff.
- Un socio con la stessa email di un utente del sito con altri ruoli lo collega solo un amministratore.
- In Pagamenti compare un avviso se le chiavi di sicurezza di WordPress mancano o sono quelle di esempio.

## 1.2.36
- Dopo un ripristino di fabbrica la configurazione guidata riprende le pagine già presenti invece di crearne di doppie.
- Nella scheda del socio il testo dice «tessera valida fino al 31 dicembre».

## 1.2.35
- Il livello della licenza viene dalla prova firmata dal portale, non dal campo salvato
- Un livello o uno stato di licenza sconosciuto non sblocca più le funzioni

## 1.2.34
- Più sicurezza: la copia di sicurezza non contiene più la chiave di licenza né i codici dei QR e del calendario, e il file temporaneo si cancella sempre
- La segreteria non può cambiare l'email di accesso di tesoriere, presidente e staff
- Nel voto segreto i risultati e l'elenco di chi ha votato si vedono solo a votazione chiusa
- Una votazione con voti non si può riaprire dopo la chiusura
- I termini personalizzati non accettano più HTML

## 1.2.33
- Nella configurazione guidata, scegliendo «Chiunque può chiedere di iscriversi» si accende anche la domanda di adesione online (pagina «Diventa socio»).

## 1.2.32
- Su schermi stretti i campi lunghi delle impostazioni non escono più dalla pagina.
- Gli avvisi dicono «1 avviso inviato» al singolare.

## 1.2.31
- Aggiornamento di compatibilità con il Pro 1.1.28: aggiorna insieme gratuito e Pro.

## 1.2.30
- Nuove convenzioni per i soci (Registri → Convenzioni): sconti dei partner con descrizione, validità, codice, logo e a chi si rivolgono. I soci con tessera valida le vedono nell'area riservata; un elenco pubblico è facoltativo.
- Pulsante «Avvisa i soci» per ogni convenzione, scheda «Convenzioni in scadenza» in Bacheca ed esportazione CSV.
- La quota associativa si può versare a rate: vedi quanto manca e la tessera arriva quando la quota è saldata (si cambia da Limiti e soglie).
- Il saldo si incassa dalla scheda del socio o da «Pagamenti da incassare» con l'importo già pronto.

## 1.2.29
- Aggiornamento di compatibilità con il Pro 1.1.25: aggiorna insieme gratuito e Pro.

## 1.2.28
- Il registro azioni si pulisce da solo: restano gli ultimi 18 mesi (si cambia da Limiti e soglie).
- Nel registro azioni vedi quanto spazio occupa e puoi liberarlo subito con un pulsante.

## 1.2.27
- Nuove votazioni e sondaggi, anche a scrutinio segreto, per tutti i soci o per chi è iscritto a un'attività.
- Nuovo inventario dei beni con prestiti ai soci, scadenze e promemoria automatici.
- Nuovo archivio documenti riservato: ogni file è visibile a segreteria, soci o tutti.

## 1.2.26
- Per ogni metodo di pagamento online puoi indicare quanto costa incassare (una cifra fissa e/o una percentuale) e, se vuoi, ribaltare la commissione su chi paga (spento di partenza: la legge lo vieta sulle carte dei consumatori).
- Sotto il pulsante di pagamento il socio legge la commissione, se è a suo carico.
- Gli incassi con SumUp entrano in prima nota sul conto SumUp.

## 1.2.25
- Domanda di adesione online: chi vuole iscriversi compila un modulo sul sito e la segreteria la approva o la rifiuta.
- I minori si registrano con i genitori o i tutori: loro non sono soci e non compaiono nel libro soci, e ricevono l'invito per l'accesso.
- La tessera vale dal momento in cui la quota è pagata online o se la quota è zero.

## 1.2.24
- Sul telefono le tabelle larghe scorrono da sole e la pagina non si sposta di lato.
- La tabella dei listini si legge bene anche su schermi stretti.
- Il testo di aiuto sull'email del socio ora dice che è facoltativa.
- Le sezioni dell'area soci stanno nella larghezza del telefono.
- Gli elenchi di attività ed eventi e i posti liberi non restano più vecchi nella cache del sito: si aggiornano subito.

## 1.2.23
- Il programma è stato rivisto secondo le indicazioni di WordPress.org: pagine e moduli più sicuri e compatibili.
- Tolta la migrazione dal vecchio nome APSemplice: non serve più.

## 1.2.22
- Prima di aggiungere o spostare le date di un corso o di un evento il programma controlla che non si sovrappongano a qualcos'altro.

## 1.2.21
- Prima di salvare un corso o un evento il programma controlla che la risorsa scelta sia libera.
- Un corso o un evento può avere un tempo di allestimento prima e dopo.
- Gli eventi già salvati senza risorsa indicata dovranno sceglierla alla prima modifica.

## 1.2.20
- Nella Bacheca di WordPress ci sono due riquadri nuovi: «Da lavorare» (richieste di accesso, soci da rinnovare, ospiti da invitare) e «Eventi e corsi della settimana», con i pulsanti per le funzioni principali.

## 1.2.19
- Gli anni solari si aprono e si chiudono anche nella versione gratuita (Cassa → Anni solari).
- Da settembre compare un avviso in Bacheca per aprire il nuovo anno: lo puoi chiudere e ricompare a inizio mese; a dicembre resta sempre visibile.
- Nell'elenco dei plugin l'autore è Wega Studios, con il link al suo profilo.

## 1.2.18
- Eventi con più prezzi (listini): ad esempio individuale, di gruppo, pacchetto da 4 individuale e pacchetto da 4 di gruppo.
- Con un pacchetto si paga una volta sola: le altre date si prenotano «dal pacchetto» senza altro da pagare.
- In area riservata i soci scelgono il listino quando si prenotano.
