<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy (GDPR):
 *  - consenso/informativa: quando e come è stato registrato (cartaceo, sul sito, importato);
 *  - accesso: ogni persona (o l'amministratore) scarica i propri dati in JSON;
 *  - cancellazione: l'anonimizzazione toglie i dati personali ma lascia intatti i movimenti contabili (che l'associazione deve conservare);
 *  - ex soci da anonimizzare: persone inattive da più di N anni (impostabile), da confermare una per una o scegliendole dall'elenco.
 */
final class Privacy {

	const SOURCES = array( 'paper' => 'Modulo cartaceo', 'web' => 'Sul sito', 'verbal' => 'Verbale / altro', 'import' => 'Importato' );

	public static function register(): void {
		add_action( 'admin_post_asem_privacy_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_nopriv_asem_privacy_export', Csrf::nopriv( array( __CLASS__, 'handle_export' ), array( Csrf::class, 'to_login' ) ) );
	}

	// ---------- Consenso ----------

	/** @param int|null $by il tutore che dà il consenso per conto di un minore (null = lo dà la persona stessa) */
	public static function set_consent( int $person_id, string $source, ?int $by = null ): void {
		$p = Plugin::people()->get( $person_id );
		if ( ! $p ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		if ( ! isset( self::SOURCES[ $source ] ) ) {
			throw new \InvalidArgumentException( 'Modalità non valida.' );
		}
		Db::db()->update( Db::t( 'people' ), array( 'privacy_consent_at' => Db::now(), 'privacy_consent_source' => $source, 'privacy_consent_by' => $by && $by !== $person_id ? $by : null ), array( 'id' => $person_id ) );
		Audit::log( 'privacy.consent', 'person', $person_id, array( 'source' => $source ) + ( $by && $by !== $person_id ? array( 'by' => $by ) : array() ) );
	}

	public static function clear_consent( int $person_id ): void {
		Db::db()->update( Db::t( 'people' ), array( 'privacy_consent_at' => null, 'privacy_consent_source' => null, 'privacy_consent_by' => null ), array( 'id' => $person_id ) );
		Audit::log( 'privacy.consent_cleared', 'person', $person_id );
	}

	public static function has_consent( array $p ): bool {
		return ! empty( $p['privacy_consent_at'] );
	}

	// ---------- Accesso ai dati ----------

	/** Tutti i dati che il sito ha su una persona. */
	public static function export( int $person_id ): array {
		$p = Plugin::people()->get( $person_id );
		if ( ! $p ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		$db  = Db::db();
		$acts = Plugin::activities();
		$q   = function ( string $sql, array $args ) use ( $db ) {
			return $db->get_results( $db->prepare( $sql, $args ), ARRAY_A ) ?: array();
		};
		$bookings = array();
		foreach ( $acts->bookings_for_person( $person_id ) as $b ) {
			$bookings[] = array( 'evento' => $b['activity_name'], 'data' => $b['session_date'], 'stato' => $b['status'], 'ingresso' => $b['checked_in_at'] ?? null, 'contributo_cents' => (int) $b['fee_due_cents'] )
				+ ( ! empty( $b['booked_by'] ) && (int) $b['booked_by'] !== $person_id ? array( 'prenotata_da_un_altro_socio' => true, 'contributo_a_carico_di_chi_ha_prenotato' => true, 'confermata' => $b['confirmed_at'] ?? null, 'rifiutata' => $b['declined_at'] ?? null ) : array() );
		}
		// Le prenotazioni fatte per altri: evento, data e contributo (i dati delle altre persone non sono di chi chiede)
		$for_others = $q( 'SELECT a.name AS evento, s.session_date AS data, b.status AS stato, b.fee_due_cents AS contributo_cents FROM ' . Db::t( 'bookings' ) . ' b JOIN ' . Db::t( 'sessions' ) . ' s ON s.id = b.session_id JOIN ' . Db::t( 'activities' ) . ' a ON a.id = s.activity_id WHERE b.booked_by = %d AND b.person_id <> %d ORDER BY s.session_date', array( $person_id, $person_id ) );
		$courses = $q( 'SELECT a.name AS corso, e.start_month AS dal_mese, e.end_month AS al_mese FROM ' . Db::t( 'enrollments' ) . ' e JOIN ' . Db::t( 'activities' ) . ' a ON a.id = e.activity_id WHERE e.person_id = %d', array( $person_id ) );
		$memberships = $q( 'SELECT social_year AS anno, valid_from AS dal, valid_to AS al, source AS origine FROM ' . Db::t( 'memberships' ) . ' WHERE person_id = %d AND deleted_at IS NULL ORDER BY valid_from', array( $person_id ) );
		$payments = $q(
			'SELECT t.tx_date AS data, t.amount_cents AS importo_cents, t.method AS modalita, c.name AS voce, t.description AS descrizione, a.name AS attivita FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id LEFT JOIN ' . Db::t( 'activities' ) . ' a ON a.id = t.activity_id '
			. "WHERE t.voided_at IS NULL AND t.type IN ('income','expense') AND (t.person_id = %d OR t.payer_person_id = %d) ORDER BY t.tx_date",
			array( $person_id, $person_id )
		);
		$guests = array();
		foreach ( Plugin::people()->guests_of( $person_id ) as $g ) {
			$guests[] = array( 'nome' => trim( $g['first_name'] . ' ' . $g['last_name'] ), 'cellulare' => $g['phone'] );
		}
		$tutori = array();
		foreach ( Guardians::of( $person_id ) as $g ) {
			$tutori[] = array( 'nome' => trim( $g['first_name'] . ' ' . $g['last_name'] ), 'email' => $g['email'] );
		}
		$loans = $q(
			'SELECT i.name AS bene, l.quantity AS pezzi, l.lent_on AS uscita, l.due_on AS rientro_previsto, l.returned_on AS rientrato_il, l.notes_out AS note_uscita, l.notes_in AS note_rientro FROM ' . Db::t( 'loans' ) . ' l JOIN ' . Db::t( 'items' ) . ' i ON i.id = l.item_id WHERE l.person_id = %d ORDER BY l.lent_on',
			array( $person_id )
		);
		$polls = $q( 'SELECT po.title AS votazione, po.secret AS segreta, v.voted_at AS votato_il FROM ' . Db::t( 'poll_voters' ) . ' v JOIN ' . Db::t( 'polls' ) . ' po ON po.id = v.poll_id WHERE v.person_id = %d ORDER BY v.voted_at', array( $person_id ) );
		foreach ( $polls as &$pl ) {
			$pl['segreta'] = ! empty( $pl['segreta'] ) ? 'sì (la scelta non è registrata)' : 'no';
		}
		unset( $pl );
		$open_choices = $q( 'SELECT po.title AS votazione, o.label AS scelta FROM ' . Db::t( 'poll_votes' ) . ' pv JOIN ' . Db::t( 'polls' ) . ' po ON po.id = pv.poll_id JOIN ' . Db::t( 'poll_options' ) . ' o ON o.id = pv.option_id WHERE pv.person_id = %d ORDER BY po.id', array( $person_id ) );
		$export = array(
			'generato_il' => Db::now(),
			'associazione' => (string) Settings::get( 'association_name' ),
			'anagrafica'  => array(
				'tipo' => Levels::label( $p ), 'nome' => $p['first_name'], 'cognome' => $p['last_name'], 'email' => $p['email'], 'cellulare' => $p['phone'],
				'codice_fiscale' => $p['tax_code'], 'data_di_nascita' => $p['birth_date'] ?? null, 'indirizzo' => $p['address'] ?? null, 'cap' => $p['zip'] ?? null, 'comune' => $p['city'] ?? null, 'provincia' => $p['province'] ?? null, 'tessera' => $p['card_number'], 'iscritto_dal' => $p['joined_on'], 'carica' => BoardRole::label( $p['board_role'] ?? null ), 'uscito_il' => $p['left_on'] ?? null, 'motivo_uscita' => $p['left_reason'] ?? null, 'note' => $p['notes'],
				'regolamento_accettato' => $p['rules_accepted_at'] ?? null, 'regolamento_versione' => $p['rules_accepted_version'] ?? null,
				'consenso_privacy' => $p['privacy_consent_at'], 'consenso_modalita' => $p['privacy_consent_source'] ? ( self::SOURCES[ $p['privacy_consent_source'] ] ?? $p['privacy_consent_source'] ) : null,
			),
			'iscrizioni_tessera' => $memberships,
			'libro_soci_fotografato' => MemberBook::snapshot_export( $person_id ), // le righe dei libri soci degli anni fiscali chiusi in cui compare (restano per dovere di conservazione)
			'corsi'        => $courses,
			'prenotazioni' => $bookings,
			'contributi_a_lezione' => Db::db()->get_results( Db::db()->prepare( 'SELECT a.name AS corso, d.month AS mese, d.lessons AS lezioni, d.due_cents AS dovuto_centesimi FROM ' . Db::t( 'course_month_dues' ) . ' d JOIN ' . Db::t( 'activities' ) . ' a ON a.id = d.activity_id WHERE d.person_id = %d ORDER BY d.month', $person_id ), ARRAY_A ) ?: array(),
			'mensilita_moneta_interna' => Db::db()->get_results( Db::db()->prepare( 'SELECT a.name AS corso, c.month AS mese, c.credits AS quantita, c.cents AS valore_centesimi, c.status AS stato FROM ' . Db::t( 'course_credit_payments' ) . ' c JOIN ' . Db::t( 'activities' ) . ' a ON a.id = c.activity_id WHERE c.person_id = %d ORDER BY c.month', $person_id ), ARRAY_A ) ?: array(),
			'lezioni_annullate' => Db::db()->get_results( Db::db()->prepare( 'SELECT a.name AS corso, c.lesson_date AS lezione, c.cents AS importo_centesimi, c.status AS stato, c.makeup_date AS recupero FROM ' . Db::t( 'course_credits' ) . ' c JOIN ' . Db::t( 'activities' ) . ' a ON a.id = c.activity_id WHERE c.person_id = %d ORDER BY c.lesson_date', $person_id ), ARRAY_A ) ?: array(),
			'prove_gratuite' => array_map( function ( $t ) { return array( 'corso' => $t['activity_name'], 'giorno' => $t['trial_date'] ); }, Trials::of_person( $person_id ) ),
			'prenotazioni_fatte_per_altri' => $for_others,
			'altri_soci_possono_prenotare_per_me' => empty( $p['no_booking_by_others'] ),
			'verifica_in_due_passaggi_accesa' => ! empty( $p['tfa_on_at'] ), // solo sì o no: segreto e codici di riserva non escono mai
			'pagamenti'    => $payments,
			'ospiti_inseriti' => $guests,
			'tutori' => $tutori,
			'prestiti_di_beni' => $loans,
			'votazioni_a_cui_ha_partecipato' => $polls,
			'scelte_nelle_votazioni_palesi' => $open_choices,
		);
		return (array) apply_filters( 'asem_privacy_export', $export, $person_id ); // le estensioni aggiungono i loro dati
	}

	/**
	 * Frase per chi esegue una cancellazione o un'anonimizzazione: i dati minimi del libro soci restano nelle fotografie degli esercizi chiusi
	 * (dovere di conservazione), non si toccano. Vuota se la persona non compare in nessuna fotografia.
	 */
	public static function closed_books_note( int $person_id ): string {
		$n = MemberBook::snapshot_count_for( $person_id );
		return 0 === $n ? '' : ' Attenzione: i dati del libro soci (nome, codice fiscale, nascita, residenza, date) restano nei libri degli anni fiscali già chiusi (' . $n . ( 1 === $n ? ' libro' : ' libri' ) . '), perché la legge chiede di conservarli: non si eliminano né si rendono anonimi.';
	}

	/**
	 * Frase per chi anonimizza: nei movimenti degli esercizi già chiusi la descrizione non si riscrive (il chiuso è chiuso), quindi un nome scritto
	 * a mano lì può restare. Importi, categorie e date non contengono dati personali e non cambiano. Vuota se la persona non ha movimenti in esercizi chiusi.
	 */
	public static function closed_descriptions_note( int $person_id ): string {
		$db = Db::db();
		$n  = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'transactions' ) . " WHERE (person_id = %d OR payer_person_id = %d) AND description <> '' AND " . YearLock::in_closed_sql( 'tx_date' ), $person_id, $person_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- la condizione sugli anni fiscali chiusi è già preparata (date)
		return 0 === $n ? '' : ' Attenzione: ' . $n . ( 1 === $n ? ' movimento' : ' movimenti' ) . ' di anni fiscali già chiusi ' . ( 1 === $n ? 'ha' : 'hanno' ) . ' una descrizione che non si può più modificare: se contiene il nome della persona, resta. Per toglierlo devi riaprire l\'anno fiscale.';
	}

	public static function can_export( int $person_id ): bool {
		return $person_id > 0 && ( current_user_can( Plugin::CAP_OPS ) || current_user_can( 'asem_view_person', $person_id ) );
	}

	public static function export_url( int $person_id ): string {
		return Csrf::url( add_query_arg( array( 'action' => 'asem_privacy_export', 'person' => $person_id ), admin_url( 'admin-post.php' ) ), 'asem_privacy_export_' . $person_id );
	}

	public static function handle_export(): void {
		$pid = isset( $_GET['person'] ) ? (int) $_GET['person'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		Csrf::check( 'asem_privacy_export_' . $pid );
		if ( ! self::can_export( $pid ) ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		try {
			$data = self::export( $pid );
		} catch ( \InvalidArgumentException $e ) {
			wp_die( esc_html( $e->getMessage() ), 404 );
		}
		Audit::log( 'privacy.exported', 'person', $pid );
		$json = (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="miei-dati-' . gmdate( 'Y-m-d' ) . '.json"' );
		Download::bytes( $json );
		exit;
	}

	// ---------- Anonimizzazione ----------

	/** La scheda della persona, anche se eliminata (le eliminate prima della 1.3.44 hanno ancora i dati personali). */
	private static function row( int $person_id ): ?array {
		$db = Db::db();
		$r  = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE id = %d', $person_id ), ARRAY_A );
		return $r ?: null;
	}

	/**
	 * Lavoro notturno: anonimizza a lotti le persone eliminate quando eliminare non voleva ancora dire anonimizzare. Le domande di adesione
	 * respinte restano fuori: hanno la loro pulizia (dopo {@see Applications::REJECTED_DAYS} giorni, per l'eventuale restituzione della quota).
	 */
	public static function anonymize_deleted_job( int $limit = 50 ): int {
		$db  = Db::db();
		$ids = $db->get_col( $db->prepare( 'SELECT id FROM ' . Db::t( 'people' ) . " WHERE deleted_at IS NOT NULL AND anonymized_at IS NULL AND ( application_status IS NULL OR application_status <> 'rejected' ) ORDER BY id LIMIT %d", $limit ) ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella del plugin
		$n   = 0;
		foreach ( $ids as $id ) {
			try {
				self::anonymize( (int) $id );
				++$n;
			} catch ( \Throwable $e ) {
				Audit::log( 'person.anonymize_failed', 'person', (int) $id ); // senza il motivo: potrebbe contenere dati; si riprova la notte dopo
			}
		}
		return $n;
	}

	/** Condizione SQL «la persona ha una tessera che tocca un anno fiscale non chiuso» ($col: colonna con l'id della persona, scritta nel codice). */
	private static function open_member_sql( string $col ): string {
		// gli anni prima del primo anno fiscale del programma contano come chiusi (decisione del titolare del 10/12/2026); una sola lettura degli anni
		$db    = Db::db();
		$rows  = FiscalYears::all();
		$first = $rows ? FiscalYears::range( (int) min( array_column( $rows, 'year' ) ) )[0] : FiscalYears::range( FiscalYears::year_of( Db::today() ) )[0];
		$in    = function ( string $c ) use ( $rows, $db ): string {
			$parts = array();
			foreach ( $rows as $r ) {
				if ( 'closed' === $r['status'] ) {
					$span    = FiscalYears::range( (int) $r['year'] );
					$parts[] = $db->prepare( $c . ' BETWEEN %s AND %s', $span[0], $span[1] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di colonna scritto nel codice
				}
			}
			return $parts ? '(' . implode( ' OR ', $parts ) . ')' : '0 = 1';
		};
		return 'EXISTS (SELECT 1 FROM ' . Db::t( 'memberships' ) . ' om WHERE om.person_id = ' . $col . ' AND om.deleted_at IS NULL AND ' . $db->prepare( 'om.valid_to >= %s', $first ) . ' AND NOT (' . $in( 'om.valid_from' ) . ' AND ' . $in( 'om.valid_to' ) . '))';
	}

	/** È socio (ha una tessera) in un anno fiscale non ancora chiuso? Allora non è ancora un ex socio e non si anonimizza. */
	public static function member_in_open_year( int $person_id ): bool {
		$db = Db::db();
		return (bool) $db->get_var( 'SELECT ' . self::open_member_sql( (string) $person_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- id intero, condizioni sulle date già preparate
	}

	/**
	 * Motivo per cui una persona non si può anonimizzare ora, oppure '' se si può.
	 *
	 * @param bool $open_year false = senza il controllo «socio in un anno non chiuso» (per disattivarla con «Elimina persona»)
	 */
	public static function blocker( int $person_id, bool $open_year = true ): string {
		$db = Db::db();
		$p  = self::row( $person_id );
		if ( ! $p ) {
			return 'Persona non trovata.';
		}
		if ( ! empty( $p['anonymized_at'] ) ) {
			return 'È già stata resa anonima.';
		}
		if ( ! empty( $p['deleted_at'] ) ) {
			return ''; // eliminata prima che eliminare volesse dire anonimizzare: tessera, utente e legami sono già stati tolti, si anonimizza senza altri controlli
		}
		if ( ! empty( $p['wp_user_id'] ) && user_can( (int) $p['wp_user_id'], Plugin::CAP_OPS ) ) {
			return 'Ha il ruolo di amministratore del sito: toglilo prima.';
		}
		if ( ! empty( $p['board_role'] ) ) {
			return 'Ha una carica nel consiglio direttivo: toglila prima.';
		}
		if ( Plugin::people()->guests_of( $person_id ) ) {
			return 'Ha degli ospiti collegati: rendi anonimi o sposta prima loro.';
		}
		if ( (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'enrollments' ) . ' WHERE person_id = %d AND end_month IS NULL', $person_id ) ) > 0 ) {
			return 'È iscritta a un corso: termina prima l\'iscrizione.';
		}
		if ( Inventory::open_loans_of( $person_id ) > 0 ) {
			return 'Ha dei beni in prestito: registra prima il rientro.';
		}
		$future = (int) $db->get_var(
			$db->prepare(
				'SELECT COUNT(*) FROM ' . Db::t( 'bookings' ) . ' b JOIN ' . Db::t( 'sessions' ) . " s ON s.id = b.session_id WHERE b.person_id = %d AND b.status = 'booked' AND s.session_date >= %s AND s.cancelled_at IS NULL",
				$person_id,
				current_time( 'Y-m-d' )
			)
		);
		if ( $future > 0 ) {
			return 'Ha prenotazioni future: annullale prima.';
		}
		if ( Plugin::activities()->has_future_for_others( $person_id ) ) {
			return 'Ha prenotato per altre persone a date future: annulla prima quelle prenotazioni.';
		}
		if ( $open_year && self::member_in_open_year( $person_id ) ) { // decisione del titolare del 10/12/2026: resta nei dati dell'anno in cui è socio finché l'anno non si chiude
			return 'È socio in un anno fiscale non ancora chiuso: potrai renderlo anonimo dopo la chiusura dell\'anno. Intanto «Elimina persona» lo disattiva e gli toglie l\'accesso.';
		}
		return '';
	}

	/**
	 * Toglie i dati personali: nome, contatti, codice fiscale, tessera, note; scollega (e, se è solo un socio, elimina) l'utente del sito.
	 * I movimenti restano (obbligo di conservazione): il nome nelle descrizioni viene sostituito.
	 *
	 * @param bool $open_checked il chiamante ha già controllato che non sia socio in un anno non chiuso (una lettura in meno a persona)
	 * @throws \InvalidArgumentException
	 */
	public static function anonymize( int $person_id, bool $open_checked = false ): void {
		$why = self::blocker( $person_id, ! $open_checked );
		if ( '' !== $why ) {
			throw new \InvalidArgumentException( $why ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$p    = self::row( $person_id );
		$db   = Db::db();
		$name = Plugin::people()->full_name( $p );
		$uid  = (int) ( $p['wp_user_id'] ?? 0 );
		$db->update(
			Db::t( 'people' ),
			array(
				'first_name' => 'Persona', 'last_name' => 'anonimizzata #' . $person_id, 'email' => null, 'phone' => null, 'tax_code' => null, 'address' => null, 'zip' => null, 'city' => null, 'province' => null, 'profile_due' => 0, 'card_number' => null, 'notes' => null,
				'wp_user_id' => null, 'left_reason' => null, 'ex_member_reason' => null, 'family_head_id' => null, 'privacy_consent_at' => null, 'privacy_consent_source' => null, 'rules_accepted_at' => null, 'rules_accepted_version' => null, 'rules_accepted_source' => null, 'birth_date' => null, 'rules_accepted_by' => null, 'privacy_consent_by' => null, 'no_booking_by_others' => 1, 'application_data' => null, 'tfa_secret' => null, 'tfa_backup' => null, 'tfa_on_at' => null, 'tfa_last_step' => 0, 'anonymized_at' => Db::now(), 'updated_at' => Db::now(),
			),
			array( 'id' => $person_id )
		);
		$db->update( Db::t( 'people' ), array( 'family_head_id' => null ), array( 'family_head_id' => $person_id ) ); // chi faceva parte del suo nucleo
		Guardians::forget( $person_id );
		MemberSession::forget_person( $person_id ); // sessioni, password e codici di accesso proprio
		Frontend\Actions::forget_group_draft( $person_id );
		// Votazioni e prestiti: restano i numeri e lo storico dei beni, ma la persona non è più riconoscibile (il nome è già tolto dalla scheda).
		$db->update( Db::t( 'loans' ), array( 'notes_out' => '', 'notes_in' => '' ), array( 'person_id' => $person_id ) );
		do_action( 'asem_person_anonymized', $person_id, $uid, $name ); // le estensioni cancellano i loro dati della persona
		if ( $uid > 0 ) {
			$db->update( Db::t( 'notices' ), array( 'author_name' => 'Persona anonimizzata' ), array( 'author_user_id' => $uid ) ); // firma degli avvisi
		}
		self::scrub_copies( $person_id, $name );
		if ( '' !== trim( $name ) ) { // il nome scritto a mano nelle descrizioni dei movimenti
			// I movimenti di un esercizio chiuso non si toccano (il rendiconto è fotografato e la prima nota chiusa non cambia): lì la descrizione resta com'è.
			// È un'eccezione al dovere di anonimizzare, spiegata a chi esegue la richiesta con {@see Privacy::closed_descriptions_note()}.
			// Il nome può stare anche nei movimenti di un'altra persona (la restituzione a chi ha pagato per lui, il mese del figlio pagato dal genitore)
			// e scritto «Cognome Nome» a mano: si cerca in tutti i movimenti degli anni aperti. Un nome troppo corto resta limitato ai suoi movimenti.
			$variants = array_unique( array_filter( array( trim( $name ), trim( (string) $p['last_name'] . ' ' . (string) $p['first_name'] ) ) ) );
			foreach ( $variants as $v ) {
				$own = mb_strlen( $v ) < 5 ? $db->prepare( ' AND (person_id = %d OR payer_person_id = %d)', $person_id, $person_id ) : '';
				$db->query(
					$db->prepare(
						'UPDATE ' . Db::t( 'transactions' ) . ' SET description = REPLACE(description, %s, %s) WHERE description LIKE %s AND NOT ' . YearLock::in_closed_sql( 'tx_date' ) . $own, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- la condizione sugli anni fiscali chiusi e quella sulla persona sono già preparate
						$v,
						'[anonimizzato]',
						'%' . $db->esc_like( $v ) . '%'
					)
				);
			}
		}
		if ( $uid > 0 ) {
			$user = get_userdata( $uid );
			if ( $user && Gatekeeper::is_member_only( (array) $user->roles ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $uid );
			}
		}
		Audit::log( 'person.anonymized', 'person', $person_id, array( 'type' => $p['type'] ) ); // senza il nome
	}

	/** Le copie del nome e dei dati di una persona rimaste in altre tabelle: voci dei pagamenti online, nome dei fondi, dati precedenti salvati dagli import. */
	private static function scrub_copies( int $person_id, string $name ): void {
		$db = Db::db();
		// fondi per i rimborsi: il nome del volontario è nel nome del fondo
		if ( '' !== trim( $name ) ) {
			$db->query( $db->prepare( 'UPDATE ' . Db::t( 'funds' ) . ' SET name = REPLACE(name, %s, %s) WHERE person_id = %d', $name, '[anonimizzato]', $person_id ) );
		}
		// import: i dati che la scheda aveva prima dell'aggiornamento (servono ad annullare l'import)
		$imp = Db::t( 'import_batches' );
		foreach ( $db->get_results( "SELECT id, data FROM $imp WHERE data LIKE '%people_updated%'", ARRAY_A ) ?: array() as $r ) {
			$data = json_decode( (string) $r['data'], true );
			if ( is_array( $data ) && isset( $data['people_updated'][ $person_id ] ) ) {
				unset( $data['people_updated'][ $person_id ] );
				$db->update( $imp, array( 'data' => wp_json_encode( $data ) ), array( 'id' => (int) $r['id'] ) );
			}
		}
	}

	/**
	 * Si può scegliere nell'anonimizzazione in blocco? No se è stato socio in un anno fiscale non ancora chiuso (non è ancora un ex socio) o se è
	 * un fondatore non uscito (si rinnova da solo): per loro resta l'anonimizzazione dalla scheda, una per una.
	 *
	 * @return array{bulk:bool,why:string}
	 */
	public static function bulk_rule( bool $member_in_open_year, bool $auto_renewed ): array {
		if ( $member_in_open_year ) {
			return array( 'bulk' => false, 'why' => 'socio in un anno fiscale non ancora chiuso' );
		}
		return $auto_renewed ? array( 'bulk' => false, 'why' => 'socio fondatore, si rinnova da solo' ) : array( 'bulk' => true, 'why' => '' );
	}

	/** Delle persone scelte, quelle che si possono anonimizzare in blocco: solo chi è tra gli ex soci proposti. @param int[] $ids @return array[] come retention_candidates() */
	public static function bulk_candidates( array $ids ): array {
		$want = array_flip( array_map( 'intval', $ids ) );
		return array_values(
			array_filter(
				$want ? self::retention_candidates() : array(),
				function ( $c ) use ( $want ) {
					return $c['bulk'] && isset( $want[ $c['id'] ] );
				}
			)
		);
	}

	/**
	 * Anonimizza in blocco gli ex soci scelti, con gli stessi controlli di uno per uno. Si ferma dopo 15 secondi: gli altri restano nell'elenco.
	 *
	 * @param int[] $ids
	 * @return array{done:int,left:int} anonimizzati e rimasti
	 */
	public static function anonymize_many( array $ids ): array {
		$list    = self::bulk_candidates( $ids );
		$started = microtime( true );
		$done    = 0;
		foreach ( $list as $c ) {
			try {
				self::anonymize( $c['id'] );
				++$done;
			} catch ( \Throwable $e ) {
				Audit::log( 'person.anonymize_failed', 'person', $c['id'] ); // senza il motivo: potrebbe contenere dati
			}
			if ( microtime( true ) - $started >= 15 ) {
				break;
			}
		}
		if ( $done > 0 ) {
			Audit::log( 'person.anonymized_many', 'person', null, array( 'count' => $done ) );
		}
		return array( 'done' => $done, 'left' => count( $list ) - $done );
	}

	/**
	 * Persone inattive da più di N anni (ultimo movimento, iscrizione, prenotazione o registrazione) che si possono anonimizzare.
	 *
	 * @return array[] id, name, type, last_seen, bulk (si può scegliere nell'anonimizzazione in blocco), why (perché no)
	 */
	public static function retention_candidates( ?int $years = null, int $limit = 100 ): array {
		$years = $years ?? max( 1, (int) Settings::get( 'privacy_retention_years' ) );
		$limit_date = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . $years . ' years' ) );
		$db  = Db::db();
		$p   = Db::t( 'people' );
		// socio in un anno fiscale non ancora chiuso: non è ancora un ex socio (decisione del titolare del 10/12/2026), resta nei dati di quell'anno
		$open = self::open_member_sql( 'p.id' ) . ' AS open_member, ';
		$sql  = "SELECT p.id, p.first_name, p.last_name, p.type, p.left_on, " . $open . "GREATEST(COALESCE(p.joined_on, DATE(p.created_at)), DATE(p.created_at), "
			. 'COALESCE((SELECT MAX(m.valid_to) FROM ' . Db::t( 'memberships' ) . " m WHERE m.person_id = p.id AND m.deleted_at IS NULL), '1970-01-01'), "
			. 'COALESCE((SELECT MAX(s.session_date) FROM ' . Db::t( 'bookings' ) . ' b JOIN ' . Db::t( 'sessions' ) . " s ON s.id = b.session_id WHERE b.person_id = p.id), '1970-01-01'), "
			. 'COALESCE((SELECT MAX(t.tx_date) FROM ' . Db::t( 'transactions' ) . " t WHERE t.person_id = p.id OR t.payer_person_id = p.id), '1970-01-01'), "
			. 'COALESCE((SELECT MAX(tr.trial_date) FROM ' . Db::t( 'trials' ) . " tr WHERE tr.person_id = p.id), '1970-01-01'), "
			. 'COALESCE((SELECT MAX(CONCAT(e.start_month, \'-28\')) FROM ' . Db::t( 'enrollments' ) . " e WHERE e.person_id = p.id), '1970-01-01')) AS last_seen "
			. "FROM $p p WHERE p.deleted_at IS NULL AND p.anonymized_at IS NULL "
			. 'HAVING last_seen < %s ORDER BY last_seen, p.id LIMIT %d';
		$out = array();
		foreach ( $db->get_results( $db->prepare( $sql, $limit_date, $limit * 3 ), ARRAY_A ) ?: array() as $r ) {
			if ( '' !== self::blocker( (int) $r['id'] ) ) {
				continue;
			}
			if ( MemberType::SUPPORTER === $r['type'] && $r['last_seen'] >= gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . PrivacyNotice::ACCOUNTING_YEARS . ' years' ) ) ) {
				continue; // chi ha donato resta finché dura l'obbligo di conservare la ricevuta, non solo per gli anni di inattività dei soci
			}
			$out[] = array( 'id' => (int) $r['id'], 'name' => trim( $r['first_name'] . ' ' . $r['last_name'] ), 'type' => $r['type'], 'last_seen' => $r['last_seen'] ) + self::bulk_rule( ! empty( $r['open_member'] ), MemberType::is_auto_renewed( (string) $r['type'] ) && empty( $r['left_on'] ) );
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
