<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Pagina pubblica di eventi e corsi: un contenuto WordPress («Evento sul sito») per ogni evento o corso creato in Associazione Semplice.
 *
 * - Il collegamento è **obbligatorio e univoco**: il contenuto nasce da solo quando si crea l'attività (e per quelle già esistenti la prima volta
 *   che si apre l'amministrazione), non si può creare a mano né eliminare finché l'attività esiste, e non si può collegare ad altro.
 * - Date, orari, luogo, contributo e posti **non si copiano**: la pagina li legge dall'attività a ogni visualizzazione.
 * - Si scrivono nel contenuto solo ciò che non sta nell'attività: descrizione, locandina (immagine in evidenza), riassunto e categorie.
 * - La prenotazione usa le stesse regole e lo stesso modulo dell'area soci.
 */
final class PublicEvents {

	const POST_TYPE = 'asem_evento';
	const TAXONOMY  = 'asem_evento_cat';
	const NO_DATES  = 'Date da definire'; // cosa dice {@see PublicEvents::when_text()} di un corso senza giorni né orari
	const META      = '_asem_activity_id';
	const OPT_DONE  = 'asem_public_events_backfill';
	const OPT_FLUSH = 'asem_public_events_rewrite';

	/** Impostazioni di prenotazione dell'evento (campi della pagina). */
	const OPT_GUESTS    = '_asem_ev_guests';
	const OPT_APPROVAL  = '_asem_ev_approval';
	const OPT_MAX_SEATS = '_asem_ev_max_seats';
	const OPT_HIDE_CANC = '_asem_ev_hide_cancelled';

	/** Contatti per le informazioni di quell'evento (può occuparsene qualcuno esterno): email e telefono/WhatsApp. */
	const META_EMAIL = '_asem_contact_email';
	const META_PHONE = '_asem_contact_phone';

	/**
	 * Contatti mostrati nella pagina dell'evento. Email: quella scelta per l'evento (anche vuota = nessuna), altrimenti di chi ha creato la pagina,
	 * e solo per le pagine vecchie senza autore con email quella della segreteria. Telefono: quello dell'evento (vuoto = nessuno), altrimenti
	 * quello della segreteria (pagine create prima di questa impostazione).
	 *
	 * @return array{email:string,phone:string}
	 */
	public static function contacts( int $post_id ): array {
		$email = '';
		if ( $post_id && metadata_exists( 'post', $post_id, self::META_EMAIL ) ) {
			$email = (string) sanitize_email( (string) get_post_meta( $post_id, self::META_EMAIL, true ) );
		} else {
			$post   = $post_id ? get_post( $post_id ) : null;
			$author = $post && (int) $post->post_author > 0 ? get_userdata( (int) $post->post_author ) : false;
			$email  = $author && is_email( (string) $author->user_email ) ? (string) $author->user_email : (string) Applications::notify_email();
		}
		$phone = '';
		if ( $post_id && metadata_exists( 'post', $post_id, self::META_PHONE ) ) {
			$phone = trim( (string) get_post_meta( $post_id, self::META_PHONE, true ) );
		} else {
			$phone = trim( (string) Settings::get( 'secretary_phone' ) );
		}
		return array(
			'email' => $email,
			'phone' => Phone::is_valid( $phone ) ? $phone : '',
		);
	}

