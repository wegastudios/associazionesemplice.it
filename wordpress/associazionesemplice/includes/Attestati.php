<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Attestati di partecipazione a corsi ed eventi (Associazione Semplice Pro): impostazioni di ogni attività, calcolo di presenze e ore dal registro
 * presenze, soglia, firmatari, testo e registro di quelli rilasciati (numero progressivo per anno, mai doppio per la stessa attività, persona e periodo).
 *
 * Gli attestati non si conservano come file: il PDF si rigenera dal registro. Le regole pure stanno in {@see AttestatoRules}, le firme in {@see Signatures}.
 */
final class Attestati {

	const TABLE_ACTIVITIES = 'attestato_activities';
	const TABLE            = 'attestati';

	/** Chi ha generato l'attestato dall'area soci (il socio stesso o chi ne è responsabile). */
	const BY_MEMBER = 'socio';

	private static function db(): \wpdb {
		return Db::db();
	}

	// ---------- Impostazioni di un'attività ----------

	/** Le impostazioni dell'attività (quelle di partenza se non è mai stata salvata). @return array{enabled:int,signers:string,signer_person_id:int,min_pct:int,custom_text:string} */
	public static function settings( int $activity_id ): array {
		$r = self::db()->get_row( self::db()->prepare( 'SELECT enabled, signers, signer_person_id, min_pct, custom_text FROM ' . Db::t( self::TABLE_ACTIVITIES ) . ' WHERE activity_id = %d', $activity_id ), ARRAY_A );
		return $r ? AttestatoRules::clean( $r ) : AttestatoRules::defaults();
	}

	/** L'attività rilascia l'attestato? */
	public static function enabled( int $activity_id ): bool {
		return ! empty( self::settings( $activity_id )['enabled'] );
	}

	/** Attività con l'attestato acceso, tra quelle indicate. @param int[] $activity_ids @return array<int,bool> */
	public static function enabled_among( array $activity_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $activity_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$db  = self::db();
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out = array();
		foreach ( $db->get_col( $db->prepare( 'SELECT activity_id FROM ' . Db::t( self::TABLE_ACTIVITIES ) . " WHERE enabled = 1 AND activity_id IN ($in)", $ids ) ) ?: array() as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- i segnaposto sono %d, uno per id
			$out[ (int) $id ] = true;
		}
		return $out;
	}

