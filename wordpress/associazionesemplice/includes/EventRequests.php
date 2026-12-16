<?php
namespace AssociazioneSemplice;

use AssociazioneSemplice\Frontend\Application;
use AssociazioneSemplice\Frontend\Assets;
use AssociazioneSemplice\Frontend\CardVerify;
use AssociazioneSemplice\Frontend\Restrict;

defined( 'ABSPATH' ) || exit;

/**
 * Prenotazione dalla pagina pubblica dell'evento per chi non è socio («ospiti»).
 *
 * Percorso: modulo con tutti i dati → email con un collegamento da aprire entro 24 ore (conferma dell'indirizzo) → se l'evento lo prevede la
 * segreteria approva, altrimenti la prenotazione è automatica → l'email dice come pagare: bonifico istantaneo e ricevuta alla segreteria entro
 * il termine (ore impostabili nei Limiti), altrimenti il posto si libera. Chi non è socio non ha un pannello: le disdette le gestisce la segreteria.
 *
 * Minori: prenota sempre un adulto (il tutore), che dichiara di rispondere dei minori indicati come accompagnati; un minorenne da solo non prenota.
 * Gli ospiti che hanno già raggiunto il limite di partecipazioni devono iscriversi, salvo che l'evento costi di più agli ospiti che ai soci.
 * La risposta del modulo è sempre la stessa: non si scopre chi è già socio. Le richieste mai confermate si cancellano quando il link scade (24 ore); quelle non approvate dopo 30 giorni.
 * Tetti: la coda ha un limite proprio (separato dalle domande di adesione) e i posti chiesti da una stessa email o connessione in 24 ore sono limitati; la segreteria non è mai limitata.
 * I posti di un evento gratuito prenotato dal sito non scadono da soli (non c'è nulla da pagare): li protegge il tetto dei posti.
 */
final class EventRequests {

	const HOOK      = 'asem_event_requests';
	const PARAM     = 'asem_evreq';
	const KEEP_DAYS = 30;
	const CONFIRM_H = 24;
	const MAX_SEATS = 10;
	const MESSAGE   = 'Richiesta ricevuta. Ti abbiamo scritto un\'email: apri il link che contiene entro 24 ore per confermare l\'indirizzo (controlla anche la posta indesiderata).';
	const ALREADY   = 'Hai già confermato questa richiesta: ti abbiamo scritto un\'email con le informazioni.';
	/** Esito di una richiesta che la segreteria deve esaminare: lo stesso per qualunque motivo (approvazione prevista, dati da verificare, codice fiscale già in anagrafica). */
	const REVIEW    = 'Email confermata. La segreteria esamina la richiesta e ti scrive appena è approvata.';
	/** Stato transitorio: la richiesta è in lavorazione (presa atomica); chi non la ottiene non fa nulla. */
	const WORKING   = 'processing';
	/** Dopo quanto una richiesta rimasta «in lavorazione» (lavoro interrotto) torna alla segreteria. */
	const STUCK_H   = 1;

	/** Esito dell'invio già elaborato nella richiesta in corso (il testo della pagina può passare più volte dal filtro). */
	private static $handled = null;

	private static function db(): \wpdb {
		return Db::db();
	}

	// ---------- Regole ----------

	/** Dalla pagina di questo evento i non soci possono chiedere un posto? */
	public static function available( array $activity ): bool {
		if ( ! ActivityKind::uses_sessions( (string) $activity['kind'] ) || ! Settings::guests_enabled() || ! Edition::allows( 'member_area' ) ) {
			return false;
		}
		return PublicEvents::options( (int) $activity['id'] )['guests'];
	}

	private static function pay_hours(): int {
		return max( 1, Limits::get( 'event_pay_hours' ) );
	}

	/** «1 ora» o «N ore»: il termine per mandare la ricevuta del bonifico. */
	private static function pay_hours_text(): string {
		return Texts::n( self::pay_hours(), '{n} ora', '{n} ore' );
	}

	/** Contributo di un ospite (centesimi). */
	private static function guest_fee( array $a ): int {
		return Plugin::activities()->fee_for( $a, MemberType::GUEST );
	}

	/** Dopo il limite di partecipazioni, un ospite deve iscriversi se per lui il contributo è uguale a quello dei soci. */
	private static function must_join( array $a ): bool {
		return self::guest_fee( $a ) <= Plugin::activities()->fee_for( $a, MemberType::ORDINARY );
	}