	/**
	 * Come si prenota questo evento dal sito.
	 *
	 * @return array{guests:bool,approval:bool,max_seats:int,hide_cancelled:bool} ospiti ammessi (predefinito sì), richiesta con approvazione (predefinito no),
	 *         posti per richiesta (0 = nessun limite), pagina nascosta se l'evento è annullato (predefinito no: resta con l'avviso)
	 */
	public static function options( int $activity_id ): array {
		$pid = self::post_of( $activity_id );
		$get = function ( string $k ) use ( $pid ) {
			return $pid ? (string) get_post_meta( $pid, $k, true ) : '';
		};
		return array(
			'guests'         => '0' !== $get( self::OPT_GUESTS ),
			'approval'       => '1' === $get( self::OPT_APPROVAL ),
			'max_seats'      => max( 0, min( 50, (int) $get( self::OPT_MAX_SEATS ) ) ),
			'hide_cancelled' => '1' === $get( self::OPT_HIDE_CANC ),
		);
	}

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_types' ) );
		add_action( 'asem_activity_created', array( __CLASS__, 'ensure' ) );
		add_action( 'asem_activity_updated', array( __CLASS__, 'activity_updated' ), 10, 2 );
		add_action( 'asem_activity_deleted', array( __CLASS__, 'activity_deleted' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'protect' ), 10, 4 );
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_caps' ), 10, 4 );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 20 );
		add_filter( 'post_thumbnail_html', array( __CLASS__, 'hide_theme_poster' ), 10, 2 );
		add_filter( 'render_block', array( __CLASS__, 'hide_theme_poster_block' ), 10, 2 );
		add_action( 'wp_head', array( __CLASS__, 'structured_data' ) );
		add_action( 'wp_head', array( __CLASS__, 'social_meta' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_ics' ) );
		add_action( 'wp_ajax_asem_event_slot', array( __CLASS__, 'ajax_slot' ) );
		add_action( 'wp_ajax_nopriv_asem_event_slot', array( __CLASS__, 'ajax_slot' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_hide_cancelled' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// la conferma della prenotazione dei non soci (link dell'email) la smista Frontend\Front::links(): la classe si carica solo con quel link
		PageCache::register(); // copie delle parti pubbliche, svuotate a ogni cambio dei dati
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'save_options' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'backfill' ) );
			add_action( 'add_meta_boxes_' . self::POST_TYPE, array( __CLASS__, 'meta_box' ) );
			add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
			add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
			add_filter( 'enter_title_here', array( __CLASS__, 'title_hint' ), 10, 2 );
		}
	}

	/** Base degli indirizzi (modificabile con il filtro). */
	public static function slug(): string {
		$s = sanitize_title( (string) apply_filters( 'asem_public_event_slug', 'eventi' ) );
		return '' !== $s ? $s : 'eventi';
	}

	public static function register_types(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'               => 'Eventi sul sito',
					'singular_name'      => 'Evento sul sito',
					'menu_name'          => 'Eventi sul sito',
					'edit_item'          => 'Modifica la pagina dell\'evento',
					'view_item'          => 'Vedi la pagina',
					'search_items'       => 'Cerca eventi',
					'not_found'          => 'Nessuna pagina: nascono da sole quando crei un evento o un corso in Associazione Semplice.',
					'all_items'          => 'Tutti gli eventi sul sito',
					'featured_image'     => 'Locandina',
					'set_featured_image' => 'Scegli la locandina',
					'remove_featured_image' => 'Togli la locandina',
					'use_featured_image' => 'Usa come locandina',
				),
				'public'              => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'menu_position'       => 31,
				'menu_icon'           => 'dashicons-calendar-alt',
				'show_in_rest'        => true,
				'has_archive'         => false,
				'exclude_from_search' => false,
				'supports'            => array( 'title', 'editor', 'thumbnail', 'excerpt' ),
				'rewrite'             => array( 'slug' => self::slug(), 'with_front' => false ),
				'capability_type'     => array( 'asem_evento', 'asem_eventi' ), // permessi propri: non toccano gli articoli
				'map_meta_cap'        => true,
				'capabilities'        => array( 'create_posts' => 'do_not_allow' ), // si creano solo dall'attività
			)
		);
		register_taxonomy(
			self::TAXONOMY,
			array( self::POST_TYPE ),
			array(
				'labels'       => array( 'name' => 'Categorie degli eventi', 'singular_name' => 'Categoria', 'menu_name' => 'Categorie' ),
				'public'       => true,
				'hierarchical' => true,
				'capabilities' => array( 'manage_terms' => Plugin::CAP_OPS, 'edit_terms' => Plugin::CAP_OPS, 'delete_terms' => Plugin::CAP_OPS, 'assign_terms' => Plugin::CAP_OPS ),
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => self::slug() . '/categoria', 'with_front' => false ),
			)
		);
		register_post_meta(
			self::POST_TYPE,
			self::META,
			array( 'type' => 'integer', 'single' => true, 'show_in_rest' => false, 'auth_callback' => '__return_false' )
		);
		if ( '1' !== (string) BootState::get( 'events_rewrite', self::OPT_FLUSH, '' ) ) { // indirizzi nuovi: si ricaricano una volta
			flush_rewrite_rules( false );
			BootState::set( 'events_rewrite', '1' );
		}
	}

	// ---------- Collegamento con l'attività ----------

	/** Id dell'attività collegata a un contenuto (0 se non c'è). */
	public static function activity_of( int $post_id ): int {
		return (int) get_post_meta( $post_id, self::META, true );
	}

	/** Pagina con l'elenco degli eventi: quella guidata, oppure una pagina pubblicata che contiene lo shortcode (vuoto se non c'è). */
	public static function list_page_url(): string {
		$id = (int) ( Pages::existing()['eventi'] ?? 0 );
		if ( ! $id ) {
			$found = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => 'associazionesemplice_eventi', 'numberposts' => 1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
			$id    = $found ? (int) $found[0] : 0;
		}
		return $id ? (string) get_permalink( $id ) : '';
	}

	/** Indirizzo della pagina pubblica dell'attività, se è pubblicata (altrimenti vuoto). */
	public static function page_url( int $activity_id ): string {
		$id = self::post_of( $activity_id );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	/** Locandina della pagina pubblicata (immagine già escapata, vuoto se manca). */
	public static function poster( int $activity_id, string $size = 'medium' ): string {
		$id = self::post_of( $activity_id );
		return $id && 'publish' === get_post_status( $id ) && has_post_thumbnail( $id ) ? wp_get_attachment_image( (int) get_post_thumbnail_id( $id ), $size ) : '';
	}

	/** Contenuto collegato a un'attività, anche nel cestino (0 se non c'è). */
	public static function post_of( int $activity_id ): int {
		$wpdb = Db::db();
		if ( RequestMemo::has( 'event_post_of', $activity_id ) ) { // già cercato in questa richiesta: la memoria si svuota da sola a ogni scrittura su contenuti e meta
			return (int) RequestMemo::get( 'event_post_of', $activity_id );
		}
		return (int) RequestMemo::put( 'event_post_of', $activity_id, self::find_post_of( $activity_id ), array( $wpdb->posts, $wpdb->postmeta ) );
	}

	/**
	 * Cerca in una volta sola il contenuto collegato a più attività (stessa scelta di {@see PublicEvents::post_of()}: il più vecchio, anche nel cestino)
	 * e prepara in memoria stato e immagine in evidenza dei contenuti trovati: l'elenco pubblico non fa più una ricerca per attività.
	 *
	 * @param int[] $activity_ids
	 */
	public static function prime_posts( array $activity_ids ): void {
		$wpdb = Db::db();
		$todo = array();
		foreach ( $activity_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! RequestMemo::has( 'event_post_of', $id ) ) {
				$todo[ $id ] = $id;
			}
		}
		if ( count( $todo ) < 2 ) { // una sola: basta la ricerca di sempre
			return;
		}
		$in    = implode( ',', array_fill( 0, count( $todo ), '%s' ) ); // testo come in get_posts(): stesso confronto di prima
		$args  = array_merge( array( self::META, self::POST_TYPE ), array_map( 'strval', array_values( $todo ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT m.meta_value AS activity, MIN(p.ID) AS post FROM ' . $wpdb->postmeta . ' m JOIN ' . $wpdb->posts . " p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s AND p.post_status IN ('publish','draft','pending','private','future','trash') AND m.meta_value IN ($in) GROUP BY m.meta_value", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- segnaposto generati, nomi di tabella di WordPress
		$found = array();
		foreach ( (array) $rows as $r ) {
			$found[ (string) $r['activity'] ] = (int) $r['post'];
		}
		foreach ( $todo as $id ) {
			RequestMemo::put( 'event_post_of', $id, $found[ (string) $id ] ?? 0, array( $wpdb->posts, $wpdb->postmeta ) );
		}
		if ( $found ) { // contenuti e meta in memoria con due ricerche in tutto
			get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ), 'include' => array_values( array_unique( $found ) ), 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
		}
	}

	/** Id delle attività (tra quelle indicate) che hanno già un contenuto collegato, anche nel cestino: una sola query. @return array<int,true> */
	private static function activities_with_page( array $activity_ids ): array {
		$wpdb = Db::db();
		$out  = array();
		if ( ! $activity_ids ) {
			return $out;
		}
		$in   = implode( ',', array_fill( 0, count( $activity_ids ), '%s' ) ); // testo come in get_posts(): stesso confronto di prima
		$args = array_merge( array( self::META, self::POST_TYPE ), array_map( 'strval', $activity_ids ) );
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT m.meta_value FROM ' . $wpdb->postmeta . ' m JOIN ' . $wpdb->posts . " p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s AND p.post_status IN ('publish','draft','pending','private','future','trash') AND m.meta_value IN ($in)", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- segnaposto generati, nomi di tabella di WordPress
		foreach ( (array) $rows as $v ) {
			$out[ (int) $v ] = true;
		}
		return $out;
	}

	private static function find_post_of( int $activity_id ): int {
		$ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $activity_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'numberposts'      => 5,
				'fields'           => 'ids',
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** Crea (o riprende) il contenuto dell'attività: uno solo, in bozza finché non lo pubblichi. */
	public static function ensure( $activity_id ): int {
		$activity_id = (int) $activity_id;
		$a           = $activity_id > 0 ? Plugin::activities()->get( $activity_id ) : null;
		if ( ! $a || ! ActivityKind::is_valid( (string) $a['kind'] ) ) {
			return 0;
		}
		$lock = 'asem_pe_lock_' . $activity_id;
		if ( ! add_option( $lock, (string) time(), '', false ) ) { // blocco atomico: due richieste insieme non fanno due pagine
			if ( (int) get_option( $lock, 0 ) < time() - 60 ) {
				delete_option( $lock );
			}
			return self::post_of( $activity_id );
		}
		try {
			$id = self::post_of( $activity_id );
			if ( $id ) {
				if ( 'trash' === get_post_status( $id ) ) {
					wp_untrash_post( $id );
				}
				return $id;
			}
			$meta  = array( self::META => $activity_id );
			$me    = wp_get_current_user();
			$phone = trim( (string) Settings::get( 'secretary_phone' ) );
			if ( $me && $me->exists() && is_email( (string) $me->user_email ) ) {
				$meta[ self::META_EMAIL ] = (string) $me->user_email; // di default chi crea l'evento, poi si cambia per ogni evento
			}
			if ( Phone::is_valid( $phone ) ) {
				$meta[ self::META_PHONE ] = $phone; // di default la segreteria
			}
			$new = wp_insert_post(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'draft',
					'post_title'  => (string) $a['name'],
					'post_name'   => sanitize_title( (string) $a['name'] ),
					'meta_input'  => $meta,
				),
				true
			);
			if ( is_wp_error( $new ) ) {
				return 0;
			}
			self::dedupe( $activity_id ); // se un'altra richiesta è arrivata prima resta la più vecchia
			return self::post_of( $activity_id );
		} finally {
			delete_option( $lock );
		}
	}

	private static function dedupe( int $activity_id ): void {
		$ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'any',
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $activity_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'numberposts'      => 20,
				'fields'           => 'ids',
			)
		);
		foreach ( array_slice( $ids, 1 ) as $extra ) {
			wp_delete_post( (int) $extra, true );
		}
	}

	/** Se l'attività cambia nome e il titolo della pagina era ancora quello, il titolo segue. */
	public static function activity_updated( $activity_id, $old_name = '' ): void {
		$id = self::ensure( (int) $activity_id );
		$a  = $id ? Plugin::activities()->get( (int) $activity_id ) : null;
		if ( $id && $a && '' !== (string) $old_name && (string) $old_name !== (string) $a['name'] && get_the_title( $id ) === (string) $old_name ) {
			wp_update_post( array( 'ID' => $id, 'post_title' => (string) $a['name'] ) );
		}
	}

	/** Attività eliminata: la pagina va nel cestino (si può ancora recuperare per un po'). */
	public static function activity_deleted( $activity_id ): void {
		$id = self::post_of( (int) $activity_id );
		if ( $id && 'trash' !== get_post_status( $id ) ) {
			wp_trash_post( $id );
		}
	}

	/** Attività già esistenti: la prima volta (e a piccoli gruppi) si crea la loro pagina in bozza. */
	public static function backfill(): void {
		if ( 'done' === BootState::get( 'events_backfill', self::OPT_DONE, '' ) || ! current_user_can( Plugin::CAP ) ) {
			return;
		}
		$db  = Db::db();
		$ids = $db->get_col( 'SELECT id FROM ' . Db::t( 'activities' ) . ' WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 400' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$have = self::activities_with_page( array_map( 'intval', (array) $ids ) ); // una sola query per sapere quali attività hanno già la pagina
		$todo = 0;
		foreach ( (array) $ids as $aid ) {
			if ( ! isset( $have[ (int) $aid ] ) ) {
				if ( ++$todo > 40 ) {
					return; // il resto alla prossima pagina dell'amministrazione
				}
				self::ensure( (int) $aid );
			}
		}
		BootState::set( 'events_backfill', 'done' );
	}

	/** Chi lavora sulla gestione (segreteria, tesoriere, amministratore) può scrivere le pagine degli eventi e caricare le locandine; sugli altri contenuti del sito non guadagna nulla. */
	public static function grant_caps( $allcaps, $caps, $args, $user ) {
		if ( empty( $allcaps[ Plugin::CAP_OPS ] ) ) {
			return $allcaps;
		}
		foreach ( array( 'edit_asem_eventi', 'edit_others_asem_eventi', 'edit_published_asem_eventi', 'edit_private_asem_eventi', 'publish_asem_eventi', 'read_private_asem_eventi', 'delete_asem_eventi', 'delete_others_asem_eventi', 'delete_published_asem_eventi', 'delete_private_asem_eventi', 'upload_files' ) as $c ) {
			$allcaps[ $c ] = true;
		}
		return $allcaps;
	}

	/** Nessuno crea a mano, e finché l'attività esiste la pagina non si elimina né si collega ad altro. */
	public static function protect( $caps, $cap, $user_id, $args ) {
		if ( in_array( $cap, array( 'delete_post', 'edit_post' ), true ) && ! empty( $args[0] ) && self::POST_TYPE === get_post_type( (int) $args[0] ) ) {
			$aid = self::activity_of( (int) $args[0] );
			if ( 'delete_post' === $cap && $aid && Plugin::activities()->get( $aid ) && ! doing_action( 'asem_activity_deleted' ) && ! self::deleting_for_cleanup() ) {
				return array( 'do_not_allow' );
			}
		}
		return $caps;
	}

	private static function deleting_for_cleanup(): bool {
		return defined( 'WP_UNINSTALL_PLUGIN' );
	}

	// ---------- Modifica nell'amministrazione ----------

	public static function title_hint( $text, $post ) {
		return $post && self::POST_TYPE === $post->post_type ? 'Titolo dell\'evento (parte da quello dell\'attività)' : $text;
	}

	public static function columns( $cols ): array {
		$out = array();
		foreach ( (array) $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['asem_activity'] = 'Evento o corso';
				$out['asem_when']     = 'Quando';
			}
		}
		return $out;
	}

	public static function column( $col, $post_id ): void {
		$aid = self::activity_of( (int) $post_id );
		$a   = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( 'asem_activity' === $col ) {
			echo $a ? '<a href="' . esc_url( admin_url( 'admin.php?page=asem-activity&id=' . $aid ) ) . '">' . esc_html( $a['name'] ) . '</a> <span class="description">(' . esc_html( ActivityKind::short_label( (string) $a['kind'] ) ) . ')</span>' : '—'; // phpcs:ignore WordPress.Security.EscapeOutput
		} elseif ( 'asem_when' === $col ) {
			echo esc_html( $a ? self::when_text( $a ) : '—' );
		}
	}

	public static function meta_box(): void {
		add_meta_box( 'asem_event_data', 'Dati presi dall\'attività', array( __CLASS__, 'render_meta_box' ), self::POST_TYPE, 'side', 'high' );
		add_meta_box( 'asem_event_booking', 'Prenotazione online', array( __CLASS__, 'render_options_box' ), self::POST_TYPE, 'side', 'default' );
		add_meta_box( 'asem_event_contacts', 'Contatti per le informazioni', array( __CLASS__, 'render_contacts_box' ), self::POST_TYPE, 'side', 'default' );
	}

	/** Email e telefono/WhatsApp mostrati nella pagina: di chi l'ha creata e della segreteria, ma si cambiano per ogni evento (può occuparsene qualcuno esterno). */
	public static function render_contacts_box( $post ): void {
		$c = self::contacts( (int) $post->ID );
		echo '<p><label>Email per le informazioni<br><input type="email" name="asem_ev_email" value="' . esc_attr( $c['email'] ) . '" class="widefat"></label></p>';
		echo '<p><label>Telefono per le informazioni (anche WhatsApp)<br><input type="text" name="asem_ev_phone" value="' . esc_attr( $c['phone'] ) . '" class="widefat" autocomplete="off"></label></p>';
		echo '<p class="description">Di solito sono i tuoi e quelli della segreteria. Cambiali se di questo evento si occupa qualcun altro; lasciali vuoti per non mostrare niente. Le richieste di prenotazione arrivano comunque alla segreteria.</p>';
	}

	public static function render_options_box( $post ): void {
		$aid = self::activity_of( (int) $post->ID );
		$o   = $aid ? self::options( $aid ) : self::options( 0 );
		wp_nonce_field( 'asem_event_options', '_asem_ev_nonce' );
		echo '<p><label><input type="checkbox" name="asem_ev_guests" value="1"' . checked( $o['guests'], true, false ) . '> Anche chi non è socio può chiedere un posto dalla pagina</label></p>';
		echo '<p><label><input type="checkbox" name="asem_ev_approval" value="1"' . checked( $o['approval'], true, false ) . '> Richiesta di partecipazione: la segreteria approva ogni richiesta (altrimenti la prenotazione è automatica)</label></p>';
		echo '<p><label>Numero massimo di posti per richiesta (0 = nessun limite)<br><input type="number" min="0" max="50" name="asem_ev_max_seats" value="' . (int) $o['max_seats'] . '" style="width:5em"></label></p>';
		echo '<p><label><input type="checkbox" name="asem_ev_hide_cancelled" value="1"' . checked( $o['hide_cancelled'], true, false ) . '> Se l\'evento viene annullato, nascondi la pagina (altrimenti resta con l\'avviso «annullato»)</label></p>';
		echo '<p class="description">I soci prenotano sempre dall\'area soci. I non soci pagano in anticipo con bonifico e inviano la ricevuta del bonifico.</p>';
	}

	public static function save_options( $post_id ): void {
		if ( ! isset( $_POST['_asem_ev_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_asem_ev_nonce'] ) ), 'asem_event_options' ) || ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}
		update_post_meta( (int) $post_id, self::OPT_GUESTS, isset( $_POST['asem_ev_guests'] ) ? '1' : '0' );
		update_post_meta( (int) $post_id, self::OPT_APPROVAL, isset( $_POST['asem_ev_approval'] ) ? '1' : '0' );
		update_post_meta( (int) $post_id, self::OPT_MAX_SEATS, (string) max( 0, min( 50, isset( $_POST['asem_ev_max_seats'] ) ? absint( wp_unslash( $_POST['asem_ev_max_seats'] ) ) : 0 ) ) );
		update_post_meta( (int) $post_id, self::OPT_HIDE_CANC, isset( $_POST['asem_ev_hide_cancelled'] ) ? '1' : '0' );
		if ( isset( $_POST['asem_ev_email'] ) ) { // vuoto = nessuna email nella pagina
			update_post_meta( (int) $post_id, self::META_EMAIL, (string) sanitize_email( wp_unslash( $_POST['asem_ev_email'] ) ) );
		}
		if ( isset( $_POST['asem_ev_phone'] ) ) {
			$phone = trim( sanitize_text_field( wp_unslash( $_POST['asem_ev_phone'] ) ) );
			if ( '' === $phone || Phone::is_valid( $phone ) ) { // un numero non valido non sostituisce quello di prima
				update_post_meta( (int) $post_id, self::META_PHONE, mb_substr( $phone, 0, 30 ) );
			}
		}
	}

	/** Evento annullato con l'opzione «nascondi»: la pagina non si trova più (chi gestisce la vede ancora). */
	public static function maybe_hide_cancelled(): void {
		if ( ! is_singular( self::POST_TYPE ) ) {
			return;
		}
		$post = get_queried_object();
		$aid  = $post ? self::activity_of( (int) $post->ID ) : 0;
		if ( ! $aid || current_user_can( 'edit_post', (int) $post->ID ) || ! self::options( $aid )['hide_cancelled'] ) {
			return;
		}
		if ( ! self::upcoming_sessions( $aid ) && self::cancelled_future( $aid ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	public static function render_meta_box( $post ): void {
		$aid = self::activity_of( (int) $post->ID );
		$a   = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( ! $a ) {
			echo '<p>Questa pagina non è più collegata a un evento o corso.</p>';
			return;
		}
		echo '<p><strong>' . esc_html( $a['name'] ) . '</strong> · ' . esc_html( ActivityKind::short_label( (string) $a['kind'] ) ) . '</p>';
		echo '<p>' . esc_html( self::when_text( $a ) ) . '</p>';
		$where = self::where_text( $a );
		echo '<p>' . ( '' !== $where ? esc_html( $where ) : '<em>Luogo non indicato</em>' ) . '</p>';
		echo '<p>' . esc_html( self::price_text( $a ) ) . '</p>';
		echo '<p class="description">Date, luogo, contributo e posti si cambiano nella scheda dell\'attività: la pagina li mostra sempre aggiornati. Qui scrivi la descrizione, scegli la locandina e il riassunto.</p>';
		echo '<p class="description"><strong>Impaginazione personalizzata:</strong> la pagina si impagina da sola. Per comporla come vuoi (con Gutenberg, Elementor o shortcode) inserisci nel contenuto i pezzi «Associazione Semplice» con vista <em>evento_locandina</em>, <em>evento_dati</em>, <em>evento_prenotazione</em>, <em>evento_dove</em>, <em>evento_navigazione</em> o <em>evento_condividi</em> (shortcode <code>[associazionesemplice_evento_dati]</code> e simili): da quel momento la pagina mostra solo ciò che hai scritto.</p>';
		echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=asem-activity&id=' . $aid ) ) . '">Apri l\'attività</a></p>';
	}

	/**
	 * Pagine pubbliche ancora in bozza (o in attesa di revisione) tra le attività indicate: le pagine importate non si pubblicano da sole.
	 *
	 * @param int[] $activity_ids
	 * @return array<int,int> id attività => id della pagina
	 */
	public static function draft_pages( array $activity_ids ): array {
		$out = array();
		self::prime_posts( $activity_ids ); // i contenuti collegati si cercano tutti insieme, non una ricerca per attività
		foreach ( array_unique( array_map( 'intval', $activity_ids ) ) as $aid ) {
			$pid = $aid > 0 ? self::post_of( $aid ) : 0;
			if ( $pid && in_array( get_post_status( $pid ), array( 'draft', 'pending' ), true ) ) {
				$out[ $aid ] = $pid;
			}
		}
		return $out;
	}

	/**
	 * Pubblica in una volta le pagine in bozza delle attività indicate (quelle già pubblicate o nel cestino non si toccano).
	 *
	 * @param int[] $activity_ids
	 * @return int pagine pubblicate
	 */
	public static function publish_pages( array $activity_ids ): int {
		$n = 0;
		foreach ( self::draft_pages( $activity_ids ) as $aid => $pid ) {
			if ( ! is_wp_error( wp_update_post( array( 'ID' => $pid, 'post_status' => 'publish' ), true ) ) ) {
				Audit::log( 'event.page_published', 'activity', (int) $aid, array( 'bulk' => true ) );
				$n++;
			}
		}
		return $n;
	}

	/** Riquadro per la scheda dell'attività: collegamenti alla pagina pubblica. */
	public static function activity_box( int $activity_id ): string {
		$id = self::ensure( $activity_id );
		if ( ! $id ) {
			return '';
		}
		$status = get_post_status( $id );
		$live   = 'publish' === $status;
		$html   = '<div class="asem-card"><h2>Pagina sul sito</h2><p>' . ( $live ? '<span class="asem-badge asem-badge-ok">Pubblicata</span>' : '<span class="asem-badge">In bozza: non si vede ancora</span>' ) . '</p>'
			. '<p><a class="button button-primary" href="' . esc_url( (string) get_edit_post_link( $id, 'raw' ) ) . '">Modifica la pagina (descrizione, locandina)</a> ';
		if ( $live ) {
			$html .= '<a class="button" href="' . esc_url( (string) get_permalink( $id ) ) . '" target="_blank" rel="noopener">Vedi la pagina</a>';
		}
		return $html . '</p><p class="description">La pagina è collegata a questa attività e prende da qui date, luogo, contributo e posti.</p></div>';
	}

	// ---------- Testi dai dati dell'attività ----------

	/** @param array $a attività */
	public static function when_text( array $a ): string {
		if ( ActivityKind::uses_sessions( (string) $a['kind'] ) ) {
			$rows = array_values( array_filter( Plugin::activities()->sessions( (int) $a['id'] ), function ( $s ) {
				return empty( $s['cancelled_at'] ) && ActivityService::last_day( $s ) >= Db::today();
			} ) );
			if ( ! $rows ) {
				if ( self::cancelled_future( (int) $a['id'] ) ) {
					return 'Evento annullato';
				}
				$past = self::past_sessions( (int) $a['id'] );
				if ( $past ) {
					$last = Frontend\Views::date_long( ActivityService::last_day( (array) end( $past ) ) );
					return 1 === count( $past ) ? 'Si è svolto ' . $last : 'Si è svolto in ' . count( $past ) . ' date, l\'ultima ' . $last;
				}
				return 'Nessuna data in programma';
			}
			$first = $rows[0];
			$t     = Frontend\Views::date_long( (string) $first['session_date'] ) . ( ! empty( $first['start_time'] ) ? ' · ore ' . $first['start_time'] : '' );
			if ( ! empty( $first['end_date'] ) ) { // su più giorni: da quando a quando
				$t = 'Da ' . Frontend\Views::date_long( (string) $first['session_date'] ) . ( ! empty( $first['start_time'] ) ? ', ore ' . $first['start_time'] : '' )
					. ', a ' . Frontend\Views::date_long( (string) $first['end_date'] ) . ( ! empty( $first['end_time'] ) ? ', ore ' . $first['end_time'] : '' );
			}
			return count( $rows ) > 1 ? $t . ' (e altre ' . ( count( $rows ) - 1 ) . ' date)' : $t;
		}
		$days  = array( 1 => 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica' );
		$parts = array();
		foreach ( ActivityService::slots( $a ) as $s ) {
			$parts[] = ( $days[ (int) $s['day'] ] ?? '' ) . ( ! empty( $s['start'] ) ? ' ' . $s['start'] . ( ! empty( $s['end'] ) ? '–' . $s['end'] : '' ) : '' );
		}
		foreach ( ActivityService::lesson_dates( $a ) as $s ) {
			if ( (string) $s['date'] >= Db::today() ) {
				$parts[] = Frontend\Views::date_long( (string) $s['date'] ) . ( ! empty( $s['start'] ) ? ' ' . $s['start'] : '' );
			}
		}
		return $parts ? implode( ', ', $parts ) : self::NO_DATES;
	}

	/** @param array $a attività */
	public static function where_text( array $a ): string {
		if ( ActivityKind::uses_sessions( (string) $a['kind'] ) ) {
			foreach ( Plugin::activities()->sessions( (int) $a['id'] ) as $s ) {
				if ( empty( $s['cancelled_at'] ) && ActivityService::last_day( $s ) >= Db::today() && ! empty( $s['location'] ) ) {
					return (string) $s['location'];
				}
			}
			foreach ( array_reverse( self::past_sessions( (int) $a['id'] ) ) as $s ) { // un evento passato dice comunque dove si è tenuto
				if ( ! empty( $s['location'] ) ) {
					return (string) $s['location'];
				}
			}
			return '';
		}
		return (string) ( $a['location'] ?? '' );
	}

	/** @param array $a attività */
	public static function price_text( array $a ): string {
		$fee  = (int) $a['fee_cents'];
		$unit = ActivityKind::fee_unit( (string) $a['kind'], (string) ( $a['billing'] ?? 'monthly' ) );
		if ( 0 === $fee && null === $a['guest_fee_cents'] ) {
			return 'Gratuito';
		}
		$t = 'Soci: ' . ( 0 === $fee ? 'gratuito' : Money::format( $fee ) . ( '' !== $unit ? ' ' . $unit : '' ) );
		if ( null !== $a['guest_fee_cents'] && (int) $a['guest_fee_cents'] !== $fee ) {
			$g  = (int) $a['guest_fee_cents'];
			$t .= ' · Ospiti: ' . ( 0 === $g ? 'gratuito' : Money::format( $g ) );
		}
		return $t;
	}

	// ---------- La pagina sul sito ----------

	private static function is_event_page(): bool {
		return is_singular( self::POST_TYPE ) && in_the_loop() && is_main_query();
	}

	public static function assets(): void {
		if ( is_singular( self::POST_TYPE ) ) {
			Frontend\Assets::enqueue();
		}
	}

	/** Locandina: la mostra la pagina stessa, il tema non la ripete. */
	public static function hide_theme_poster( $html, $post_id ) {
		return ( is_singular( self::POST_TYPE ) && in_the_loop() && is_main_query() && self::POST_TYPE === get_post_type( (int) $post_id ) ) ? '' : $html;
	}

	public static function hide_theme_poster_block( $block_content, $block ) {
		if ( ! is_array( $block ) || ! is_singular( self::POST_TYPE ) ) {
			return $block_content;
		}
		// Il tema mostra locandina, autore, data e categorie degli articoli: per un evento non hanno senso (la pagina ha già i suoi dati).
		if ( in_array( $block['blockName'] ?? '', array( 'core/post-featured-image', 'core/post-author', 'core/post-author-name', 'core/post-author-biography', 'core/post-date', 'core/post-terms' ), true ) ) {
			return '';
		}
		// Ciò che resta della riga «Scritto da … in …» una volta tolti autore e categorie.
		if ( 'core/group' === ( $block['blockName'] ?? '' ) ) {
			$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $block_content ) ) );
			if ( '' !== $text && ( preg_match( '/^(scritto da|written by|di|il|in|,|\s)+$/iu', $text ) || preg_match( '/^(altri articoli|more posts|articoli correlati)\b/iu', $text ) ) ) { // anche «Altri articoli»: porterebbe a post che non c\'entrano
				return '';
			}
		}
		return $block_content;
	}

	/** Contenuto della pagina: locandina, dati dell'attività, descrizione, prenotazione. */
	public static function content( $content ) {
		if ( ! self::is_event_page() ) {
			return $content;
		}
		$post = get_post();
		$aid  = $post ? self::activity_of( (int) $post->ID ) : 0;
		$a    = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( ! $a ) {
			return $content;
		}
		if ( self::has_custom_layout( $post ) ) { // chi ha composto la pagina con i pezzi (blocchi, widget, shortcode) decide da solo l'impaginazione
			return $content;
		}
		$deferred = PageCache::eligible(); // un anonimo che apre l'indirizzo pulito: la pagina è uguale per tutti e può stare in cache
		if ( $deferred ) {
			PageCache::announce_public();
		} else {
			Frontend\Views::no_cache();
		}
		$head = PageCache::remember(
			'event-head',
			array( (int) $post->ID ),
			function () use ( $a, $post ) {
				$all = self::list_page_url();
				return '<div class="asemf asemf-event">' . ( '' !== $all ? '<p class="asemf-back"><a href="' . esc_url( $all ) . '">← Tutti gli eventi</a></p>' : '' ) . '<div class="asemf-event-head' . ( has_post_thumbnail( $post ) ? ' has-poster' : '' ) . '">'
					. self::poster_html( $post ) . self::facts_html( $a ) . '</div>';
			}
		);
		$tail = PageCache::remember(
			'event-tail',
			array( (int) $post->ID ),
			function () use ( $a, $post ) {
				return self::venue_html( $a, $post ) . self::share_html( $post ) . self::prev_next_html( $post );
			}
		);
		// la prenotazione (moduli, posti, stato di chi guarda) non si conserva mai: si disegna a ogni visita
		return $head . '<div class="asemf-event-text">' . $content . '</div>' . self::booking_part( $a, $post ) . DonationInvite::html( 'event' ) . $tail . '</div>';
	}

	/**
	 * La prenotazione di questa pagina evento: per un anonimo senza parametri personali è solo un segnaposto (la pagina intera è la stessa per tutti
	 * e le cache di pagina la possono conservare); date, posti liberi e modulo, che cambiano a ogni visita e portano un gettone, arrivano con una
	 * piccola chiamata quando il segnaposto compare sullo schermo. Per chi è collegato, ha cookie dei soci, invia un modulo o apre l'indirizzo con
	 * `asem_vista=prenota` (anche senza JavaScript) la prenotazione è nella pagina, come prima.
	 */
	public static function booking_part( array $a, \WP_Post $post ): string {
		if ( PageCache::eligible() ) {
			return self::booking_slot( $post );
		}
		Frontend\Views::no_cache();
		return self::booking_html( $a, $post );
	}

	private static function booking_slot( \WP_Post $post ): string {
		Frontend\Assets::enqueue();
		PageCache::bypass();
		$url  = add_query_arg( array( 'action' => 'asem_event_slot', 'e' => (int) $post->ID ), admin_url( 'admin-ajax.php' ) );
		$full = add_query_arg( 'asem_vista', 'prenota', (string) get_permalink( $post ) );
		return \AssociazioneSemplice\Texts::html(
			'<div class="asemf-booking-slot" data-url="' . esc_url( $url ) . '" data-full="' . esc_url( $full ) . '"><p class="asemf-small asemf-muted">Caricamento di date e posti…</p>'
			. '<noscript><p><a class="asemf-btn wp-element-button" href="' . esc_url( $full ) . '">Vedi le date e prenota</a></p></noscript></div>'
		);
	}

	/** La risposta della chiamata del segnaposto: la prenotazione disegnata ora, con i posti di adesso e un gettone nuovo; vuota se l'evento non è visibile. */
	public static function booking_fragment( \WP_Post $post ): string {
		if ( self::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status || ! Frontend\Restrict::can_view_post( (int) $post->ID ) ) {
			return '';
		}
		$aid = self::activity_of( (int) $post->ID );
		$a   = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( ! $a ) {
			return '';
		}
		Frontend\Restrict::use_url( (string) get_permalink( $post ) ); // i link e il modulo tornano alla pagina dell'evento, non alla chiamata
		try {
			return self::booking_html( $a, $post );
		} finally {
			Frontend\Restrict::use_url( '' );
		}
	}

	/** admin-ajax: `asem_event_slot&e=<id del contenuto>`. Mai in cache: posti e gettone sono di questo istante. */
	public static function ajax_slot(): void {
		$post = isset( $_GET['e'] ) ? get_post( absint( $_GET['e'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lettura pubblica, nessuna modifica
		Frontend\Views::no_cache();
		header( 'Content-Type: text/html; charset=utf-8' );
		if ( $post instanceof \WP_Post ) {
			echo self::booking_fragment( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML già escapato dalle viste della prenotazione
		}
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/** Pezzi della pagina evento, ognuno una vista (shortcode `associazionesemplice_evento_*`, blocco e widget «Associazione Semplice»). */
	const PARTS = array( 'locandina', 'dati', 'prenotazione', 'dove', 'navigazione', 'condividi' );

	/**
	 * La pagina evento usa solo ciò che ha scritto il gestore se nel suo contenuto c'è almeno uno dei pezzi:
	 * shortcode, blocco «Associazione Semplice» con una vista `evento_*`, widget Elementor (dati salvati dal builder).
	 */
	private static function has_custom_layout( \WP_Post $post ): bool {
		$custom = (bool) preg_match( '/associazionesemplice_evento_[a-z]+|"vista"\s*:\s*"evento_[a-z]+"/', (string) $post->post_content );
		if ( ! $custom ) {
			$el     = get_post_meta( $post->ID, '_elementor_data', true );
			$custom = is_string( $el ) && (bool) preg_match( '/"view"\s*:\s*"evento_[a-z]+"/', $el );
		}
		return (bool) apply_filters( 'asem_event_custom_layout', $custom, $post );
	}

	private static function poster_html( \WP_Post $post ): string {
		if ( ! has_post_thumbnail( $post ) ) {
			return '';
		}
		$tid  = (int) get_post_thumbnail_id( $post );
		$full = (string) wp_get_attachment_image_url( $tid, 'full' );
		$img  = wp_get_attachment_image( $tid, 'large' );
		if ( '' !== $full ) { // la locandina intera si apre in un'altra scheda, senza JavaScript
			$img = '<a href="' . esc_url( $full ) . '" target="_blank" rel="noopener" aria-label="Apri la locandina a grandezza intera (si apre in un\'altra scheda)">' . $img . '</a>';
		}
		return '<figure class="asemf-poster">' . $img . '</figure>'; // direttamente: il filtro del tema che toglie la locandina duplicata non deve toccare questa
	}

	private static function facts_html( array $a ): string {
		$html  = '<dl class="asemf-facts">'
			. '<div><dt>' . esc_html( ActivityKind::COURSE === $a['kind'] ? 'Quando' : 'Data e ora' ) . '</dt><dd>' . esc_html( self::when_text( $a ) ) . '</dd></div>';
		$where = self::where_text( $a );
		if ( '' !== $where ) {
			$html .= '<div><dt>Dove</dt><dd>' . esc_html( $where ) . '</dd></div>';
		}
		$html .= '<div><dt>Contributo</dt><dd>' . esc_html( self::price_text( $a ) ) . '</dd></div>';
		$org   = (string) Settings::get( 'association_name' );
		if ( '' !== $org ) {
			$html .= '<div><dt>Organizza</dt><dd>' . esc_html( $org ) . '</dd></div>';
		}
		return $html . '</dl>';
	}

	/** Date e modulo per prenotarsi (eventi) o richiesta di iscrizione (corsi). */
	private static function booking_html( array $a, \WP_Post $post ): string {
		if ( ActivityService::is_archived( $a ) ) {
			return '<p class="asemf-notice" role="status">' . esc_html( Texts::t( 'Iscrizioni e prenotazioni chiuse.' ) ) . '</p>';
		}
		if ( ! ActivityKind::uses_sessions( (string) $a['kind'] ) ) {
			return Frontend\Views::course_request( $a ); // iscrizione al corso: richiesta del socio o modulo per chi non lo è
		}
		$html = '';
		if ( ! self::upcoming_sessions( (int) $a['id'] ) && self::cancelled_future( (int) $a['id'] ) ) {
			$html .= '<p class="asemf-notice asemf-notice-cancelled" role="status"><strong>Evento annullato.</strong> Ci dispiace: le date previste non si terranno. Segui le novità sul sito dell\'associazione.</p>';
		} else {
			$html .= Frontend\Views::event_booking( $a );
		}
		if ( ! self::upcoming_sessions( (int) $a['id'] ) ) {
			return $html; // niente date future: niente calendario da salvare
		}
		return $html . '<p class="asemf-ics"><a class="asemf-btn asemf-btn-ghost wp-element-button" href="' . esc_url( add_query_arg( 'asem_ics', '1', (string) get_permalink( $post ) ) ) . '">Salva nel tuo calendario</a></p>';
	}

	/**
	 * Un pezzo della pagina evento (vista `evento_<pezzo>`): solo i dati, nessuna impaginazione. L'evento è quello indicato
	 * con `evento` (ID del contenuto) oppure quello della pagina in cui si trova.
	 *
	 * @param string $part uno di self::PARTS
	 * @param array  $atts evento, titolo
	 */
	public static function part( string $part, array $atts = array() ): string {
		if ( ! in_array( $part, self::PARTS, true ) ) {
			return '';
		}
		$id   = (int) ( $atts['evento'] ?? 0 );
		$id   = $id > 0 ? $id : (int) get_the_ID();
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type || ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $post->ID ) ) ) {
			return '';
		}
		$aid = self::activity_of( (int) $post->ID );
		$a   = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( ! $a ) {
			return '';
		}
		if ( 'prenotazione' === $part ) { // moduli, posti e stato di chi guarda: mai in cache, né nostra né della pagina
			Frontend\Views::no_cache();
			PageCache::bypass();
			$h = self::booking_html( $a, $post );
			return '' === $h ? '' : Frontend\Views::shell( self::title_html( $atts ) . $h, 'asemf-event' );
		}
		PageCache::announce_public();
		return PageCache::remember(
			'event-part',
			array( $part, (int) $post->ID, $atts, (string) get_permalink() ),
			function () use ( $part, $a, $post, $atts ) {
				switch ( $part ) {
					case 'locandina':
						$h = self::poster_html( $post );
						break;
					case 'dati':
						$h = self::facts_html( $a );
						break;
					case 'dove':
						$h = self::venue_html( $a, $post );
						break;
					case 'navigazione':
						$all = self::list_page_url();
						$h   = ( '' !== $all ? '<p class="asemf-back"><a href="' . esc_url( $all ) . '">← Tutti gli eventi</a></p>' : '' ) . self::prev_next_html( $post );
						break;
					default:
						$h = self::share_html( $post );
				}
				return '' === $h ? '' : Frontend\Views::shell( self::title_html( $atts ) . $h, 'asemf-event' );
			}
		);
	}

	/** Dove e come contattarci: luogo con il collegamento alla mappa (si apre solo cliccando) e l'email della segreteria. */
	private static function venue_html( array $a, ?\WP_Post $post = null ): string {
		$where   = self::where_text( $a );
		$pid     = $post ? (int) $post->ID : self::post_of( (int) $a['id'] );
		$contact = self::contacts( $pid ); // email e telefono di questo evento
		$mail    = $contact['email'];
		if ( '' === $where && '' === $mail && '' === $contact['phone'] ) {
			return '';
		}
		$h = '<div class="asemf-venue">';
		if ( '' !== $where ) {
			$h .= '<div><strong>Dove</strong><br>' . esc_html( $where ) . '<br><a href="' . esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $where ), array( 'https' ) ) . '" target="_blank" rel="noopener noreferrer">Apri su Google Maps</a></div>';
		}
		$tel = Phone::whatsapp( $contact['phone'] ); // il telefono di questo evento, non per forza quello della segreteria
		$wa  = \AssociazioneSemplice\Contacts::whatsapp_allowed( $contact['phone'] ) ? $tel : ''; // il pulsante WhatsApp solo se acceso (se è il numero della segreteria) o se il numero è dell'evento
		if ( '' !== $mail || '' !== $tel ) {
			$h .= '<div><strong>Info e contatti</strong>';
			if ( '' !== $wa ) {
				$h .= '<br><a class="asemf-btn wp-element-button asemf-wa" href="' . esc_url( 'https://wa.me/' . $wa . '?text=' . rawurlencode( 'Ciao, vorrei informazioni su «' . (string) $a['name'] . '»' ), array( 'https' ) ) . '" target="_blank" rel="noopener noreferrer">💬 Scrivici su WhatsApp</a>';
			}
			if ( '' !== $tel ) {
				$h .= '<br><a href="' . esc_url( 'tel:+' . $tel, array( 'tel' ) ) . '">' . esc_html( $contact['phone'] ) . '</a>';
			}
			if ( '' !== $mail ) {
				$h .= '<br><a href="mailto:' . esc_attr( antispambot( $mail ) ) . '">' . esc_html( antispambot( $mail ) ) . '</a>';
			}
			$h .= '</div>';
		}
		return $h . '</div>';
	}

	/** Evento precedente e successivo in programma (per data), come sul sito di riferimento. */
	private static function prev_next_html( \WP_Post $post ): string {
		$posts = self::posts_by_activity( '' );
		$me    = self::activity_of( (int) $post->ID );
		$order = array();
		foreach ( self::rows( $posts, Db::today(), '9999-12-31' ) as $s ) {
			$order[ (int) $s['activity_id'] ] = true; // già in ordine di data: conta la prima data di ognuno
		}
		$ids = array_keys( $order );
		$i   = array_search( $me, $ids, true );
		if ( false === $i ) {
			return '';
		}
		$link = function ( int $aid, string $rel, string $label ) use ( $posts ) {
			return isset( $posts[ $aid ] ) ? '<a rel="' . esc_attr( $rel ) . '" href="' . esc_url( (string) get_permalink( $posts[ $aid ] ) ) . '">' . $label . '</a>' : '';
		};
		$prev = $i > 0 ? $link( (int) $ids[ $i - 1 ], 'prev', '« ' . esc_html( get_the_title( $posts[ (int) $ids[ $i - 1 ] ] ) ) ) : '';
		$next = isset( $ids[ $i + 1 ] ) ? $link( (int) $ids[ $i + 1 ], 'next', esc_html( get_the_title( $posts[ (int) $ids[ $i + 1 ] ] ) ) . ' »' ) : '';
		return '' === $prev . $next ? '' : '<nav class="asemf-prevnext" aria-label="Altri eventi"><span>' . $prev . '</span><span>' . $next . '</span></nav>';
	}

	/** Pulsanti di condivisione: semplici collegamenti, nessuno script né richiesta a siti esterni finché non si clicca. */
	private static function share_html( \WP_Post $post ): string {
		$url   = rawurlencode( (string) get_permalink( $post ) );
		$title = rawurlencode( get_the_title( $post ) );
		$links = array(
			'WhatsApp' => 'https://wa.me/?text=' . $title . '%20' . $url,
			'Facebook' => 'https://www.facebook.com/sharer/sharer.php?u=' . $url,
			'Email'    => 'mailto:?subject=' . $title . '&body=' . $url,
		);
		$h = '<div class="asemf-share"><span class="asemf-share-label">Condividi</span>';
		foreach ( $links as $name => $href ) {
			$h .= '<a class="asemf-chip" href="' . esc_url( $href, array( 'https', 'mailto' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $name ) . '</a>';
		}
		return $h . '</div>';
	}

	/** Altri eventi in programma (fino a tre; prima quelli della stessa categoria). */
	private static function related_html( \WP_Post $post ): string {
		$posts = self::posts_by_activity( '' );
		unset( $posts[ self::activity_of( (int) $post->ID ) ] );
		if ( ! $posts ) {
			return '';
		}
		$mine = wp_list_pluck( (array) wp_get_post_terms( $post->ID, self::TAXONOMY ), 'term_id' );
		$rows = array();
		foreach ( self::rows( $posts, Db::today(), '9999-12-31' ) as $s ) {
			$same   = (bool) array_intersect( $mine, wp_list_pluck( (array) wp_get_post_terms( $posts[ (int) $s['activity_id'] ]->ID, self::TAXONOMY ), 'term_id' ) );
			$rows[] = array( $same ? 0 : 1, $s );
		}
		usort( $rows, function ( $x, $y ) {
			return $x[0] <=> $y[0] ?: strcmp( (string) $x[1]['session_date'], (string) $y[1]['session_date'] );
		} );
		$h    = '';
		$seen = array();
		foreach ( $rows as $r ) {
			$s   = $r[1];
			$aid = (int) $s['activity_id'];
			$a   = isset( $seen[ $aid ] ) ? null : Plugin::activities()->get( $aid );
			if ( ! $a ) {
				continue;
			}
			$seen[ $aid ] = true;
			$h           .= self::card( $posts[ $aid ], $a, $s, (int) strtotime( (string) $s['session_date'] . ' 12:00:00' ) );
			if ( count( $seen ) >= 3 ) {
				break;
			}
		}
		return '' === $h ? '' : '<h2 class="asemf-event-h">Ti può interessare anche</h2><ul class="asemf-cards">' . $h . '</ul>';
	}

	/** Anteprima per i social (titolo, descrizione, locandina), solo se non c'è già un plugin SEO che la fornisce. */
	public static function social_meta(): void {
		if ( ! is_singular( self::POST_TYPE ) || defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$desc = Frontend\Restrict::can_view_post( (int) $post->ID ) ? wp_trim_words( wp_strip_all_tags( has_excerpt( $post ) ? get_the_excerpt( $post ) : (string) $post->post_content ), 30 ) : ''; // un evento riservato non anticipa nulla nell'anteprima
		echo '<meta property="og:type" content="website" />' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( get_the_title( $post ) ) . '" />' . "\n";
		echo '<meta property="og:url" content="' . esc_url( (string) get_permalink( $post ) ) . '" />' . "\n";
		if ( '' !== $desc ) {
			echo '<meta property="og:description" content="' . esc_attr( $desc ) . '" />' . "\n";
			echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
		$img = get_the_post_thumbnail_url( $post, 'large' );
		if ( $img ) {
			echo '<meta property="og:image" content="' . esc_url( $img ) . '" />' . "\n";
			echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
		}
	}

	// ---------- Elenco pubblico a card, per mese ----------

	/**
	 * Vista pubblica degli eventi sul sito: elenco a card per mese (predefinita) o calendario mensile.
	 *
	 * @param array $atts modo (elenco|mese), categoria (indirizzo), limite (date, 1–100), mesi (quanti mesi, 1–24), filtri (si|no).
	 */
	public static function list_html( array $atts = array() ): string {
		PageCache::announce_public(); // senza moduli né dati di chi guarda: a un anonimo si può servire una copia, a chiunque altro no
		return PageCache::remember(
			'event-list',
			array( $atts, (string) get_permalink() ),
			function () use ( $atts ) {
				return self::render_list( $atts );
			}
		);
	}

	/** Disegna l'elenco o il calendario (vedi {@see PublicEvents::list_html()}). */
	private static function render_list( array $atts ): string {
		$view = 'mese' === strtolower( (string) ( $atts['modo'] ?? '' ) ) ? 'mese' : 'elenco';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filtri di sola lettura sull'indirizzo della pagina
		$cat = isset( $_GET['asem_cat'] ) ? sanitize_title( wp_unslash( (string) $_GET['asem_cat'] ) ) : sanitize_title( (string) ( $atts['categoria'] ?? '' ) );
		$ym  = isset( $_GET['asem_mese'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['asem_mese'] ) ) : '';
		$pick = isset( $_GET['asem_vista'] ) ? sanitize_key( wp_unslash( (string) $_GET['asem_vista'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'elenco' === $pick || 'mese' === $pick ) { // la scelta dei pulsanti Elenco/Calendario vale più del modo scritto nella pagina
			$view = $pick;
		}
		$filters = 'no' !== strtolower( (string) ( $atts['filtri'] ?? 'si' ) );
		$title   = self::title_html( $atts );
		$custom  = trim( (string) ( $atts['vuoto'] ?? '' ) );
		$btn     = trim( (string) ( $atts['pulsante'] ?? '' ) );
		$bar     = $title . ( $filters ? self::filter_bar( $view, $cat, $ym ) : '' );
		if ( 'mese' === $view ) {
			return Frontend\Views::shell( $bar . self::calendar( $cat, $ym, $custom ), 'asemf-events' );
		}
		// L'elenco guarda una finestra di mesi (di norma il corrente e il prossimo); le frecce la spostano di un mese alla volta, anche nel passato.
		$span  = (int) ( $atts['mesi'] ?? 0 );
		$span  = $span > 0 ? min( 6, $span ) : 2;
		$start = preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $ym ) ? $ym : wp_date( 'Y-m' );
		$end   = gmdate( 'Y-m', (int) strtotime( $start . '-01 +' . ( $span - 1 ) . ' months' ) );
		$empty = '' !== $custom ? $custom : ( wp_date( 'Y-m' ) === $start ? 'Nessun evento in programma.' : 'Nessun evento in questi mesi.' );
		$nav   = $filters ? self::list_nav( $cat, $start ) : '';
		$limit = max( 1, min( 100, (int) ( $atts['limite'] ?? 30 ) ) );
		$posts = self::posts_by_activity( $cat );
		$rows  = self::upcoming_first( self::trim_recurring( self::rows( $posts, $start . '-01', $end . '-31' ), Db::today() ), Db::today() );
		$rows  = array_slice( $rows, 0, $limit );
		if ( ! $rows ) {
			return Frontend\Views::shell( $bar . $nav . '<p class="asemf-muted">' . esc_html( $empty ) . '</p>', 'asemf-events' );
		}
		$html  = '';
		$month = '';
		$acts  = array();
		foreach ( $rows as $s ) {
			$aid = (int) $s['activity_id'];
			if ( ! isset( $acts[ $aid ] ) ) {
				$acts[ $aid ] = Plugin::activities()->get( $aid );
			}
			$a = $acts[ $aid ];
			if ( ! $a ) {
				continue;
			}
			$ts = (int) strtotime( (string) $s['session_date'] . ' 12:00:00' );
			$m  = wp_date( 'Y-m', $ts );
			if ( $m !== $month ) {
				$html .= ( '' === $month ? '' : '</ul>' ) . '<h3 class="asemf-month">' . esc_html( ucfirst( wp_date( 'F Y', $ts ) ) ) . '</h3><ul class="asemf-cards">';
				$month = $m;
			}
			$html .= self::card( $posts[ $aid ], $a, $s, $ts, $btn );
		}
		return Frontend\Views::shell( $bar . $nav . $html . '</ul>', 'asemf-events' );
	}

	/**
	 * Mese in corso: prima gli eventi ancora da tenere (anche quelli in corso), poi quelli già finiti, ognuno nel suo ordine di data.
	 * Gli altri mesi restano in ordine di data (richiesta del titolare, 4/12/2026).
	 *
	 * @param array[] $rows righe già in ordine di data
	 * @return array[]
	 */
	public static function upcoming_first( array $rows, string $today ): array {
		$month = substr( $today, 0, 7 );
		$out   = array();
		$past  = array();
		foreach ( $rows as $s ) {
			if ( substr( (string) $s['session_date'], 0, 7 ) !== $month ) {
				if ( $past && (string) $s['session_date'] > $month ) { // finito il mese in corso: prima di passare al mese dopo, i suoi eventi già tenuti
					array_push( $out, ...$past );
					$past = array();
				}
				$out[] = $s;
			} elseif ( ActivityService::last_day( $s ) < $today ) {
				$past[] = $s;
			} else {
				$out[] = $s;
			}
		}
		array_push( $out, ...$past );
		return $out;
	}

	/** Frecce dell'elenco: la finestra di mesi si sposta di uno indietro o avanti. */
	private static function list_nav( string $cat, string $start ): string {
		$prev = gmdate( 'Y-m', (int) strtotime( $start . '-01 -1 month' ) );
		$next = gmdate( 'Y-m', (int) strtotime( $start . '-01 +1 month' ) );
		$lab  = function ( string $ym ): string {
			return ucfirst( wp_date( 'F Y', (int) strtotime( $ym . '-01 12:00:00' ) ) );
		};
		return '<div class="asemf-list-nav"><a class="asemf-chip" href="' . esc_url( self::view_url( array( 'asem_cat' => $cat, 'asem_vista' => 'elenco', 'asem_mese' => $prev ) ) ) . '">← ' . esc_html( $lab( $prev ) ) . '</a>'
			. '<a class="asemf-chip" href="' . esc_url( self::view_url( array( 'asem_cat' => $cat, 'asem_vista' => 'elenco', 'asem_mese' => $next ) ) ) . '">' . esc_html( $lab( $next ) ) . ' →</a></div>';
	}

	/** Intestazione facoltativa sopra una vista (attributo `titolo`): testo scelto da chi compone la pagina. */
	public static function title_html( array $atts ): string {
		$t = trim( (string) ( $atts['titolo'] ?? '' ) );
		return '' === $t ? '' : '<h2 class="asemf-title">' . esc_html( $t ) . '</h2>';
	}

	/** Contenuti pubblicati (id delle attività) di una categoria o di tutte: per le viste che filtrano per categoria. @return int[] */
	public static function activity_ids( string $cat = '' ): array {
		return array_keys( self::posts_by_activity( sanitize_title( $cat ) ) );
	}

	/** Contenuti pubblicati, per id dell'attività (facoltativo: solo di una categoria). @return \WP_Post[] */
	private static function posts_by_activity( string $cat ): array {
		$query = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'no_found_rows'  => true,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		if ( '' !== $cat ) {
			$query['tax_query'] = array( array( 'taxonomy' => self::TAXONOMY, 'field' => 'slug', 'terms' => $cat ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}
		$posts = array();
		foreach ( get_posts( $query ) as $p ) {
			if ( ! Frontend\Restrict::can_view_post( (int) $p->ID ) ) {
				continue; // un evento riservato non compare (con data, luogo e contributo) a chi non può leggerlo
			}
			$aid = self::activity_of( (int) $p->ID );
			if ( $aid && ! isset( $posts[ $aid ] ) ) {
				$posts[ $aid ] = $p;
			}
		}
		return $posts;
	}

	/** Date non annullate degli eventi pubblicati, tra due giorni (inclusi). */
	private static function rows( array $posts, string $from, string $to ): array {
		if ( ! $posts ) {
			return array();
		}
		return array_values(
			array_filter(
				Plugin::activities()->sessions_between( $from, $to, 500 ),
				function ( $s ) use ( $posts ) {
					return isset( $posts[ (int) $s['activity_id'] ] );
				}
			)
		);
	}

	/**
	 * Un evento ricorrente non riempie l'elenco (il calendario mostra sempre tutte le date):
	 *  - corso: solo la prossima data;
	 *  - serie regolare (stesso giorno della settimana, ogni 7 giorni, almeno 3 date): una scheda con la prossima data
	 *    e la dicitura «Tutti i giovedì» (chiave `series_label`);
	 *  - poche date (fino a 5): tutte; di più e irregolari: la prossima con «e altre N date».
	 */
	private static function trim_recurring( array $rows, string $today = '' ): array {
		$by   = array();
		$keep = array();
		foreach ( $rows as $s ) {
			if ( '' !== $today && ActivityService::last_day( $s ) < $today ) {
				$keep[] = $s; // le date già passate restano una per una: l'elenco fa da storico
				continue;
			}
			$by[ (int) $s['activity_id'] ][] = $s;
		}
		foreach ( $by as $list ) {
			$n    = count( $list );
			$kind = (string) ( $list[0]['kind'] ?? '' );
			if ( ActivityKind::COURSE === $kind ) {
				$keep[] = $list[0];
				continue;
			}
			if ( 1 === $n ) {
				$keep[] = $list[0];
				continue;
			}
			if ( $n >= 3 && self::is_weekly( $list ) ) {
				$first                 = $list[0];
				$first['series_label'] = 'Ogni ' . wp_date( 'l', (int) strtotime( (string) $first['session_date'] . ' 12:00:00' ) );
				$keep[]                = $first;
				continue;
			}
			if ( $n <= 5 ) {
				foreach ( $list as $s ) {
					$keep[] = $s;
				}
				continue;
			}
			$first                 = $list[0];
			$first['series_label'] = 'e altre ' . ( $n - 1 ) . ' date';
			$keep[]                = $first;
		}
		usort(
			$keep,
			function ( $a, $b ) {
				return strcmp( (string) $a['session_date'] . (string) ( $a['start_time'] ?? '' ), (string) $b['session_date'] . (string) ( $b['start_time'] ?? '' ) );
			}
		);
		return $keep;
	}

	/** Le date sono a distanza di 7 giorni una dall'altra? */
	private static function is_weekly( array $list ): bool {
		for ( $i = 1, $c = count( $list ); $i < $c; $i++ ) {
			$d = ( strtotime( (string) $list[ $i ]['session_date'] . ' 12:00:00' ) - strtotime( (string) $list[ $i - 1 ]['session_date'] . ' 12:00:00' ) ) / DAY_IN_SECONDS;
			if ( 7 !== (int) round( $d ) ) {
				return false;
			}
		}
		return true;
	}

	/** Indirizzo della pagina corrente con i filtri indicati. */
	private static function view_url( array $args ): string {
		$base = (string) get_permalink();
		return add_query_arg( array_filter( $args, 'strlen' ), '' !== $base ? $base : home_url( '/' ) );
	}

	/** Barra dei filtri: scelta della vista e categorie. */
	private static function filter_bar( string $view, string $cat, string $ym ): string {
		$terms = get_terms( array( 'taxonomy' => self::TAXONOMY, 'hide_empty' => true ) );
		$valid = (bool) preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $ym );
		$month = 'mese' === $view ? ( $valid ? $ym : wp_date( 'Y-m' ) ) : ( $valid ? $ym : '' );
		$h     = '<nav class="asemf-filters" aria-label="Filtri degli eventi">';
		$h    .= '<span class="asemf-filter-group">'
			. '<a class="asemf-chip' . ( 'elenco' === $view ? ' is-on' : '' ) . '" href="' . esc_url( self::view_url( array( 'asem_cat' => $cat, 'asem_vista' => 'elenco', 'asem_mese' => $valid ? $ym : '' ) ) ) . '">Elenco</a>'
			. '<a class="asemf-chip' . ( 'mese' === $view ? ' is-on' : '' ) . '" href="' . esc_url( self::view_url( array( 'asem_cat' => $cat, 'asem_vista' => 'mese', 'asem_mese' => '' !== $ym ? $ym : wp_date( 'Y-m' ) ) ) ) . '">Calendario</a></span>';
		if ( $terms && ! is_wp_error( $terms ) ) {
			$h .= '<span class="asemf-filter-group"><a class="asemf-chip' . ( '' === $cat ? ' is-on' : '' ) . '" href="' . esc_url( self::view_url( array( 'asem_vista' => $view, 'asem_mese' => $month ) ) ) . '">Tutte le categorie</a>';
			foreach ( $terms as $t ) {
				$h .= '<a class="asemf-chip' . ( $cat === $t->slug ? ' is-on' : '' ) . '" href="' . esc_url( self::view_url( array( 'asem_cat' => $t->slug, 'asem_vista' => $view, 'asem_mese' => $month ) ) ) . '">' . esc_html( $t->name ) . '</a>';
			}
			$h .= '</span>';
		}
		return $h . '</nav>';
	}

	/** Calendario di un mese (Y-m; vuoto = mese in corso): gli eventi nei giorni, su telefono solo i giorni con eventi. */
	private static function calendar( string $cat, string $ym, string $empty = '' ): string {
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $ym ) ) {
			$ym = wp_date( 'Y-m' );
		}
		$first = (int) strtotime( $ym . '-01 12:00:00' );
		$days  = (int) gmdate( 't', $first );
		$last  = $ym . '-' . sprintf( '%02d', $days );
		$posts = self::posts_by_activity( $cat );
		$by    = array(); // giorno => date
		foreach ( self::rows( $posts, $ym . '-01', $last ) as $s ) {
			$from_day = max( (string) $s['session_date'], $ym . '-01' ); // una data su più giorni compare in ognuno dei giorni di questo mese
			$to_day   = min( ActivityService::last_day( $s ), $last );
			for ( $d = (int) substr( $from_day, 8, 2 ), $z = (int) substr( $to_day, 8, 2 ); $d <= $z; $d++ ) {
				$by[ $ym . '-' . sprintf( '%02d', $d ) ][] = $s;
			}
		}
		foreach ( $posts as $aid => $unused ) { // i corsi non hanno «date»: nel calendario compaiono con le loro lezioni settimanali
			$a = Plugin::activities()->get( (int) $aid );
			if ( ! $a || ActivityKind::COURSE !== $a['kind'] ) {
				continue;
			}
			$slots = array();
			foreach ( ActivityService::slots( $a ) as $sl ) {
				$slots[ (int) $sl['day'] ] = (string) ( $sl['start'] ?? '' );
			}
			foreach ( CourseCalendar::dates( $a, $ym . '-01', $last ) as $d ) {
				$dow = (int) gmdate( 'N', (int) strtotime( $d . ' 12:00:00' ) );
				$by[ $d ][] = array( 'activity_id' => (int) $aid, 'session_date' => $d, 'start_time' => $slots[ $dow ] ?? (string) ( $a['lesson_start'] ?? '' ) );
			}
		}
		$prev = gmdate( 'Y-m', (int) strtotime( $ym . '-01 -1 month' ) );
		$next = gmdate( 'Y-m', (int) strtotime( $ym . '-01 +1 month' ) );
		$h    = '<div class="asemf-cal-nav"><a class="asemf-chip" href="' . esc_url( self::view_url( array( 'asem_cat' => $cat, 'asem_vista' => 'mese', 'asem_mese' => $prev ) ) ) . '">← ' . esc_html( ucfirst( wp_date( 'F', (int) strtotime( $prev . '-01 12:00:00' ) ) ) ) . '</a>'
			. '<h3 class="asemf-month">' . esc_html( ucfirst( wp_date( 'F Y', $first ) ) ) . '</h3>'
			. '<a class="asemf-chip" href="' . esc_url( self::view_url( array( 'asem_cat' => $cat, 'asem_vista' => 'mese', 'asem_mese' => $next ) ) ) . '">' . esc_html( ucfirst( wp_date( 'F', (int) strtotime( $next . '-01 12:00:00' ) ) ) ) . ' →</a></div>';
		$h   .= '<table class="asemf-cal"><caption class="screen-reader-text">Eventi di ' . esc_html( wp_date( 'F Y', $first ) ) . '</caption><thead><tr>';
		foreach ( array( 'Lun', 'Mar', 'Mer', 'Gio', 'Ven', 'Sab', 'Dom' ) as $d ) {
			$h .= '<th scope="col">' . $d . '</th>';
		}
		$h     .= '</tr></thead><tbody>';
		$offset = (int) gmdate( 'N', $first ) - 1;
		$cells  = (int) ceil( ( $offset + $days ) / 7 ) * 7;
		$today  = Db::today();
		for ( $i = 0; $i < $cells; $i++ ) {
			if ( 0 === $i % 7 ) {
				$h .= '<tr>';
			}
			$day = $i - $offset + 1;
			if ( $day < 1 || $day > $days ) {
				$h .= '<td class="asemf-cal-out"></td>';
			} else {
				$date = $ym . '-' . sprintf( '%02d', $day );
				$list = $by[ $date ] ?? array();
				$cls  = 'asemf-cal-day' . ( $list ? ' has-events' : ' asemf-cal-empty' ) . ( $date === $today ? ' is-today' : '' );
				$h   .= '<td class="' . $cls . '"><span class="asemf-cal-num">' . (int) $day . '<span class="asemf-cal-wd"> ' . esc_html( wp_date( 'D', (int) strtotime( $date . ' 12:00:00' ) ) ) . '</span></span>';
				foreach ( $list as $s ) {
					$p  = $posts[ (int) $s['activity_id'] ];
					$h .= '<a class="asemf-cal-ev" href="' . esc_url( (string) get_permalink( $p ) ) . '">' . ( ! empty( $s['start_time'] ) ? '<span class="asemf-cal-time">' . esc_html( (string) $s['start_time'] ) . '</span> ' : '' ) . esc_html( get_the_title( $p ) ) . '</a>';
				}
				$h .= '</td>';
			}
			if ( 6 === $i % 7 ) {
				$h .= '</tr>';
			}
		}
		$h .= '</tbody></table>';
		if ( ! $by ) {
			$h .= '<p class="asemf-muted">' . esc_html( '' !== $empty ? $empty : 'Nessun evento in questo mese.' ) . '</p>';
		}
		return $h;
	}

	/** Una card: badge della data, locandina, categoria, titolo, orario, luogo, contributo. */
	private static function card( \WP_Post $post, array $a, array $s, int $ts, string $button = '' ): string {
		$url   = (string) get_permalink( $post );
		$cats  = get_the_terms( $post, self::TAXONOMY );
		$cat   = ( $cats && ! is_wp_error( $cats ) ) ? (string) $cats[0]->name : '';
		$where = ! empty( $s['location'] ) ? (string) $s['location'] : (string) ( $a['location'] ?? '' );
		$fee   = (int) $a['fee_cents'] > 0 ? Money::format( (int) $a['fee_cents'] ) : ( null !== $a['guest_fee_cents'] && (int) $a['guest_fee_cents'] > 0 ? 'Ospiti: ' . Money::format( (int) $a['guest_fee_cents'] ) : 'Gratuito' );
		$time  = ! empty( $s['start_time'] ) ? ( ! empty( $s['end_time'] ) ? $s['start_time'] . '–' . $s['end_time'] : $s['start_time'] ) : '';
		$h     = '<li class="asemf-card' . ( has_post_thumbnail( $post ) ? ' has-poster' : '' ) . '">';
		$h    .= '<a class="asemf-card-date" href="' . esc_url( $url ) . '" aria-hidden="true" tabindex="-1"><span class="asemf-card-day">' . esc_html( wp_date( 'j', $ts ) ) . '</span><span class="asemf-card-mon">' . esc_html( wp_date( 'M', $ts ) ) . '</span></a>';
		if ( has_post_thumbnail( $post ) ) {
			$h .= '<a class="asemf-card-poster" href="' . esc_url( $url ) . '" aria-hidden="true" tabindex="-1">' . wp_get_attachment_image( (int) get_post_thumbnail_id( $post ), 'medium' ) . '</a>';
		}
		$h .= '<div class="asemf-card-body">';
		if ( '' !== $cat ) {
			$h .= '<div class="asemf-card-cat">' . esc_html( $cat ) . '</div>';
		}
		$h .= '<h4 class="asemf-card-title"><a href="' . esc_url( $url ) . '">' . esc_html( get_the_title( $post ) ) . '</a></h4>';
		if ( ! empty( $s['end_date'] ) ) { // su più giorni: «Dal 12 al 14 giugno», con «In corso» finché dura
			$tse  = (int) strtotime( (string) $s['end_date'] . ' 12:00:00' );
			if ( wp_date( 'Y', $ts ) !== wp_date( 'Y', $tse ) ) { // a cavallo di due anni: «Dal 30 dicembre 2026 al 2 gennaio 2027»
				$span = 'Dal ' . wp_date( 'j F Y', $ts ) . ' al ' . wp_date( 'j F Y', $tse );
			} elseif ( wp_date( 'Y-m', $ts ) !== wp_date( 'Y-m', $tse ) ) { // a cavallo di due mesi: «Dal 30 maggio al 2 giugno»
				$span = 'Dal ' . wp_date( 'j F', $ts ) . ' al ' . wp_date( 'j F', $tse );
			} else {
				$span = 'Dal ' . wp_date( 'j', $ts ) . ' al ' . wp_date( 'j F', $tse );
			}
			$h   .= '<div class="asemf-small">' . esc_html( $span ) . ( '' !== $time ? esc_html( ' · ore ' . $time ) : '' ) . ( (string) $s['session_date'] <= Db::today() && (string) $s['end_date'] >= Db::today() ? ' <span class="asemf-badge">In corso</span>' : '' ) . '</div>';
		} else {
			$h .= '<div class="asemf-small">' . esc_html( ucfirst( wp_date( 'l j F', $ts ) ) . ( '' !== $time ? ' · ore ' . $time : '' ) ) . '</div>';
		}
		if ( ! empty( $s['series_label'] ) ) {
			$h .= '<div class="asemf-small"><strong>' . esc_html( (string) $s['series_label'] ) . '</strong></div>';
		}
		if ( '' !== $where ) {
			$h .= '<div class="asemf-small">' . esc_html( $where ) . '</div>';
		}
		$ex = has_excerpt( $post ) ? get_the_excerpt( $post ) : '';
		if ( '' !== $ex ) {
			$h .= '<p class="asemf-card-ex">' . esc_html( wp_trim_words( $ex, 28 ) ) . '</p>';
		}
		$h .= '<div class="asemf-card-foot"><span class="asemf-card-price">' . esc_html( $fee ) . '</span><a class="asemf-btn wp-element-button" href="' . esc_url( $url ) . '">' . esc_html( '' !== $button ? $button : ( ! ActivityService::online_bookable( $s ) ? 'Dettagli' : 'Dettagli e prenotazione' ) ) . '</a></div>';
		return $h . '</div></li>';
	}

	// ---------- Calendario (.ics) e dati strutturati ----------

	/** Date prenotabili o in programma dell'evento. @return array[] */
	/** Date future annullate (per dire «evento annullato» quando non ne resta nessuna). @return array[] */
	private static function cancelled_future( int $activity_id ): array {
		return array_values( array_filter( Plugin::activities()->sessions( $activity_id ), function ( $s ) {
			return ! empty( $s['cancelled_at'] ) && ActivityService::last_day( $s ) >= Db::today();
		} ) );
	}

	/** Date già passate e non annullate, dalla più vecchia. @return array[] */
	public static function past_sessions( int $activity_id ): array {
		return array_values( array_filter( Plugin::activities()->sessions( $activity_id ), function ( $s ) {
			return empty( $s['cancelled_at'] ) && ActivityService::last_day( $s ) < Db::today();
		} ) );
	}

	private static function upcoming_sessions( int $activity_id ): array {
		return array_values( array_filter( Plugin::activities()->sessions( $activity_id ), function ( $s ) {
			return empty( $s['cancelled_at'] ) && ActivityService::last_day( $s ) >= Db::today();
		} ) );
	}

	public static function maybe_ics(): void {
		if ( ! is_singular( self::POST_TYPE ) || empty( $_GET['asem_ics'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$ics = self::ics_for( $post );
		if ( '' === $ics ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $post->post_name ?: 'evento' ) . '.ics"' );
		echo $ics; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/**
	 * Le date da mettere nel calendario. Evento a turni (4/12/2026): chi ha prenotato riceve solo i turni suoi e delle persone che ha
	 * prenotato; gli altri un appuntamento per giorno, dal primo all'ultimo turno.
	 *
	 * @param array[] $sessions
	 * @return array[]
	 */
	public static function ics_sessions( array $a, array $sessions, ?int $person_id = null ): array {
		if ( (int) ( $a['slot_minutes'] ?? 0 ) <= 0 || ! $sessions ) {
			return $sessions;
		}
		if ( null === $person_id ) {
			$me        = MemberSession::logged_in() ? Access::current_person() : null;
			$person_id = $me ? (int) $me['id'] : 0;
		}
		if ( $person_id > 0 ) {
			$ids  = array_map( 'intval', array_column( $sessions, 'id' ) );
			$mine = array_map(
				'intval',
				(array) Db::db()->get_col( Db::db()->prepare( 'SELECT DISTINCT session_id FROM ' . Db::t( 'bookings' ) . " WHERE status = 'booked' AND ( person_id = %d OR booked_by = %d ) AND session_id IN (" . implode( ',', $ids ) . ')', $person_id, $person_id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- id interi
			);
			if ( $mine ) {
				return array_values( array_filter( $sessions, function ( $s ) use ( $mine ) {
					return in_array( (int) $s['id'], $mine, true );
				} ) );
			}
		}
		$days = array();
		foreach ( $sessions as $s ) {
			$d = (string) $s['session_date'];
			if ( ! isset( $days[ $d ] ) ) {
				$days[ $d ] = $s;
				continue;
			}
			if ( (string) $s['start_time'] < (string) $days[ $d ]['start_time'] ) {
				$days[ $d ]['start_time'] = $s['start_time'];
			}
			if ( (string) $s['end_time'] > (string) $days[ $d ]['end_time'] ) {
				$days[ $d ]['end_time'] = $s['end_time'];
			}
		}
		return array_values( $days );
	}

	/** Calendario delle date dell'evento; vuoto se non ce ne sono o se chi guarda non può leggere la pagina (contenuto riservato). */
	public static function ics_for( \WP_Post $post ): string {
		if ( ! Frontend\Restrict::can_view_post( (int) $post->ID ) ) {
			return '';
		}
		$aid = self::activity_of( (int) $post->ID );
		$a   = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( ! $a || ! ActivityKind::uses_sessions( (string) $a['kind'] ) ) {
			return '';
		}
		$events = array();
		foreach ( self::ics_sessions( $a, self::upcoming_sessions( $aid ) ) as $s ) {
			$events[] = array(
				'uid'         => 'asem-evento-' . (int) $s['id'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
				'summary'     => (string) $post->post_title,
				'date'        => (string) $s['session_date'],
				'end_date'    => ! empty( $s['end_date'] ) ? (string) $s['end_date'] : null,
				'start'       => ! empty( $s['start_time'] ) ? (string) $s['start_time'] : null,
				'end'         => ! empty( $s['end_time'] ) ? (string) $s['end_time'] : null,
				'location'    => (string) ( $s['location'] ?? '' ),
				'description' => wp_strip_all_tags( (string) get_the_excerpt( $post ) ),
				'url'         => (string) get_permalink( $post ),
			);
		}
		if ( ! $events ) {
			return '';
		}
		return Ics::calendar( (string) $post->post_title, $events, wp_timezone_string(), gmdate( 'Ymd\THis\Z' ) );
	}

	/** Dati strutturati schema.org/Event per i motori di ricerca. */
	public static function structured_data(): void {
		if ( ! is_singular( self::POST_TYPE ) ) {
			return;
		}
		$post = get_queried_object();
		$json = $post instanceof \WP_Post ? self::structured_json( $post ) : '';
		if ( '' !== $json ) {
			wp_print_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
		}
	}

	/** JSON-LD dell'evento; vuoto se non c'è nulla da dire o se chi guarda non può leggere la pagina (contenuto riservato). */
	public static function structured_json( \WP_Post $post ): string {
		if ( ! Frontend\Restrict::can_view_post( (int) $post->ID ) ) {
			return '';
		}
		$aid = self::activity_of( (int) $post->ID );
		$a   = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( ! $a || ! ActivityKind::uses_sessions( (string) $a['kind'] ) ) {
			return '';
		}
		$rows      = self::upcoming_sessions( $aid );
		$cancelled = false;
		if ( ! $rows ) {
			$rows      = self::cancelled_future( $aid ); // annullato: i motori di ricerca lo sanno (EventCancelled)
			$cancelled = (bool) $rows;
		}
		if ( ! $rows ) {
			return '';
		}
		$s   = $rows[0];
		$tz  = wp_timezone();
		$iso = function ( string $date, ?string $time ) use ( $tz ): string {
			try {
				return ( new \DateTimeImmutable( $date . ' ' . ( $time ?: '00:00' ), $tz ) )->format( \DateTimeInterface::ATOM );
			} catch ( \Exception $e ) {
				return $date;
			}
		};
		$data = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'Event',
			'name'                => (string) $post->post_title,
			'startDate'           => $iso( (string) $s['session_date'], $s['start_time'] ?? null ),
			'eventStatus'         => $cancelled ? 'https://schema.org/EventCancelled' : 'https://schema.org/EventScheduled',
			'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
			'url'                 => (string) get_permalink( $post ),
		);
		if ( ! empty( $s['end_time'] ) ) {
			$data['endDate'] = $iso( ActivityService::last_day( $s ), (string) $s['end_time'] );
		}
		if ( ! empty( $s['location'] ) ) {
			$data['location'] = array( '@type' => 'Place', 'name' => (string) $s['location'], 'address' => (string) $s['location'] );
		}
		$img = get_the_post_thumbnail_url( $post, 'large' );
		if ( $img ) {
			$data['image'] = $img;
		}
		$desc = wp_strip_all_tags( (string) get_the_excerpt( $post ) );
		if ( '' !== $desc ) {
			$data['description'] = $desc;
		}
		$org = (string) Settings::get( 'association_name' );
		if ( '' !== $org ) {
			$data['organizer'] = array( '@type' => 'Organization', 'name' => $org, 'url' => home_url( '/' ) );
		}
		$cap   = null === $s['capacity'] ? null : (int) $s['capacity'];
		$full  = null !== $cap && (int) ( $s['booked_count'] ?? 0 ) >= $cap;
		if ( $cancelled ) {
			return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		}
		$data['offers'] = array(
			'@type'         => 'Offer',
			'price'         => number_format( ( (int) $a['fee_cents'] ) / 100, 2, '.', '' ),
			'priceCurrency' => 'EUR',
			'availability'  => $full ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock',
			'url'           => (string) get_permalink( $post ),
		);
		return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
	}
}
