<?php

// Guida del gestionale «Sport»: BOZZA, DA NON PUBBLICARE finché Luca non accende l'add-on Sport (spento di partenza, nessun prezzo né bundle).
// Le regole sul lavoro sportivo sono da far controllare ai consulenti: sempre «valori di partenza», mai «per legge». Figure aggiunte: non ancora provate nel browser, niente istruzioni passo passo.
return [
    [
        'topic' => 'gestionale', 'section' => 'Sport', 'slug' => 'gestionale-sport',
        'title' => 'Sport: affiliazioni, tessere degli enti, assicurazioni e lavoro sportivo',
        'body' => <<<'MD'
> Vale per il gestionale online. Lo Sport è una funzione aggiunta a parte, accesa ente per ente: finché non è accesa per la tua associazione la voce **Sport** non compare.

Il modulo Sport tiene in ordine quello che serve a un'associazione sportiva: le affiliazioni, le tessere degli enti, le assicurazioni e i rimborsi dei volontari e i compensi del lavoro sportivo. **Non fa le dichiarazioni e non trasmette niente**: prepara i dati per il commercialista.

## Dove si trova
Nel menu **Sport**. Per vedere serve il permesso di vedere le persone, per modificare quello di modificare le schede.

## Sport e discipline
Parti da un elenco di discipline del CONI; ogni associazione aggiunge o toglie le sue.

## Affiliazioni
Per ogni affiliazione registri l'ente (CONI, ente di promozione sportiva o altro), il codice, le discipline, la stagione, la scadenza e il costo. Lo stato è **in regola**, **in scadenza** (nei prossimi 30 giorni) o **scaduta**.

## Tessere degli enti
Una per socio attivo, ente e stagione: numero, tipo, data, scadenza e costo. Si tessera solo chi è socio attivo, quindi non i tutori né gli ospiti.
- **Tessera tutti i soci attivi** crea la tessera per chi non l'ha ancora per quell'ente e stagione; il numero lo aggiungi dopo.
- **Scarica il file per i portali degli enti** produce un CSV con nome, cognome, codice fiscale, data e luogo di nascita, sesso, indirizzo, email, telefono, tipo di tessera e disciplina. Contiene dati personali: lo scarica solo chi può modificare le schede.

## Assicurazioni dei volontari
Registri compagnia, numero di polizza e periodo. Per ogni volontario lo stato è **in regola**, **in scadenza**, **scaduta** o **senza copertura**.

## Lavoro sportivo
Registri i **rapporti** (collaborazione coordinata, prestazione occasionale, lavoro subordinato, partita IVA, e le figure previste), i **compensi pagati** e i **compensi percepiti altrove**, dichiarati dalla persona. Per ogni persona il gestionale prepara un **riepilogo annuale**, esportabile in CSV.

I **valori di partenza** sono questi: fino a 5.000 € l'anno nessuna base contributiva, fino a 15.000 € nessun imponibile, oltre una ritenuta del 20% solo sull'eccedenza; il cumulo conta anche i compensi dichiarati altrove. Sono **indicazioni per il commercialista, non calcoli definitivi**: del contributo il gestionale mostra solo la base, mai importi o aliquote. Se togli un compenso, gli altri dello stesso anno si ricalcolano da soli.

**Le regole non sono fisse**: le soglie, la ritenuta, il tetto mensile dei rimborsi ai volontari e il giorno entro cui comunicare il rapporto si leggono e si cambiano dalla pagina **Regole fiscali**, nella parte **Lavoro sportivo** ([guida](guida:gestionale-regole-fiscali)), da titolare, amministratore o commercialista. Ognuna ha la sua fonte e il valore vale dalla data che indichi. Anche i tipi di rapporto e le figure si accendono e si spengono lì: un tipo spento non si sceglie più per i nuovi rapporti, quelli già registrati restano. Falle controllare dal tuo commercialista prima di fidarti.

**La dichiarazione dei compensi altrove** è un'autodichiarazione firmata dal collaboratore: inserisci la data della firma (obbligatoria, non nel futuro); restano importo, data della firma e data di registrazione. La verifica degli obblighi spetta all'associazione e al suo consulente.

**La comunicazione del rapporto** il gestionale non la fa: segna in elenco la scadenza (di partenza il 30 del mese dopo l'inizio) come promemoria. La comunicazione, le variazioni, le cessazioni e il libro unico li segue il commercialista.

## Rimborsi ai volontari
In **Sport → Rimborsi ai volontari** c'è il registro dei rimborsi forfettari ai volontari sportivi, anno per anno: volontario, data, evento, delibera (facoltativa), importo e note. Per vederlo serve il permesso di vedere le persone, per registrare o togliere quello di modificare le schede.

Per ogni riga vedi il **totale del mese** di quella persona. Se supera il tetto mensile (**valore di partenza 400 €**, impostabile nelle **Regole fiscali**) compare un **avviso**: non blocca niente, puoi registrare comunque. La regolarità va verificata con il consulente.

Questi rimborsi **non entrano** nei calcoli del lavoro sportivo (soglie e ritenuta): se concorrano è ancora da verificare con i consulenti. Il registro tiene traccia, **non certifica**. Nell'esportazione dei dati trovi il file **sport/rimborsi-volontari.csv**; eliminando la persona, i suoi rimborsi si cancellano.

## Figure aggiunte dall'associazione
Nelle **Regole fiscali**, parte **Lavoro sportivo**, puoi aggiungere figure con un nome tuo, oltre a quelle di partenza. Una figura aggiunta non si cancella: si **spegne** e resta leggibile sui rapporti già registrati. Compare tra le figure quando registri un rapporto, nell'elenco e nelle esportazioni, e si calcola come «Altra mansione».

Aggiungere una figura **non significa che la legge la riconosca** come lavoro sportivo: falla controllare al tuo consulente.

## La CU e il 730
**Il gestionale non emette la CU né il 730 e non trasmette niente.** Ti dà la base, il riepilogo e il CSV da consegnare al commercialista.

## La bacheca
Ti avvisa di affiliazioni e tessere in scadenza (o scadute da meno di 60 giorni), volontari senza copertura e comunicazioni da fare. Sono solo avvisi: non bloccano niente.

## I promemoria per email
Sono spenti di partenza e si accendono con la spunta dei promemoria Sport. Ogni giorno il gestionale controlla e manda:
- **alla segreteria**: un solo messaggio con affiliazioni e tessere in scadenza o scadute da meno di 30 giorni, ogni voce una sola volta per scadenza;
- **al socio**: un'email per la sua tessera dell'ente in scadenza o scaduta da poco, una sola volta per tessera e scadenza. Se è minorenne o non ha email va al tutore, con il nome della persona.

## Se qualcosa non torna
- **Non riesco a tesserare una persona**: non è un socio attivo (tutore, ospite o tessera sociale scaduta).
- **L'imponibile non è zero**: il totale dei compensi dell'anno, anche quelli dichiarati altrove, ha superato la soglia.
- **Elimino una persona**: le sue tessere, polizze, rapporti, compensi, dichiarazioni e rimborsi si cancellano.
- **Il rimborso supera il tetto, posso registrarlo?** Sì, il gestionale avvisa soltanto; la regolarità va verificata con il consulente.
- **Conservazione**: il modulo non conserva documenti «per legge» per conto dell'associazione; la conservazione spetta all'ente.

## Biglietto QR e ingresso sul posto
Stanno nelle **Attività**, non nel modulo Sport.
MD,
    ],
];
