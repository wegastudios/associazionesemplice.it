<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/** Tutte le impostazioni si cambiano dal pannello (menu Associazione Semplice → Impostazioni): nessun file da modificare. */
final class Settings {

	const OPTION = 'asem_settings';

	/** Chiavi segrete: nel database restano cifrate e non vengono mai mostrate (le estensioni aggiungono le loro con il filtro `asem_secret_keys`). */
	public static function secret_keys(): array {
		return function_exists( 'apply_filters' ) ? (array) apply_filters( 'asem_secret_keys', array() ) : array();
	}

	const DEFAULT_PAYMENT_HINT = 'Puoi pagare in sede, in segreteria.';
	const OLD_PAYMENT_HINT     = 'Il pagamento si effettua in sede presso la segreteria.'; // il testo predefinito fino alla 1.3.30

	/** @var array|null valori predefiniti, costruiti una sola volta per richiesta (non dipendono da nulla che cambi) */
	private static $defaults_cache = null;

	public static function defaults(): array {
		if ( null === self::$defaults_cache ) {
			self::$defaults_cache = self::build_defaults();
			if ( function_exists( 'apply_filters' ) ) {
				self::$defaults_cache = (array) apply_filters( 'asem_settings_defaults', self::$defaults_cache ); // un'estensione aggiunge le sue impostazioni
			}
		}
		return self::$defaults_cache;
	}

