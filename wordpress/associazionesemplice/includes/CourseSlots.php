<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Corsi a turni (scelta del titolare, 4/12/2026): ogni lezione si divide in turni da N minuti.
 *
 * - Turno fisso (slot_book «fixed»): all'iscrizione si sceglie un turno della lezione settimanale (giorno e ora di inizio) che vale ogni settimana;
 *   si cambia da un giorno in poi (la riga di prima si chiude il giorno prima). Riga di course_slots con weekday e from_date.
 * - Turno da prenotare (slot_book «weekly»): l'iscritto, o la segreteria, sceglie ogni settimana un turno libero di quella lezione.
 *   Riga di course_slots con lesson_date.
 *
 * Un turno è di una sola iscrizione (slot_mode «single»: una persona o un gruppo, cioè le richieste con lo stesso group_key) oppure ha
 * slot_seats posti (slot_mode «seats»). Lezioni, presenze e contributi restano quelli del corso: il turno dice solo a che ora viene la persona.
 */
final class CourseSlots {

	const FIXED  = 'fixed';
	const WEEKLY = 'weekly';

	/** Il corso è diviso in turni. */
	public static function on( array $a ): bool {
		return ActivityKind::COURSE === (string) ( $a['kind'] ?? '' ) && (int) ( $a['slot_minutes'] ?? 0 ) >= 5;
	}

	/** Turno fisso o da prenotare ogni settimana. */
	public static function mode( array $a ): string {
		return self::WEEKLY === (string) ( $a['slot_book'] ?? '' ) ? self::WEEKLY : self::FIXED;
	}

	/** Quante persone stanno in un turno: 1 iscrizione (persona o gruppo) se «un turno = una iscrizione», altrimenti i posti scelti. */
	public static function seats( array $a ): int {
		return 'seats' === (string) ( $a['slot_mode'] ?? '' ) ? max( 1, (int) ( $a['slot_seats'] ?? 0 ) ) : 1;
	}

	/** I turni di un orario: [ ['start' => 'HH:MM', 'end' => 'HH:MM'], ... ]; nessuno se l'orario manca o è più corto di un turno. */
	public static function split( ?string $start, ?string $end, int $minutes ): array {
		if ( ! $start || ! $end || $minutes < 5 ) {
			return array();
		}
		try {
			return array_map( function ( $t ) {
				return array( 'start' => $t['start'], 'end' => $t['end'] );
			}, Schedule::split( array( array( 'date' => '2000-01-01', 'start' => $start, 'end' => $end ) ), $minutes ) );
		} catch ( \InvalidArgumentException $e ) {
			return array();
		}
	}

