<?php
namespace AssociazioneSemplice\Frontend;

use AssociazioneSemplice\Access;
use AssociazioneSemplice\Admin\SignatureActions;
use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\AttestatoDownload;
use AssociazioneSemplice\BoardRole;
use AssociazioneSemplice\Csrf;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\FileCrypt;
use AssociazioneSemplice\FileCryptError;
use AssociazioneSemplice\FileKey;
use AssociazioneSemplice\Guardians;
use AssociazioneSemplice\MemberThrottle;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\PrivateFiles;
use AssociazioneSemplice\ProBoot;
use AssociazioneSemplice\SignatureImage;
use AssociazioneSemplice\Signatures;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/**
 * Area soci degli attestati di partecipazione (Pro): l'elenco dei corsi e degli eventi con l'attestato acceso (della persona e dei minori di cui è
 * responsabile), con «Scarica l'attestato» o il motivo per cui non c'è ancora; e «La mia firma» per chi firma gli attestati di almeno un'attività.
 *
 * La firma si carica in due passi: il file va alla pagina stessa, che lo sistema e tiene l'anteprima cifrata per pochi minuti (la firma vera non
 * cambia); «Conferma» la sistema di nuovo e la salva cifrata. Le immagini arrivano al browser da un gestore che manda solo la firma di chi è
 * collegato: l'indirizzo non contiene mai la firma né il percorso del file. (Un'immagine «data:» non si può usare: l'area soci passa da wp_kses.)
 */
final class AttestatiFront {

	const SECTION      = 'attestati';
	const SECTION_SIGN = 'firma';

	/** Azione del primo passo (anteprima nella pagina stessa): solo il codice di sicurezza, nessun gestore di admin-post. */
	const PREVIEW = 'asem_front_signature_preview';

	/** Gestore delle immagini della firma della persona collegata (salvata o anteprima). */
	const IMAGE = 'asem_front_signature_image';

	/** Secondi in cui l'anteprima resta, cifrata, in attesa della conferma. */
	const PREVIEW_TTL = 900;

	/** @var array|null esito del primo passo in questa richiesta (si calcola una volta sola) */
	private static $preview = null;

	public static function register(): void {
		add_filter( 'asem_my_sections', array( __CLASS__, 'my_sections' ), 25 );
		add_filter( 'asem_area_section', array( __CLASS__, 'area_section' ), 25, 3 );
		add_filter(
			'asem_admin_post_classes', // scarico del PDF: la classe si carica solo quando lo si chiede
			function ( $map ) {
				return (array) $map + array( AttestatoDownload::ACTION => 'AttestatoDownload' );
			}
		);
		if ( ProBoot::handlers_needed( 'asem_front_' ) ) {
			Actions::add_handler( 'asem_front_signature_save', array( __CLASS__, 'do_signature_save' ) );
			Actions::add_handler( 'asem_front_signature_delete', array( __CLASS__, 'do_signature_delete' ) );
			Actions::add_handler( 'asem_front_signature_cancel', array( __CLASS__, 'do_signature_cancel' ) );
			add_action( 'admin_post_' . self::IMAGE, array( __CLASS__, 'handle_image' ) );
			add_action( 'admin_post_nopriv_' . self::IMAGE, Csrf::nopriv( array( __CLASS__, 'handle_image' ), array( Csrf::class, 'to_login' ) ) );
		}
	}

	// ---------- Sezioni ----------

	/** Gli attestati dopo le attività; la firma dopo il profilo. */
	public static function my_sections( array $sections ): array {
		if ( ! Edition::has( 'attestati' ) ) {
			return $sections;
		}
		$out = array();
		foreach ( $sections as $s ) {
			$out[] = $s;
			if ( 'attivita' === $s ) {
				$out[] = self::SECTION;
			} elseif ( 'profilo' === $s ) {
				$out[] = self::SECTION_SIGN;
			}
		}
		return $out;
	}

