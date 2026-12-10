<?php

// Guida del gestionale «Vita associativa»: BOZZA, DA NON PUBBLICARE finché l'add-on association_life non è acceso da Luca (ora spento ovunque, non in vendita).
return [
    [
        'topic' => 'gestionale', 'section' => 'Vita associativa', 'slug' => 'gestionale-vita-associativa',
        'title' => 'Vita associativa: assemblee, deleghe, votazioni, inventario e convenzioni',
        'body' => <<<'MD'
> Vale per il gestionale online. È una funzione aggiunta a parte, non inclusa nei piani base: la parte rivolta ai soci richiede anche l'area soci.

La Vita associativa raccoglie quello che l'associazione fa insieme: le assemblee, le votazioni, i beni in prestito, le convenzioni, i documenti e i verbali.

## Dove si trova
- **Segreteria**: menu **Vita associativa**, con Assemblee, Votazioni e sondaggi, Inventario e prestiti, Convenzioni, Documenti e Libro dei verbali.
- **Soci**: la voce **Vita** nell'area soci.

## Le assemblee
1. **Crea** l'assemblea in bozza: tipo, prima e seconda convocazione, luogo, ordine del giorno.
2. **Convoca**: serve l'ordine del giorno. I soci con diritto di voto ricevono un'email, una sola a persona, con il collegamento per la delega. Se il preavviso è breve, il gestionale te lo segnala: è un avviso, non un blocco.
3. Registra **presenze e deleghe** e controlla il **numero legale**.
4. **Chiudi come svolta**: nasce il verbale numerato.

Non c'è un promemoria dell'assemblea prima della data: vale la convocazione.

## Le deleghe
Il socio sceglie da solo il suo delegato, dall'area soci, su un'assemblea già convocata:
- **scrive il nome e cognome** del delegato. Non c'è nessun elenco né suggerimento: un socio non vede mai i nomi degli altri;
- se il testo corrisponde esattamente a **un solo socio con diritto di voto** (va bene anche «Cognome Nome», senza badare a maiuscole e spazi), la delega è registrata;
- in tutti gli altri casi (nome non trovato, due soci con lo stesso nome, delega non ammessa, o se stesso) il socio vede sempre la stessa risposta: «Nome non trovato: la segreteria controlla la tua delega». Così nessuno scopre chi è socio.

La richiesta arriva nella pagina dell'assemblea, in **Deleghe scritte dai soci da verificare**: la segreteria può **Scartarla**, oppure registrare la delega vera con il modulo di sempre (la richiesta sparisce da sola). Il socio può revocare finché l'assemblea è convocata, e la segreteria può comunque registrare a mano le deleghe scritte ricevute, anche in bozza.

Le regole restano: un massimo di deleghe per delegato stabilito dalla legge e dallo statuto, e nessuna catena (chi riceve una delega non può delegare).

**La delega vale solo per l'assemblea.** Nelle votazioni e nei sondaggi online il voto è strettamente personale: il delegato non vota per conto di altri.

## Votazioni e sondaggi
Imposti la finestra di apertura e chiusura, la scelta singola o multipla e, se serve, il **voto segreto**: si salvano solo i contatori, nessuna scheda con il nome, quindi non si può sapere chi ha votato cosa. I **risultati** si mostrano solo a chiusura e solo se li hai previsti. Con la spunta **Avvisa i soci** ogni giorno arriva un avviso di votazione aperta e un promemoria nelle ultime 48 ore a chi non ha ancora votato.

## Inventario e prestiti
I beni dell'associazione, con foto, e i prestiti a soci o volontari con la data di rientro. Quando un prestito è scaduto, chi ha il bene riceve un promemoria.

## Convenzioni
Nome, vantaggio, validità, a chi spetta (tutti o per tipo di socio), logo e codice. Con **Avvisa i soci** parte un'email una volta sola. Le convenzioni le vedono solo i soci in regola, con la tessera valida.

## Documenti e verbali
- **Documenti**: carichi un file (viene cifrato) e scegli chi lo vede: solo lo staff, i soci o tutti.
- **Libro dei verbali**: il testo del verbale, numerato per tipo e per anno.

## Cosa vede il socio
Nell'area soci, in **Vita**: le assemblee convocate o svolte da meno di 60 giorni (ordine del giorno, delega e revoca, chi ti ha delegato), le votazioni e i sondaggi aperti o chiusi da meno di 60 giorni a cui hai diritto (si vota una volta sola, con conferma), le convenzioni valide per il tuo tipo di socio e i documenti visibili ai soci.

## Avvisi per email
Si inviano solo con la funzione accesa e la spunta dei promemoria dell'ente. Una sola email per persona e per avviso.

## Il chiuso è chiuso
Le assemblee e gli anni fiscali chiusi non si modificano.

## Quanto restano i documenti
A fine conservazione si cancella solo il **file** dei documenti, la riga resta. I tempi sono quelli di tutti i documenti del gestionale: [Quanto restano i documenti](guida:gestionale-quanto-restano-i-documenti). Le foto dei beni e i loghi delle convenzioni non rientrano.
MD,
    ],
];
