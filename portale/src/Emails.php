<?php
namespace Portale;

/**
 * Email per ogni evento. I testi di base sono qui; dal pannello si possono modificare (oggetto, testo, attivo/spento)
 * e riportare al testo originale. Nel testo valgono i segnaposto tra graffe, per esempio {dominio}.
 */
final class Emails {

	/** Firma uguale in tutte le email; {supporto_url} diventa l'indirizzo del supporto. */
	const FOOTER = "\n\n— Associazione Semplice\nHai bisogno di aiuto? Scrivici da {supporto_url}";

	/** Le risposte alle email ai clienti arrivano alla casella dell'ente (pagine legali), non all'indirizzo tecnico di invio. */
	private static function replyTo(): ?string {
		$a = (string) ( Legal::vars()['email'] ?? '' );
		return false !== filter_var( $a, FILTER_VALIDATE_EMAIL ) ? $a : null;
	}

	/** Tono e testo del pulsante di ogni evento nel layout HTML (default: informativo, «Apri»). */
	const STYLE = array(
		'login_link'          => array( 'info', 'Entra nell\'area riservata' ),
		'register_confirm'    => array( 'info', 'Conferma la mia email' ),
		'free_confirm'        => array( 'info', 'Conferma e ricevi la chiave' ),
		'welcome'             => array( 'ok', 'Vedi la mia chiave' ),
		'renewed'             => array( 'ok', 'Vai all\'area riservata' ),
		'payment_failed'      => array( 'danger', 'Controlla il pagamento' ),
		'canceled'            => array( 'warn', 'Vai all\'area riservata' ),
		'refund_issued'       => array( 'info', 'Vai all\'area riservata' ),
		'plan_upgraded'       => array( 'ok', 'Vai all\'area riservata' ),
		'plan_downgrade_scheduled' => array( 'warn', 'Vai all\'area riservata' ),
		'plan_downgraded'     => array( 'warn', 'Vai all\'area riservata' ),
		'expiring'            => array( 'warn', 'Rinnova adesso' ),
		'trial_started'       => array( 'ok', 'Vai all\'area riservata' ),
		'trial_ending'        => array( 'warn', 'Scegli un piano' ),
		'domain_changed'      => array( 'info', 'Vai all\'area riservata' ),
		'saas_welcome'        => array( 'ok', 'Vedi il tuo ordine' ),
		'saas_ready'          => array( 'ok', 'Scegli la password' ),
		'saas_renewed'        => array( 'ok', 'Vai all\'area riservata' ),
		'saas_payment_failed' => array( 'danger', 'Controlla il pagamento' ),
		'saas_expiring'       => array( 'warn', 'Rinnova adesso' ),
		'saas_trial_started'  => array( 'ok', 'Guarda i piani' ),
		'saas_trial_offer'    => array( 'promo', 'Scegli il piano' ),
		'saas_cancelled'      => array( 'warn', 'Vai all\'area riservata' ),
	);

	/** Titolo breve dentro l'email (distinto dall'oggetto); senza titolo si usa l'oggetto. Stessi segnaposto del modello. */
	const TITLES = array(
		'login_link'          => 'Entra nella tua area riservata',
		'register_confirm'    => 'Benvenuto in Associazione Semplice',
		'free_confirm'        => 'Manca un solo passo',
		'welcome'             => 'Grazie, il piano {piano} è attivo',
		'renewed'             => 'Tutto a posto: licenza rinnovata',
		'payment_failed'      => 'Non siamo riusciti a incassare il rinnovo',
		'canceled'            => 'Disdetta registrata',
		'plan_upgraded'       => 'Il tuo piano è stato aggiornato',
		'plan_downgrade_scheduled' => 'Passerai al piano {nuovo_piano}',
		'plan_downgraded'     => 'Il cambio piano è fatto',
		'expiring'            => 'La licenza scade il {scadenza}',
		'trial_started'       => 'La prova è partita',
		'trial_ending'        => 'La prova sta per finire',
		'domain_changed'      => 'La licenza è passata al nuovo dominio',
		'saas_welcome'        => 'Grazie, {nome}: ordine confermato',
		'saas_ready'          => 'È pronto!',
		'saas_renewed'        => 'Tutto a posto: abbiamo rinnovato',
		'saas_payment_failed' => 'Il pagamento non è andato a buon fine',
		'saas_expiring'       => 'Il gestionale si sospende dopo il {scadenza}',
		'saas_trial_started'  => 'Benvenuto! Hai {giorni} giorni per provare tutto',
		'saas_trial_offer'    => 'Il {sconto} di sconto sul primo pagamento',
		'saas_cancelled'      => 'Disdetta registrata',
		'refund_issued'       => 'Abbiamo effettuato il rimborso',
	);