	private static function build_defaults(): array {
		return array(
			'association_name'        => '',
			'tax_code'                => '',
			'social_year_legacy_month' => 9,    // il mese da cui partivano gli anni con la barra («2025/2026») prima del passaggio a gennaio (si ricorda da solo)
			'social_year_start_month' => 1,    // l'anno sociale (tessere e attività) inizia a gennaio; si sceglie in modo indipendente dall'anno fiscale
			'fiscal_start_month'      => 1,     // l'anno fiscale (bilancio e rendiconto) inizia a gennaio, cioè come l'anno fiscale; vale per tutte le edizioni; si sceglie in modo indipendente dall'anno sociale
			'membership_fee_cents'    => 1000,  // quota associativa proposta negli incassi
			'athlete_fee_cents'       => 1000,  // quota di tesseramento dei tesserati sportivi (non soci), per una stagione
			'athlete_season_month'    => 9,     // mese di inizio della stagione sportiva: la tessera dei tesserati vale 12 mesi da lì
			'founder_years'           => 99,    // durata della tessera del socio fondatore
			'guest_max_events'        => 2,     // quante volte un non socio può partecipare (eventi e corsi) prima di doversi iscrivere; 0 = nessun limite
			'board_councillors'       => 7,     // posti da consigliere nel consiglio direttivo (più 1 presidente e 1 vicepresidente)
			'card_enabled'            => 1,     // tessera digitale nell'area soci
			'reports_enabled'         => 1,     // report e rendiconto
			'cash_basis'              => 0,     // gestione per cassa pura: rendiconto senza accantonamenti (4/12/2026)
			'language'                => 'it',  // lingua dei testi (pacchetti di traduzione)
			'patron_day'              => '',   // festa del patrono, «MM-GG» (vuoto = nessuna): giorno senza lezioni per i corsi che saltano i festivi
			'closures'                => '',   // chiusure dell'associazione, una per riga: giorni senza lezioni per i corsi che saltano i festivi
			'red_history'             => '',   // patrono e chiusure in vigore da quale giorno (si scrive da solo: cambiarli non tocca le date passate)
			'coin_singular'           => '',   // nome della moneta interna, singolare (vuoto = AssoCredito)
			'coin_plural'             => '',   // ... e plurale (vuoto = AssoCrediti)
			'family_discount_pct'     => 0,    // sconto sulla quota dei familiari del capofamiglia (%)
			'entity_type'             => 'associazione', // tipo di ente: i testi si adattano (articoli compresi)
			'entity_types_custom'     => '',    // tipi aggiunti a mano, uno per riga: nome;m|f
			'member_term'             => 'socio', // come si chiamano le persone che partecipano (singolare)
			'member_terms_custom'     => '',    // termini aggiunti a mano, uno per riga: singolare;plurale;m|f
			'reminders_enabled'       => 0,     // promemoria automatici per email: spenti di default
			'reminders_membership'    => 1,     // ... tessera in scadenza o scaduta
			'reminders_membership_days' => 30,  // ... quanti giorni prima della scadenza
			'reminders_dues'          => 1,     // ... mensilità dei corsi non pagate
			'reminders_events'        => 1,     // ... evento il giorno dopo
			'reminders_polls'         => 1,     // ... votazioni aperte e in chiusura
			'reminders_loans'         => 1,     // ... rientri dei prestiti scaduti
			'rules_enabled'           => 0,     // regolamento: se attivo, i soci devono accettarlo
			'rules_title'             => 'Regolamento',
			'rules_text'              => '',    // testo del regolamento (facoltativo se c'è l'indirizzo di una pagina)
			'rules_url'               => '',    // pagina con il regolamento (facoltativa se c'è il testo)
			'rules_version'           => '1',   // cambiandola, tutti devono accettare di nuovo
			'rules_block_booking'     => 1,     // senza accettazione non si prenota
			'privacy_url'             => '',    // pagina con l'informativa privacy: se c'è, chi attiva l'accesso deve accettarla
			'privacy_email'           => '',    // indirizzo email per le richieste sulla privacy (vuoto = si usa la PEC)
			'privacy_extra_cookies'   => '',    // altri cookie del sito da elencare nell'informativa: uno per riga, «nome — a cosa serve»
			'privacy_retention_years' => 5,     // dopo quanti anni di inattività si propone l'anonimizzazione
			'member_area_page_id'     => 0,     // pagina del sito con l'area soci (shortcode); 0 = home
			'cancel_policy_default'   => CancelPolicy::H48, // termine predefinito per annullare gli eventi cancellabili
			'accent_color'            => '',    // colore d'accento del front-end; vuoto = quello del tema
			'secondary_color'         => '',    // colore secondario; vuoto = quello del sito (Elementor o tema)
			'logo_id'                 => 0,     // logo dell'ente (allegato della libreria media); 0 = il logo del sito
			'card_mode'               => 'standard', // tessera: 'standard' (bianca) oppure 'image' (su un'immagine propria)
			'card_bg_id'              => 0,     // immagine della tessera (libreria media), facoltativa
			'card_w_cm'               => 8.56,  // misure della tessera personalizzata, in centimetri (orizzontale come una carta di credito)
			'card_h_cm'               => 5.4,
			'card_text'               => '',    // testo libero sulla tessera (facoltativo)
			'card_layout'             => array(), // posizione di nome, numero, scadenza e QR sull'immagine (vedi CardLayout)
			'payment_hint'            => self::DEFAULT_PAYMENT_HINT, // testo mostrato ai soci che hanno importi da pagare
			'gate_message'            => '',    // messaggio sui contenuti riservati; vuoto = automatico
			'card_qr_enabled'         => 0,     // QR sulla tessera digitale: a scelta del gestore, spento di default
			'ticket_qr_enabled'       => 0,     // biglietti QR delle prenotazioni (poi si scelgono per singolo evento)
			'ical_enabled'            => 0,     // indirizzo del calendario per Google Calendar e simili
			'wpai_default_type'       => 'ordinary', // import da WP All Import: tipo socio se manca la colonna
			'wpai_default_account_id' => 0,         // ... e conto della prima nota se manca
			'wpai_keep_balances'      => 1,         // ... non cambiare i saldi attuali dei conti
			'wpai_mark_members'       => 0,         // ... segna i soci come iscritti all'anno sociale corrente
			'fiscal_regime'           => 'ordinario', // regime fiscale (vedi Fiscal)
			'legal_address'           => '',       // sede legale
			'legal_zip'               => '',
			'legal_city'              => '',
			'legal_province'          => '',
			'runts_number'            => '',        // iscrizione al RUNTS / registro (testo libero)
			'runts_section'           => '',        // sezione del RUNTS: '', 'odv', 'aps', 'other' (vedi RuntsRules)
			'runts_volunteers'        => 0,         // volontari iscritti nel registro dei volontari (numero inserito a mano: il programma non ha ancora il registro)
			'runts_manual_year'       => 0,         // anno (31 dicembre) a cui si riferisce il numero dei volontari inserito a mano; 0 = non indicato
			'pec'                     => '',        // PEC dell'ente
			'vat_number'              => '',        // partita IVA dell'ente (11 cifre): è un dato dell'ente, anche senza le funzioni IVA
			'no_vat'                  => 0,         // casella «L'associazione non ha la partita IVA»
			'entity_form'             => '',        // forma dell'ente: '', 'culturale', 'asd', 'aps', 'odv', 'ets', 'circolo', 'altro' (vedi EntityRules); separata dalla sezione del RUNTS
			'no_runts'                => 0,         // casella «L'associazione non è iscritta al RUNTS»
			'no_pec'                  => 0,         // casella «L'associazione non ha una PEC»
			'sdi_code'                => '',        // codice destinatario per la fatturazione elettronica
			'modules'                 => array(),   // parti del gestionale usate (vedi Modules): vuoto = tutte, come prima della configurazione guidata
			'join_mode'               => 'request', // chi non è in elenco: 'request' = può chiedere l'accesso alla segreteria; 'invite' = solo su presentazione
			'member_wp_users'         => 0,         // 0 = i soci entrano con un link o un codice via email e non hanno un utente WordPress (consigliato); 1 = si crea anche un utente WordPress per ogni socio (scelta dell'amministratore)
			'guests_enabled'          => 1,         // si accettano ospiti (non soci): se spento non si registrano e spariscono dall'area soci
			'apply_enabled'           => 0,         // domanda di adesione online per chi non è ancora socio: spenta di default
			'apply_athlete'           => 0,         // dalla domanda online si può chiedere il tesseramento sportivo, senza diventare soci
			'apply_volunteer'         => 0,         // nella domanda si può chiedere anche di essere «socio e volontario»
			'apply_pay_online'        => 0,         // nella domanda si può pagare subito la quota online (se c'è un metodo di pagamento attivo)
			'apply_email'             => '',        // a chi arriva l'avviso di una nuova domanda (vuoto = l'indirizzo del sito)
			'whatsapp_button'         => 0,         // pulsante fisso «Scrivici su WhatsApp» sul sito (a parte dal telefono, che può essere un fisso)
			'secretary_email'         => '',       // email della segreteria (obbligatoria): risposta e riga in calce alle email ai soci, informativa privacy
			'secretary_phone'         => '',        // telefono della segreteria (obbligatorio, anche WhatsApp se è un cellulare), mostrato nelle email, nell'area soci e sulle pagine degli eventi
			'delete_on_uninstall'     => 0,         // all'eliminazione del plugin da WordPress si cancellano anche i dati (di default restano)
			'limits'                  => array(),   // limiti e soglie personalizzati (vedi Limits): vuoto = valori predefiniti
			'bank_enabled'            => 0,         // coordinate bancarie (IBAN) mostrate ai soci e inviate per email: spente di default
			'donate_enabled'          => 0,         // raccolta donazioni con PayPal: spenta di default
			'donate_paypal'           => '',        // email PayPal o ID commerciante che riceve le donazioni
			'donate_amounts'          => '5;10;20;50', // importi proposti (euro), separati da punto e virgola
			'donate_purpose'          => '',        // causale mostrata a chi dona (vuoto = nome dell'ente)
			'donate_invite_event'     => 0,         // invito «Non puoi partecipare? Sostienici con una donazione»: pagina dell'evento o del corso
			'donate_invite_confirm'   => 0,         // … conferma dopo l'iscrizione o la prenotazione
			'donate_invite_area'      => 0,         // … area soci
			'donate_invite_mail'      => 0,         // … piede delle email ai soci
			'donate_invite_page'      => '',        // pagina delle donazioni a cui porta l'invito (vuoto = la prima con il modulo)
			'places_enabled'          => 0,         // ricerca dei luoghi con Google nei campi «Luogo»: spenta di default
			'places_key'              => '',        // chiave API di Google Maps (per il browser, limitata ai siti dell'ente)
			'bank_title'              => '',        // titolo del riquadro (vuoto = «Pagamento con bonifico»)
			'bank_note'               => '',        // istruzioni sotto le coordinate (vuoto = testo predefinito)
			'bank_in_reminders'       => 1,         // ... aggiunte anche ai promemoria di pagamento
			'bank_accounts'           => array(),   // conti: label, holder, iban, bic, bank, note (al massimo 5)
		);
	}