	/** Ogni lezione di un corso a turni ha inizio e fine e dura almeno un turno. @throws \InvalidArgumentException */
	public static function validate( array $lessons, int $minutes ): void {
		foreach ( $lessons as $l ) {
			if ( empty( $l['start'] ) || empty( $l['end'] ) ) {
				throw new \InvalidArgumentException( 'In un corso a turni ogni lezione ha bisogno dell\'ora di inizio e di fine.' );
			}
			if ( ! self::split( (string) $l['start'], (string) $l['end'], $minutes ) ) {
				throw new \InvalidArgumentException( 'In un corso a turni ogni lezione dura almeno un turno (' . $minutes . ' minuti).' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
		}
	}

	/** La lezione settimanale di quel giorno della settimana che vale il giorno $date (null = nessuna). */
	public static function rule( array $a, int $day, string $date ): ?array {
		foreach ( ActivityService::slots( $a ) as $s ) {
			if ( (int) $s['day'] === $day && ( ! $s['from'] || (string) $s['from'] <= $date ) && ( ! $s['until'] || (string) $s['until'] >= $date ) ) {
				return $s;
			}
		}
		return null;
	}

	/**
	 * I turni fissi che si possono scegliere da un giorno in poi: per ogni lezione settimanale che vale quel giorno (o che inizia dopo),
	 * giorno e turni. @return array[] day, start, end (in ordine di giorno e ora)
	 */
	public static function choices( array $a, string $from ): array {
		$out  = array();
		$seen = array();
		foreach ( ActivityService::slots( $a ) as $s ) {
			if ( $s['until'] && (string) $s['until'] < $from ) {
				continue;
			}
			$r = self::rule( $a, (int) $s['day'], $from ) ?? $s; // quella che vale quel giorno; se nessuna, la prima che inizia dopo
			if ( isset( $seen[ (int) $r['day'] ] ) ) {
				continue;
			}
			$seen[ (int) $r['day'] ] = true;
			foreach ( self::split( $r['start'], $r['end'], (int) $a['slot_minutes'] ) as $t ) {
				$out[] = array( 'day' => (int) $r['day'], 'start' => $t['start'], 'end' => $t['end'] );
			}
		}
		usort( $out, function ( $x, $y ) {
			return strcmp( $x['day'] . $x['start'], $y['day'] . $y['start'] );
		} );
		return $out;
	}

	/** Il turno scelto in un modulo («4|10:30»): [giorno, inizio] o null. */
	public static function parse( string $key ): ?array {
		return preg_match( '/^([1-7])\|(\d{2}:\d{2})$/', $key, $m ) ? array( (int) $m[1], $m[2] ) : null;
	}

	/** Da che giorno vale il turno fisso scelto all'iscrizione: oggi, o il primo giorno del primo mese dovuto se è più avanti. */
	public static function enroll_from( string $start_month ): string {
		return max( Db::today(), $start_month . '-01' );
	}

	/** Nome breve di un turno: «giovedì 10:30–11:00». */
	public static function label( int $day, string $start, string $end ): string {
		$days = array( 1 => 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica' );
		return ( $days[ $day ] ?? '' ) . ' ' . $start . '–' . $end;
	}

	/** Chi occupa un turno: il gruppo, o la persona se non è in un gruppo. */
	private static function holder( array $r ): string {
		return ! empty( $r['group_key'] ) ? 'g' . $r['group_key'] : 'p' . (int) $r['person_id'];
	}

	/** Le righe dei turni fissi di un corso che valgono da $from in poi (anche solo in parte). @return array[] */
	private static function fixed_rows( int $aid, string $from ): array {
		$db = Db::db();
		return $db->get_results( $db->prepare( 'SELECT * FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND weekday > 0 AND ( until_date IS NULL OR until_date >= %s ) ORDER BY from_date, id', $aid, $from ), ARRAY_A ) ?: array();
	}

	/** Il turno fisso è libero per questa persona dal giorno $from in poi. */
	public static function fixed_free( array $a, int $day, string $start, string $from, int $person_id, string $group = '' ): bool {
		$me     = '' !== $group ? 'g' . $group : 'p' . $person_id;
		$others = array();
		foreach ( self::fixed_rows( (int) $a['id'], $from ) as $r ) {
			if ( (int) $r['weekday'] !== $day || (string) $r['slot_start'] !== $start || (int) $r['person_id'] === $person_id ) {
				continue;
			}
			$others[ 1 === self::seats( $a ) ? self::holder( $r ) : 'p' . (int) $r['person_id'] ] = true;
		}
		unset( $others[ $me ] ); // il proprio gruppo non occupa il turno
		return count( $others ) < self::seats( $a );
	}

	/** Posti liberi di un turno fisso da $from in poi (0 = occupato). */
	public static function fixed_left( array $a, int $day, string $start, string $from ): int {
		$taken = array();
		foreach ( self::fixed_rows( (int) $a['id'], $from ) as $r ) {
			if ( (int) $r['weekday'] === $day && (string) $r['slot_start'] === $start ) {
				$taken[ 1 === self::seats( $a ) ? self::holder( $r ) : 'p' . (int) $r['person_id'] ] = true;
			}
		}
		return max( 0, self::seats( $a ) - count( $taken ) );
	}

	/**
	 * Assegna il turno fisso a un iscritto dal giorno $from in poi: la riga di prima si chiude il giorno prima (o si toglie, se partiva da lì in poi).
	 *
	 * @throws \InvalidArgumentException turno che non c'è o già occupato
	 */
	public static function assign( array $a, int $person_id, int $day, string $start, string $from, string $group = '', int $by = 0 ): void {
		if ( ! self::on( $a ) || self::FIXED !== self::mode( $a ) ) {
			throw new \InvalidArgumentException( 'Il corso non ha turni fissi.' );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			throw new \InvalidArgumentException( 'Indica da quale giorno vale il turno.' );
		}
		$ok = false;
		foreach ( self::choices( $a, $from ) as $c ) {
			$ok = $ok || ( $c['day'] === $day && $c['start'] === $start );
		}
		if ( ! $ok ) {
			throw new \InvalidArgumentException( 'Scegli uno dei turni del corso.' );
		}
		if ( ! self::fixed_free( $a, $day, $start, $from, $person_id, $group ) ) {
			throw new \InvalidArgumentException( 'Il turno scelto è già occupato: scegline un altro.' );
		}
		self::close_fixed( (int) $a['id'], $person_id, $from );
		Db::db()->insert(
			Db::t( 'course_slots' ),
			array(
				'activity_id' => (int) $a['id'],
				'person_id'   => $person_id,
				'weekday'     => $day,
				'slot_start'  => $start,
				'from_date'   => $from,
				'group_key'   => '' !== $group ? $group : null,
				'booked_by'   => $by > 0 ? $by : null,
				'created_at'  => Db::now(),
			)
		);
		Audit::log( 'course.slot_assigned', 'activity', (int) $a['id'], array( 'person_id' => $person_id, 'day' => $day, 'start' => $start, 'from' => $from ) );
	}

	/** Chiude i turni fissi di una persona dal giorno $from: valgono fino al giorno prima. */
	private static function close_fixed( int $aid, int $person_id, string $from ): void {
		$db   = Db::db();
		$tbl  = Db::t( 'course_slots' );
		$prev = ( new \DateTimeImmutable( $from ) )->modify( '-1 day' )->format( 'Y-m-d' );
		foreach ( self::fixed_rows( $aid, $from ) as $r ) {
			if ( (int) $r['person_id'] !== $person_id ) {
				continue;
			}
			if ( (string) $r['from_date'] >= $from ) {
				$db->delete( $tbl, array( 'id' => (int) $r['id'] ) );
			} else {
				$db->update( $tbl, array( 'until_date' => $prev ), array( 'id' => (int) $r['id'] ) );
			}
		}
	}

	/** Il turno fisso di una persona che vale il giorno $date (riga di course_slots), o null. */
	public static function fixed_of( int $aid, int $person_id, string $date ): ?array {
		$db  = Db::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND person_id = %d AND weekday > 0 AND from_date <= %s AND ( until_date IS NULL OR until_date >= %s ) ORDER BY from_date DESC, id DESC LIMIT 1', $aid, $person_id, $date, $date ), ARRAY_A );
		return $row ?: null;
	}

	/** Il prossimo turno fisso di una persona: quello che vale oggi o, se parte più avanti, il primo dopo. */
	public static function fixed_next( int $aid, int $person_id ): ?array {
		$today = Db::today();
		$now   = self::fixed_of( $aid, $person_id, $today );
		if ( $now ) {
			return $now;
		}
		$db  = Db::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND person_id = %d AND weekday > 0 AND from_date > %s ORDER BY from_date, id LIMIT 1', $aid, $person_id, $today ), ARRAY_A );
		return $row ?: null;
	}

	/** Fine di un turno fisso nella lezione settimanale che vale il giorno $date. */
	public static function fixed_end( array $a, array $row, string $date ): string {
		foreach ( self::choices( $a, max( $date, (string) $row['from_date'] ) ) as $c ) {
			if ( $c['day'] === (int) $row['weekday'] && $c['start'] === (string) $row['slot_start'] ) {
				return $c['end'];
			}
		}
		return self::add_minutes( (string) $row['slot_start'], (int) $a['slot_minutes'] );
	}

	private static function add_minutes( string $hm, int $minutes ): string {
		$t = (int) substr( $hm, 0, 2 ) * 60 + (int) substr( $hm, 3, 2 ) + $minutes;
		return sprintf( '%02d:%02d', intdiv( $t, 60 ) % 24, $t % 60 );
	}

	/** Gli orari delle lezioni del corso in quel giorno (con quelle spostate), dal calendario. @return array[] start, end */
	public static function lesson_times( array $a, string $date ): array {
		$out = array();
		foreach ( Calendar::occurrences( $date, $date ) as $o ) {
			if ( 'course' === $o['kind'] && (int) $o['activity_id'] === (int) $a['id'] && ! empty( $o['start'] ) && ! empty( $o['end'] ) ) {
				$out[] = array( 'start' => (string) $o['start'], 'end' => (string) $o['end'] );
			}
		}
		return $out;
	}

	/** I turni di una lezione: [ ['start','end'], ... ]; nessuno se quel giorno il corso non ha lezione. */
	public static function day_slots( array $a, string $date ): array {
		$out = array();
		foreach ( self::lesson_times( $a, $date ) as $l ) {
			$out = array_merge( $out, self::split( $l['start'], $l['end'], (int) $a['slot_minutes'] ) );
		}
		return $out;
	}

	/** La lezione spostata in quel giorno: la data originale e il nuovo inizio (null = nessuna). */
	private static function moved_to( int $aid, string $date ): ?array {
		$db  = Db::db();
		$row = $db->get_row( $db->prepare( 'SELECT lesson_date, new_start FROM ' . Db::t( 'lesson_exceptions' ) . ' WHERE activity_id = %d AND action = %s AND new_date = %s', $aid, LessonExceptions::MOVE, $date ), ARRAY_A );
		return $row ?: null;
	}

	/**
	 * Il turno della persona in una lezione: ['start','end'] o null (nessun turno, o quel giorno niente lezione).
	 * Con il turno fisso, in una lezione spostata il turno resta lo stesso per posizione (il secondo turno resta il secondo).
	 */
	public static function person_slot( array $a, int $person_id, string $date ): ?array {
		if ( ! self::on( $a ) ) {
			return null;
		}
		$aid = (int) $a['id'];
		$min = (int) $a['slot_minutes'];
		if ( self::WEEKLY === self::mode( $a ) ) {
			$db    = Db::db();
			$start = $db->get_var( $db->prepare( 'SELECT slot_start FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND person_id = %d AND lesson_date = %s', $aid, $person_id, $date ) );
			return $start ? array( 'start' => (string) $start, 'end' => self::add_minutes( (string) $start, $min ) ) : null;
		}
		$move = self::moved_to( $aid, $date );
		$orig = $move ? (string) $move['lesson_date'] : $date;
		$row  = self::fixed_of( $aid, $person_id, $orig );
		if ( ! $row || (int) $row['weekday'] !== (int) gmdate( 'N', strtotime( $orig ) ) ) { // il turno è di un giorno della settimana: negli altri giorni di lezione non c'è
			return null;
		}
		if ( ! $move ) {
			if ( ! in_array( (string) $row['slot_start'], array_column( self::day_slots( $a, $date ), 'start' ), true ) ) {
				return null; // quel giorno niente lezione (o annullata), oppure il turno non è nell'orario di quel giorno
			}
			return array( 'start' => (string) $row['slot_start'], 'end' => self::add_minutes( (string) $row['slot_start'], $min ) );
		}
		$rule = self::rule( $a, (int) $row['weekday'], $orig );
		if ( ! $rule || ! $rule['start'] ) {
			return null;
		}
		$k     = intdiv( self::minutes( (string) $row['slot_start'] ) - self::minutes( (string) $rule['start'] ), $min );
		$times = self::lesson_times( $a, $date );
		$base  = $move['new_start'] ? (string) $move['new_start'] : ( $times ? $times[0]['start'] : (string) $rule['start'] );
		$start = self::add_minutes( $base, $k * $min );
		return array( 'start' => $start, 'end' => self::add_minutes( $start, $min ) );
	}

	private static function minutes( string $hm ): int {
		return (int) substr( $hm, 0, 2 ) * 60 + (int) substr( $hm, 3, 2 );
	}

	/**
	 * Chi c'è in ogni turno di una lezione: inizio => [person_id, ...]. Le persone senza turno quel giorno non compaiono.
	 *
	 * @param int[] $people iscritti da guardare (turno fisso); con il turno da prenotare si leggono le prenotazioni della lezione
	 * @return array<string,int[]>
	 */
	public static function occupants( array $a, string $date, array $people ): array {
		$out = array();
		if ( ! self::on( $a ) ) {
			return $out;
		}
		if ( self::WEEKLY === self::mode( $a ) ) {
			$db = Db::db();
			foreach ( $db->get_results( $db->prepare( 'SELECT person_id, slot_start FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND lesson_date = %s ORDER BY slot_start, id', (int) $a['id'], $date ), ARRAY_A ) ?: array() as $r ) {
				$out[ (string) $r['slot_start'] ][] = (int) $r['person_id'];
			}
			return $out;
		}
		foreach ( $people as $pid ) {
			$s = self::person_slot( $a, (int) $pid, $date );
			if ( $s ) {
				$out[ $s['start'] ][] = (int) $pid;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Prenota il turno di una lezione (corso con il turno da prenotare ogni settimana). Una persona ha un turno per lezione: prenotarne un altro
	 * cambia quello di prima.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function book( array $a, int $person_id, string $date, string $start, string $group = '', int $by = 0 ): void {
		if ( ! self::on( $a ) || self::WEEKLY !== self::mode( $a ) ) {
			throw new \InvalidArgumentException( 'Il corso non ha turni da prenotare.' );
		}
		if ( ActivityService::is_archived( $a ) ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'attività è archiviata: per iscrivere o prenotare riportala attiva dalla sua scheda.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			throw new \InvalidArgumentException( 'Scegli la lezione.' );
		}
		if ( $date < Db::today() ) {
			throw new \InvalidArgumentException( 'La lezione è già passata.' );
		}
		$month = substr( $date, 0, 7 );
		$db    = Db::db();
		$enr   = $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d AND person_id = %d AND start_month <= %s AND ( end_month IS NULL OR end_month >= %s )', (int) $a['id'], $person_id, $month, $month ) );
		if ( ! (int) $enr ) {
			throw new \InvalidArgumentException( 'Per prenotare il turno serve l\'iscrizione al corso in quel mese.' );
		}
		if ( ! in_array( $start, array_column( self::day_slots( $a, $date ), 'start' ), true ) ) {
			throw new \InvalidArgumentException( 'Quel giorno il corso non ha questo turno.' );
		}
		$tbl  = Db::t( 'course_slots' );
		$rows = $db->get_results( $db->prepare( "SELECT * FROM $tbl WHERE activity_id = %d AND lesson_date = %s AND slot_start = %s AND person_id <> %d", (int) $a['id'], $date, $start, $person_id ), ARRAY_A ) ?: array();
		$held = array();
		foreach ( $rows as $r ) {
			$held[ 1 === self::seats( $a ) ? self::holder( $r ) : 'p' . (int) $r['person_id'] ] = true;
		}
		unset( $held[ '' !== $group ? 'g' . $group : 'p' . $person_id ] );
		if ( count( $held ) >= self::seats( $a ) ) {
			throw new \InvalidArgumentException( 'Il turno scelto è già occupato: scegline un altro.' );
		}
		$db->delete( $tbl, array( 'activity_id' => (int) $a['id'], 'person_id' => $person_id, 'lesson_date' => $date ) );
		$db->insert(
			$tbl,
			array(
				'activity_id' => (int) $a['id'],
				'person_id'   => $person_id,
				'weekday'     => 0,
				'lesson_date' => $date,
				'slot_start'  => $start,
				'group_key'   => '' !== $group ? $group : null,
				'booked_by'   => $by > 0 ? $by : null,
				'created_at'  => Db::now(),
			)
		);
		Audit::log( 'course.slot_booked', 'activity', (int) $a['id'], array( 'person_id' => $person_id, 'date' => $date, 'start' => $start ) );
	}

	/** Toglie la prenotazione del turno di una lezione. */
	public static function unbook( int $aid, int $person_id, string $date ): void {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			throw new \InvalidArgumentException( 'Scegli la lezione.' );
		}
		if ( $date < Db::today() ) {
			throw new \InvalidArgumentException( 'La lezione è già passata.' );
		}
		Db::db()->delete( Db::t( 'course_slots' ), array( 'activity_id' => $aid, 'person_id' => $person_id, 'lesson_date' => $date ) );
		Audit::log( 'course.slot_unbooked', 'activity', $aid, array( 'person_id' => $person_id, 'date' => $date ) );
	}

	/** Posti liberi di un turno in una lezione (turno da prenotare). */
	public static function day_left( array $a, string $date, string $start ): int {
		$db   = Db::db();
		$rows = $db->get_results( $db->prepare( 'SELECT * FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND lesson_date = %s AND slot_start = %s', (int) $a['id'], $date, $start ), ARRAY_A ) ?: array();
		$held = array();
		foreach ( $rows as $r ) {
			$held[ 1 === self::seats( $a ) ? self::holder( $r ) : 'p' . (int) $r['person_id'] ] = true;
		}
		return max( 0, self::seats( $a ) - count( $held ) );
	}

	/** Le prossime lezioni (da oggi, al massimo $n) con i turni. @return array[] date, slots ([start,end,left,mine]) */
	public static function upcoming( array $a, int $person_id, int $n = 6 ): array {
		$today = Db::today();
		$out   = array();
		foreach ( CourseCalendar::dates( $a, $today, ( new \DateTimeImmutable( $today ) )->modify( '+60 days' )->format( 'Y-m-d' ) ) as $d ) {
			$mine  = self::person_slot( $a, $person_id, $d );
			$slots = array();
			foreach ( self::day_slots( $a, $d ) as $t ) {
				$slots[] = $t + array( 'left' => self::day_left( $a, $d, $t['start'] ), 'mine' => $mine && $mine['start'] === $t['start'] );
			}
			if ( $slots ) {
				$out[] = array( 'date' => $d, 'slots' => $slots, 'mine' => $mine );
			}
			if ( count( $out ) >= $n ) {
				break;
			}
		}
		return $out;
	}

	/** Gli iscritti al corso in un mese. @return int[] */
	public static function enrolled_ids( int $aid, string $month ): array {
		$db = Db::db();
		return array_map( 'intval', $db->get_col( $db->prepare( 'SELECT person_id FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d AND start_month <= %s AND ( end_month IS NULL OR end_month >= %s )', $aid, $month, $month ) ) ?: array() );
	}

	/** Il corso ha turni fissi che valgono da oggi o prenotazioni di turni da oggi in poi. */
	public static function in_use( int $aid ): bool {
		$db    = Db::db();
		$today = Db::today();
		return (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND ( ( weekday > 0 AND ( until_date IS NULL OR until_date >= %s ) ) OR lesson_date >= %s )', $aid, $today, $today ) ) > 0;
	}

	/** A chi si toglie l'iscrizione: i turni fissi finiscono il giorno prima di $from e le prenotazioni dei turni da $from si tolgono. */
	public static function release( int $aid, int $person_id, string $from ): void {
		self::close_fixed( $aid, $person_id, $from );
		$db = Db::db();
		$db->query( $db->prepare( 'DELETE FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND person_id = %d AND lesson_date >= %s', $aid, $person_id, $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome tabella interno
	}

	/**
	 * Chi resterebbe fuori se l'orario di un giorno della settimana cambiasse da $from: turni fissi e prenotazioni dei turni che nel nuovo
	 * orario non ci sono. Il cambio si blocca e si dice chi spostare (scelta del titolare, 4/12/2026). @return string[] «gio 10:30: nomi»
	 */
	public static function outside( array $a, int $day, string $from, string $start, ?string $end ): array {
		if ( ! self::on( $a ) ) {
			return array();
		}
		$keep = array_column( self::split( $start, $end, (int) $a['slot_minutes'] ), 'start' );
		$who  = array();
		if ( self::FIXED === self::mode( $a ) ) {
			foreach ( self::fixed_rows( (int) $a['id'], $from ) as $r ) {
				if ( (int) $r['weekday'] === $day && ! in_array( (string) $r['slot_start'], $keep, true ) && self::covers_day( $r, $day, $from ) ) {
					$who[ self::label( $day, (string) $r['slot_start'], self::add_minutes( (string) $r['slot_start'], (int) $a['slot_minutes'] ) ) ][] = self::name( (int) $r['person_id'] );
				}
			}
		} else {
			$db = Db::db();
			foreach ( $db->get_results( $db->prepare( 'SELECT person_id, lesson_date, slot_start FROM ' . Db::t( 'course_slots' ) . ' WHERE activity_id = %d AND lesson_date >= %s ORDER BY lesson_date, slot_start', (int) $a['id'], $from ), ARRAY_A ) ?: array() as $r ) {
				if ( (int) gmdate( 'N', strtotime( (string) $r['lesson_date'] ) ) === $day && ! in_array( (string) $r['slot_start'], $keep, true ) ) {
					$who[ gmdate( 'd/m', strtotime( (string) $r['lesson_date'] ) ) . ' ' . $r['slot_start'] ][] = self::name( (int) $r['person_id'] );
				}
			}
		}
		$out = array();
		foreach ( $who as $k => $names ) {
			$out[] = $k . ': ' . implode( ', ', $names );
		}
		return $out;
	}

	/** Il turno fisso vale almeno in un giorno di quella settimana dal giorno $from in poi (un turno chiuso prima del primo giorno utile non conta). */
	private static function covers_day( array $r, int $day, string $from ): bool {
		$d = new \DateTimeImmutable( max( $from, (string) $r['from_date'] ) );
		$d = $d->modify( '+' . ( ( $day - (int) $d->format( 'N' ) + 7 ) % 7 ) . ' days' );
		return empty( $r['until_date'] ) || $d->format( 'Y-m-d' ) <= (string) $r['until_date'];
	}

	private static function name( int $person_id ): string {
		$p = Plugin::people()->get( $person_id );
		return $p ? trim( $p['first_name'] . ' ' . $p['last_name'] ) : '#' . $person_id;
	}
}