	/** Versione HTML (tema Indaco) del testo di un'email: stesso contenuto, solo incorniciato. */
	private static function html( string $event, string $subject, string $text, array $vars ): string {
		$st    = self::STYLE[ $event ] ?? array( 'info', 'Apri' );
		$title = isset( self::TITLES[ $event ] ) ? trim( (string) preg_replace( array( '/ ,/', '/: ?:/', '/\s+/' ), array( ',', ':', ' ' ), str_replace( array( 'Grazie, :', 'Grazie, ,' ), 'Grazie:', self::render( self::TITLES[ $event ], $vars ) ) ) ) : $subject;
		return EmailLayout::render( $title, $text, array( 'tone' => $st[0], 'button' => $st[1], 'help_url' => (string) ( $vars['supporto_url'] ?? SupportSso::supportUrl() ) ) );
	}

	public static function footer( array $vars = array() ): string {
		return self::render( self::FOOTER, $vars + array( 'supporto_url' => SupportSso::supportUrl() ) );
	}

	/** Eventi che non si possono spegnere: senza questi il cliente non riesce a entrare. */
	const ALWAYS_ON = array( 'login_link', 'free_confirm', 'register_confirm' );

	/** @return array evento => [label, when, vars, subject, body] */
	public static function events(): array {
		return array(
			'login_link' => array(
				'label' => 'Link di accesso', 'when' => 'Il cliente chiede di entrare nell\'area riservata.', 'vars' => array( 'link', 'email' ),
				'subject' => 'Il tuo link per entrare in Associazione Semplice',
				'body' => "Ciao,\necco il tuo link per entrare nell'area riservata. Vale 15 minuti:\n\n{link}\n\nNon hai chiesto tu di entrare? Ignora questa email: senza il link nessuno può accedere al tuo account.",
			),
			'register_confirm' => array(
				'label' => 'Conferma email dell\'account', 'when' => 'Dopo la registrazione prima dell\'acquisto: serve a confermare l\'indirizzo.', 'vars' => array( 'link', 'email' ),
				'subject' => 'Conferma la tua email per iniziare',
				'body' => "Ciao,\nbenvenuto in Associazione Semplice! Manca un solo passo: conferma che questo indirizzo è tuo. Poi potrai vedere la chiave della tua licenza e gestire il tuo piano.\n\nApri questo link entro 15 minuti:\n\n{link}\n\nNon hai creato tu l'account? Ignora questa email.",
			),
			'free_confirm' => array(
				'label' => 'Conferma licenza gratuita', 'when' => 'Dopo la richiesta della licenza gratuita: serve a confermare l\'email.', 'vars' => array( 'link', 'dominio', 'email' ),
				'subject' => 'Conferma e attiva la licenza gratuita per {dominio}',
				'body' => "Ciao,\nhai chiesto la licenza gratuita di Associazione Semplice per {dominio}. Conferma l'indirizzo e ricevi la tua chiave, da copiare nel plugin.\n\nApri questo link entro 15 minuti:\n\n{link}\n\nNon hai fatto tu questa richiesta? Ignora questa email.",
			),
			'welcome' => array(
				'label' => 'Abbonamento attivo', 'when' => 'Subito dopo il primo pagamento riuscito.', 'vars' => array( 'link', 'dominio', 'piano', 'scadenza', 'email' ),
				'subject' => 'Benvenuto! Il piano {piano} per {dominio} è attivo',
				'body' => "Ciao,\ngrazie per l'acquisto! La licenza {piano} per {dominio} è pronta e vale fino al {scadenza}.\n\nPer usarla bastano tre passi:\n\n1. Apri questo link e copia la chiave della licenza (il link vale 15 minuti):\n{link}\n\n2. Nel tuo sito WordPress vai su Impostazioni → Licenza e incolla la chiave.\n\n3. Le funzioni del piano compaiono entro un giorno, oppure subito premendo «Controlla adesso» nella stessa pagina.\n\nIl link è scaduto? Nessun problema: entra di nuovo dall'area riservata e troverai la chiave nella tua licenza.",
			),
			'renewed' => array(
				'label' => 'Rinnovo ricevuto', 'when' => 'A ogni rinnovo automatico andato a buon fine.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'Rinnovo confermato: {piano} fino al {scadenza}',
				'body' => "Ciao,\nabbiamo ricevuto il pagamento: la licenza {piano} per {dominio} è rinnovata fino al {scadenza}. Non devi fare nulla.\n\nPuoi gestirla da qui:\n{account_url}",
			),
			'payment_failed' => array(
				'label' => 'Pagamento non riuscito', 'when' => 'Il pagamento di un rinnovo non è andato a buon fine.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'Azione richiesta: il rinnovo di {dominio} non è andato a buon fine',
				'body' => "Ciao,\nnon siamo riusciti a incassare il rinnovo del piano {piano} per {dominio}. Di solito succede per una carta scaduta o un limite di spesa, e si risolve in un minuto.\n\nCosa fare: controlla il metodo di pagamento dall'area riservata.\n{account_url}\n\nCosa succede nel frattempo:\n\n- La licenza resta valida fino al {scadenza}.\n- Dopo quella data restano le funzioni del piano gratuito.\n- I tuoi dati non vengono cancellati.",
			),
			'canceled' => array(
				'label' => 'Disdetta registrata', 'when' => 'Il cliente disdice il rinnovo, o il provider annulla l\'abbonamento.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'Disdetta registrata: {dominio} resta attivo fino al {scadenza}',
				'body' => "Ciao,\nabbiamo registrato la disdetta del piano {piano} per {dominio}. Non ci saranno altri addebiti.\n\nLa licenza resta valida fino al {scadenza}: fino ad allora usi tutto come prima.\n\nSe cambi idea puoi scegliere di nuovo un piano dall'area riservata:\n{account_url}\n\nTi va di dirci perché hai disdetto? Basta rispondere a questa email: leggiamo tutto.",
			),
			'refund_issued' => array(
				'label' => 'Rimborso effettuato', 'when' => 'Dopo un rimborso totale: dal portale (staff) o fatto direttamente su Stripe/PayPal.', 'vars' => array( 'dominio', 'piano', 'importo', 'account_url', 'email' ),
				'subject' => 'Rimborso effettuato: {importo} in arrivo',
				'body' => "Ciao,\nabbiamo effettuato il rimborso di {importo} per il piano {piano} di {dominio}. I tempi dipendono dalla tua banca o da PayPal: di solito entro 10 giorni lavorativi (con PayPal spesso molto prima).\n\nCon il rimborso la licenza è stata chiusa e non ci saranno altri addebiti.\n\nPuoi vedere i tuoi piani da qui:\n{account_url}\n\nQualcosa non torna? Rispondi a questa email: ti risponde una persona.",
			),
			'plan_upgraded' => array(
				'label' => 'Piano cambiato (upgrade)', 'when' => 'Il cliente passa a un piano superiore e paga la differenza.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'Fatto: {dominio} ora ha il piano {piano}',
				'body' => "Ciao,\nil pagamento della differenza è andato a buon fine: {dominio} ora ha il piano {piano}. La chiave e la scadenza ({scadenza}) restano le stesse.\n\nLe nuove funzioni compaiono nel plugin entro un giorno, oppure subito da Impostazioni → Licenza → «Controlla adesso».\n\nPuoi gestire la licenza da qui:\n{account_url}",
			),
			'plan_downgrade_scheduled' => array(
				'label' => 'Cambio piano programmato (downgrade)', 'when' => 'Il cliente sceglie un piano più economico dal prossimo rinnovo.', 'vars' => array( 'dominio', 'piano', 'nuovo_piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'Cambio piano programmato per {dominio}',
				'body' => "Ciao,\nabbiamo registrato il passaggio al piano {nuovo_piano} per {dominio}. Fino al {scadenza} la licenza resta {piano}; dal rinnovo successivo cambiano piano e prezzo.\n\nPuoi annullare il cambio prima della scadenza, dall'area riservata:\n{account_url}",
			),
			'plan_downgraded' => array(
				'label' => 'Piano cambiato (downgrade)', 'when' => 'Dopo il rinnovo, la licenza passa al piano più economico scelto.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'Da oggi {dominio} è sul piano {piano}',
				'body' => "Ciao,\ncon il rinnovo la licenza per {dominio} è passata al piano {piano}, come avevi chiesto. La chiave non cambia; le funzioni dei piani superiori si disattivano, i dati restano. Prossima scadenza: {scadenza}.\n\nPer vedere i piani:\n{account_url}",
			),
			'expiring' => array(
				'label' => 'Licenza in scadenza', 'when' => 'Qualche giorno prima della scadenza di una licenza senza rinnovo automatico.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'La licenza di {dominio} scade il {scadenza}',
				'body' => "Ciao,\nla licenza {piano} per {dominio} non si rinnova da sola e scade il {scadenza}. Per continuare a usare le funzioni del piano puoi rinnovarla da qui:\n{account_url}\n\nSe non la rinnovi, restano le funzioni del piano gratuito e i tuoi dati non vengono cancellati.",
			),
			'trial_started' => array(
				'label' => 'Prova Pro attivata', 'when' => 'Il cliente attiva la prova gratuita del piano Pro.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'La tua prova di {piano} è attiva fino al {scadenza}',
				'body' => "Ciao,\nla prova gratuita di {piano} per {dominio} è attiva fino al {scadenza}. Per cominciare:\n\n1. apri l'area riservata e copia la chiave di prova:\n{account_url}\n\n2. incollala nel plugin, in Impostazioni → Licenza, al posto di quella gratuita;\n3. prova tutto con calma.\n\nAlla fine della prova rimetti la chiave gratuita oppure scegli un piano.",
			),
			'trial_ending' => array(
				'label' => 'Prova in scadenza', 'when' => 'Qualche giorno prima della fine della prova gratuita.', 'vars' => array( 'dominio', 'piano', 'scadenza', 'account_url', 'email' ),
				'subject' => 'La prova di {piano} finisce il {scadenza}',
				'body' => "Ciao,\nla prova gratuita di {piano} per {dominio} finisce il {scadenza}. Per tenere le funzioni Pro scegli un piano; altrimenti rimetti la chiave gratuita e tutto continua con le funzioni di base. In entrambi i casi non perdi nulla.\n\nScegli da qui:\n{account_url}",
			),
			'domain_changed' => array(
				'label' => 'Dominio cambiato', 'when' => 'Il dominio di una licenza viene cambiato.', 'vars' => array( 'dominio', 'vecchio_dominio', 'piano', 'account_url', 'email' ),
				'subject' => 'Dominio aggiornato: la licenza ora è per {dominio}',
				'body' => "Ciao,\nil dominio della licenza {piano} è passato da {vecchio_dominio} a {dominio}. Il vecchio dominio smette di funzionare al prossimo controllo.\n\nControlla la licenza da qui:\n{account_url}\n\nNon hai fatto tu questa richiesta? Rispondi subito a questa email.",
			),
			// Gestionale SaaS (acquisto dal portale). Testi dell'audit del 13/11/2026. Regole della titolare (13/11/2026): nuovi tentativi per 7 giorni (3 al giorno
			// nei primi 2, poi 1), dati conservati per i giorni che dice il gestionale (catalogo). Gli avvisi su dati e accesso li manda il gestionale.
			'saas_welcome' => array(
				'label' => 'Gestionale: benvenuto', 'when' => 'Subito dopo il pagamento dell\'ordine del gestionale SaaS.', 'vars' => array( 'nome', 'associazione', 'piano', 'periodo', 'gestionale_url', 'link_password', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'Ordine confermato: stiamo preparando il gestionale di {associazione}',
				'body' => "Ciao {nome},\ngrazie per aver scelto Associazione Semplice: abbiamo ricevuto il pagamento per il gestionale di {associazione}.\n\nPiano: {piano}, pagamento {periodo}. Fatture e pagamenti li trovi nella tua area clienti:\n{account_url}\n\nStiamo preparando il tuo spazio: tra pochi minuti ti scriviamo con i dati per entrare. Non devi fare altro.",
			),
			'saas_ready' => array(
				'label' => 'Gestionale: pronto', 'when' => 'Quando il gestionale dell\'associazione è stato creato.', 'vars' => array( 'nome', 'associazione', 'gestionale_url', 'link_password', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'Il gestionale di {associazione} è pronto: ecco come entrare',
				'body' => "Ciao {nome},\nil gestionale di {associazione} è pronto.\n\n1. Scegli la tua password:\n{link_password}\nSi apre una pagina: scrivi {email} e ti mandiamo il link per scegliere la password.\n\n2. Entra da {gestionale_url} con la tua email e la password che hai scelto. Salvalo tra i preferiti: entrerai sempre da lì.\n\nPer cominciare bastano tre passi: completa i dati dell'associazione nella configurazione guidata; importa l'elenco dei soci da Excel; invita le persone che lavorano con te.",
			),
			'saas_renewed' => array(
				'label' => 'Gestionale: rinnovo avvenuto', 'when' => 'A ogni rinnovo del gestionale andato a buon fine.', 'vars' => array( 'nome', 'associazione', 'piano', 'importo', 'scadenza', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'Rinnovo riuscito: {piano} valido fino al {scadenza}',
				'body' => "Ciao {nome},\nil piano {piano} di {associazione} è rinnovato. Non devi fare nulla.\n\nImporto: {importo}\nValido fino al: {scadenza}\n\nLa fattura è già nella tua area clienti:\n{account_url}",
			),
			'saas_payment_failed' => array(
				'label' => 'Gestionale: pagamento non riuscito', 'when' => 'Il pagamento di un rinnovo del gestionale non è andato a buon fine.', 'vars' => array( 'nome', 'associazione', 'piano', 'importo', 'scadenza', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'Serve un tuo intervento: il pagamento di {associazione} non è andato a buon fine',
				'body' => "Ciao {nome},\nnon siamo riusciti ad addebitare {importo} per il piano {piano}. Di solito succede per una carta scaduta o un limite di spesa.\n\nSistema il pagamento da qui:\n{account_url}\nSe paghi con carta, premi «Fatture e metodo di pagamento»; se paghi con PayPal, controlla il conto PayPal.\n\nCosa succede adesso:\n\n- riproviamo in automatico nei prossimi giorni: se sistemi il metodo di pagamento non devi fare altro;\n- il gestionale funziona normalmente fino al {scadenza};\n- se entro quel giorno il pagamento non riesce, dal giorno dopo il gestionale è sospeso finché non lo sistemi; i dati restano al loro posto.",
			),
			'saas_expiring' => array(
				'label' => 'Gestionale: piano in scadenza', 'when' => 'Nei giorni di preavviso prima della scadenza di un gestionale disdetto (non si rinnova da solo).', 'vars' => array( 'nome', 'associazione', 'piano', 'scadenza', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'Il piano di {associazione} scade il {scadenza}',
				'body' => "Ciao {nome},\nil piano {piano} di {associazione} non si rinnova da solo e scade il {scadenza}. Per continuare a usare il gestionale rinnovalo da qui:\n{account_url}\n\nSe non lo rinnovi, dal giorno dopo il gestionale viene sospeso: i dati restano conservati, ma tu e i soci non potrete entrare.\n\nScarica i tuoi dati prima del {scadenza}, da «Gestione → Copie di sicurezza»: da sospeso non si può più scaricare.",
			),
			'saas_trial_started' => array(
				'label' => 'Prova gestionale: benvenuto', 'when' => 'Subito dopo l\'avvio della prova gratuita del gestionale (testo scritto dal portale, da rivedere con l\'audit).', 'vars' => array( 'nome', 'associazione', 'giorni', 'fine_prova', 'dopo_prova', 'gestionale_url', 'link_password', 'piani_url', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'La prova di {associazione} è partita: hai tempo fino al {fine_prova}',
				'body' => "Ciao {nome},\nla prova gratuita del gestionale di {associazione} è partita. Dura {giorni} giorni, fino al {fine_prova}, e non ti chiediamo la carta.\n\nStiamo preparando il tuo spazio: tra pochi minuti ti scriviamo con i dati per entrare.\n\nDurante la prova usi tutto il gestionale. Due cose si sbloccano solo con un piano: scaricare i dati e dare l'accesso al commercialista.\n\nAlla fine della prova non ti addebitiamo nulla.{dopo_prova}\n\nPer vedere i piani:\n{piani_url}",
			),
			// Offerta di fine prova (soldi: la manda il portale). Parte solo se lo sconto del catalogo è > 0 e c'è il codice `saas_trial_promo`; parla solo dell'offerta.
			'saas_trial_offer' => array(
				'label' => 'Prova gestionale: offerta di fine prova', 'when' => 'Il giorno in cui finisce la prova, senza un piano, solo se lo sconto di fine prova è impostato.', 'vars' => array( 'nome', 'associazione', 'sconto', 'codice_sconto', 'scadenza_sconto', 'piani_url', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'Il {sconto} di sconto per {associazione} vale fino al {scadenza_sconto}',
				'body' => "Ciao {nome},\nla prova di {associazione} è finita. Se scegli un piano entro il {scadenza_sconto} hai il {sconto} di sconto sul primo pagamento.\n\nUsa il codice {codice_sconto} al momento dell'acquisto. Scegli il piano da qui:\n{piani_url}\n\nSe non ti serve, non devi fare nulla.",
			),
			'saas_cancelled' => array(
				'label' => 'Gestionale: disdetta registrata', 'when' => 'Il cliente disdice il rinnovo del gestionale dall\'area clienti.', 'vars' => array( 'nome', 'associazione', 'piano', 'scadenza', 'conservazione', 'account_url', 'supporto_url', 'email' ),
				'subject' => 'Disdetta registrata: {associazione} resta attivo fino al {scadenza}',
				'body' => "Ciao {nome},\nabbiamo registrato la disdetta del piano {piano} di {associazione}. Non ci saranno altri addebiti.\n\nIl gestionale resta attivo fino al {scadenza}.\n\nScarica i tuoi dati prima di quella data, da «Gestione → Copie di sicurezza»: dopo la scadenza il gestionale è sospeso e non si può più scaricare.\n\nHai cambiato idea? Scrivici da {supporto_url}.{conservazione}",
			),
		);
	}

	/** @return array|null [subject, body, enabled, custom] */
	public static function template( Db $db, string $event ): ?array {
		$def = self::events()[ $event ] ?? null;
		if ( ! $def ) {
			return null;
		}
		$row = $db->one( 'SELECT * FROM email_templates WHERE event = ?', array( $event ) );
		return $row
			? array( 'subject' => (string) $row['subject'], 'body' => (string) $row['body'], 'enabled' => (bool) $row['enabled'], 'custom' => true )
			: array( 'subject' => $def['subject'], 'body' => $def['body'], 'enabled' => $def['default_enabled'] ?? true, 'custom' => false );
	}

	public static function render( string $text, array $vars ): string {
		$map = array();
		foreach ( $vars as $k => $v ) {
			$map[ '{' . $k . '}' ] = (string) $v;
		}
		// Senza nome del cliente «Ciao {nome},» diventa «Ciao,».
		// Un paragrafo che resta vuoto (per esempio l'offerta senza sconto) non lascia righe vuote di troppo.
		return (string) preg_replace( array( '/^Ciao ,/m', "/\n{3,}/" ), array( 'Ciao,', "\n\n" ), strtr( $text, $map ) );
	}

	/** Segnaposto scritti nel testo che non esistono per questo evento (per avvisare chi modifica). */
	public static function unknownVars( string $event, string $text ): array {
		$def = self::events()[ $event ] ?? null;
		preg_match_all( '/\{([a-z_]+)\}/', $text, $m );
		return $def ? array_values( array_diff( array_unique( $m[1] ), $def['vars'] ) ) : array();
	}

	/** @return bool true se la mail è partita (false se l'evento è spento o l'invio è fallito) */
	public static function send( Db $db, string $event, string $to, array $vars = array() ): bool {
		$t = self::template( $db, $event );
		if ( ! $t || ( ! $t['enabled'] && ! in_array( $event, self::ALWAYS_ON, true ) ) ) {
			return false;
		}
		$vars += array( 'email' => $to, 'account_url' => rtrim( (string) Config::get( 'base_url' ), '/' ) . '/account', 'supporto_url' => SupportSso::supportUrl() );
		$subject = self::noBraces( $event, trim( str_replace( array( "\r", "\n" ), ' ', self::render( $t['subject'], $vars ) ) ) );
		$text    = self::noBraces( $event, self::render( $t['body'], $vars ) );
		return Mailer::send( $to, $subject, $text . self::footer( $vars ) . "\n", null, null, self::replyTo(), self::html( $event, $subject, $text, $vars ) );
	}

	/** Un segnaposto rimasto {così} dopo la sostituzione non deve mai arrivare a un cliente: si scrive nel log e si toglie. */
	private static function noBraces( string $event, string $s ): string {
		if ( ! preg_match_all( '/\{[a-z_]+\}/', $s, $m ) ) {
			return $s;
		}
		error_log( '[portale] email ' . $event . ': segnaposto non sostituito ' . implode( ' ', array_unique( $m[0] ) ) );
		return (string) preg_replace( array( '/\{[a-z_]+\}/', '/[ \t]+([,.;:])/', '/[ \t]{2,}/' ), array( '', '$1', ' ' ), $s );
	}

	/** Invia il modello com'è adesso (anche se spento) con dati di esempio: serve a vedere l'effetto prima di usarlo. */
	public static function sendTest( Db $db, string $event, string $to, array $vars ): bool {
		$t = self::template( $db, $event );
		if ( ! $t ) {
			return false;
		}
		$subject = trim( str_replace( array( "\r", "\n" ), ' ', self::render( $t['subject'], $vars ) ) );
		$text = self::render( $t['body'], $vars );
		return Mailer::send( $to, '[PROVA] ' . $subject, $text . self::footer( $vars ) . "\n", null, null, self::replyTo(), self::html( $event, $subject, $text, $vars ) );
	}

	public static function save( Db $db, string $event, string $subject, string $body, bool $enabled ): void {
		if ( ! isset( self::events()[ $event ] ) ) {
			throw new UserError( 'Evento sconosciuto.' );
		}
		$subject = trim( str_replace( array( "\r", "\n" ), ' ', $subject ) );
		if ( '' === $subject || '' === trim( $body ) ) {
			throw new UserError( 'Oggetto e testo non possono essere vuoti.' );
		}
		$db->run( 'DELETE FROM email_templates WHERE event = ?', array( $event ) );
		$db->run( 'INSERT INTO email_templates (event, subject, body, enabled, updated_at) VALUES (?,?,?,?,?)', array( $event, mb_substr( $subject, 0, 255 ), mb_substr( $body, 0, 8000 ), $enabled ? 1 : 0, Db::now() ) );
	}

	public static function reset( Db $db, string $event ): void {
		$db->run( 'DELETE FROM email_templates WHERE event = ?', array( $event ) );
	}
}