	public static function all(): array {
		if ( RequestMemo::has( 'settings', 'all' ) ) { // già letta in questa richiesta: la memoria si svuota da sola a ogni scrittura sulle opzioni
			return RequestMemo::get( 'settings', 'all' );
		}
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		if ( self::OLD_PAYMENT_HINT === ( $all['payment_hint'] ?? '' ) ) { // il testo di prima, mai cambiato dall'associazione: vale quello nuovo (un testo scritto da lei resta com'è)
			$all['payment_hint'] = self::DEFAULT_PAYMENT_HINT;
		}
		return RequestMemo::put( 'settings', 'all', $all, array( $GLOBALS['wpdb']->options ) );
	}

	/** Dopo ogni scrittura dell'opzione delle impostazioni (anche da copie di sicurezza e aggiornamenti): si rilegge dal database. */
	public static function forget(): void {
		RequestMemo::forget( 'settings' );
	}

	/** L'ente accetta ospiti (persone che partecipano senza essere soci)? */
	/** Righe dell'elenco dei cookie: senza tag, al massimo 30 righe di 300 caratteri. @return string[] */
	public static function cookie_lines( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( wp_strip_all_tags( (string) $line ) );
			if ( '' !== $line ) {
				$out[] = mb_substr( $line, 0, 300 );
			}
		}
		return array_slice( $out, 0, 30 );
	}

	/** L'amministratore ha scelto di creare anche un utente WordPress per ogni socio (di default no). */
	public static function member_wp_users(): bool {
		return ! empty( self::get( 'member_wp_users' ) );
	}

	public static function guests_enabled(): bool {
		return ! empty( self::get( 'guests_enabled' ) );
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Salva le impostazioni. Per le chiavi segrete: valore vuoto = lascia quella che c'è; valore nuovo = lo cifra.
	 * (Per toglierne una si usa {@see Settings::clear_secret()}.)
	 */
	public static function update( array $values ): void {
		$clean  = self::all();
		$before = $clean;
		foreach ( self::defaults() as $k => $_ ) {
			if ( ! array_key_exists( $k, $values ) ) {
				continue;
			}
			if ( in_array( $k, self::secret_keys(), true ) ) {
				$plain = trim( (string) $values[ $k ] );
				if ( '' !== $plain ) {
					$clean[ $k ] = Secrets::is_encrypted( $plain ) ? $plain : Secrets::encrypt( $plain, wp_salt( 'auth' ) );
				}
				continue;
			}
			$clean[ $k ] = $values[ $k ];
		}
		$clean['social_year_start_month'] = max( 1, min( 12, (int) $clean['social_year_start_month'] ) );
		$prev_month                       = max( 1, min( 12, (int) ( $before['social_year_start_month'] ?? 1 ) ) );
		if ( 1 === $clean['social_year_start_month'] && $prev_month > 1 ) { // passando a gennaio si ricorda il mese di prima: le attività già create restano nel loro anno («2025/2026»)
			$clean['social_year_legacy_month'] = $prev_month;
		}
		$old_fiscal                       = max( 1, min( 12, (int) ( $before['fiscal_start_month'] ?? 1 ) ) );
		$clean['fiscal_start_month']      = max( 1, min( 12, (int) $clean['fiscal_start_month'] ) );
		if ( $clean['fiscal_start_month'] !== $old_fiscal && FiscalYears::start_month_locked() ) { // dalla prima chiusura (anche se poi riaperta) il mese non si cambia più
			throw new \InvalidArgumentException( FiscalYears::start_month_locked_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$clean['membership_fee_cents']    = max( 0, (int) $clean['membership_fee_cents'] );
		$clean['athlete_fee_cents']       = max( 0, (int) $clean['athlete_fee_cents'] );
		$clean['athlete_season_month']    = max( 1, min( 12, (int) $clean['athlete_season_month'] ) );
		$clean['founder_years']           = max( 1, (int) $clean['founder_years'] );
		$clean['guest_max_events']         = max( 0, min( 20, (int) $clean['guest_max_events'] ) );
		$clean['board_councillors']       = max( 0, min( 30, (int) $clean['board_councillors'] ) );
		$clean['card_enabled']            = empty( $clean['card_enabled'] ) ? 0 : 1;
		$clean['reports_enabled']         = empty( $clean['reports_enabled'] ) ? 0 : 1;
		$clean['cash_basis']              = empty( $clean['cash_basis'] ) ? 0 : 1;
		$clean['language']                = preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/', (string) $clean['language'] ) ? (string) $clean['language'] : 'it';
		$clean['patron_day']              = RedDays::clean_patron( (string) $clean['patron_day'] );
		$clean['closures']                = RedDays::closures_text( RedDays::parse_closures( (string) $clean['closures'] ) );
		$red_hist                         = RedDays::history_after( RedDays::decode_history( (string) $before['red_history'] ), $clean['patron_day'], $clean['closures'], Db::today() );
		$clean['red_history']             = $red_hist ? (string) wp_json_encode( $red_hist ) : '';
		$clean['coin_singular']           = CoinName::clean( (string) $clean['coin_singular'] );
		$clean['coin_plural']             = CoinName::clean( (string) $clean['coin_plural'] );
		$clean['family_discount_pct']      = max( 0, min( 100, (int) $clean['family_discount_pct'] ) );
		$clean['member_area_page_id']     = max( 0, (int) $clean['member_area_page_id'] );
		$clean['entity_type']         = mb_substr( trim( (string) $clean['entity_type'] ), 0, 60 );
		$clean['member_term']         = mb_substr( trim( (string) $clean['member_term'] ), 0, 60 );
		$clean['entity_types_custom'] = mb_substr( trim( str_replace( array( '<', '>', '"' ), '', wp_strip_all_tags( (string) $clean['entity_types_custom'], false ) ) ), 0, 1000 );
		$clean['member_terms_custom'] = mb_substr( trim( str_replace( array( '<', '>', '"' ), '', wp_strip_all_tags( (string) $clean['member_terms_custom'], false ) ) ), 0, 1000 );
		Texts::flush(); // tipo di ente e termini (funzione di Associazione Semplice Pro): le sostituzioni si ricalcolano
		foreach ( array( 'reminders_enabled', 'reminders_membership', 'reminders_dues', 'reminders_events', 'reminders_polls', 'reminders_loans' ) as $k ) {
			$clean[ $k ] = empty( $clean[ $k ] ) ? 0 : 1;
		}
		$clean['reminders_membership_days'] = max( 1, min( 120, (int) $clean['reminders_membership_days'] ) );
		$clean['privacy_url']             = esc_url_raw( trim( (string) $clean['privacy_url'] ) );
		$clean['privacy_email']           = is_email( trim( (string) $clean['privacy_email'] ) ) ? strtolower( trim( (string) $clean['privacy_email'] ) ) : '';
		$clean['rules_enabled']           = empty( $clean['rules_enabled'] ) ? 0 : 1;
		$clean['rules_block_booking']     = empty( $clean['rules_block_booking'] ) ? 0 : 1;
		$clean['rules_title']             = mb_substr( trim( (string) $clean['rules_title'] ), 0, 80 );
		$clean['rules_text']              = mb_substr( trim( str_replace( "\r\n", "\n", (string) $clean['rules_text'] ) ), 0, 30000 );
		$clean['rules_url']               = esc_url_raw( trim( (string) $clean['rules_url'] ) );
		$clean['rules_version']           = mb_substr( trim( (string) $clean['rules_version'] ), 0, 20 );
		$clean['privacy_retention_years'] = max( 1, min( 30, (int) $clean['privacy_retention_years'] ) );
		$clean['privacy_extra_cookies']   = implode( "\n", self::cookie_lines( (string) $clean['privacy_extra_cookies'] ) );
		$clean['cancel_policy_default']   = CancelPolicy::is_valid( (string) $clean['cancel_policy_default'] ) ? (string) $clean['cancel_policy_default'] : CancelPolicy::H48;
		$clean['accent_color']            = Color::normalize( (string) $clean['accent_color'] );
		$clean['secondary_color']         = Color::normalize( (string) $clean['secondary_color'] );
		$clean['logo_id']                 = max( 0, (int) $clean['logo_id'] );
		$clean['card_mode']               = CardLayout::MODE_IMAGE === (string) $clean['card_mode'] ? CardLayout::MODE_IMAGE : CardLayout::MODE_STANDARD;
		$clean['card_bg_id']              = max( 0, (int) $clean['card_bg_id'] );
		$clean['card_layout']             = CardLayout::clean( $clean['card_layout'] );
		$clean['card_w_cm']               = CardLayout::clean_cm( $clean['card_w_cm'], 8.56 );
		$clean['card_h_cm']               = CardLayout::clean_cm( $clean['card_h_cm'], 5.4 );
		$clean['card_text']               = mb_substr( trim( (string) $clean['card_text'] ), 0, 160 );
		$clean['payment_hint']            = '' === trim( (string) $clean['payment_hint'] ) ? self::DEFAULT_PAYMENT_HINT : mb_substr( trim( (string) $clean['payment_hint'] ), 0, 300 );
		$clean['gate_message']            = mb_substr( trim( (string) $clean['gate_message'] ), 0, 200 );
		$clean['wpai_default_type']       = MemberType::has_card( (string) $clean['wpai_default_type'] ) ? (string) $clean['wpai_default_type'] : MemberType::ORDINARY;
		$clean['wpai_default_account_id'] = max( 0, (int) $clean['wpai_default_account_id'] );
		$clean['wpai_keep_balances']      = empty( $clean['wpai_keep_balances'] ) ? 0 : 1;
		$clean['card_qr_enabled']         = empty( $clean['card_qr_enabled'] ) ? 0 : 1;
		$clean['ticket_qr_enabled']       = empty( $clean['ticket_qr_enabled'] ) ? 0 : 1;
		$clean['ical_enabled']            = empty( $clean['ical_enabled'] ) ? 0 : 1;
		$clean['wpai_mark_members']       = empty( $clean['wpai_mark_members'] ) ? 0 : 1;
		$clean['fiscal_regime']           = isset( Fiscal::regimes()[ (string) $clean['fiscal_regime'] ] ) ? (string) $clean['fiscal_regime'] : Fiscal::ORDINARY;
		foreach ( array( 'legal_address' => 160, 'legal_zip' => 10, 'legal_city' => 80, 'legal_province' => 40, 'runts_number' => 80, 'pec' => 120 ) as $k => $max ) {
			$clean[ $k ] = mb_substr( trim( (string) $clean[ $k ] ), 0, $max );
		}
		$clean['entity_form']             = in_array( (string) $clean['entity_form'], EntityRules::FORM_KEYS, true ) ? (string) $clean['entity_form'] : '';
		$clean['no_runts']                = empty( $clean['no_runts'] ) ? 0 : 1;
		$clean['no_pec']                  = empty( $clean['no_pec'] ) ? 0 : 1;
		$clean['no_vat']                  = empty( $clean['no_vat'] ) ? 0 : 1;
		$clean['vat_number']              = mb_substr( Fiscal::normalize_vat( (string) $clean['vat_number'] ), 0, 11 );
		$clean['sdi_code']                = strtoupper( substr( preg_replace( '/[^A-Za-z0-9]/', '', (string) $clean['sdi_code'] ), 0, 7 ) );
		$clean['modules']                 = Modules::sanitize( is_array( $clean['modules'] ) ? $clean['modules'] : array() );
		$clean['guests_enabled']          = empty( $clean['guests_enabled'] ) ? 0 : 1;
		$clean['member_wp_users']         = empty( $clean['member_wp_users'] ) ? 0 : 1;
		$clean['delete_on_uninstall']     = empty( $clean['delete_on_uninstall'] ) ? 0 : 1;
		$clean['join_mode']             ='invite' === $clean['join_mode'] ? 'invite' : 'request';
		$clean['apply_enabled']           = empty( $clean['apply_enabled'] ) ? 0 : 1;
		$clean['apply_athlete']           = empty( $clean['apply_athlete'] ) ? 0 : 1;
		$clean['apply_volunteer']         = empty( $clean['apply_volunteer'] ) ? 0 : 1;
		$clean['apply_pay_online']        = empty( $clean['apply_pay_online'] ) ? 0 : 1;
		$clean['apply_email']             = is_email( trim( (string) $clean['apply_email'] ) ) ? strtolower( trim( (string) $clean['apply_email'] ) ) : '';
		$clean['whatsapp_button']         = empty( $clean['whatsapp_button'] ) ? 0 : 1;
		$clean['secretary_email']        = is_email( trim( (string) $clean['secretary_email'] ) ) ? strtolower( trim( (string) $clean['secretary_email'] ) ) : '';
		$clean['secretary_phone']         = Contacts::phone_valid( (string) $clean['secretary_phone'] ) ? trim( (string) $clean['secretary_phone'] ) : '';
		$clean['limits']                  = Limits::sanitize( is_array( $clean['limits'] ) ? $clean['limits'] : array() );
		$clean['bank_enabled']            = empty( $clean['bank_enabled'] ) ? 0 : 1;
		$clean['donate_enabled']          = empty( $clean['donate_enabled'] ) ? 0 : 1;
		$clean['donate_paypal']           = Donations::clean_account( (string) $clean['donate_paypal'] );
		$clean['donate_amounts']          = Donations::clean_amounts( (string) $clean['donate_amounts'] );
		$clean['donate_purpose']          = mb_substr( trim( (string) $clean['donate_purpose'] ), 0, 120 );
		foreach ( DonationInvite::PLACES as $invite_key ) {
			$clean[ $invite_key ] = empty( $clean[ $invite_key ] ) ? 0 : 1;
		}
		$clean['donate_invite_page']      = esc_url_raw( trim( (string) $clean['donate_invite_page'] ) );
		$clean['places_enabled']          = empty( $clean['places_enabled'] ) ? 0 : 1;
		$clean['places_key']              = Places::clean_key( (string) $clean['places_key'] );
		$clean['bank_in_reminders']       = empty( $clean['bank_in_reminders'] ) ? 0 : 1;
		$clean['bank_title']              = mb_substr( trim( (string) $clean['bank_title'] ), 0, 80 );
		$clean['bank_note']               = mb_substr( trim( (string) $clean['bank_note'] ), 0, 400 );
		$clean['bank_accounts']           = Bank::sanitize_accounts( is_array( $clean['bank_accounts'] ) ? $clean['bank_accounts'] : array() );
		if ( function_exists( 'apply_filters' ) ) {
			$clean = (array) apply_filters( 'asem_settings_clean', $clean, $values ); // un'estensione controlla le sue impostazioni
		}
		Audit::log( 'settings.updated', 'settings', null, array( 'keys' => array_slice( Audit::changed_keys( $before, $clean ), 0, 60 ) ) ); // solo i nomi delle voci cambiate, mai i valori: nel registro non finiscono chiavi
		update_option( self::OPTION, $clean, true ); // caricata con le altre opzioni (si legge a quasi ogni richiesta); chi l'aveva senza caricamento automatico la riallinea al primo salvataggio che cambia qualcosa
		self::forget();
		// Chi riceve i soldi non cambia in silenzio, da qualunque strada arrivi la modifica (pannello, ripristino di una copia): registro e email agli amministratori.
		Bank::notify_change( is_array( $before['bank_accounts'] ?? null ) ? $before['bank_accounts'] : array(), is_array( $clean['bank_accounts'] ?? null ) ? $clean['bank_accounts'] : array() );
		Donations::notify_change( (string) ( $before['donate_paypal'] ?? '' ), (string) ( $clean['donate_paypal'] ?? '' ) );
		if ( $clean['fiscal_start_month'] !== $old_fiscal ) { // gli anni si ridisegnano: devono esistere quelli che contengono i movimenti
			FiscalYears::seed();
		}
	}

	// ---------- QR della tessera ----------

	const CARD_SALT_OPTION = 'asem_card_salt';

	/** Segreto che firma i QR delle tessere: legato al sito e a un "sale" che l'amministratore può rigenerare (invalida tutti i QR in circolazione). */
	public static function card_secret(): string {
		$salt = (string) get_option( self::CARD_SALT_OPTION, '' );
		if ( '' === $salt ) {
			$salt = bin2hex( random_bytes( 16 ) );
			update_option( self::CARD_SALT_OPTION, $salt, false );
		}
		return wp_salt( 'auth' ) . '|' . $salt;
	}

	/**
	 * Segreto dei QR di un socio: quello del sito più la versione del suo codice. Con la versione 0 è identico a card_secret(), così i QR già
	 * stampati valgono finché il socio non rigenera il codice.
	 */
	public static function card_secret_for( int $person_id ): string {
		$v = QrVersion::of( $person_id );
		return self::card_secret() . ( $v > 0 ? '|qr' . $v : '' );
	}

	public static function regenerate_card_salt(): void {
		update_option( self::CARD_SALT_OPTION, bin2hex( random_bytes( 16 ) ), false );
		Audit::log( 'card.qr_regenerated', 'settings' );
	}

	public static function tickets_enabled(): bool {
		return ! empty( self::get( 'ticket_qr_enabled' ) );
	}

	public static function card_qr_enabled(): bool {
		return ! empty( self::get( 'card_qr_enabled' ) );
	}

	/** Indirizzo di verifica del biglietto di una prenotazione (quello che c'è scritto nel QR dell'evento). */
	public static function ticket_url( int $session_id, int $person_id ): string {
		return add_query_arg( 'asem_ticket', CardToken::ticket_param( $session_id, $person_id, self::card_secret_for( $person_id ) ), home_url( '/' ) );
	}

	/** Indirizzo di verifica della tessera di una persona (quello che c'è scritto nel QR). */
	public static function card_url( int $person_id ): string {
		return add_query_arg( 'asem_card', CardToken::param( $person_id, self::card_secret_for( $person_id ) ), home_url( '/' ) );
	}

	public static function clear_secret( string $key ): void {
		if ( ! in_array( $key, self::secret_keys(), true ) ) {
			return;
		}
		$all         = self::all();
		$all[ $key ] = '';
		update_option( self::OPTION, $all, true );
		self::forget();
		Audit::log( 'settings.secret_cleared', 'settings', null, array( 'key' => $key ) );
	}

	/**
	 * Chiave segreta in chiaro, decifrata dal database. Stringa vuota se manca o se non è leggibile su questo sito.
	 *
	 * La cifratura dipende dai "salt" di questo sito: copiando il database su un altro sito (ad esempio da produzione a staging)
	 * le chiavi NON sono leggibili lì. È voluto: lo staging non può usare per sbaglio le chiavi reali dei pagamenti.
	 */
	public static function secret( string $key ): string {
		$plain = Secrets::decrypt( (string) self::get( $key ), wp_salt( 'auth' ) );
		return null === $plain ? '' : $plain;
	}

	/** True se c'è una chiave salvata (anche se non leggibile su questo sito). */
	public static function has_secret( string $key ): bool {
		return '' !== (string) self::get( $key );
	}

	/** True se la chiave è salvata ma non si riesce a leggerla (database copiato da un altro sito, salt cambiati). */
	public static function secret_unreadable( string $key ): bool {
		return self::has_secret( $key ) && '' === self::secret( $key );
	}

	public static function payment_hint(): string {
		return (string) self::get( 'payment_hint' );
	}

	public static function start_month(): int {
		SocialYear::$legacy_month = max( 2, min( 12, (int) self::get( 'social_year_legacy_month' ) ) );
		return (int) self::get( 'social_year_start_month' );
	}

	public static function social_year( ?string $date = null ): SocialYear {
		return SocialYear::for_date( $date ?? Db::today(), self::start_month() );
	}

	public static function family_discount(): int {
		return max( 0, min( 100, (int) self::get( 'family_discount_pct' ) ) );
	}

	public static function councillors(): int {
		return max( 0, (int) self::get( 'board_councillors' ) );
	}

	/** Il mese da cui parte la tessera: quello dell'anno fiscale (quote, iscrizioni e incassi seguono i conti, non il calendario delle attività). */
	public static function membership_start_month(): int {
		return max( 1, min( 12, FiscalYears::start_month() ) );
	}

	/** Anno della tessera associativa: segue l'anno fiscale (con gennaio è l'anno solare); non dipende dall'anno delle attività (corsi ed eventi). I soci fondatori sono a parte. */
	public static function membership_year( ?string $date = null ): SocialYear {
		self::start_month(); // allinea anche il mese delle vecchie etichette con la barra
		return SocialYear::for_date( $date ?? Db::today(), self::membership_start_month() );
	}

	/** Giorni prima della fine della tessera in cui si apre il rinnovo per l'anno dopo (gli stessi dell'avviso di scadenza). */
	public static function renewal_days(): int {
		return max( 1, min( 120, (int) self::get( 'reminders_membership_days' ) ) );
	}
}