	private static function free_seats( array $s ): ?int {
		if ( null === $s['capacity'] ) {
			return null;
		}
		$taken = (int) self::db()->get_var( self::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'bookings' ) . " WHERE session_id = %d AND status = 'booked'", (int) $s['id'] ) );
		return max( 0, (int) $s['capacity'] - $taken );
	}

	// ---------- Tetti ----------

	/** La segreteria (chi ha poteri oltre a quelli di un socio) non è mai limitata dai tetti delle richieste pubbliche. */
	private static function exempt(): bool {
		return is_user_logged_in() && Access::has_powers( get_current_user_id() );
	}

	/**
	 * Richieste che contano contro il tetto: quelle in attesa della segreteria e quelle da confermare per email, queste solo finché il link vale
	 * (poi si cancellano). Il tetto è proprio delle richieste di evento e corso, separato da quello delle domande di adesione.
	 */
	public static function open_count(): int {
		return (int) self::db()->get_var(
			self::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'event_requests' ) . " WHERE status = 'approval' OR ( status = 'new' AND created_at > %s )", wp_date( 'Y-m-d H:i:s', time() - self::CONFIRM_H * HOUR_IN_SECONDS ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tabella interna, valori preparati
		);
	}

	/** La coda ha raggiunto il tetto? */
	public static function queue_full(): bool {
		return self::open_count() >= Limits::get( 'event_requests_max' );
	}

	/** @return string[] chiavi del conteggio dei posti chiesti: indirizzo email e connessione */
	private static function seat_keys( string $email ): array {
		$keys = array( 'asem_evq_se_' . md5( strtolower( $email ) ) );
		$ip   = ClientIp::get();
		if ( '' !== $ip ) {
			$keys[] = 'asem_evq_si_' . md5( $ip );
		}
		return $keys;
	}

	/**
	 * Una nuova richiesta può essere registrata? No se lo stesso indirizzo email o la stessa connessione ha già chiesto troppi posti nelle ultime
	 * 24 ore (posti tenuti senza pagare), o se una verifica aggiuntiva la ferma. In questi casi chi scrive legge comunque lo stesso esito di sempre
	 * (la coda piena invece si dice apertamente: vedi queue_refusal). Se sì, i posti si aggiungono al conteggio.
	 *
	 * @return true|false|string[] vero se può proseguire; falso se la verifica aggiuntiva la ferma (esito di sempre); altrimenti il messaggio per chi scrive (troppi posti)
	 */
	private static function admit( string $email, int $seats ) {
		if ( self::exempt() ) {
			return true;
		}
		$caps = array( Limits::get( 'event_seats_per_email' ), Limits::get( 'event_seats_per_ip' ) );
		$keys = self::seat_keys( $email );
		foreach ( $keys as $i => $key ) {
			if ( (int) get_transient( $key ) + $seats > $caps[ $i ] ) {
				set_transient( 'asem_evq_dropped_seats', (int) get_transient( 'asem_evq_dropped_seats' ) + 1, 7 * DAY_IN_SECONDS ); // solo un contatore: nessuna riga nel registro, un invio ripetuto lo riempirebbe
				$mail  = trim( (string) Applications::notify_email() );
				$where = '' !== $mail ? ' (' . $mail . ')' : '';
				return array(
					0 === $i
						? 'Con questo indirizzo email sono già stati chiesti molti posti nelle ultime 24 ore: per altri posti scrivi alla segreteria' . $where . '.'
						: 'Da questa connessione sono già stati chiesti molti posti nelle ultime 24 ore: riprova più tardi o scrivi alla segreteria' . $where . '.',
				);
			}
		}
		/**
		 * Verifica aggiuntiva (ad esempio un CAPTCHA) prima di registrare una richiesta: oggi non ne esiste nessuna. Restituire false scarta la richiesta.
		 *
		 * @param bool   $pass  vero se la richiesta può proseguire
		 * @param string $email indirizzo email di chi chiede
		 * @param int    $seats posti chiesti
		 */
		if ( ! apply_filters( 'asem_event_request_challenge', true, $email, $seats ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			set_transient( $key, (int) get_transient( $key ) + $seats, DAY_IN_SECONDS );
		}
		return true;
	}

	/**
	 * Coda al tetto: la richiesta non viene registrata e chi scrive lo legge subito (nessuna email). La segreteria non è mai limitata.
	 *
	 * @return string[] messaggio da mostrare, oppure vuoto se la richiesta può proseguire
	 */
	private static function queue_refusal(): array {
		if ( self::exempt() || ! self::queue_full() ) {
			return array();
		}
		set_transient( 'asem_evq_dropped', (int) get_transient( 'asem_evq_dropped' ) + 1, 7 * DAY_IN_SECONDS );
		$mail = trim( (string) Applications::notify_email() );
		return array( 'In questo momento non possiamo ricevere altre richieste per questa attività: riprova più tardi o scrivi alla segreteria' . ( '' !== $mail ? ' (' . $mail . ')' : '' ) . '.' );
	}

	/** Avviso per la Bacheca quando la coda ha raggiunto il tetto (già escapato); vuoto se non serve. */
	public static function queue_alert(): string {
		$out = '';
		if ( self::queue_full() ) {
			$dropped = (int) get_transient( 'asem_evq_dropped' );
			$out    .= '<strong>Le richieste di evento e di corso sono al limite.</strong> Ce ne sono ' . (int) self::open_count() . ' in attesa (il limite è ' . (int) Limits::get( 'event_requests_max' ) . ')'
				. ( $dropped > 0 ? ' e ' . $dropped . ( 1 === $dropped ? ' nuova richiesta è stata scartata' : ' nuove richieste sono state scartate' ) . ' negli ultimi giorni' : '' )
				. ': chi scrive vede un messaggio che gli chiede di riprovare più tardi o di scrivere alla segreteria. Approva o rifiuta quelle in attesa dalla scheda delle attività, oppure alza il limite da <a href="' . esc_url( admin_url( 'admin.php?page=asem-limits' ) ) . '">Limiti e soglie</a>.';
		}
		$seats = (int) get_transient( 'asem_evq_dropped_seats' );
		if ( $seats > 0 ) {
			$out .= ( '' !== $out ? '<br>' : '' ) . ( 1 === $seats ? '1 richiesta è stata respinta' : $seats . ' richieste sono state respinte' ) . ' perché una email o una connessione aveva già chiesto molti posti (il limite si cambia da <a href="' . esc_url( admin_url( 'admin.php?page=asem-limits' ) ) . '">Limiti e soglie</a>).';
		}
		return $out;
	}

	// ---------- Modulo ----------

	private static function field( string $label, string $name, string $type, array $post, string $auto = '', bool $required = false, string $extra = '' ): string {
		return '<label>' . esc_html( $label ) . ( $required ? ' *' : '' ) . ' <input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) ( $post[ $name ] ?? '' ) ) . '"'
			. ( $required ? ' required' : '' ) . ( '' !== $auto ? ' autocomplete="' . esc_attr( $auto ) . '"' : '' ) . $extra . '></label>';
	}

	/** Riquadro «Non sei socio?» con il modulo (o l'esito, dopo l'invio). @param array[] $sessions date prenotabili */
	public static function form_html( array $activity, array $sessions ): string {
		Assets::enqueue();
		$opt  = PublicEvents::options( (int) $activity['id'] );
		$post = array();
		$errors = array();
		$sent   = false;
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) && isset( $_POST['asem_evreq_go'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- gettone firmato verificato in handle_submit (la pagina può essere in cache)
			$post = Plugin::post_data(); // phpcs:ignore WordPress.Security.NonceVerification
			if ( null === self::$handled ) {
				self::$handled = self::handle_submit( $post, $activity, $opt );
			}
			$errors = self::$handled['errors'];
			$sent   = self::$handled['sent'];
		}
		if ( $sent ) {
			return '<div class="asemf-notice asemf-ok" role="status">' . esc_html( self::MESSAGE ) . DonationInvite::html( 'confirm' ) . '</div>';
		}
		$html = '';
		if ( $errors ) {
			$html .= '<div class="asemf-notice asemf-err" role="alert"><ul style="margin:0;padding-left:1.2em">';
			foreach ( $errors as $e ) {
				$html .= '<li>' . esc_html( $e ) . '</li>';
			}
			$html .= '</ul></div>';
		}
		$fee  = self::guest_fee( $activity );
		$cap  = 0 === $opt['max_seats'] ? self::MAX_SEATS : min( self::MAX_SEATS, $opt['max_seats'] );
		$rows = '';
		$sel  = (int) ( $post['session_id'] ?? 0 );
		foreach ( $sessions as $s ) {
			if ( ! ActivityService::online_bookable( $s ) ) {
				continue; // il giorno stesso, o a evento iniziato, si chiede alla segreteria
			}
			$free = self::free_seats( $s );
			if ( null !== $free && $free < 1 ) {
				continue;
			}
			$id    = (int) $s['id'];
			$rows .= '<label class="asemf-check"><input type="radio" name="session_id" value="' . $id . '"' . checked( $sel === $id || ( 0 === $sel && '' === $rows ), true, false ) . '> '
				. esc_html( Frontend\Views::date_long( (string) $s['session_date'] ) . ( $s['start_time'] ? ' · ore ' . $s['start_time'] : '' ) . ( null !== $free ? ' · ' . $free . ( 1 === (int) $free ? ' posto libero' : ' posti liberi' ) : '' ) ) . '</label>';
		}
		if ( '' === $rows ) {
			return $html . '<p class="asemf-small asemf-muted">I posti per le date in programma sono esauriti.</p>';
		}
		$form = '<form class="asemf-form" method="post" action="' . esc_url( Restrict::current_url() ) . '">'
			. '<input type="hidden" name="asem_evreq_go" value="1"><input type="hidden" name="t" value="' . esc_attr( Application::make_token( time() ) ) . '">'
			. '<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true"><label>Non compilare questo campo <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>'
			. '<fieldset><legend>Scegli la data</legend>' . $rows . '</fieldset>'
			. '<p class="asemf-small">I tuoi dati (per prenotare devi essere maggiorenne):</p><div class="asemf-fields">'
			. self::field( 'Nome', 'first_name', 'text', $post, 'given-name', true ) . self::field( 'Cognome', 'last_name', 'text', $post, 'family-name', true )
			. self::field( 'Data di nascita', 'birth_date', 'date', $post, 'bday', true, ' max="' . esc_attr( gmdate( 'Y-m-d' ) ) . '"' ) . self::field( 'Luogo di nascita', 'birth_place', 'text', $post, 'off', false, ' maxlength="120"' )
			. self::field( 'Codice fiscale', 'tax_code', 'text', $post, 'off', true, ' maxlength="16"' ) . self::field( 'Indirizzo di residenza', 'address', 'text', $post, 'street-address', false, ' maxlength="190"' )
			. self::field( 'CAP', 'zip', 'text', $post, 'postal-code', false, ' maxlength="12"' ) . self::field( 'Comune', 'city', 'text', $post, 'address-level2', false, ' maxlength="100"' ) . self::field( 'Provincia', 'province', 'text', $post, 'address-level1', false, ' maxlength="5"' )
			. self::field( 'Email', 'email', 'email', $post, 'email', true ) . self::field( 'Cellulare', 'phone', 'tel', $post, 'tel', true, ' inputmode="tel"' )
			. '</div>';
		$ui = min( $cap, 6 ); // nel modulo al massimo 5 accompagnatori: oltre si passa dalla segreteria
		if ( $ui > 1 ) {
			$form .= '<details class="asemf-more"><summary>Prenoti anche per altre persone?</summary>';
			$form .= '<p class="asemf-small">Scrivi i dati di ogni persona (al massimo ' . (int) ( $ui - 1 ) . '): ognuna occupa un posto. Dei minorenni rispondi tu, come genitore o tutore.</p>';
			for ( $i = 1; $i < $ui; $i++ ) {
				$c      = isset( $post['c'][ $i ] ) && is_array( $post['c'][ $i ] ) ? $post['c'][ $i ] : array();
				$form  .= '<details' . ( ! empty( $c['first_name'] ) ? ' open' : '' ) . '><summary>Altra persona ' . (int) $i . '</summary><div class="asemf-fields">';
				foreach ( array( 'first_name' => array( 'Nome', 'text' ), 'last_name' => array( 'Cognome', 'text' ), 'birth_date' => array( 'Data di nascita', 'date' ), 'tax_code' => array( 'Codice fiscale', 'text' ) ) as $k => $def ) {
					$form .= '<label>' . esc_html( $def[0] ) . ' <input type="' . esc_attr( $def[1] ) . '" name="c[' . (int) $i . '][' . esc_attr( $k ) . ']" value="' . esc_attr( (string) ( $c[ $k ] ?? '' ) ) . '"' . ( 'tax_code' === $k ? ' maxlength="16"' : '' ) . ' autocomplete="off"></label>';
				}
				$form .= '</div></details>';
			}
			$form .= '<label class="asemf-check"><input type="checkbox" name="guardian_ok" value="1"' . checked( ! empty( $post['guardian_ok'] ), true, false ) . '> Se tra le persone indicate ci sono minorenni, dichiaro di essere genitore o tutore e di rispondere di loro.</label>'; $form .= '</details>';
		}
		$url   = (string) Settings::get( 'privacy_url' );
		$form .= '<div class="asemf-rules-box">' . ( '' === $url ? '<div style="max-height:200px;overflow:auto;border:1px solid #c3c4c7;border-radius:8px;padding:10px 12px;margin:8px 0;background:#fff">' . PrivacyNotice::html() . '</div>' : '' )
			. '<label class="asemf-check"><input type="checkbox" name="privacy_ok" value="1"' . checked( ! empty( $post['privacy_ok'] ), true, false ) . '> Ho letto ' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">l\'informativa sulla privacy</a>' : 'l\'informativa sulla privacy' ) . ' e acconsento al trattamento dei dati.</label></div>';
		$form .= '<p class="asemf-small asemf-muted">' . ( $fee > 0 ? 'Contributo: ' . esc_html( Money::format( $fee ) ) . ' a persona. Come funziona: 1) invii la richiesta; 2) ricevi un\'email con i dati per il bonifico istantaneo; 3) entro ' . self::pay_hours_text() . ' dalla conferma mandi alla segreteria la ricevuta del bonifico. Se la ricevuta non arriva in tempo, il posto torna libero. ' : 'Partecipazione gratuita. ' )
			. ( $opt['approval'] ? 'La segreteria conferma la partecipazione dopo la tua richiesta.' : 'La prenotazione è automatica dopo la conferma dell\'email.' ) . ' Per disdire scrivi alla segreteria.</p>'
			. '<button type="submit" class="asemf-btn wp-element-button">' . ( $opt['approval'] ? 'Invia la richiesta di partecipazione' : 'Prenota' ) . '</button></form>';
		return $html . '<section class="asemf-guest-request"><h3 class="asemf-event-h">Non sei socio?</h3><details class="asemf-guest-details"' . ( $errors || $post ? ' open' : '' ) . '><summary class="asemf-btn wp-element-button">Prenota senza diventare socio</summary><p class="asemf-small">Puoi partecipare anche senza essere socio: compila i dati qui sotto.</p>' . $form . '</details></section>';
	}

	// ---------- Invio ----------

	/** @return array{errors:string[],sent:bool} */
	private static function handle_submit( array $post, array $activity, array $opt, bool $course = false ): array {
		$out = array( 'errors' => array(), 'sent' => false );
		if ( ! empty( $post['website'] ) ) {
			$out['sent'] = true; // campo esca compilato: stessa risposta, nessuna richiesta
			return $out;
		}
		$key = 'asem_evq_ip_' . md5( ClientIp::get() );
		$n   = (int) get_transient( $key );
		if ( $n >= Limits::get( 'apply_per_ip' ) ) {
			$out['errors'][] = 'Troppi tentativi: riprova tra un\'ora.';
			return $out;
		}
		$token = Application::check_token( (string) ( $post['t'] ?? '' ), time() );
		if ( 'invalid' === $token ) {
			$out['errors'][] = 'La pagina è rimasta aperta troppo a lungo: ricaricala e riprova.';
			return $out;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		if ( 'early' === $token ) {
			$out['sent'] = true;
			return $out;
		}
		$res = $course ? self::course_create( $post, $activity ) : self::create( $post, $activity, $opt );
		if ( 'invalid' === $res['status'] ) {
			$out['errors'] = $res['errors'];
			set_transient( $key, $n, HOUR_IN_SECONDS ); // un dato scritto male non consuma i tentativi: il limite conta gli invii validi
			return $out;
		}
		$out['sent'] = true;
		return $out;
	}

	/**
	 * Controlla i dati e registra la richiesta (in attesa della conferma dell'email).
	 *
	 * @return array{status:string,errors:string[]} status: invalid | ok (anche quando la richiesta non viene registrata: stessa risposta per tutti)
	 */
	public static function create( array $in, array $activity, array $opt ): array {
		$ok  = array( 'status' => 'ok', 'errors' => array() );
		$sid = (int) ( $in['session_id'] ?? 0 );
		$s   = $sid ? Plugin::activities()->session( $sid ) : null;
		if ( ! $s || (int) $s['activity_id'] !== (int) $activity['id'] || $s['cancelled_at'] || ! ActivityService::online_bookable( $s ) ) {
			return array( 'status' => 'invalid', 'errors' => array( 'Scegli una delle date indicate.' ) );
		}
		$today = Db::today();
		$chk   = ApplicationRules::check( array_merge( $in, array( 'type' => MemberType::ORDINARY ) ), $today, false, array( MemberType::ORDINARY ) );
		if ( $chk['minor'] ) {
			return array( 'status' => 'invalid', 'errors' => array( 'Chi prenota deve essere maggiorenne: per un minorenne prenota un genitore o tutore, oppure rivolgiti alla segreteria.' ) );
		}
		$errors = $chk['errors'];
		$people = array( $chk['data'] );
		$cap    = 0 === $opt['max_seats'] ? self::MAX_SEATS : min( self::MAX_SEATS, $opt['max_seats'] );
		$minor  = false;
		$comp   = isset( $in['c'] ) && is_array( $in['c'] ) ? $in['c'] : array();
		for ( $i = 1; $i < $cap; $i++ ) {
			$c = isset( $comp[ $i ] ) && is_array( $comp[ $i ] ) ? $comp[ $i ] : array();
			if ( '' === trim( (string) ( $c['first_name'] ?? '' ) ) && '' === trim( (string) ( $c['last_name'] ?? '' ) ) ) {
				continue;
			}
			$birth = Age::parse( trim( (string) ( $c['birth_date'] ?? '' ) ) );
			$tax   = TaxCode::normalize( trim( (string) ( $c['tax_code'] ?? '' ) ) );
			$fn    = mb_substr( trim( (string) ( $c['first_name'] ?? '' ) ), 0, 120, 'UTF-8' );
			$ln    = mb_substr( trim( (string) ( $c['last_name'] ?? '' ) ), 0, 120, 'UTF-8' );
			if ( '' === $fn || '' === $ln || null === $birth || $birth > $today || ! TaxCode::is_valid( $tax ) ) {
				$errors[] = 'Altra persona ' . $i . ': servono nome, cognome, data di nascita e codice fiscale validi.';
				continue;
			}
			if ( Age::is_minor( $birth, $today ) ) {
				$minor = true;
			}
			$people[] = array( 'first_name' => $fn, 'last_name' => $ln, 'birth_date' => $birth, 'tax_code' => $tax, 'email' => '', 'phone' => '', 'birth_place' => '', 'address' => '', 'zip' => '', 'city' => '', 'province' => '' );
		}
		if ( $minor && empty( $in['guardian_ok'] ) ) {
			$errors[] = 'Spunta la casella con cui dichiari di essere genitore o tutore dei minorenni indicati.';
		}
		$taxes = array();
		foreach ( $people as $p ) {
			$taxes[] = $p['tax_code'];
		}
		if ( count( $taxes ) !== count( array_unique( $taxes ) ) ) {
			$errors[] = 'Lo stesso codice fiscale compare due volte: controlla i dati.';
		}
		if ( $errors ) {
			return array( 'status' => 'invalid', 'errors' => array_values( array_unique( $errors ) ) );
		}
		$full = self::queue_refusal();
		if ( $full ) {
			return array( 'status' => 'invalid', 'errors' => $full );
		}
		// Da qui in poi l'esito per chi scrive è sempre lo stesso.
		$email = $people[0]['email'];
		$ekey  = 'asem_evq_em_' . md5( $email );
		if ( (int) get_transient( $ekey ) >= 3 ) {
			return $ok; // un solo flusso di email per indirizzo (impedisce di riempire una casella o di inviare due volte per un doppio clic)
		}
		set_transient( $ekey, (int) get_transient( $ekey ) + 1, HOUR_IN_SECONDS );
		$adm = self::admit( $email, count( $people ) );
		if ( is_array( $adm ) ) {
			return array( 'status' => 'invalid', 'errors' => $adm ); // troppi posti dallo stesso indirizzo o dalla stessa connessione: si dice apertamente, nessuna richiesta registrata
		}
		if ( ! $adm ) {
			return $ok; // fermata da una verifica aggiuntiva: esito di sempre
		}
		$token = wp_generate_password( 32, false, false );
		$now   = Db::now();
		$done  = self::db()->insert(
			Db::t( 'event_requests' ),
			array(
				'activity_id' => (int) $activity['id'],
				'session_id'  => $sid,
				'seats'       => count( $people ),
				'status'      => 'new',
				'token_hash'  => hash( 'sha256', $token ),
				'email'       => $email,
				'data'        => wp_json_encode( array( 'people' => $people, 'image_ok' => ! empty( $in['image_ok'] ) ) ),
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( ! $done ) {
			return $ok;
		}
		$id = (int) self::db()->insert_id;
		Texts::mail(
			$email,
			\AssociazioneSemplice\Texts::subject( 'Conferma la tua richiesta: ' . $activity['name'] ),
			'Ciao ' . $people[0]['first_name'] . ",\n\nhai chiesto " . count( $people ) . ( 1 === count( $people ) ? ' posto' : ' posti' ) . ' per «' . $activity['name'] . '» di ' . Frontend\Views::date_words( (string) $s['session_date'] ) . ".\n\n"
			. 'Per confermare che l\'indirizzo è tuo apri questo link entro ' . self::CONFIRM_H . " ore:\n" . self::confirm_url( $id, $token ) . "\n\n"
			. 'Se non hai fatto tu la richiesta, ignora questo messaggio: non succederà nulla.'
		);
		Audit::log( 'event_request.received', 'activity', (int) $activity['id'], array( 'seats' => count( $people ) ) ); // niente dati personali nel registro
		return $ok;
	}

	/**
	 * I due passi per pagare con bonifico istantaneo, scritti uno per riga nelle email: bonifico, poi ricevuta alla segreteria entro il termine.
	 *
	 * @param string $what     cosa si conferma: «il posto» o «l'iscrizione»
	 * @param string $deadline termine di pagamento («Y-m-d H:i:s», ora del sito), vuoto se non c'è
	 * @param string $fail     cosa succede se la ricevuta non arriva («il posto torna libero»)
	 */
	private static function pay_steps( string $what, int $fee, string $deadline, string $title, string $surname, string $fail ): string {
		$until = '' !== $deadline ? ' (cioè entro ' . Frontend\Views::date_words( substr( $deadline, 0, 10 ) ) . ' alle ' . substr( $deadline, 11, 5 ) . ')' : '';
		$tag   = trim( $title . ( '' !== $surname ? ' – ' . $surname : '' ) );
		return 'Per confermare ' . $what . ":\n1. fai un bonifico istantaneo di " . Money::format( $fee ) . ( Bank::enabled() ? ' con i dati qui sotto' : '' ) . ";\n"
			. '2. entro ' . self::pay_hours_text() . $until . ' manda la ricevuta del bonifico a ' . Applications::notify_email() . ' scrivendo «' . $tag . "».\n"
			. 'Se la ricevuta non arriva in tempo ' . $fail . ".\n\n";
	}

	private static function assoc_suffix(): string {
		$assoc = (string) Settings::get( 'association_name' );
		return '' !== $assoc ? ' — ' . $assoc : '';
	}

	public static function confirm_url( int $id, string $token ): string {
		return add_query_arg( self::PARAM, $id . '.' . $token, home_url( '/' ) );
	}

	// ---------- Conferma dell'email ----------

	private static function stop( string $title, string $text, string $color = '#2271b1' ): void {
		CardVerify::send_headers();
		CardVerify::output( CardVerify::layout( $title, $color, '<p>' . esc_html( $text ) . '</p><p><a href="' . esc_url( home_url( '/' ) ) . '">← Torna al sito</a></p>' ) );
		exit;
	}

	public static function handle_confirm(): void {
		if ( ! isset( $_GET[ self::PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$param = sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$post  = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) && isset( $_POST['asem_evq_cf_go'] ); // phpcs:ignore WordPress.Security.NonceVerification -- il nonce si controlla in submit_confirm
		if ( ! $post ) {
			// Aprire il link (anche in un'anteprima dell'email) mostra soltanto la richiesta: non conferma nulla.
			CardVerify::send_headers();
			CardVerify::output( self::confirm_page( $param ) );
			exit;
		}
		$key = 'asem_evq_cf_' . md5( ClientIp::get() );
		$n   = (int) get_transient( $key );
		if ( $n >= Limits::get( 'apply_per_ip' ) * 2 ) {
			self::stop( 'Conferma della richiesta', 'Troppi tentativi: riprova tra un\'ora.', '#b32d2e' );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		$r = self::submit_confirm( $param, sanitize_text_field( wp_unslash( $_POST['_asem_nonce'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- verificato in submit_confirm
		self::stop( 'Conferma della richiesta', $r['message'], $r['ok'] ? '#1a7f37' : '#b32d2e' );
	}

	/**
	 * Conferma dal pulsante della pagina: vale solo con il nonce emesso dalla pagina stessa.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function submit_confirm( string $param, string $nonce ): array {
		if ( ! preg_match( '/^(\d{1,12})\.[A-Za-z0-9]{32}$/', $param, $m ) || ! wp_verify_nonce( $nonce, 'asem_evq_confirm_' . (int) $m[1] ) ) {
			return array( 'ok' => false, 'message' => 'La pagina è scaduta: riapri il link che hai ricevuto per email.' );
		}
		return self::confirm( $param );
	}

	/** La pagina del link: i dati essenziali della richiesta e il pulsante «Conferma». Non modifica nulla e non consuma il link. */
	public static function confirm_page( string $param ): string {
		$title = 'Conferma della richiesta';
		$msg   = static function ( string $text, bool $ok ) use ( $title ): string {
			return CardVerify::layout( $title, $ok ? '#1a7f37' : '#b32d2e', '<p>' . esc_html( $text ) . '</p><p><a href="' . esc_url( home_url( '/' ) ) . '">← Torna al sito</a></p>' );
		};
		$row = self::lookup( $param );
		if ( isset( $row['error'] ) ) {
			return $msg( $row['error'], $row['ok'] );
		}
		$a = Plugin::activities()->get( (int) $row['activity_id'] );
		if ( ! $a ) {
			return $msg( 'L\'evento non esiste più.', false );
		}
		$s    = (int) $row['session_id'] > 0 ? Plugin::activities()->session( (int) $row['session_id'] ) : null;
		$info = '<div class="n">' . esc_html( (string) $a['name'] ) . '</div>';
		if ( $s ) {
			$info .= '<p>' . esc_html( Frontend\Views::date_words( (string) $s['session_date'] ) ) . '</p>';
		}
		if ( ActivityKind::COURSE !== $a['kind'] ) {
			$info .= '<p>' . esc_html( 1 === (int) $row['seats'] ? '1 posto' : (int) $row['seats'] . ' posti' ) . '</p>';
		}
		$accent = Assets::accent( '#2271b1' );
		$body   = $info . '<p>Per confermare la richiesta tocca il pulsante.</p>'
			. '<form method="post" action="' . esc_url( self::confirm_url( (int) $row['id'], substr( $param, (int) strpos( $param, '.' ) + 1 ) ) ) . '">'
			. '<input type="hidden" name="asem_evq_cf_go" value="1">' . wp_nonce_field( 'asem_evq_confirm_' . (int) $row['id'], '_asem_nonce', false, false )
			. '<button type="submit" style="width:100%;padding:14px;font-size:18px;border:0;border-radius:10px;cursor:pointer;background:' . esc_attr( $accent ) . ';color:#fff">Conferma</button></form>';
		return CardVerify::layout( $title, $accent, $body );
	}

	/**
	 * Controlli di sola lettura sul link (formato, token, stato, scadenza).
	 *
	 * @return array la riga della richiesta, oppure array{error:string,ok:bool} con il messaggio da mostrare
	 */
	private static function lookup( string $param ): array {
		if ( ! preg_match( '/^(\d{1,12})\.([A-Za-z0-9]{32})$/', $param, $m ) ) {
			return array( 'error' => 'Il link non è valido.', 'ok' => false );
		}
		$row = self::row( (int) $m[1] );
		if ( ! $row || ! hash_equals( (string) $row['token_hash'], hash( 'sha256', $m[2] ) ) ) {
			return array( 'error' => 'Il link non è valido o la richiesta è stata annullata.', 'ok' => false );
		}
		if ( 'new' !== $row['status'] ) {
			return array( 'error' => self::ALREADY, 'ok' => true );
		}
		if ( ( new \DateTimeImmutable( (string) $row['created_at'], wp_timezone() ) )->getTimestamp() < time() - self::CONFIRM_H * HOUR_IN_SECONDS ) {
			return array( 'error' => 'Il link è scaduto: invia di nuovo la richiesta dalla pagina dell\'evento.', 'ok' => false );
		}
		return $row;
	}

	/** @return array{ok:bool,message:string} */
	public static function confirm( string $param ): array {
		$row = self::lookup( $param );
		if ( isset( $row['error'] ) ) {
			return array( 'ok' => $row['ok'], 'message' => $row['error'] );
		}
		$a = Plugin::activities()->get( (int) $row['activity_id'] );
		if ( ! $a ) {
			return array( 'ok' => false, 'message' => 'L\'evento non esiste più.' );
		}
		// Presa atomica: con due conferme insieme (doppio clic, più schede aperte) una sola va avanti, l'altra legge l'esito «già confermata».
		if ( ! self::claim( (int) $row['id'], array( 'new' ) ) ) {
			return array( 'ok' => true, 'message' => self::ALREADY );
		}
		if ( ActivityKind::COURSE === $a['kind'] ) { // l'iscrizione a un corso la approva sempre la segreteria
			self::set( (int) $row['id'], array( 'status' => 'approval' ) );
			Texts::mail(
				self::staff_recipients( (int) $a['id'] ),
				\AssociazioneSemplice\Texts::subject( 'Richiesta di iscrizione da approvare: ' . $a['name'] ),
				'È arrivata una richiesta di iscrizione al corso «' . $a['name'] . "».\n\nApprovala o rifiutala dalla scheda dell'attività: " . admin_url( 'admin.php?page=asem-activity&id=' . (int) $a['id'] )
			);
			return array( 'ok' => true, 'message' => 'Email confermata. La segreteria esamina la richiesta di iscrizione e ti scrive appena è approvata, spiegandoti come pagare.' );
		}
		if ( PublicEvents::options( (int) $a['id'] )['approval'] ) {
			self::set( (int) $row['id'], array( 'status' => 'approval' ) );
			Texts::mail(
				self::staff_recipients( (int) $a['id'] ),
				\AssociazioneSemplice\Texts::subject( 'Richiesta di partecipazione da approvare: ' . $a['name'] ),
				'È arrivata una richiesta di partecipazione a «' . $a['name'] . '» (' . (int) $row['seats'] . ( 1 === (int) $row['seats'] ? ' posto).' : ' posti).' ) . "\n\nApprovala o rifiutala dalla scheda dell'attività: " . admin_url( 'admin.php?page=asem-activity&id=' . (int) $a['id'] )
			);
			return array( 'ok' => true, 'message' => self::REVIEW );
		}
		return self::process( self::row( (int) $row['id'] ) ?: $row, 'new', false );
	}

	// ---------- Prenotazione ----------

	/**
	 * Presa atomica di una richiesta: passa a «in lavorazione» solo se è ancora in uno degli stati indicati.
	 * Vera per una sola chiamata alla volta: chi perde non deve fare nulla (niente ospiti o prenotazioni doppi).
	 *
	 * @param string[] $from stati di partenza ammessi (new, approval)
	 */
	private static function claim( int $id, array $from ): bool {
		$db = self::db();
		$in = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$n  = $db->query( $db->prepare( 'UPDATE ' . Db::t( 'event_requests' ) . " SET status = %s, updated_at = %s WHERE id = %d AND status IN ($in)", array_merge( array( self::WORKING, Db::now(), $id ), $from ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- segnaposto costruiti qui, valori preparati
		return 1 === (int) $n;
	}

	private static function row( int $id ): ?array {
		$r = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'event_requests' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $r ?: null;
	}

	private static function set( int $id, array $fields ): void {
		self::db()->update( Db::t( 'event_requests' ), array_merge( $fields, array( 'updated_at' => Db::now() ) ), array( 'id' => $id ) );
	}

	/** Chiude la richiesta con un rifiuto e lo scrive a chi l'ha fatta. */
	private static function fail( array $row, string $status, string $mail_text, ?string $subject = null ): array {
		self::set( (int) $row['id'], array( 'status' => $status, 'data' => null ) );
		$to = self::recipient( $row );
		if ( '' !== $to ) {
			Texts::mail( $to, $subject ?? \AssociazioneSemplice\Texts::subject( 'Richiesta non accolta' ), $mail_text );
		}
		return array( 'ok' => false, 'message' => $mail_text );
	}

	/** A chi scrivere: l'email della richiesta (non soci), quella del socio che l'ha inviata per altri o quella del socio. */
	private static function recipient( array $row ): string {
		if ( is_email( (string) $row['email'] ) ) {
			return (string) $row['email'];
		}
		$p = ! empty( $row['booked_by'] ) ? Plugin::people()->get( (int) $row['booked_by'] ) : ( ! empty( $row['person_id'] ) ? Plugin::people()->get( (int) $row['person_id'] ) : null );
		return $p && is_email( (string) $p['email'] ) ? (string) $p['email'] : '';
	}

	// ---------- Richieste dei soci (eventi con approvazione) ----------

	/** C'è già una richiesta in attesa di questa persona per questa data? */
	/**
	 * Chi riceve l'avviso di una richiesta di prenotazione o iscrizione: la segreteria e anche l'email di contatto di quell'evento o corso
	 * (può occuparsene qualcuno esterno), se è valida e diversa da quella della segreteria. La conferma a chi chiede non cambia.
	 *
	 * @return string[]
	 */
	public static function staff_recipients( int $activity_id ): array {
		$to      = array();
		$office  = trim( (string) Applications::notify_email() );
		if ( '' !== $office ) {
			$to[] = $office;
		}
		$pid     = PublicEvents::post_of( $activity_id );
		$contact = $pid ? PublicEvents::contacts( $pid )['email'] : '';
		if ( '' !== $contact && is_email( $contact ) && ( '' === $office || 0 !== strcasecmp( $contact, $office ) ) ) {
			$to[] = $contact;
		}
		return $to;
	}

	public static function pending_for( int $session_id, int $person_id ): bool {
		return (bool) self::db()->get_var( self::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'event_requests' ) . " WHERE session_id = %d AND person_id = %d AND status = 'approval'", $session_id, $person_id ) );
	}

	/** Un socio (o un suo ospite o minore) chiede di partecipare: la segreteria le esamina nell'ordine di arrivo. @throws \InvalidArgumentException */
	public static function member_request( int $session_id, int $person_id ): void {
		$s = Plugin::activities()->session( $session_id );
		$p = Plugin::people()->get( $person_id );
		if ( ! $s || ! $p || $s['cancelled_at'] || (string) $s['session_date'] < Db::today() ) {
			throw new \InvalidArgumentException( 'Evento non disponibile.' );
		}
		if ( ! PublicEvents::options( (int) $s['activity_id'] )['approval'] ) {
			throw new \InvalidArgumentException( 'Questo evento si prenota direttamente.' );
		}
		if ( Plugin::activities()->has_active_booking( $session_id, $person_id ) || self::pending_for( $session_id, $person_id ) ) {
			throw new \InvalidArgumentException( 'C\'è già una prenotazione o una richiesta per questa data.' );
		}
		$now = Db::now();
		self::db()->insert(
			Db::t( 'event_requests' ),
			array( 'activity_id' => (int) $s['activity_id'], 'session_id' => $session_id, 'person_id' => $person_id, 'seats' => 1, 'status' => 'approval', 'token_hash' => hash( 'sha256', wp_generate_password( 32, false, false ) ), 'created_at' => $now, 'updated_at' => $now )
		);
		Audit::log( 'event_request.member', 'activity', (int) $s['activity_id'], array( 'person_id' => $person_id ) );
		$a = Plugin::activities()->get( (int) $s['activity_id'] );
		Texts::mail( self::staff_recipients( (int) $s['activity_id'] ), \AssociazioneSemplice\Texts::subject( 'Richiesta di partecipazione da approvare' . ( $a ? ': ' . $a['name'] : '' ) ), "È arrivata una richiesta di partecipazione di un socio.\n\nEsaminala dalla scheda dell'attività: " . admin_url( 'admin.php?page=asem-activity&id=' . (int) $s['activity_id'] ) );
	}

	/** Prenota un socio la cui richiesta è stata approvata (contributo e blocco posti come per ogni prenotazione). */
	private static function book_member( array $row, string $prev ): array {
		$svc = Plugin::activities();
		$a   = $svc->get( (int) $row['activity_id'] );
		$s   = $svc->session( (int) $row['session_id'] );
		if ( ! $a || ! $s || $s['cancelled_at'] || (string) $s['session_date'] < Db::today() ) {
			return self::fail( $row, 'rejected', 'Ci dispiace, la data che hai chiesto non è più disponibile. Guarda il calendario degli eventi sul sito.' );
		}
		try {
			$svc->book( (int) $s['id'], (int) $row['person_id'], array( 'approved' => true ) );
		} catch ( \InvalidArgumentException $e ) {
			self::set( (int) $row['id'], array( 'status' => $prev ) ); // la richiesta resta in attesa
			return array( 'ok' => false, 'message' => 'Non è stato possibile prenotare: ' . $e->getMessage() );
		}
		self::set( (int) $row['id'], array( 'status' => 'booked', 'data' => null ) );
		$to = self::recipient( $row );
		if ( '' !== $to ) {
			Texts::mail( $to, \AssociazioneSemplice\Texts::subject( 'Richiesta approvata: ' . $a['name'] ), 'La tua richiesta di partecipazione a «' . $a['name'] . '» di ' . Frontend\Views::date_words( (string) $s['session_date'] ) . ' è stata approvata: il posto è prenotato. Lo trovi nella tua area soci, tra le prenotazioni.' );
		}
		return array( 'ok' => true, 'message' => 'Richiesta approvata: il socio è prenotato.' );
	}

	/**
	 * Crea gli ospiti e le prenotazioni di una richiesta confermata (automatica, o approvata dalla segreteria) e scrive come pagare.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function book_request( int $id ): array {
		$row = self::row( $id );
		if ( ! $row || ! in_array( $row['status'], array( 'new', 'approval' ), true ) || ! self::claim( $id, array( 'new', 'approval' ) ) ) {
			return array( 'ok' => false, 'message' => 'Richiesta non trovata o già gestita.' );
		}
		return self::process( $row, (string) $row['status'], 'approval' === $row['status'] ); // approvata dalla segreteria: vale anche per i casi da verificare
	}

	/**
	 * Lavora una richiesta già presa (stato «in lavorazione»). Se non si può concludere e deve restare in attesa, torna a $prev.
	 *
	 * @param string $prev     stato di partenza (new o approval)
	 * @param bool   $reviewed la segreteria ha già esaminato la richiesta (può riusare una scheda con dati diversi)
	 * @return array{ok:bool,message:string}
	 */
	private static function process( array $row, string $prev, bool $reviewed ): array {
		$id = (int) $row['id'];
		if ( 0 === (int) $row['session_id'] ) { // richiesta di iscrizione a un corso (nessuna data)
			return self::enroll_request( $row, $prev ); // l'approvazione della segreteria c'è sempre (la scheda mostra se i dati non coincidono con quelli in anagrafica)
		}
		if ( ! empty( $row['person_id'] ) ) {
			return self::book_member( $row, $prev );
		}
		$data = json_decode( (string) $row['data'], true );
		$list = is_array( $data ) && ! empty( $data['people'] ) ? $data['people'] : array();
		$svc  = Plugin::activities();
		$a    = $svc->get( (int) $row['activity_id'] );
		$s    = $svc->session( (int) $row['session_id'] );
		if ( ! $list || ! $a || ! $s || $s['cancelled_at'] || (string) $s['session_date'] < Db::today() ) {
			return self::fail( $row, 'rejected', 'Ci dispiace, la data che hai chiesto non è più disponibile. Guarda il calendario degli eventi sul sito.' );
		}
		$free = self::free_seats( $s );
		if ( null !== $free && $free < count( $list ) ) {
			return self::fail( $row, 'expired', 'Ci dispiace, i posti per questa data sono esauriti o non bastano per tutte le persone indicate. Puoi scegliere un\'altra data o scrivere alla segreteria.' );
		}
		// Chi è già socio prenota dal proprio accesso; chi ha raggiunto il limite di partecipazioni da ospite deve iscriversi (salvo contributo maggiore per gli ospiti).
		$existing = array();
		$counts   = array();
		$differs  = array();
		foreach ( $list as $i => $p ) {
			$found = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND tax_code = %s LIMIT 1', $p['tax_code'] ), ARRAY_A );
			if ( $found && MemberType::GUEST !== $found['type'] ) {
				return self::member_tax_code( $row, $a, $found, $prev, $reviewed );
			}
			if ( $found && ! $reviewed && ! EventRequestRules::same_person( $found, $p ) ) {
				$differs[] = trim( $found['first_name'] . ' ' . $found['last_name'] );
			}
			$existing[ $i ] = $found ?: null;
			if ( $found ) {
				$counts[ $i ] = $svc->participation_counts( array( (int) $found['id'] ) )[ (int) $found['id'] ] ?? 0;
			}
		}
		if ( $differs ) {
			return self::hold_for_office( $row, $a, $differs );
		}
		$limit = $svc->guest_limit();
		if ( $limit > 0 && self::must_join( $a ) ) {
			foreach ( $counts as $n ) {
				if ( $n >= $limit ) {
					$page = (int) ( Pages::existing()['adesione'] ?? 0 );
					return self::fail( $row, 'rejected', 'Hai già partecipato ' . $limit . ( 1 === (int) $limit ? ' volta' : ' volte' ) . ' come ospite: per continuare devi diventare socio.' . ( $page ? ' Puoi farlo qui: ' . get_permalink( $page ) : ' Rivolgiti alla segreteria.' ) );
				}
			}
		}
		$booked = array();
		$fee    = 0;
		try {
			foreach ( $list as $i => $p ) {
				$pid = $existing[ $i ] ? (int) $existing[ $i ]['id'] : self::new_guest( $p, ! empty( $data['image_ok'] ), 0 === $i ? (string) $row['email'] : '' );
				$svc->book( (int) $s['id'], $pid, array( 'approved' => true, 'slot_group' => $i > 0 ) ); // richiesta confermata (o approvata dalla segreteria); nei turni il gruppo della stessa richiesta occupa un turno solo
				$booked[] = array( 'person_id' => $pid, 'session_id' => (int) $s['id'] );
				$fee     += self::guest_fee( $a );
			}
		} catch ( \InvalidArgumentException $e ) {
			foreach ( $booked as $b ) {
				$svc->cancel_booking( (int) $b['session_id'], (int) $b['person_id'] );
			}
			return self::fail( $row, 'expired', 'Ci dispiace, non è stato possibile completare la prenotazione (' . $e->getMessage() . '). Scrivi alla segreteria.' );
		}
		$deadline = $fee > 0 ? wp_date( 'Y-m-d H:i:s', time() + self::pay_hours() * HOUR_IN_SECONDS ) : null;
		self::set( $id, array( 'status' => 'booked', 'deadline' => $deadline, 'data' => wp_json_encode( array( 'bookings' => $booked ) ) ) );
		Audit::log( 'event_request.booked', 'activity', (int) $a['id'], array( 'seats' => count( $booked ) ) );
		$text = 'Ciao ' . $list[0]['first_name'] . ",\n\nil tuo posto per «" . $a['name'] . '» di ' . Frontend\Views::date_words( (string) $s['session_date'] ) . ( $s['start_time'] ? ' alle ' . $s['start_time'] : '' ) . ' (' . count( $booked ) . ( 1 === count( $booked ) ? ' persona' : ' persone' ) . ") è prenotato.\n\n";
		if ( $fee > 0 ) {
			$text .= self::pay_steps( 'il posto', $fee, (string) $deadline, (string) $a['name'], (string) ( $list[0]['last_name'] ?? '' ), 'il posto torna libero' )
				. ( Bank::enabled() ? Bank::text_block() . "\n\n" : '' );
		}
		$text .= 'Per disdire scrivi alla segreteria (' . Applications::notify_email() . ').';
		Texts::mail( $row['email'], \AssociazioneSemplice\Texts::subject( 'Prenotazione: ' . $a['name'] ), $text );
		return array( 'ok' => true, 'message' => $fee > 0 ? 'Prenotazione registrata. Ti abbiamo scritto come pagare con bonifico istantaneo: manda la ricevuta del bonifico alla segreteria entro ' . self::pay_hours_text() . ', altrimenti il posto torna libero.' : 'Prenotazione confermata: ti abbiamo scritto un\'email di riepilogo.' );
	}

	/**
	 * Il codice fiscale è quello di un ospite già in anagrafica ma nome, cognome o data di nascita non coincidono: la scheda esistente non si riusa
	 * e la richiesta resta per la segreteria. Chi scrive legge lo stesso testo di una richiesta che aspetta l'approvazione.
	 *
	 * Effetto sui pagamenti, se la segreteria approva (si usa la scheda esistente): la prenotazione si aggiunge a quella scheda e il contributo dovuto
	 * segue le sue regole; se la scheda ha un socio ospitante, resta a lui (o a chi gestisce la scheda) la corrispondenza di ricevute e promemoria.
	 * Nessun pagamento viene spostato o modificato da questa funzione.
	 *
	 * @param string[] $names nomi delle schede esistenti con dati diversi
	 * @return array{ok:bool,message:string}
	 */
	private static function hold_for_office( array $row, array $activity, array $names ): array {
		self::set( (int) $row['id'], array( 'status' => 'approval' ) );
		Audit::log( 'event_request.held', 'activity', (int) $activity['id'], array( 'seats' => (int) $row['seats'] ) ); // niente dati personali nel registro
		self::review_notice( $row, $activity );
		Texts::mail(
			self::staff_recipients( (int) $activity['id'] ),
			\AssociazioneSemplice\Texts::subject( 'Richiesta di partecipazione da verificare: ' . $activity['name'] ),
			'È arrivata una richiesta di partecipazione a «' . $activity['name'] . '» (' . (int) $row['seats'] . " posti). Il codice fiscale è già in anagrafica, ma nome, cognome o data di nascita sono diversi da quelli della scheda (" . implode( ', ', $names ) . ").\n\nNon è stata prenotata. Se i dati sono della stessa persona approvala (si userà la scheda esistente), altrimenti rifiutala: " . admin_url( 'admin.php?page=asem-activity&id=' . (int) $activity['id'] )
		);
		return array( 'ok' => true, 'message' => self::REVIEW );
	}

	/** A chi ha chiesto: la richiesta è confermata e la segreteria risponde (lo stesso testo per qualunque motivo, senza dettagli). */
	private static function review_notice( array $row, array $activity ): void {
		$to = self::recipient( $row );
		if ( '' !== $to ) {
			Texts::mail( $to, \AssociazioneSemplice\Texts::subject( 'Richiesta ricevuta: ' . $activity['name'] ), 'Abbiamo confermato la tua richiesta per «' . $activity['name'] . "». La segreteria la esamina e ti scrive appena è approvata.\n\nPer qualsiasi dubbio scrivi alla segreteria (" . Applications::notify_email() . ').' );
		}
	}

	/**
	 * Il codice fiscale indicato è quello di un socio: chi ha chiesto non viene a saperlo (stesso esito di una richiesta da esaminare, nessun
	 * messaggio che lo dica) e la richiesta non si prenota come ospite. La segreteria riceve l'avviso preciso con il nome del socio (email, scheda
	 * dell'attività, registro). Se è la segreteria stessa ad approvare, la richiesta resta in attesa e legge il motivo.
	 *
	 * @param array  $member scheda del socio con quel codice fiscale
	 * @param string $prev   stato di partenza (new o approval)
	 * @return array{ok:bool,message:string}
	 */
	private static function member_tax_code( array $row, array $activity, array $member, string $prev, bool $reviewed ): array {
		$name = trim( $member['first_name'] . ' ' . $member['last_name'] );
		if ( $reviewed ) {
			self::set( (int) $row['id'], array( 'status' => $prev ) );
			return array( 'ok' => false, 'message' => 'Il codice fiscale indicato è quello del socio ' . $name . ': non si può prenotare come ospite. Rifiuta la richiesta, oppure prenota il socio dalla sua area.' );
		}
		self::set( (int) $row['id'], array( 'status' => 'approval' ) );
		Audit::log( 'event_request.member_tax_code', 'activity', (int) $activity['id'], array( 'person_id' => (int) $member['id'], 'name' => $name ) );
		Texts::mail(
			self::staff_recipients( (int) $activity['id'] ),
			\AssociazioneSemplice\Texts::subject( 'Richiesta di partecipazione da verificare: ' . $activity['name'] ),
			'È arrivata una richiesta di partecipazione a «' . $activity['name'] . '» (' . (int) $row['seats'] . ( 1 === (int) $row['seats'] ? ' posto)' : ' posti)' ) . ' con il codice fiscale del socio ' . $name . ".\n\nNon è stata prenotata e a chi l'ha inviata non è stato detto il motivo. Rifiutala, oppure contatta il socio: i soci prenotano dalla propria area. " . admin_url( 'admin.php?page=asem-activity&id=' . (int) $activity['id'] )
		);
		self::review_notice( $row, $activity );
		return array( 'ok' => true, 'message' => self::REVIEW );
	}

	/** Registra un ospite senza socio ospitante (la prenotazione online non lo richiede). */
	private static function new_guest( array $p, bool $image_ok, string $email ): int {
		$db = self::db();
		if ( '' !== $email && Plugin::people()->find_by_email( $email ) ) {
			$email = ''; // già usata da un'altra persona: resta solo nella richiesta
		}
		$now = Db::now();
		$ok  = $db->insert(
			Db::t( 'people' ),
			array(
				'type'             => MemberType::GUEST,
				'first_name'       => $p['first_name'],
				'last_name'        => $p['last_name'],
				'email'            => '' === $email ? null : $email,
				'phone'            => '' === ( $p['phone'] ?? '' ) ? null : $p['phone'],
				'tax_code'         => $p['tax_code'],
				'birth_date'       => $p['birth_date'],
				'birth_place'      => '' === ( $p['birth_place'] ?? '' ) ? null : $p['birth_place'],
				'address'          => '' === ( $p['address'] ?? '' ) ? null : $p['address'],
				'zip'              => '' === ( $p['zip'] ?? '' ) ? null : $p['zip'],
				'city'             => '' === ( $p['city'] ?? '' ) ? null : $p['city'],
				'province'         => '' === ( $p['province'] ?? '' ) ? null : $p['province'],
				'image_consent'    => $image_ok ? 1 : 0,
				'image_consent_at' => $now,
				'joined_on'        => Db::today(),
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		if ( ! $ok ) {
			throw new \InvalidArgumentException( 'registrazione non riuscita' );
		}
		$id = (int) $db->insert_id;
		Privacy::set_consent( $id, 'web' );
		Audit::log( 'person.created', 'person', $id, array( 'type' => MemberType::GUEST, 'via' => 'event' ) );
		return $id;
	}

	// ---------- Iscrizione a un corso ----------

	/**
	 * Dalla pagina pubblica del corso si può chiedere l'iscrizione? Sì per ogni corso (la segreteria approva sempre).
	 * Le richieste dei corsi stanno nella stessa tabella degli eventi, con session_id = 0.
	 */
	public static function course_open( array $activity ): bool {
		return ActivityKind::COURSE === (string) $activity['kind'] && Edition::allows( 'member_area' );
	}

	/** I non soci possono chiedere l'iscrizione da un modulo? */
	public static function course_guests_open( array $activity ): bool {
		return self::course_open( $activity ) && Settings::guests_enabled();
	}

	/** Mese di partenza dell'iscrizione: sempre il mese corrente. */
	public static function course_month(): string {
		return substr( Db::today(), 0, 7 );
	}

	/** C'è già una richiesta in attesa di questa persona per questo corso? */
	public static function course_pending_for( int $activity_id, int $person_id ): bool {
		return (bool) self::db()->get_var( self::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'event_requests' ) . " WHERE activity_id = %d AND session_id = 0 AND person_id = %d AND status = 'approval'", $activity_id, $person_id ) );
	}

	/** Un socio (o un suo ospite o minore) chiede l'iscrizione al corso: la segreteria le esamina nell'ordine di arrivo. @throws \InvalidArgumentException */
	public static function course_member_request( int $activity_id, int $person_id, int $booked_by = 0, string $group_key = '', bool $notify = true, string $slot = '' ): void {
		$a = Plugin::activities()->get( $activity_id );
		$p = Plugin::people()->get( $person_id );
		if ( ! $a || ! $p || ! self::course_open( $a ) ) {
			throw new \InvalidArgumentException( 'Corso non disponibile.' );
		}
		if ( in_array( $activity_id, Plugin::activities()->active_activity_ids( $person_id ), true ) || self::course_pending_for( $activity_id, $person_id ) ) {
			throw new \InvalidArgumentException( 'C\'è già un\'iscrizione o una richiesta per questo corso.' );
		}
		$now = Db::now();
		self::db()->insert(
			Db::t( 'event_requests' ),
			array( 'activity_id' => $activity_id, 'session_id' => 0, 'person_id' => $person_id, 'seats' => 1, 'status' => 'approval', 'token_hash' => hash( 'sha256', wp_generate_password( 32, false, false ) ), 'created_at' => $now, 'updated_at' => $now )
				+ ( $booked_by > 0 && $booked_by !== $person_id ? array( 'booked_by' => $booked_by ) : array() ) + ( '' !== $group_key ? array( 'group_key' => $group_key ) : array() )
				+ ( '' !== $slot ? array( 'data' => wp_json_encode( array( 'slot' => $slot ) ) ) : array() ) // corso a turno fisso: il turno chiesto, assegnato all'approvazione
		);
		Audit::log( 'event_request.course_member', 'activity', $activity_id, array( 'person_id' => $person_id ) + ( $booked_by > 0 && $booked_by !== $person_id ? array( 'booked_by' => $booked_by ) : array() ) );
		if ( $notify ) {
			self::course_staff_mail( $a, 1 );
		}
	}

	/** Avvisa la segreteria delle richieste di iscrizione arrivate insieme ($n persone). */
	public static function course_staff_mail( array $a, int $n ): void {
		$who = $n > 1 ? 'di ' . $n . ' persone, inviate insieme da un socio,' : 'di un socio';
		Texts::mail( self::staff_recipients( (int) $a['id'] ), \AssociazioneSemplice\Texts::subject( 'Richiesta di iscrizione da approvare: ' . $a['name'] ), 'È arrivata la richiesta di iscrizione ' . $who . ' al corso «' . $a['name'] . "».\n\nEsaminala dalla scheda dell'attività: " . admin_url( 'admin.php?page=asem-activity&id=' . (int) $a['id'] ) );
	}

	/** Chi ha chiesto l'iscrizione di un altro socio adulto (non un proprio ospite o minore): paga il primo mese. 0 = nessuno. */
	private static function other_member_booker( array $row ): int {
		$by = (int) ( $row['booked_by'] ?? 0 );
		$p  = $by && ! empty( $row['person_id'] ) ? Plugin::people()->get( (int) $row['person_id'] ) : null;
		if ( ! $p || (int) $p['id'] === $by || ! MemberType::is_member( (string) $p['type'] ) || Guardians::is_guardian_of( $by, (int) $p['id'] ) ) {
			return 0;
		}
		return $by;
	}

	/** Iscrizione approvata di un altro socio: a lui chi paga e come ritirarsi, a chi l'ha iscritto il primo mese da pagare (l'altro socio solo con la tessera). */
	private static function course_other_mails( array $a, int $person_id, int $payer_id, string $month ): void {
		$p     = Plugin::people()->get( $person_id );
		$payer = Plugin::people()->get( $payer_id );
		if ( ! $p || ! $payer ) {
			return;
		}
		$m     = mb_strtolower( Admin\Ui::month( $month ) );
		$assoc = (string) Settings::get( 'association_name' );
		$sign  = '' !== $assoc ? "\n\n—\n" . $assoc : '';
		$to    = Reminders::recipient( $p );
		if ( $to ) {
			Texts::mail( $to['email'], Texts::subject( 'Sei iscritto al corso: ' . $a['name'] ), 'Ciao ' . $to['name'] . ",\n\n" . trim( $payer['first_name'] . ' ' . $payer['last_name'] ) . ' ti ha iscritto al corso «' . $a['name'] . '», dal mese di ' . $m . '. Il primo mese lo paga chi ti ha iscritto; dal mese dopo il contributo è a tuo carico e lo trovi nella tua area soci.' . "\n\nSe non vuoi partecipare, ritirati dalla tua area soci: dal mese dopo non devi più nulla." . $sign );
		}
		$tp = Reminders::recipient( $payer );
		if ( $tp ) {
			Texts::mail( $tp['email'], Texts::subject( 'Iscrizione approvata: ' . $a['name'] ), 'Ciao ' . $tp['name'] . ",\n\nl'iscrizione al corso «" . $a['name'] . '» per il ' . ActivityService::participant_name( $p, $payer_id ) . ' è stata approvata. Il mese di ' . $m . ' è a tuo carico e lo trovi da pagare nella tua area soci; dal mese dopo paga la persona iscritta.' . $sign );
		}
	}

	/** Approva tutte le richieste di iscrizione ancora in attesa di un gruppo. @return string messaggio */
	public static function approve_group( string $group_key, int $activity_id ): string {
		$group_key = preg_replace( '/[^a-z0-9]/', '', strtolower( $group_key ) );
		$ids       = '' === $group_key ? array() : array_map( 'intval', self::db()->get_col( self::db()->prepare( 'SELECT id FROM ' . Db::t( 'event_requests' ) . " WHERE group_key = %s AND activity_id = %d AND status = 'approval' ORDER BY id", $group_key, $activity_id ) ) ?: array() ); // solo di quel corso: il permesso si controlla su di esso
		if ( ! $ids ) {
			throw new \InvalidArgumentException( 'Nessuna richiesta del gruppo è ancora in attesa.' );
		}
		$ok  = 0;
		$bad = array();
		foreach ( $ids as $id ) {
			$r = self::book_request( $id );
			if ( $r['ok'] ) {
				$ok++;
			} else {
				$bad[] = $r['message'];
			}
		}
		return 'Approvate ' . $ok . ' richieste su ' . count( $ids ) . '.' . ( $bad ? ' ' . implode( ' ', array_unique( $bad ) ) : '' );
	}

	/** Modulo del non socio per chiedere l'iscrizione a un corso (o l'esito, dopo l'invio). */
	public static function course_form_html( array $activity ): string {
		Assets::enqueue();
		$post   = array();
		$errors = array();
		$sent   = false;
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) && isset( $_POST['asem_evreq_go'] ) && isset( $_POST['course'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- gettone firmato verificato in handle_submit (la pagina può essere in cache)
			$post = Plugin::post_data(); // phpcs:ignore WordPress.Security.NonceVerification
			if ( null === self::$handled ) {
				self::$handled = self::handle_submit( $post, $activity, array(), true );
			}
			$errors = self::$handled['errors'];
			$sent   = self::$handled['sent'];
		}
		if ( $sent ) {
			return '<div class="asemf-notice asemf-ok" role="status">' . esc_html( self::MESSAGE ) . DonationInvite::html( 'confirm' ) . '</div>';
		}
		$html = '';
		if ( $errors ) {
			$html .= '<div class="asemf-notice asemf-err" role="alert"><ul style="margin:0;padding-left:1.2em">';
			foreach ( $errors as $e ) {
				$html .= '<li>' . esc_html( $e ) . '</li>';
			}
			$html .= '</ul></div>';
		}
		$fee  = Plugin::activities()->fee_for( $activity, MemberType::GUEST );
		$form = '<form class="asemf-form" method="post" action="' . esc_url( Restrict::current_url() ) . '">'
			. '<input type="hidden" name="asem_evreq_go" value="1"><input type="hidden" name="course" value="1"><input type="hidden" name="t" value="' . esc_attr( Application::make_token( time() ) ) . '">'
			. '<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true"><label>Non compilare questo campo <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>'
			. '<p class="asemf-small">I tuoi dati (devi essere maggiorenne; per iscrivere un minorenne scrivi alla segreteria):</p><div class="asemf-fields">'
			. self::field( 'Nome', 'first_name', 'text', $post, 'given-name', true ) . self::field( 'Cognome', 'last_name', 'text', $post, 'family-name', true )
			. self::field( 'Data di nascita', 'birth_date', 'date', $post, 'bday', true, ' max="' . esc_attr( gmdate( 'Y-m-d' ) ) . '"' ) . self::field( 'Luogo di nascita', 'birth_place', 'text', $post, 'off', false, ' maxlength="120"' )
			. self::field( 'Codice fiscale', 'tax_code', 'text', $post, 'off', true, ' maxlength="16"' ) . self::field( 'Indirizzo di residenza', 'address', 'text', $post, 'street-address', false, ' maxlength="190"' )
			. self::field( 'CAP', 'zip', 'text', $post, 'postal-code', false, ' maxlength="12"' ) . self::field( 'Comune', 'city', 'text', $post, 'address-level2', false, ' maxlength="100"' ) . self::field( 'Provincia', 'province', 'text', $post, 'address-level1', false, ' maxlength="5"' )
			. self::field( 'Email', 'email', 'email', $post, 'email', true ) . self::field( 'Cellulare', 'phone', 'tel', $post, 'tel', true, ' inputmode="tel"' )
			. '</div>';
		$url   = (string) Settings::get( 'privacy_url' );
		$form .= '<div class="asemf-rules-box">' . ( '' === $url ? '<div style="max-height:200px;overflow:auto;border:1px solid #c3c4c7;border-radius:8px;padding:10px 12px;margin:8px 0;background:#fff">' . PrivacyNotice::html() . '</div>' : '' )
			. '<label class="asemf-check"><input type="checkbox" name="privacy_ok" value="1"' . checked( ! empty( $post['privacy_ok'] ), true, false ) . '> Ho letto ' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">l\'informativa sulla privacy</a>' : 'l\'informativa sulla privacy' ) . ' e acconsento al trattamento dei dati.</label></div>';
		$form .= '<p class="asemf-small asemf-muted">' . ( $fee > 0 ? 'Contributo: ' . esc_html( Money::format( $fee ) ) . ' ' . ( '' === ActivityKind::fee_unit( ActivityKind::COURSE, (string) ( $activity['billing'] ?? 'monthly' ) ) ? 'al mese' : esc_html( ActivityKind::fee_unit( ActivityKind::COURSE, (string) ( $activity['billing'] ?? 'monthly' ) ) ) ) . '. Dopo l\'approvazione della segreteria ti scriviamo come pagare in anticipo con bonifico istantaneo; entro ' . self::pay_hours_text() . ' devi mandare alla segreteria la ricevuta del bonifico, altrimenti l\'iscrizione viene annullata. ' : 'Corso gratuito. ' )
			. 'L\'iscrizione parte dal mese corrente e la conferma la segreteria dopo la tua richiesta.' . ( $fee > 0 && Trials::shares( $activity ) ? ' Il primo mese si paga in proporzione alle lezioni che restano dal giorno della conferma.' : '' ) . '</p>'
			. '<button type="submit" class="asemf-btn wp-element-button">Invia la richiesta di iscrizione</button></form>';
		return $html . '<section class="asemf-guest-request"><h3 class="asemf-event-h">Non sei socio?</h3><details class="asemf-guest-details"' . ( $errors || $post ? ' open' : '' ) . '><summary class="asemf-btn wp-element-button">Chiedi l\'iscrizione senza essere socio</summary><p class="asemf-small">Puoi chiedere di iscriverti al corso anche se non sei ancora socio: compila i dati qui sotto.</p>' . $form . '</details></section>';
	}

	/**
	 * Controlla i dati e registra la richiesta di iscrizione di un non socio (in attesa della conferma dell'email).
	 *
	 * @return array{status:string,errors:string[]} status: invalid | ok (stessa risposta anche se non viene registrata)
	 */
	public static function course_create( array $in, array $activity ): array {
		$ok  = array( 'status' => 'ok', 'errors' => array() );
		$chk = ApplicationRules::check( array_merge( $in, array( 'type' => MemberType::ORDINARY ) ), Db::today(), false, array( MemberType::ORDINARY ) );
		if ( $chk['minor'] ) {
			return array( 'status' => 'invalid', 'errors' => array( 'Chi chiede l\'iscrizione deve essere maggiorenne: per un minorenne rivolgiti alla segreteria.' ) );
		}
		if ( $chk['errors'] ) {
			return array( 'status' => 'invalid', 'errors' => array_values( array_unique( $chk['errors'] ) ) );
		}
		$full = self::queue_refusal();
		if ( $full ) {
			return array( 'status' => 'invalid', 'errors' => $full );
		}
		$p     = $chk['data'];
		$email = $p['email'];
		$ekey  = 'asem_evq_em_' . md5( $email );
		if ( (int) get_transient( $ekey ) >= 3 ) {
			return $ok; // un solo flusso di email per indirizzo
		}
		set_transient( $ekey, (int) get_transient( $ekey ) + 1, HOUR_IN_SECONDS );
		$adm = self::admit( $email, 1 );
		if ( is_array( $adm ) ) {
			return array( 'status' => 'invalid', 'errors' => $adm );
		}
		if ( ! $adm ) {
			return $ok;
		}
		$token = wp_generate_password( 32, false, false );
		$now   = Db::now();
		$done  = self::db()->insert(
			Db::t( 'event_requests' ),
			array(
				'activity_id' => (int) $activity['id'],
				'session_id'  => 0,
				'seats'       => 1,
				'status'      => 'new',
				'token_hash'  => hash( 'sha256', $token ),
				'email'       => $email,
				'data'        => wp_json_encode( array( 'people' => array( $p ), 'image_ok' => ! empty( $in['image_ok'] ) ) ),
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( ! $done ) {
			return $ok;
		}
		$id = (int) self::db()->insert_id;
		Texts::mail(
			$email,
			\AssociazioneSemplice\Texts::subject( 'Conferma la tua richiesta: ' . $activity['name'] ),
			'Ciao ' . $p['first_name'] . ",\n\nhai chiesto di iscriverti al corso «" . $activity['name'] . "».\n\n"
			. 'Per confermare che l\'indirizzo è tuo apri questo link entro ' . self::CONFIRM_H . " ore:\n" . self::confirm_url( $id, $token ) . "\n\n"
			. 'Se non hai fatto tu la richiesta, ignora questo messaggio: non succederà nulla.'
		);
		Audit::log( 'event_request.course_received', 'activity', (int) $activity['id'] ); // niente dati personali nel registro
		return $ok;
	}

	/**
	 * Iscrive al corso chi ha chiesto (richiesta approvata dalla segreteria), dal mese corrente.
	 * Il socio segue le regole del corso; il non socio è registrato come ospite e paga in anticipo con bonifico entro il termine.
	 *
	 * @return array{ok:bool,message:string}
	 */
	/** Il turno fisso chiesto dal socio: si assegna se è ancora libero, altrimenti resta da assegnare dalla scheda del corso. @return string nota per la segreteria */
	private static function assign_requested_slot( array $a, array $row, string $month ): string {
		$data = json_decode( (string) ( $row['data'] ?? '' ), true );
		$slot = is_array( $data ) ? CourseSlots::parse( (string) ( $data['slot'] ?? '' ) ) : null;
		if ( ! $slot || ! CourseSlots::on( $a ) || CourseSlots::FIXED !== CourseSlots::mode( $a ) ) {
			return '';
		}
		try {
			CourseSlots::assign( $a, (int) $row['person_id'], $slot[0], $slot[1], CourseSlots::enroll_from( $month ), (string) ( $row['group_key'] ?? '' ), (int) ( $row['booked_by'] ?? 0 ) );
			return '';
		} catch ( \InvalidArgumentException $e ) {
			return ' Il turno chiesto non è più libero: assegnalo dalla scheda del corso.';
		}
	}

	private static function enroll_request( array $row, string $prev ): array {
		$svc   = Plugin::activities();
		$a     = $svc->get( (int) $row['activity_id'] );
		$month = self::course_month();
		if ( ! $a || ActivityKind::COURSE !== $a['kind'] ) {
			return self::fail( $row, 'rejected', 'Ci dispiace, il corso che hai chiesto non è più disponibile. Guarda i corsi sul sito o scrivi alla segreteria.' );
		}
		if ( ! empty( $row['person_id'] ) ) { // socio: contributo secondo le regole del corso
			try {
				$svc->enroll( (int) $a['id'], (int) $row['person_id'], $month );
			} catch ( \InvalidArgumentException $e ) {
				self::set( (int) $row['id'], array( 'status' => $prev ) ); // la richiesta resta in attesa
				return array( 'ok' => false, 'message' => 'Non è stato possibile iscrivere: ' . $e->getMessage() );
			}
			self::set( (int) $row['id'], array( 'status' => 'booked', 'data' => null ) );
			$note  = self::assign_requested_slot( $a, $row, $month );
			$payer = self::other_member_booker( $row );
			if ( $payer ) { // un altro socio adulto iscritto da chi ha chiesto: il primo mese lo paga lui, poi la persona
				$svc->set_month_payer( (int) $a['id'], (int) $row['person_id'], $payer, $month );
				self::course_other_mails( $a, (int) $row['person_id'], $payer, $month );
				return array( 'ok' => true, 'message' => 'Richiesta approvata: il socio è iscritto al corso; il primo mese lo paga chi l\'ha iscritto.' . $note );
			}
			$to = self::recipient( $row );
			if ( '' !== $to ) {
				$p    = Plugin::people()->get( (int) $row['person_id'] );
				$whom = ! empty( $row['booked_by'] ) && $p ? 'di ' . trim( $p['first_name'] . ' ' . $p['last_name'] ) . ' ' : '';
				Texts::mail( $to, \AssociazioneSemplice\Texts::subject( 'Iscrizione approvata: ' . $a['name'] ), 'La richiesta di iscrizione ' . $whom . 'al corso «' . $a['name'] . '» è stata approvata: ' . ( '' !== $whom ? 'è iscritto' : 'sei iscritto' ) . ' dal mese corrente. Trovi il corso nella tua area soci.' );
			}
			return array( 'ok' => true, 'message' => 'Richiesta approvata: il socio è iscritto al corso.' . $note );
		}
		$data = json_decode( (string) $row['data'], true );
		$p    = is_array( $data ) && ! empty( $data['people'][0] ) ? $data['people'][0] : array();
		if ( ! $p ) {
			return self::fail( $row, 'rejected', 'Ci dispiace, la richiesta non è completa. Inviala di nuovo dalla pagina del corso.' );
		}
		$found = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND tax_code = %s LIMIT 1', $p['tax_code'] ), ARRAY_A );
		if ( $found && MemberType::GUEST !== $found['type'] ) {
			return self::member_tax_code( $row, $a, $found, $prev, true ); // approva la segreteria: la richiesta resta in attesa e lei legge il perché
		}
		try {
			$pid = $found ? (int) $found['id'] : self::new_guest( $p, ! empty( $data['image_ok'] ), (string) $row['email'] );
			$svc->enroll( (int) $a['id'], $pid, $month );
		} catch ( \InvalidArgumentException $e ) {
			return self::fail( $row, 'expired', 'Ci dispiace, non è stato possibile completare l\'iscrizione (' . $e->getMessage() . '). Scrivi alla segreteria.' );
		}
		$fee      = $svc->course_month_fee( $a, array( 'id' => $pid, 'type' => MemberType::GUEST ), $month ); // chi ha fatto la prova nel mese paga da quel giorno
		$deadline = $fee > 0 ? wp_date( 'Y-m-d H:i:s', time() + self::pay_hours() * HOUR_IN_SECONDS ) : null;
		self::set( (int) $row['id'], array( 'status' => 'booked', 'deadline' => $deadline, 'data' => wp_json_encode( array( 'enrollments' => array( array( 'person_id' => $pid, 'activity_id' => (int) $a['id'], 'month' => $month ) ) ) ) ) );
		Audit::log( 'event_request.enrolled', 'activity', (int) $a['id'], array( 'person_id' => $pid ) );
		$text = 'Ciao ' . $p['first_name'] . ",\n\nla tua richiesta di iscrizione al corso «" . $a['name'] . "» è stata approvata: sei iscritto dal mese corrente.\n\n";
		if ( $fee > 0 ) {
			$text .= self::pay_steps( 'l\'iscrizione', $fee, (string) $deadline, (string) $a['name'], (string) ( $p['last_name'] ?? '' ), 'l\'iscrizione viene annullata' )
				. ( Bank::enabled() ? Bank::text_block() . "\n\n" : '' );
		}
		$text .= 'Per ritirarti o per qualsiasi dubbio scrivi alla segreteria.';
		Texts::mail( $row['email'], \AssociazioneSemplice\Texts::subject( 'Iscrizione: ' . $a['name'] ), $text );
		return array( 'ok' => true, 'message' => $fee > 0 ? 'Iscrizione registrata. Ti abbiamo scritto come pagare con bonifico istantaneo: manda la ricevuta del bonifico alla segreteria entro ' . self::pay_hours_text() . ', altrimenti l\'iscrizione viene annullata.' : 'Iscrizione registrata: ti abbiamo scritto un\'email di riepilogo.' );
	}

	// ---------- Segreteria ----------

	/** Richieste in attesa di approvazione di un'attività. @return array[] */
	public static function awaiting( int $activity_id ): array {
		$rows = self::db()->get_results( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'event_requests' ) . " WHERE activity_id = %d AND status = 'approval' ORDER BY id", $activity_id ), ARRAY_A ) ?: array();
		foreach ( $rows as &$r ) {
			$d          = json_decode( (string) $r['data'], true );
			$r['names'] = array();
			if ( ! empty( $r['person_id'] ) ) {
				$mp           = Plugin::people()->get( (int) $r['person_id'] );
				$r['names'][] = $mp ? trim( $mp['first_name'] . ' ' . $mp['last_name'] ) . ( MemberType::GUEST === $mp['type'] ? ' (ospite)' : ' (socio)' ) : 'Socio';
				$want         = is_array( $d ) ? CourseSlots::parse( (string) ( $d['slot'] ?? '' ) ) : null;
				if ( $want ) { // corso a turno fisso: il turno chiesto
					$days         = array( 1 => 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica' );
					$r['names'][] = 'turno chiesto: ' . $days[ $want[0] ] . ' dalle ' . $want[1];
				}
			}
			$r['differs'] = array(); // schede esistenti con lo stesso codice fiscale ma altri dati: approvando si userebbe quella scheda
			$r['members'] = array(); // soci con lo stesso codice fiscale: non si può prenotare come ospite
			foreach ( is_array( $d ) && ! empty( $d['people'] ) ? $d['people'] : array() as $p ) {
				$r['names'][] = trim( $p['first_name'] . ' ' . $p['last_name'] );
				$card         = self::db()->get_row( self::db()->prepare( 'SELECT first_name, last_name, birth_date, type FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND tax_code = %s LIMIT 1', (string) ( $p['tax_code'] ?? '' ) ), ARRAY_A );
				if ( $card && MemberType::GUEST !== $card['type'] ) {
					$r['members'][] = trim( $card['first_name'] . ' ' . $card['last_name'] );
				} elseif ( $card && ! EventRequestRules::same_person( $card, $p ) ) {
					$r['differs'][] = trim( $card['first_name'] . ' ' . $card['last_name'] );
				}
			}
		}
		unset( $r );
		return $rows;
	}

	public static function approve( int $id ): string {
		$r   = self::book_request( $id );
		$now = self::row( $id );
		if ( ! $r['ok'] && $now && 'approval' === $now['status'] ) {
			throw new \InvalidArgumentException( $r['message'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return $r['message'];
	}

	public static function reject( int $id ): string {
		$row = self::row( $id );
		if ( ! $row || 'approval' !== $row['status'] ) {
			throw new \InvalidArgumentException( 'Richiesta non trovata o già gestita.' );
		}
		$p   = ! empty( $row['booked_by'] ) && ! empty( $row['person_id'] ) ? Plugin::people()->get( (int) $row['person_id'] ) : null;
		$for = $p ? ' per ' . \AssociazioneSemplice\ActivityService::participant_name( $p, (int) $row['booked_by'] ) : ''; // richiesta fatta per un'altra persona: si dice per chi
		self::fail( $row, 'rejected', 'Purtroppo la tua richiesta di partecipazione' . $for . ' non è stata accolta. Per informazioni scrivi alla segreteria.' );
		return 'Richiesta rifiutata: chi l\'ha fatta è stato avvisato.';
	}

	// ---------- Lavoro periodico ----------

	/** Libera i posti di chi non ha pagato entro il termine e cancella le richieste vecchie (30 giorni). */
	public static function run(): void {
		$db  = self::db();
		$t   = Db::t( 'event_requests' );
		$svc = Plugin::activities();
		// Una conferma interrotta a metà (richiesta rimasta «in lavorazione») torna alla segreteria, che la esamina a mano.
		PageCache::write( $db->prepare( "UPDATE $t SET status = 'approval' WHERE status = %s AND updated_at < %s", self::WORKING, wp_date( 'Y-m-d H:i:s', time() - self::STUCK_H * HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna, valori preparati
		$due  = $db->get_results( $db->prepare( "SELECT * FROM $t WHERE status = 'booked' AND deadline IS NOT NULL AND deadline <= %s", Db::now() ), ARRAY_A ) ?: array();
		$sess = array(); // le date delle richieste scadute, lette tutte insieme invece di due letture per posto
		foreach ( $due as $r ) {
			$d = json_decode( (string) $r['data'], true );
			if ( is_array( $d ) && empty( $d['enrollments'] ) && ! empty( $d['bookings'] ) ) {
				foreach ( $d['bookings'] as $b ) {
					$sess[] = (int) $b['session_id'];
				}
			}
		}
		$read = $sess ? $svc->bookings_for_sessions( $sess ) : array();
		foreach ( $due as $r ) {
			$d    = json_decode( (string) $r['data'], true );
			if ( is_array( $d ) && ! empty( $d['enrollments'] ) ) { // iscrizione a un corso: se il contributo non è arrivato entro il termine l'iscrizione si annulla
				self::release_enrollments( $r, $d['enrollments'] );
				continue;
			}
			$list = is_array( $d ) && ! empty( $d['bookings'] ) ? $d['bookings'] : array();
			$paid = false;
			foreach ( $list as $b ) {
				foreach ( $read[ (int) $b['session_id'] ] ?? array() as $x ) {
					if ( (int) $x['person_id'] === (int) $b['person_id'] && (int) $x['paid'] > 0 ) {
						$paid = true;
					}
				}
			}
			if ( $paid ) {
				self::set( (int) $r['id'], array( 'deadline' => null ) ); // pagato: il posto resta
				continue;
			}
			foreach ( $list as $b ) {
				$svc->cancel_booking( (int) $b['session_id'], (int) $b['person_id'] ); // libera il posto e fa entrare il primo della lista d'attesa
			}
			self::set( (int) $r['id'], array( 'status' => 'expired', 'deadline' => null ) );
			$a = $svc->get( (int) $r['activity_id'] );
			Audit::log( 'event_request.released', 'activity', (int) $r['activity_id'], array( 'seats' => count( $list ) ) );
			if ( is_email( (string) $r['email'] ) ) {
				Texts::mail( $r['email'], \AssociazioneSemplice\Texts::subject( 'Posto liberato' . ( $a ? ': ' . $a['name'] : '' ) ), "Il pagamento non è arrivato entro il termine, quindi il posto è tornato libero.\n\nSe hai già pagato, scrivi subito alla segreteria. Se vuoi ancora partecipare, prenota di nuovo dalla pagina dell'evento (se ci sono posti) oppure scrivi alla segreteria." );
			}
		}
		PageCache::write( $db->prepare( "DELETE FROM $t WHERE status = 'new' AND created_at < %s", wp_date( 'Y-m-d H:i:s', time() - self::CONFIRM_H * HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna, valori preparati; le richieste mai confermate spariscono quando il link scade
		PageCache::write( $db->prepare( "DELETE FROM $t WHERE updated_at < %s", wp_date( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna, valori preparati
	}

	/** Termine di pagamento scaduto per una richiesta di iscrizione a un corso: pagato resta, altrimenti l'iscrizione è annullata. */
	private static function release_enrollments( array $r, array $list ): void {
		$svc  = Plugin::activities();
		$db   = self::db();
		$gone = 0;
		foreach ( $list as $e ) {
			$aid   = (int) $e['activity_id'];
			$pid   = (int) $e['person_id'];
			$month = (string) $e['month'];
			if ( $svc->month_settled( $aid, $pid, $month ) ) {
				continue; // il mese di partenza è pagato: l'iscrizione resta (anche prima della sua prima lezione)
			}
			$db->delete( Db::t( 'enrollments' ), array( 'activity_id' => $aid, 'person_id' => $pid ) );
			Audit::log( 'activity.unenrolled', 'activity', $aid, array( 'person_id' => $pid, 'reason' => 'payment_deadline' ) );
			++$gone;
		}
		if ( 0 === $gone ) {
			self::set( (int) $r['id'], array( 'deadline' => null ) );
			return;
		}
		self::set( (int) $r['id'], array( 'status' => 'expired', 'deadline' => null ) );
		$a = $svc->get( (int) $r['activity_id'] );
		if ( is_email( (string) $r['email'] ) ) {
			Texts::mail( $r['email'], \AssociazioneSemplice\Texts::subject( 'Iscrizione annullata' . ( $a ? ': ' . $a['name'] : '' ) ), "Il pagamento non è arrivato entro il termine, quindi l'iscrizione al corso è stata annullata.\n\nSe vuoi ancora iscriverti, chiedilo di nuovo dalla pagina del corso oppure scrivi alla segreteria." );
		}
	}

	/** Riquadro per la scheda dell'attività: richieste da approvare. Già escapato; vuoto se non ce ne sono. */
	public static function admin_box( int $activity_id, string $back ): string {
		$rows = self::awaiting( $activity_id );
		if ( ! $rows ) {
			return '';
		}
		$act    = Plugin::activities()->get( $activity_id );
		$course = $act && ActivityKind::COURSE === $act['kind'];
		$h      = '<div class="asem-card"><h2>' . ( $course ? 'Richieste di iscrizione' : 'Richieste di partecipazione' ) . '</h2><p class="description">'
			. ( $course ? 'Persone che hanno chiesto l\'iscrizione al corso (i non soci dopo aver confermato l\'email). Approvando si iscrivono dal mese corrente; chi non è socio è registrato come ospite e deve pagare in anticipo con bonifico entro il termine.' : 'Persone che hanno chiesto un posto dalla pagina pubblica e confermato l\'email. Approvando si registrano come ospiti e si prenotano.' ) . '</p><ul>';
		$groups = array(); // richieste inviate insieme ancora in attesa: «Approva tutte» prima della prima
		foreach ( $rows as $r ) {
			if ( ! empty( $r['group_key'] ) ) {
				$groups[ (string) $r['group_key'] ] = ( $groups[ (string) $r['group_key'] ] ?? 0 ) + 1;
			}
		}
		$shown = array();
		foreach ( $rows as $r ) {
			$gk = (string) ( $r['group_key'] ?? '' );
			if ( '' !== $gk && ( $groups[ $gk ] ?? 0 ) > 1 && ! isset( $shown[ $gk ] ) ) {
				$shown[ $gk ] = true;
				$by           = ! empty( $r['booked_by'] ) ? Plugin::people()->get( (int) $r['booked_by'] ) : null;
				$h           .= '<li><strong>' . esc_html( 'Inviate insieme' . ( $by ? ' da ' . trim( $by['first_name'] . ' ' . $by['last_name'] ) : '' ) . ' (' . (int) $groups[ $gk ] . ' persone)' ) . '</strong> '
					. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"><input type="hidden" name="action" value="asem_event_request_approve_group"><input type="hidden" name="_back" value="' . esc_url( $back ) . '">'
					. wp_nonce_field( 'asem_event_request_approve_group', '_wpnonce', true, false ) . '<input type="hidden" name="group" value="' . esc_attr( $gk ) . '"><input type="hidden" name="activity_id" value="' . (int) $activity_id . '"><input type="hidden" name="activity_id" value="' . (int) $activity_id . '"><button class="button button-small button-primary">Approva tutte</button></form></li>';
			}
			$asker = ! empty( $r['booked_by'] ) ? Plugin::people()->get( (int) $r['booked_by'] ) : null;
			$h    .= '<li><strong>' . esc_html( implode( ', ', $r['names'] ) ) . '</strong> <span class="description">(' . ( $course ? '' : (int) $r['seats'] . ( 1 === (int) $r['seats'] ? ' posto, ' : ' posti, ' ) ) . esc_html( ( $asker ? 'chiesta da ' . trim( $asker['first_name'] . ' ' . $asker['last_name'] ) . ', ' : '' ) . mysql2date( 'd/m H:i', $r['created_at'] ) ) . ')</span> '
				. ( $r['members'] ? '' : self::admin_form( 'asem_event_request_approve', (int) $r['id'], $back, 'Approva' ) . ' ' ) . self::admin_form( 'asem_event_request_reject', (int) $r['id'], $back, 'Rifiuta' )
				. ( $r['members'] ? '<br><span class="description">' . esc_html( 'Attenzione: il codice fiscale è quello del socio ' . implode( ', ', $r['members'] ) . ': non si può prenotare come ospite. Rifiuta la richiesta (chi l\'ha inviata riceve il normale messaggio di rifiuto) o contatta il socio.' ) . '</span>' : '' )
				. ( $r['differs'] ? '<br><span class="description">' . esc_html( 'Attenzione: il codice fiscale è già in anagrafica con altri dati (' . implode( ', ', $r['differs'] ) . '). Approvando si usa la scheda esistente.' ) . '</span>' : '' ) . '</li>';
		}
		return $h . '</ul></div>';
	}

	private static function admin_form( string $action, int $id, string $back, string $label ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"><input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="_back" value="' . esc_url( $back ) . '">'
			. wp_nonce_field( $action, '_wpnonce', true, false ) . '<input type="hidden" name="id" value="' . (int) $id . '"><button class="button button-small">' . esc_html( $label ) . '</button></form>';
	}
}
