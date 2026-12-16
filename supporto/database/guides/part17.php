<?php

// Guide del plugin 1.3.44 / Pro 1.3.30: eliminare una persona, certificati, storno delle quote, IVA e scadenza di AssoCrediti.
// Guide nuove: prima all'Audit per la revisione, poi si pubblicano.
return [
    [
        'topic' => 'altro', 'section' => 'Privacy e dati personali', 'slug' => 'eliminare-una-persona',
        'title' => 'Eliminare una persona',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

**Elimina persona** cancella i dati personali: nome, email, telefono, codice fiscale, indirizzo, data di nascita, note, consensi e accessi all'area soci. La persona sparisce dagli elenchi. Non si può annullare. Se è socia in un anno fiscale non chiuso viene solo disattivata: vedi sotto.

## Cosa resta

Restano i movimenti di cassa e banca, le ricevute e il libro soci degli anni fiscali chiusi, come chiede la legge. Nei movimenti, al posto del nome, c'è «Persona anonimizzata». Negli anni ancora aperti il nome sparisce da tutte le descrizioni, anche dei movimenti intestati ad altre persone.

## L'utente WordPress

L'utente si cancella se serviva solo per l'area soci. Se la persona è anche segreteria o amministratore, l'utente resta, scollegato dalla scheda.

## Nel Pro

Si cancellano anche i certificati medici, con i file, e la firma per gli attestati. Gli attestati già rilasciati restano nel registro delle azioni, ma non si possono più scaricare. Vedi [Certificati medici: quanto si conservano](guida:certificati-medici-quanto-si-conservano).

## Quando non si può eliminare

Il pannello dice cosa sistemare prima. Non si elimina chi ha:

- una carica nel consiglio direttivo;
- ospiti collegati;
- l'iscrizione a un corso ancora aperta;
- beni in prestito;
- prenotazioni future, anche fatte per altre persone.

## Un socio di un anno non chiuso

Se la persona ha una tessera in un anno fiscale non chiuso, **Elimina persona** la **disattiva** e non la anonimizza ancora:

- registra la cessazione;
- toglie gli accessi all'area soci e i legami di tutela; cancella l'utente del sito se serviva solo per quello, altrimenti lo scollega;
- nome, dati, certificati e riga del libro soci restano.

Chiuso l'anno, **Anonimizza** torna disponibile e cancella anche certificati e firma. Gli anni prima del primo anno fiscale del programma contano come chiusi.

## Eliminare e anonimizzare

Per tutti gli altri le due azioni sono la stessa cosa. Il pulsante **Anonimizza** in **Impostazioni → Privacy e regolamento** (con il Pro **Privacy, regolamento e ricevute**) resta per chi la chiede esplicitamente: vedi [Anonimizzare un ex socio e scaricare i dati di una persona](guida:anonimizzare-un-ex-socio-e-scaricare-i-dati).

## Persone eliminate in passato

Chi è stato eliminato con le versioni precedenti si anonimizza da solo di notte, qualche decina di persone per volta. Nel Pro lo stesso vale per i certificati e le firme.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Registri del Pro', 'slug' => 'certificati-medici-quanto-si-conservano',
        'title' => 'Certificati medici: quanto si conservano',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

I certificati medici che non servono più si cancellano da soli, con il loro file. Vale per il registro descritto in [Tenere i certificati medici sportivi dei soci](guida:certificati-medici-sportivi).

- **Certificato sostituito.** Se la persona ne ha uno più recente, già iniziato, quello vecchio si cancella 30 giorni di partenza (da 1 a 3650) dopo l'inizio del nuovo, ma non prima della chiusura dell'anno fiscale in cui ha smesso di servire (o, se l'anno non si chiude, 12 mesi).
- **Certificato scaduto.** Si cancella dopo 12 mesi dalla scadenza, o dopo la durata che hai impostato, e non prima della chiusura dell'anno fiscale in cui ha smesso di servire (o 12 mesi). Vale la più lunga delle due attese. Si cancella solo se la persona non è più iscritta ad attività che lo chiedono e non ha prenotazioni future. Chi è ancora iscritto lo tiene, e lo vedi «scaduto» come sempre.
- **Persona anonimizzata.** I certificati si cancellano subito. Per un socio di un anno non chiuso vedi [Eliminare una persona](guida:eliminare-una-persona).

Gli anni prima del primo anno fiscale del programma contano come chiusi. I 30 giorni dei sostituiti valgono quindi solo negli anni chiusi.

La documentazione su infortuni, risarcimenti e simili la conserva l'ente, sotto la responsabilità di chi lo rappresenta.

## Cambiare i 12 mesi

In **Certificati medici → Impostazioni**, nella parte **Certificati scaduti**, scegli da 1 a 120 mesi. In **Certificati sostituiti** scegli i giorni, da 1 a 3650.

## Prima che si cancellino

Trenta giorni prima, la pagina **Certificati medici** mostra in alto l'elenco di quelli che stanno per essere cancellati, con il motivo e la data. Se te ne serve ancora uno, premi **«Tienilo ancora 12 mesi»**: la cancellazione di quel certificato si rimanda.

## Il registro delle azioni

Il registro ricorda solo che un certificato è stato cancellato e perché. Non scrive mai il tipo, le date o il medico.
MD,
    ],
    [
        'topic' => 'pagamenti', 'section' => 'Incassi e spese', 'slug' => 'restituzioni-lo-storno-dell-entrata',
        'title' => 'Restituzioni: lo storno dell\'entrata',
        'body' => <<<'MD'
> Disponibile in: Free, {piano_contabile}, {piano_fiscale}

Quando restituisci una quota o un contributo già incassato, la restituzione è uno **storno** dell'entrata. Succede con un corso o un evento eliminato, un'iscrizione cancellata, una lezione annullata, un importo a favore e un mese pagato in AssoCrediti reso in euro.

## In prima nota

L'uscita si scrive sulla stessa voce dell'incasso, con la scritta «Storno».

## Nel rendiconto

Quella voce compare già al netto. Sotto le entrate c'è la nota «Le entrate sono al netto degli storni: restituzioni di quote e contributi già incassati». Le uscite non contano gli storni, e il risultato dell'anno è lo stesso.

## Anni chiusi e restituzioni già registrate

Negli anni fiscali chiusi non cambia nulla. Le restituzioni registrate prima con la voce «Restituzione quote», negli anni ancora aperti, passano da sole alla voce dell'incasso; nel dubbio vanno a «Contributo attività / corso». Importo, data e conto non cambiano.
MD,
    ],
    [
        'topic' => 'plugin-pro', 'section' => 'Contabilità e adempimenti', 'slug' => 'iva-dei-pacchetti-assocrediti',
        'title' => 'IVA dei pacchetti AssoCrediti',
        'body' => <<<'MD'
> Disponibile in: {piano_fiscale}

Serve il piano {piano_fiscale}: senza la gestione dell'IVA i pacchetti restano senza IVA. Il riquadro dell'IVA compare solo se l'associazione ha acceso la gestione dell'IVA, nelle impostazioni dell'ente.

1. Apri **AssoCrediti** e vai a **Pacchetti in vendita**.
2. Scegli **Senza IVA** (di partenza) oppure **Con IVA** e l'aliquota.
3. Salva. La scelta la cambia solo l'amministratore.

L'acquisto è un'entrata nel momento in cui il socio paga. Con l'IVA, la riga in prima nota e la ricevuta mostrano l'IVA contenuta. Gli acquisti già fatti non cambiano.

La parte fiscale e contrattuale è dell'associazione: per i dubbi chiedi al tuo consulente. Per l'IVA in generale vedi [IVA su quote, attività, incassi e spese](guida:iva-su-quote-e-incassi).
MD,
    ],
    [
        'topic' => 'corsi-ed-eventi', 'section' => 'Attività', 'slug' => 'assocrediti-a-fine-anno-sociale',
        'title' => 'AssoCrediti a fine anno sociale',
        'body' => <<<'MD'
> Disponibile in: {piano_contabile}, {piano_fiscale}

In **AssoCrediti → Regole**, alla voce **A fine anno sociale**, l'associazione sceglie cosa succede alla moneta non usata:

- **La moneta resta valida** (di partenza);
- **La moneta non usata scade.**

## Se la moneta scade

Il primo giorno del nuovo anno sociale il saldo rimasto si azzera. Nel libro della moneta resta la voce «Scaduti a fine anno sociale …», senza movimenti in prima nota. Vale anche per la parte in moneta dei fondi degli istruttori.

La scelta vale dalla prossima fine d'anno: i saldi degli anni passati non scadono.

## L'avviso ai soci

Un mese prima i soci con un saldo ricevono un'email, una sola, anche se poi il saldo cambia. Per un minore arriva al genitore.

## Riattivare la moneta scaduta

Nella pagina **AssoCrediti**, accanto a ogni scadenza, premi **«Riattiva»** e scrivi il motivo. Puoi riattivare tutto o una parte, una volta sola. La moneta torna nel saldo come nuova, senza un nuovo pagamento e senza movimenti in prima nota.

Il regolamento di esempio si aggiorna con la scelta. La parte fiscale e contrattuale è dell'associazione. Per le altre regole vedi [Nome della moneta e mensilità pagata in moneta](guida:nome-della-moneta-e-mensilita-in-moneta).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Licenza e dati', 'slug' => 'posso-recuperare-una-persona-eliminata-per-sbaglio',
        'title' => 'Posso recuperare una persona eliminata per sbaglio?',
        'body' => <<<'MD'
No: i dati personali sono cancellati e l'operazione non si può annullare. Puoi ricreare la scheda; i movimenti vecchi restano, ma con «Persona anonimizzata» al posto del nome. Prima di eliminare, il pannello ti dice se qualcosa lo impedisce. Eccezione: un socio di un anno fiscale non chiuso viene disattivato e i dati restano; si anonimizza dopo la chiusura. Vedi [Eliminare una persona](guida:eliminare-una-persona).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Licenza e dati', 'slug' => 'un-socio-chiede-di-cancellare-i-suoi-dati-cosa-uso',
        'title' => 'Un socio ha chiesto di cancellare i suoi dati: cosa uso?',
        'body' => <<<'MD'
Usa **Elimina persona** oppure **Anonimizza**: cancellano i dati personali. Eccezione: un socio di un anno fiscale non chiuso viene solo disattivato, e si anonimizza dopo la chiusura. I movimenti di cassa e banca restano, senza il nome, perché la legge chiede di conservarli. Se la persona ha una carica, ospiti, un corso aperto, beni in prestito o prenotazioni future, il pannello dice cosa sistemare prima. Vedi [Eliminare una persona](guida:eliminare-una-persona).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'devo-tenere-i-certificati-medici-scaduti-per-legge',
        'title' => 'Devo tenere i certificati medici scaduti per legge?',
        'body' => <<<'MD'
Non c'è una regola uguale per tutte le associazioni: dipende dall'attività e da come ti organizzi (assicurazione, regolamento). Di partenza i certificati scaduti si cancellano dopo 12 mesi dalla scadenza (mai prima della chiusura dell'anno fiscale, o di 12 mesi). Se ti serve più tempo, cambia i mesi in **Certificati medici → Impostazioni**; per i dubbi chiedi al tuo consulente. Vedi [Certificati medici: quanto si conservano](guida:certificati-medici-quanto-si-conservano).
MD,
    ],
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'perche-compare-il-riquadro-giallo-conto-sotto-zero',
        'title' => 'Perché compare «Il conto è sotto zero»?',
        'body' => <<<'MD'
Dopo una registrazione, un conto è andato sotto zero: succede, per esempio, se manca l'incasso di una quota o di un contributo. Non è un errore e la registrazione è già salvata: il riquadro giallo, che puoi chiudere, ti ricorda di controllare se manca un incasso. In Bacheca resta una voce per conto finché il conto non torna a zero o sopra. L'importo lo vede chi ha il permesso sui saldi. Vedi [Conti, fondi e giroconti](guida:conti-fondi-e-giroconti).
MD,
    ],
];