	/** @param mixed $html */
	public static function area_section( $html, string $key, array $p ) {
		if ( ! Edition::has( 'attestati' ) ) {
			return $html;
		}
		if ( self::SECTION === $key ) {
			return self::section( $p );
		}
		if ( self::SECTION_SIGN === $key ) {
			return self::section_signature( $p );
		}
		return $html;
	}

	/**
	 * Attività (corsi ed eventi) di una persona: quelle a cui è iscritta e quelle in cui ha prenotato una data.
	 *
	 * @return int[]
	 */
	private static function activity_ids( int $person_id ): array {
		$db  = Db::db();
		$ids = $db->get_col( $db->prepare( 'SELECT DISTINCT activity_id FROM ' . Db::t( 'enrollments' ) . ' WHERE person_id = %d', $person_id ) ) ?: array();
		$ev  = $db->get_col( $db->prepare( 'SELECT DISTINCT s.activity_id FROM ' . Db::t( 'bookings' ) . ' b JOIN ' . Db::t( 'sessions' ) . ' s ON s.id = b.session_id WHERE b.person_id = %d', $person_id ) ) ?: array();
		return array_values( array_unique( array_map( 'intval', array_merge( $ids, $ev ) ) ) );
	}

	/**
	 * Le righe della sezione: per ogni persona (chi è collegato e i minori di cui è responsabile) e ogni sua attività con l'attestato acceso,
	 * l'esito del calcolo e il motivo se non si può ancora scaricare.
	 *
	 * @return array[] activity_id, person_id, activity, person, outcome (null se non è nel registro presenze), reason ('' = si scarica), minor
	 */
	public static function rows( array $p ): array {
		$people = array( $p );
		foreach ( Guardians::dependents_of( (int) $p['id'] ) as $m ) {
			$people[] = $m;
		}
		$out = array();
		foreach ( $people as $who ) {
			$pid = (int) $who['id'];
			foreach ( array_keys( Attestati::enabled_among( self::activity_ids( $pid ) ) ) as $aid ) {
				$a = Plugin::activities()->get( (int) $aid );
				if ( ! $a || ! empty( $a['deleted_at'] ) ) {
					continue;
				}
				try {
					$o = Attestati::for_person( (int) $aid, $pid );
				} catch ( \InvalidArgumentException $e ) {
					continue;
				}
				$out[] = array(
					'activity_id' => (int) $aid,
					'person_id'   => $pid,
					'activity'    => $a,
					'person'      => $who,
					'outcome'     => $o,
					'reason'      => Attestati::reason_not_eligible( $o ),
					'minor'       => $pid !== (int) $p['id'],
				);
			}
		}
		return $out;
	}

	/** Sezione «Attestati di partecipazione». Vuota se nessuna attività della persona (o dei suoi minori) rilascia l'attestato. */
	public static function section( array $p ): string {
		$rows = self::rows( $p );
		if ( ! $rows ) {
			return '';
		}
		$html = '<section class="asemf-section" id="asemf-attestati"><h3>' . esc_html( Texts::t( 'Attestati di partecipazione' ) ) . '</h3><ul class="asemf-list">';
		foreach ( $rows as $r ) {
			$o     = $r['outcome'];
			$small = array();
			if ( $r['minor'] ) {
				$small[] = trim( $r['person']['first_name'] . ' ' . $r['person']['last_name'] );
			}
			if ( $o && $o['totale'] > 0 ) {
				$small[] = Texts::t( 'Presenze: {presenze} su {totale}', array( 'presenze' => (int) $o['presenze'], 'totale' => (int) $o['totale'] ) );
			}
			$html .= '<li><div><strong>' . esc_html( (string) $r['activity']['name'] ) . '</strong>'
				. ( $small ? '<div class="asemf-small">' . esc_html( implode( ' · ', $small ) ) . '</div>' : '' ) . '</div><div class="asemf-manage">';
			if ( '' === $r['reason'] ) {
				$html .= '<a class="asemf-btn wp-element-button" target="_blank" rel="noopener" href="' . esc_url( AttestatoDownload::url( $r['activity_id'], $r['person_id'] ) ) . '">' . esc_html( Texts::t( 'Scarica l\'attestato' ) ) . '</a>';
			} else {
				$html .= '<div class="asemf-small asemf-muted">' . esc_html( $r['reason'] ) . '</div>';
			}
			$html .= '</div></li>';
		}
		return $html . '</ul></section>';
	}