	/** Salva le impostazioni dell'attività (dal modulo della scheda). Il responsabile scelto deve essere l'istruttore o una persona dello staff. */
	public static function set_settings( int $activity_id, array $in ): void {
		$a = Plugin::activities()->get( $activity_id );
		if ( ! $a ) {
			throw new \InvalidArgumentException( Texts::t( 'Attività non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$s = AttestatoRules::clean( $in );
		if ( $s['signer_person_id'] > 0 && ! isset( self::staff_choices( $a )[ $s['signer_person_id'] ] ) ) {
			$s['signer_person_id'] = 0; // una persona che non è dell'attività non firma: si torna all'istruttore
		}
		$row = $s + array( 'updated_by' => get_current_user_id() ?: null, 'updated_at' => Db::now() );
		$row['signer_person_id'] = $s['signer_person_id'] ?: null;
		$tbl = Db::t( self::TABLE_ACTIVITIES );
		if ( self::db()->get_var( self::db()->prepare( "SELECT COUNT(*) FROM $tbl WHERE activity_id = %d", $activity_id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
			self::db()->update( $tbl, $row, array( 'activity_id' => $activity_id ) );
		} else {
			self::db()->insert( $tbl, $row + array( 'activity_id' => $activity_id ) );
		}
	}

	/** Eliminata un'attività: si tolgono le sue impostazioni (il registro degli attestati rilasciati resta). @param int|string $activity_id */
	public static function activity_deleted( $activity_id ): void {
		self::db()->delete( Db::t( self::TABLE_ACTIVITIES ), array( 'activity_id' => (int) $activity_id ) );
	}

	// ---------- Impostazioni generali ----------

	/** Il modello generale del testo (quello di partenza se l'associazione non l'ha cambiato). */
	public static function template(): string {
		$t = trim( (string) Settings::get( 'attestato_text' ) );
		return '' !== $t ? $t : Texts::t( AttestatoRules::DEFAULT_TEXT ); // nella lingua del sito, con gli stessi segnaposto
	}

	/** La riga in fondo all'attestato; vuota se l'associazione l'ha spenta. */
	public static function footer(): string {
		$on = Settings::get( 'attestato_footer_on' );
		if ( null !== $on && empty( $on ) ) {
			return '';
		}
		$t = trim( (string) Settings::get( 'attestato_footer' ) );
		return '' !== $t ? $t : Texts::t( AttestatoRules::DEFAULT_FOOTER );
	}

	/** Il testo che usa l'attività: il suo, oppure il modello generale. */
	public static function template_for( int $activity_id ): string {
		$own = trim( self::settings( $activity_id )['custom_text'] );
		return '' !== $own ? $own : self::template();
	}

	// ---------- Firmatari ----------

	/** Il presidente indicato in anagrafica (carica «Presidente»), se c'è. */
	public static function president(): ?array {
		foreach ( Plugin::people()->board() as $b ) {
			if ( BoardRole::PRESIDENT === $b['board_role'] ) {
				return $b;
			}
		}
		return null;
	}

	/**
	 * Chi può firmare come responsabile: l'istruttore (o il referente) dell'attività e le persone dello staff dell'evento.
	 *
	 * @return array<int,string> person_id => nome
	 */
	public static function staff_choices( array $a ): array {
		$out = array();
		$iid = (int) ( $a['instructor_person_id'] ?? 0 );
		if ( $iid > 0 ) {
			$p = Plugin::people()->get( $iid );
			if ( $p && empty( $p['deleted_at'] ) ) {
				$out[ $iid ] = trim( $p['first_name'] . ' ' . $p['last_name'] );
			}
		}
		foreach ( Plugin::activities()->staff( (int) $a['id'] ) as $s ) {
			$out[ (int) $s['person_id'] ] = trim( $s['first_name'] . ' ' . $s['last_name'] );
		}
		return $out;
	}

	/**
	 * Le firme dell'attestato di un'attività, nell'ordine in cui vanno sul PDF: il presidente e/o il responsabile scelto (se non è scelto o non è più
	 * dell'attività, l'istruttore). Chi manca (nessun presidente in anagrafica, nessun istruttore) non c'è: la scheda dell'attività lo segnala.
	 *
	 * @return array[] role ('president'|'staff'), person_id, name, label («Il presidente», «L'istruttore», «Il responsabile»), has_signature
	 */
	public static function signers( int $activity_id ): array {
		$a = Plugin::activities()->get( $activity_id );
		if ( ! $a ) {
			return array();
		}
		$s   = self::settings( $activity_id );
		$out = array();
		foreach ( AttestatoRules::signer_roles( $s['signers'] ) as $role ) {
			if ( 'president' === $role ) {
				$p = self::president();
				if ( $p ) {
					$out[] = array( 'role' => 'president', 'person_id' => (int) $p['id'], 'name' => trim( $p['first_name'] . ' ' . $p['last_name'] ), 'label' => Texts::t( 'Il presidente' ) );
				}
				continue;
			}
			$choices = self::staff_choices( $a );
			$pid     = (int) $s['signer_person_id'];
			if ( ! isset( $choices[ $pid ] ) ) {
				$pid = (int) ( $a['instructor_person_id'] ?? 0 );
			}
			if ( isset( $choices[ $pid ] ) ) {
				$instructor = $pid === (int) ( $a['instructor_person_id'] ?? 0 ) && ActivityKind::COURSE === (string) $a['kind'];
				$out[]      = array( 'role' => 'staff', 'person_id' => $pid, 'name' => $choices[ $pid ], 'label' => $instructor ? Texts::t( 'L\'istruttore' ) : Texts::t( 'Il responsabile' ) );
			}
		}
		$have = Signatures::have( array_column( $out, 'person_id' ) );
		foreach ( $out as &$o ) {
			$o['has_signature'] = isset( $have[ $o['person_id'] ] );
		}
		unset( $o );
		return $out;
	}

	/**
	 * Avvisi per la scheda dell'attività, senza bloccare il salvataggio: firmatario senza firma caricata, nessun presidente in anagrafica, nessun responsabile.
	 *
	 * @return string[]
	 */
	public static function warnings( int $activity_id ): array {
		$s = self::settings( $activity_id );
		if ( empty( $s['enabled'] ) ) {
			return array();
		}
		$out   = array();
		$roles = AttestatoRules::signer_roles( $s['signers'] );
		$sig   = self::signers( $activity_id );
		$found = array_column( $sig, 'role' );
		if ( in_array( 'president', $roles, true ) && ! in_array( 'president', $found, true ) ) {
			$out[] = Texts::t( 'L\'associazione non ha un presidente indicato in anagrafica: l\'attestato esce senza la sua firma. Indicalo nella scheda della persona (carica nel consiglio direttivo).' );
		}
		if ( in_array( 'staff', $roles, true ) && ! in_array( 'staff', $found, true ) ) {
			$out[] = Texts::t( 'L\'attività non ha un istruttore o un responsabile che firmi: sceglilo qui sopra, oppure indica l\'istruttore dell\'attività.' );
		}
		foreach ( $sig as $g ) {
			if ( ! $g['has_signature'] ) {
				$out[] = Texts::t( '{nome} non ha ancora caricato la firma: sull\'attestato resta la riga vuota con il nome.', array( 'nome' => $g['name'] ) );
			}
		}
		return $out;
	}

	// ---------- Periodo ----------

	/**
	 * Il periodo dell'attestato: per un evento dalla prima all'ultima data; per un corso l'anno delle attività (stretto alle date di inizio e fine del corso,
	 * se ci sono). La segreteria può indicare un periodo diverso. `last` è l'ultima data in cui l'attività si tiene nel periodo: dal giorno dopo
	 * l'attestato si può rilasciare.
	 *
	 * @return array{from:string,to:string,last:string}
	 * @throws \InvalidArgumentException con un periodo scelto non valido
	 */
	public static function period( array $a, string $from = '', string $to = '' ): array {
		if ( '' !== $from || '' !== $to ) {
			try {
				list( $from, $to ) = AttestatoRules::custom_period( $from, $to );
			} catch ( \InvalidArgumentException $e ) {
				throw new \InvalidArgumentException( Texts::t( $e->getMessage() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
		} elseif ( ActivityKind::uses_sessions( (string) $a['kind'] ) ) {
			$db    = self::db();
			$range = $db->get_row( $db->prepare( 'SELECT MIN(session_date) AS f, MAX(COALESCE(end_date, session_date)) AS t FROM ' . Db::t( 'sessions' ) . ' WHERE activity_id = %d AND cancelled_at IS NULL', (int) $a['id'] ), ARRAY_A );
			$from  = (string) ( $range['f'] ?? '' );
			$to    = (string) ( $range['t'] ?? '' );
			if ( '' === $from ) {
				return array( 'from' => '', 'to' => '', 'last' => '' );
			}
		} else {
			$sy = SocialYear::from_label( (string) $a['social_year'], Settings::start_month() );
			list( $from, $to ) = AttestatoRules::course_period( $sy->start()->format( 'Y-m-d' ), $sy->end()->format( 'Y-m-d' ), (string) ( $a['starts_on'] ?? '' ), (string) ( $a['ends_on'] ?? '' ) );
		}
		$dates = Attendance::lesson_dates( $a, $from, $to );
		$last  = $dates ? (string) max( $dates ) : $to;
		return array( 'from' => $from, 'to' => $to, 'last' => $last );
	}

	// ---------- Calcolo ----------

	/**
	 * Minuti di ogni incontro, per data: eventi dagli orari delle date, corsi dall'orario delle lezioni (o da quello della lezione spostata).
	 *
	 * @param string[] $dates
	 * @return array<string,int|null> data => minuti (null = orario sconosciuto)
	 */
	public static function date_minutes( array $a, array $dates ): array {
		$out = array();
		if ( ! $dates ) {
			return $out;
		}
		if ( ActivityKind::uses_sessions( (string) $a['kind'] ) ) {
			$db    = self::db();
			$marks = implode( ',', array_fill( 0, count( $dates ), '%s' ) );
			$args  = array_merge( array( (int) $a['id'] ), array_values( $dates ) );
			$rows  = $db->get_results( $db->prepare( 'SELECT session_date, end_date, start_time, end_time FROM ' . Db::t( 'sessions' ) . " WHERE activity_id = %d AND cancelled_at IS NULL AND session_date IN ($marks)", $args ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- segnaposto generati, uno per data
			$unknown = array();
			foreach ( $dates as $d ) {
				$out[ (string) $d ] = null;
			}
			foreach ( $rows as $r ) {
				$d = (string) $r['session_date'];
				if ( ! empty( $r['end_date'] ) && (string) $r['end_date'] !== $d ) {
					$unknown[ $d ] = true; // una data su più giorni: gli orari dicono inizio e fine, non quante ore
					continue;
				}
				$m = AttestatoRules::minutes_between( $r['start_time'] ?? null, $r['end_time'] ?? null );
				if ( null !== $m ) {
					$out[ $d ] = (int) $out[ $d ] + $m;
				}
			}
			foreach ( array_keys( $unknown ) as $d ) {
				$out[ $d ] = null;
			}
			return $out;
		}
		$lessons = ActivityService::lessons( $a );
		$ex      = LessonExceptions::between( (string) min( $dates ), (string) max( $dates ), (int) $a['id'] );
		foreach ( $dates as $d ) {
			$out[ (string) $d ] = AttestatoRules::course_minutes( $lessons, $ex, (string) $d );
		}
		return $out;
	}

	/**
	 * Partecipanti di un'attività nel periodo, con presenze, incontri registrati (solo le date con le presenze segnate), minuti, percentuale e se
	 * l'attestato si può rilasciare.
	 *
	 * @return array{period:array{from:string,to:string,last:string},min_pct:int,people:array[]} ogni persona: person_id, first_name, last_name,
	 *         presenze, totale, minuti (null = senza orari), pct, needed, reaches, available_from, eligible
	 */
	public static function overview( int $activity_id, string $from = '', string $to = '', ?string $today = null ): array {
		$a = Plugin::activities()->get( $activity_id );
		if ( ! $a ) {
			throw new \InvalidArgumentException( Texts::t( 'Attività non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$period = self::period( $a, $from, $to );
		$min    = (int) self::settings( $activity_id )['min_pct'];
		$out    = array( 'period' => $period, 'min_pct' => $min, 'people' => array() );
		if ( '' === $period['from'] ) {
			return $out;
		}
		$today = $today ?: Db::today();
		$sum   = Attendance::summary( $activity_id, $period['from'], $period['to'] );
		$mins  = self::date_minutes( $a, $sum['dates'] );
		foreach ( $sum['people'] as $p ) {
			$row             = AttestatoRules::outcome( (int) $p['presenze'], (int) $p['totale'], $min, $period['last'], $today );
			$out['people'][] = array(
				'person_id'  => (int) $p['person_id'],
				'first_name' => (string) $p['first_name'],
				'last_name'  => (string) $p['last_name'],
				'minuti'     => AttestatoRules::sum_minutes( $p['by_date'], $mins ),
			) + $row;
		}
		return $out;
	}

	/** L'esito di una persona (null se non compare nel registro presenze del periodo). */
	public static function for_person( int $activity_id, int $person_id, string $from = '', string $to = '', ?string $today = null ): ?array {
		$o = self::overview( $activity_id, $from, $to, $today );
		foreach ( $o['people'] as $p ) {
			if ( $p['person_id'] === $person_id ) {
				return $p + array( 'period' => $o['period'], 'min_pct' => $o['min_pct'] );
			}
		}
		return null;
	}

	/** Perché l'attestato non si può ancora rilasciare a questa persona ('' se si può). */
	public static function reason_not_eligible( ?array $p ): string {
		if ( ! $p || $p['totale'] < 1 ) {
			return Texts::t( 'Nel registro presenze non ci sono incontri di questa persona nel periodo.' );
		}
		if ( ! $p['reaches'] ) {
			return Texts::t( 'Per l\'attestato servono almeno {needed} presenze su {totale} incontri (ora sono {presenze}).', array( 'needed' => (int) $p['needed'], 'totale' => (int) $p['totale'], 'presenze' => (int) $p['presenze'] ) );
		}
		if ( ! $p['eligible'] ) {
			return Texts::t( 'L\'attestato sarà disponibile dal {data}, dopo l\'ultimo incontro.', array( 'data' => AttestatoRules::it_date( (string) $p['available_from'] ) ) );
		}
		return '';
	}

	// ---------- Registro ----------

	/**
	 * Rilascia l'attestato (o ritrova quello già rilasciato per la stessa attività, persona e periodo: stesso numero, presenze e ore aggiornate).
	 * Ogni rilascio va nel registro delle azioni.
	 *
	 * @param string $by self::BY_MEMBER se lo chiede il socio dall'area soci, altrimenti '' (l'utente collegato)
	 * @return array la riga del registro (id, year, numero, activity_id, person_id, period_from, period_to, presenze, totale, minuti, firmatari, issued_at, issued_by, sent_at)
	 * @throws \InvalidArgumentException se l'attività non rilascia l'attestato o la persona non lo può avere
	 */
	public static function issue( int $activity_id, int $person_id, string $from = '', string $to = '', string $by = '' ): array {
		if ( ! Edition::has( 'attestati' ) ) {
			throw new \InvalidArgumentException( Edition::missing_message( 'attestati' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! self::enabled( $activity_id ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Questa attività non rilascia l\'attestato di partecipazione.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$p   = self::for_person( $activity_id, $person_id, $from, $to );
		$why = self::reason_not_eligible( $p );
		if ( '' !== $why ) {
			throw new \InvalidArgumentException( $why ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$signers = implode( ',', array_map( function ( $s ) {
			return $s['role'] . ':' . $s['person_id'];
		}, self::signers( $activity_id ) ) );
		$figures = array( 'presenze' => (int) $p['presenze'], 'totale' => (int) $p['totale'], 'minuti' => $p['minuti'], 'firmatari' => $signers );
		$db      = self::db();
		$tbl     = Db::t( self::TABLE );
		$lname   = Db::lock_name( 'asem_attestato_number' );
		$lock    = (int) $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 5)', $lname ) );
		try {
			$have = $db->get_row( $db->prepare( "SELECT * FROM $tbl WHERE activity_id = %d AND person_id = %d AND period_from = %s AND period_to = %s", $activity_id, $person_id, $p['period']['from'], $p['period']['to'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
			if ( $have ) {
				$db->update( $tbl, $figures, array( 'id' => (int) $have['id'] ) ); // stesso attestato: stesso numero, dati del registro presenze di oggi
				$id     = (int) $have['id'];
				$reused = true;
			} else {
				$year = (int) substr( Db::today(), 0, 4 );
				$max  = $db->get_var( $db->prepare( "SELECT MAX(numero) FROM $tbl WHERE year = %d", $year ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
				$new  = $figures + array(
					'year'        => $year,
					'numero'      => AttestatoRules::next_number( null === $max ? null : (int) $max ),
					'activity_id' => $activity_id,
					'person_id'   => $person_id,
					'period_from' => $p['period']['from'],
					'period_to'   => $p['period']['to'],
					'issued_at'   => Db::now(),
					'issued_by'   => self::BY_MEMBER === $by ? self::BY_MEMBER : (string) get_current_user_id(),
				);
				if ( ! $db->insert( $tbl, $new ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Il numero dell\'attestato non è stato assegnato: riprova.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				$id     = (int) $db->insert_id;
				$reused = false;
			}
		} finally {
			if ( $lock ) {
				$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $lname ) );
			}
		}
		$row = self::get( $id );
		Audit::log( 'attestato.issued', 'attestato', $id, array( 'number' => self::number_label( $row ), 'activity' => $activity_id, 'again' => $reused ? 1 : 0, 'via' => self::BY_MEMBER === $by ? 'area soci' : 'pannello' ) ); // niente nomi
		return $row;
	}

	public static function get( int $id ): ?array {
		$r = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( self::TABLE ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $r ?: null;
	}

	/** Attestati rilasciati per un'attività (dal più recente). @return array[] */
	public static function issued_for_activity( int $activity_id ): array {
		return self::db()->get_results( self::db()->prepare( 'SELECT * FROM ' . Db::t( self::TABLE ) . ' WHERE activity_id = %d ORDER BY id DESC', $activity_id ), ARRAY_A ) ?: array();
	}

	/** Attestati rilasciati a una persona (dal più recente). @return array[] */
	public static function issued_for_person( int $person_id ): array {
		return self::db()->get_results( self::db()->prepare( 'SELECT * FROM ' . Db::t( self::TABLE ) . ' WHERE person_id = %d ORDER BY id DESC', $person_id ), ARRAY_A ) ?: array();
	}

	/** «12/2026». */
	public static function number_label( ?array $row ): string {
		return $row ? (int) $row['numero'] . '/' . (int) $row['year'] : '';
	}

	/** L'attestato è stato mandato per email: si ricorda quando, e va nel registro delle azioni. */
	public static function mark_sent( int $id ): void {
		self::db()->update( Db::t( self::TABLE ), array( 'sent_at' => Db::now() ), array( 'id' => $id ) );
		Audit::log( 'attestato.sent', 'attestato', $id, array( 'number' => self::number_label( self::get( $id ) ) ) );
	}

	// ---------- Testo e destinatari ----------

	/**
	 * Tutto quello che serve al PDF di un attestato del registro: testo con i segnaposto sostituiti, riga in fondo, numero, data, associazione e firme.
	 *
	 * @return array{number:string,issued_on:string,title:string,text:string,footer:string,association:string,tax_code:string,signers:array[],person:array,activity:array,record:array}
	 * @throws \InvalidArgumentException
	 */
	public static function document( int $id ): array {
		$r = self::get( $id );
		$a = $r ? Plugin::activities()->get( (int) $r['activity_id'] ) : null;
		$p = $r ? Plugin::people()->get( (int) $r['person_id'] ) : null;
		if ( ! $r || ! $a || ! $p ) {
			throw new \InvalidArgumentException( Texts::t( 'Attestato non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$assoc = (string) Settings::get( 'association_name' );
		$text  = AttestatoRules::render(
			self::template_for( (int) $a['id'] ),
			array(
				'nome'         => (string) $p['first_name'],
				'cognome'      => (string) $p['last_name'],
				'attivita'     => (string) $a['name'],
				'dal'          => (string) $r['period_from'],
				'al'           => (string) $r['period_to'],
				'presenze'     => (int) $r['presenze'],
				'totale'       => (int) $r['totale'],
				'minuti'       => null === $r['minuti'] ? null : (int) $r['minuti'],
				'associazione' => $assoc,
			)
		);
		return array(
			'number'      => self::number_label( $r ),
			'issued_on'   => substr( (string) $r['issued_at'], 0, 10 ),
			'title'       => Texts::t( 'Attestato di partecipazione' ),
			'text'        => $text,
			'footer'      => self::footer(),
			'association' => $assoc,
			'tax_code'    => (string) Settings::get( 'tax_code' ),
			'signers'     => self::signers( (int) $a['id'] ),
			'person'      => $p,
			'activity'    => $a,
			'record'      => $r,
		);
	}

	/**
	 * A chi mandare l'attestato di una persona: la sua email; per un minore i suoi responsabili; per un ospite senza email chi lo ospita
	 * (come gli altri avvisi). Vuoto se nessuno ha un'email.
	 *
	 * @return array[] email, name, about (di chi si parla, se non è il destinatario)
	 */
	public static function recipients( int $person_id ): array {
		$p = Plugin::people()->get( $person_id );
		if ( ! $p || ! empty( $p['anonymized_at'] ) || ! empty( $p['deleted_at'] ) ) {
			return array();
		}
		if ( Age::is_minor( $p['birth_date'] ?? null, Db::today() ) ) {
			$g = array_values( array_filter( Guardians::recipients( $p ), function ( $r ) {
				return '' !== $r['about']; // l'attestato di un minore va al genitore (ai responsabili), non al minore
			} ) );
			if ( $g ) {
				return $g;
			}
		}
		$to = Reminders::recipient( $p ); // la persona, oppure chi la ospita o i suoi responsabili
		return $to ? array( $to ) : array();
	}

	// ---------- Privacy ----------

	/**
	 * Esportazione dei dati della persona: gli attestati rilasciati (numero, attività, periodo, presenze) e la firma, se ne ha una.
	 *
	 * @param array      $data
	 * @param int|string $person_id
	 */
	public static function privacy_export( $data, $person_id ): array {
		$data = (array) $data;
		$rows = array();
		foreach ( array_reverse( self::issued_for_person( (int) $person_id ) ) as $r ) {
			$a      = Plugin::activities()->get( (int) $r['activity_id'] );
			$rows[] = array(
				'numero'   => self::number_label( $r ),
				'attivita' => $a ? (string) $a['name'] : '',
				'dal'      => (string) $r['period_from'],
				'al'       => (string) $r['period_to'],
				'presenze' => (int) $r['presenze'] . ' su ' . (int) $r['totale'],
				'rilasciato' => substr( (string) $r['issued_at'], 0, 10 ),
			);
		}
		if ( $rows ) {
			$data['attestati_di_partecipazione'] = $rows;
		}
		return Signatures::privacy_export( $data, (int) $person_id );
	}
}