	// ---------- La mia firma ----------

	/** La persona firma gli attestati di almeno un'attività che li rilascia (come presidente, istruttore o responsabile)? */
	public static function is_signer( int $person_id ): bool {
		if ( $person_id <= 0 ) {
			return false;
		}
		$db   = Db::db();
		$tbl  = Db::t( Attestati::TABLE_ACTIVITIES );
		$pres = Attestati::president();
		if ( $pres && (int) $pres['id'] === $person_id && $db->get_var( "SELECT COUNT(*) FROM $tbl WHERE enabled = 1 AND signers IN ('president','both')" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- nessun valore esterno, solo il nome di tabella del plugin
			return true;
		}
		// Chi firma come responsabile è l'istruttore o la persona scelta: si guardano solo quelle attività (poche), non tutte.
		$on = $db->get_col( $db->prepare( "SELECT s.activity_id FROM $tbl s JOIN " . Db::t( 'activities' ) . " a ON a.id = s.activity_id AND a.deleted_at IS NULL WHERE s.enabled = 1 AND s.signers IN ('staff','both') AND ( a.instructor_person_id = %d OR s.signer_person_id = %d )", $person_id, $person_id ) ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nomi di tabella del plugin
		foreach ( array_map( 'intval', $on ) as $aid ) {
			foreach ( Attestati::signers( $aid ) as $s ) {
				if ( (int) $s['person_id'] === $person_id ) {
					return true;
				}
			}
		}
		return false;
	}


	// ---------- Anteprima e immagini ----------

	/**
	 * L'anteprima resta qui tra il primo passo e «Conferma»: un transient per persona (solo la sua chiave), con dentro l'immagine cifrata e un codice
	 * casuale dell'anteprima. Scade da sola dopo {@see PREVIEW_TTL}; si toglie alla conferma e ad «Annulla». Non diventa mai un file.
	 */
	private static function preview_key( int $person_id ): string {
		return 'asem_sig_preview_' . $person_id;
	}

	/**
	 * Tiene l'anteprima di una persona, sempre cifrata con la chiave dei file riservati (mai in chiaro).
	 *
	 * @return string il codice casuale dell'anteprima: serve all'immagine, a «Conferma» e ad «Annulla»
	 * @throws \InvalidArgumentException se il server non può cifrare
	 */
	public static function preview_store( int $person_id, string $png ): string {
		if ( 'encrypt' !== FileKey::mode() ) {
			throw new \InvalidArgumentException( Texts::t( 'La firma non è stata salvata: questo server non ha la libreria di cifratura (sodium) e la firma non si salva in chiaro. Chiedi a chi gestisce il server di attivare l\'estensione sodium di PHP.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$enc = PrivateFiles::field_encrypt( Signatures::TABLE, 'preview', $person_id, base64_encode( $png ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- immagine cifrata subito dopo
		if ( ! FileCrypt::is_field( $enc ) ) {
			throw new \InvalidArgumentException( Texts::t( 'La firma non è stata salvata: riprova.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$token = wp_generate_password( 32, false );
		set_transient( self::preview_key( $person_id ), array( 'token' => hash( 'sha256', $token ), 'enc' => $enc, 'until' => time() + self::PREVIEW_TTL ), self::PREVIEW_TTL );
		return $token;
	}

	/** Il PNG dell'anteprima di una persona, solo con il suo codice ('' se non c'è, è scaduta, il codice è sbagliato o non si apre). */
	public static function preview_bytes( int $person_id, string $token ): string {
		$v = get_transient( self::preview_key( $person_id ) );
		if ( ! is_array( $v ) || '' === $token || ! hash_equals( (string) ( $v['token'] ?? '' ), hash( 'sha256', $token ) ) || (int) ( $v['until'] ?? 0 ) < time() ) {
			return '';
		}
		$enc = (string) ( $v['enc'] ?? '' );
		if ( ! FileCrypt::is_field( $enc ) ) {
			return '';
		}
		try {
			$b64 = PrivateFiles::field_decrypt( Signatures::TABLE, 'preview', $person_id, $enc );
		} catch ( FileCryptError $e ) {
			return '';
		}
		$png = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- l'immagine dell'anteprima, appena decifrata
		return is_string( $png ) && SignatureImage::is_png( $png ) ? $png : '';
	}

	/** C'è un'anteprima in attesa per questa persona? (qualunque codice) */
	public static function preview_pending( int $person_id ): bool {
		return is_array( get_transient( self::preview_key( $person_id ) ) );
	}

	public static function preview_forget( int $person_id ): void {
		delete_transient( self::preview_key( $person_id ) );
	}

	/**
	 * Indirizzo dell'immagine della firma della persona collegata ('saved' o 'preview', con il codice dell'anteprima): ha il codice di sicurezza della
	 * sessione e mai il file né la firma. L'anteprima risponde solo alla stessa persona, con il codice giusto, entro {@see PREVIEW_TTL}.
	 */
	public static function image_url( string $which, string $token = '' ): string {
		$args = array( 'action' => self::IMAGE, 'which' => 'preview' === $which ? 'preview' : 'saved', 't' => time() );
		if ( 'preview' === $which ) {
			$args['k'] = $token;
		}
		return Csrf::url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::IMAGE );
	}

	/** Il PNG da mandare al browser: sempre e solo quello della persona collegata. */
	public static function image_bytes( string $which, string $token = '' ): string {
		$me = Access::current_person();
		if ( ! $me || ! Edition::has( 'attestati' ) ) {
			return '';
		}
		return 'preview' === $which ? self::preview_bytes( (int) $me['id'], $token ) : Signatures::bytes( (int) $me['id'] );
	}

	public static function handle_image(): void {
		Csrf::check( self::IMAGE );
		$which = isset( $_GET['which'] ) ? sanitize_key( wp_unslash( $_GET['which'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- codice controllato sopra
		$token = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- codice controllato sopra
		$png   = self::image_bytes( $which, $token );
		if ( '' === $png ) {
			wp_die( '', '', array( 'response' => 404 ) );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: image/png' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="firma.png"' );
		header( 'Content-Length: ' . strlen( $png ) );
		echo $png; // phpcs:ignore WordPress.Security.EscapeOutput -- immagine PNG
		exit;
	}

	/** Un'immagine della firma, su fondo bianco o a scacchi (per vedere che lo sfondo è trasparente). */
	private static function img( string $which, string $bg, string $token = '' ): string {
		$checker = 'background-color:#fff;background-image:linear-gradient(45deg,#d9d9d9 25%,transparent 25%),linear-gradient(-45deg,#d9d9d9 25%,transparent 25%),linear-gradient(45deg,transparent 75%,#d9d9d9 75%),linear-gradient(-45deg,transparent 75%,#d9d9d9 75%);background-size:16px 16px;background-position:0 0,0 8px,8px -8px,-8px 0';
		$style   = 'display:block;width:100%;height:auto;padding:8px;border:1px solid #ccc;border-radius:4px;box-sizing:border-box;' . ( 'checker' === $bg ? $checker : 'background:#fff' );
		return '<figure class="asemf-sig" style="margin:0 0 12px;flex:1 1 220px;max-width:340px"><img src="' . esc_url( self::image_url( $which, $token ) ) . '" alt="' . esc_attr( Texts::t( 'La firma' ) ) . '" style="' . esc_attr( $style ) . '">'
			. '<figcaption class="asemf-small asemf-muted">' . esc_html( 'checker' === $bg ? Texts::t( 'Su fondo trasparente' ) : Texts::t( 'Su fondo bianco' ) ) . '</figcaption></figure>';
	}

	/** Le due anteprime affiancate (una sotto l'altra sul telefono). */
	private static function previews( string $which, string $token = '' ): string {
		return '<div style="display:flex;flex-wrap:wrap;gap:12px">' . self::img( $which, 'white', $token ) . self::img( $which, 'checker', $token ) . '</div>';
	}

	/**
	 * Primo passo: il file arriva alla pagina stessa (modulo con il codice di sicurezza), si sistema e l'anteprima si tiene cifrata per poco.
	 * La firma vera non cambia finché non si conferma.
	 *
	 * @return array{token?:string,err?:string}|null null se questa richiesta non è il primo passo
	 */
	private static function preview_request( int $person_id ): ?array {
		if ( null !== self::$preview ) {
			return self::$preview;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method || empty( $_POST['asem_sig_step'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- il codice si controlla subito sotto
			return null;
		}
		$token = isset( $_POST[ Csrf::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ Csrf::FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- è proprio il controllo del codice
		if ( ! Csrf::verify( $token, self::PREVIEW ) ) {
			self::$preview = array( 'err' => Texts::t( 'Il link che hai seguito è scaduto. Torna indietro, ricarica la pagina e riprova.' ) );
			return self::$preview;
		}
		try {
			self::signer_actor();
			MemberThrottle::hit( 'profile', $person_id, 'member_profile_per_10min' );
			$file          = isset( $_FILES['asem_signature'] ) && is_array( $_FILES['asem_signature'] ) ? $_FILES['asem_signature'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- file caricato: lo controlla Signatures::process_upload(); codice controllato sopra
			self::$preview = array( 'token' => self::preview_store( $person_id, Signatures::process_upload( $file )['png'] ) ); // in memoria: nessun file
		} catch ( \InvalidArgumentException $e ) {
			self::$preview = array( 'err' => $e->getMessage() );
		}
		return self::$preview;
	}

	/** Sezione «La mia firma»: per chi firma gli attestati di almeno un'attività (o ha già una firma, per poterla togliere). */
	public static function section_signature( array $p ): string {
		$pid = (int) $p['id'];
		$has = Signatures::has( $pid );
		if ( ! $has && ! self::is_signer( $pid ) ) {
			return '';
		}
		$html  = '<section class="asemf-section" id="asemf-firma"><h3>' . esc_html( Texts::t( 'La mia firma' ) ) . '</h3>';
		$html .= '<p>' . esc_html( Texts::t( 'La tua firma compare sugli attestati di partecipazione dei corsi e degli eventi che firmi.' ) ) . '</p>';
		$step  = self::preview_request( $pid );
		if ( $step && isset( $step['token'] ) ) {
			$k     = Views::hidden( 'k', $step['token'] );
			$html .= '<p><strong>' . esc_html( Texts::t( 'Anteprima: controlla che la firma sia intera e ben leggibile, poi conferma.' ) ) . '</strong></p>' . self::previews( 'preview', $step['token'] );
			$html .= '<div class="asemf-manage">' . Views::form( 'asem_front_signature_save', $k, Texts::t( 'Conferma' ), false, 'asemf-inline' )
				. ' ' . Views::form( 'asem_front_signature_cancel', $k, Texts::t( 'Annulla' ), false, 'asemf-inline' ) . '</div>';
			return $html . '</section>';
		}
		if ( $step && isset( $step['err'] ) ) {
			$html .= '<div class="asemf-notice asemf-err" role="alert">' . esc_html( $step['err'] ) . '</div>';
		}
		if ( $has ) {
			$html .= '<p class="asemf-small">' . esc_html( Texts::t( 'La tua firma attuale:' ) ) . '</p>' . self::previews( 'saved' );
			$html .= Views::form( 'asem_front_signature_delete', '', Texts::t( 'Elimina la firma' ), Texts::t( 'Eliminare la firma? Sugli attestati resterà la riga vuota con il tuo nome.' ), 'asemf-inline' );
		} else {
			$html .= '<p class="asemf-small asemf-muted">' . esc_html( Texts::t( 'Non hai ancora caricato la firma: sugli attestati resta la riga vuota con il tuo nome.' ) ) . '</p>';
		}
		$html .= '<form class="asemf-form" method="post" enctype="multipart/form-data" action="' . esc_url( Restrict::current_url() ) . '#asemf-firma">'
			. '<input type="hidden" name="asem_sig_step" value="1">' . Csrf::field( self::PREVIEW )
			. '<p class="asemf-small">' . esc_html( Texts::t( 'Firma in nero su foglio bianco, ben illuminata; va bene anche una foto dal telefono: il programma taglia i margini e toglie lo sfondo.' ) ) . '</p>'
			. '<label>' . esc_html( $has ? Texts::t( 'Nuova immagine della firma (JPG o PNG, al massimo 5 MB)' ) : Texts::t( 'Immagine della firma (JPG o PNG, al massimo 5 MB)' ) )
			. ' <input type="file" name="asem_signature" accept="image/jpeg,image/png" required></label> '
			. '<button type="submit" class="asemf-btn wp-element-button">' . esc_html( Texts::t( 'Carica e guarda l\'anteprima' ) ) . '</button></form>';
		return $html . '</section>';
	}

	// ---------- Azioni ----------

	/**
	 * La persona collegata, se può cambiare la propria firma: deve firmare almeno un'attività (oppure averne già una da togliere), e vale la regola
	 * della scheda della persona ({@see \AssociazioneSemplice\Admin\SignatureActions::can_change()}): la firma del presidente o del vicepresidente la
	 * cambiano gli amministratori e il presidente o il vicepresidente in carica. Qui la persona è sempre sé stessa: un presidente o vicepresidente
	 * cambia la propria firma da «La mia firma» perché è lui l'ufficiale.
	 */
	private static function signer_actor(): array {
		if ( ! Edition::has( 'attestati' ) ) {
			throw new \InvalidArgumentException( Edition::missing_message( 'attestati' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$me  = Actions::actor();
		$pid = (int) $me['id'];
		if ( ! Signatures::has( $pid ) && ! self::is_signer( $pid ) ) {
			throw new \InvalidArgumentException( Texts::t( 'La firma serve solo a chi firma gli attestati di un corso o di un evento.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$officer = in_array( (string) ( $me['board_role'] ?? '' ), array( BoardRole::PRESIDENT, BoardRole::VICE_PRESIDENT ), true );
		if ( ! $officer && ! SignatureActions::can_change( $pid ) ) {
			throw new \InvalidArgumentException( Texts::t( SignatureActions::OFFICERS_NOTE ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return $me;
	}

	/** Secondo passo: «Conferma». L'anteprima (con il suo codice) si sistema di nuovo qui, si salva come firma e si toglie. */
	public static function do_signature_save( array $post ): string {
		$me  = self::signer_actor();
		$pid = (int) $me['id'];
		MemberThrottle::hit( 'profile', $pid, 'member_profile_per_10min' );
		$raw = self::preview_bytes( $pid, (string) ( $post['k'] ?? '' ) );
		if ( '' === $raw ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'anteprima è scaduta: carica di nuovo l\'immagine della firma.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		self::preview_forget( $pid );
		Signatures::save_png( $pid, Signatures::process( $raw )['png'], Attestati::BY_MEMBER );
		return Texts::t( 'Firma salvata: da ora compare sugli attestati.' );
	}

	/** «Annulla» dell'anteprima: l'immagine cifrata si toglie subito, la firma vera resta com'era. */
	public static function do_signature_cancel( array $post ): string {
		unset( $post );
		$me = Actions::actor();
		self::preview_forget( (int) $me['id'] );
		return Texts::t( 'Anteprima annullata: la firma non è cambiata.' );
	}

	public static function do_signature_delete( array $post ): string {
		unset( $post );
		$me = self::signer_actor();
		MemberThrottle::hit( 'profile', (int) $me['id'], 'member_profile_per_10min' );
		self::preview_forget( (int) $me['id'] );
		if ( ! Signatures::delete( (int) $me['id'], Attestati::BY_MEMBER ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Non c\'è nessuna firma da eliminare.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return Texts::t( 'Firma eliminata: sugli attestati resta la riga vuota con il tuo nome.' );
	}
}
