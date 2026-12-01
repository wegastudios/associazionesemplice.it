<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Quanto si conserva un certificato medico (regole approvate da Audit il 1/12/2026, decisione del titolare «cancelliamo certificati scaduti o inutili»).
 *  - Sostituito: un certificato più recente della stessa persona, già valido, lo sostituisce; il vecchio si cancella 30 giorni dopo l'inizio del nuovo.
 *  - Scaduto senza seguito: si cancella N mesi dopo la scadenza (impostazione della segreteria, di partenza 12), solo se la persona non è iscritta
 *    né prenotata per il futuro ad attività che richiedono il certificato.
 *  - Persona eliminata o anonimizzata: subito (ProData::purge_person).
 * Trenta giorni prima la pagina dei certificati li elenca; «Tienilo ancora 12 mesi» rimanda la cancellazione di quel certificato.
 * Il registro azioni ricorda solo il numero del certificato e il motivo, mai dati sanitari.
 */
final class CertificateRetention {

	const REPLACED      = 'replaced';
	const EXPIRED       = 'expired';
	const REPLACED_DAYS = 30;
	const NOTICE_DAYS   = 30;
	const KEEP_MONTHS   = 12;
	/** Certificati da tenere ancora: id => data fino alla quale non si cancella. */
	const KEEP_OPT = 'asem_cert_keep';

	private static function db(): \wpdb {
		return Db::db();
	}

	/** Mesi dopo la scadenza (impostazione «cert_keep_months», tra 1 e 120). */
	public static function months(): int {
		$n = (int) Settings::get( 'cert_keep_months' );
		return $n >= 1 && $n <= 120 ? $n : self::KEEP_MONTHS;
	}

	private static function add_days( string $ymd, int $days ): string {
		return gmdate( 'Y-m-d', strtotime( $ymd . ' ' . ( $days >= 0 ? '+' : '' ) . $days . ' days' ) );
	}

	private static function add_months( string $ymd, int $months ): string {
		return ( new \DateTimeImmutable( $ymd ) )->modify( '+' . $months . ' months' )->format( 'Y-m-d' );
	}

	/** @return array<int,string> id => data fino alla quale si tiene */
	private static function kept(): array {
		$k = get_option( self::KEEP_OPT, array() );
		return is_array( $k ) ? array_map( 'strval', $k ) : array();
	}

	/**
	 * Certificati che si cancellano entro $ahead giorni da $today (0 = da cancellare oggi).
	 *
	 * @return array<int,array{id:int,person_id:int,kind:string,expires_on:string,reason:string,due:string}> per id
	 */
	public static function candidates( string $today, int $ahead = 0 ): array {
		$db    = self::db();
		$t     = Db::t( 'medical_certs' );
		$limit = self::add_days( $today, $ahead );
		$kept  = self::kept();
		$out   = array();
		// sostituiti: il più vecchio, quando uno più recente è già iniziato
		$rows = $db->get_results( $db->prepare( "SELECT c.id, c.person_id, c.kind, c.expires_on, MIN(n.issued_on) AS newer_from FROM $t c JOIN $t n ON n.person_id = c.person_id AND n.id <> c.id AND n.expires_on > c.expires_on AND n.issued_on <= %s GROUP BY c.id, c.person_id, c.kind, c.expires_on", $today ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
		foreach ( $rows as $r ) {
			$due = self::add_days( (string) $r['newer_from'], self::REPLACED_DAYS );
			if ( $due <= $limit ) {
				$out[ (int) $r['id'] ] = array( 'id' => (int) $r['id'], 'person_id' => (int) $r['person_id'], 'kind' => (string) $r['kind'], 'expires_on' => (string) $r['expires_on'], 'reason' => self::REPLACED, 'due' => $due );
			}
		}
		// scaduti senza seguito: N mesi dopo la scadenza, se la persona non ha più bisogno del certificato
		$cut  = ( new \DateTimeImmutable( $limit ) )->modify( '-' . self::months() . ' months' )->format( 'Y-m-d' );
		$rows = $db->get_results( $db->prepare( "SELECT c.id, c.person_id, c.kind, c.expires_on FROM $t c WHERE c.expires_on < %s AND NOT EXISTS ( SELECT 1 FROM $t n WHERE n.person_id = c.person_id AND n.id <> c.id AND n.expires_on > c.expires_on )", $cut ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
		$need = self::still_needed( array_map( 'intval', array_column( $rows, 'person_id' ) ), $today );
		foreach ( $rows as $r ) {
			if ( isset( $need[ (int) $r['person_id'] ] ) || isset( $out[ (int) $r['id'] ] ) ) {
				continue;
			}
			$out[ (int) $r['id'] ] = array( 'id' => (int) $r['id'], 'person_id' => (int) $r['person_id'], 'kind' => (string) $r['kind'], 'expires_on' => (string) $r['expires_on'], 'reason' => self::EXPIRED, 'due' => self::add_months( (string) $r['expires_on'], self::months() ) );
		}
		foreach ( $out as $id => $c ) {
			if ( isset( $kept[ $id ] ) && $kept[ $id ] > $c['due'] ) {
				if ( $kept[ $id ] > $limit ) {
					unset( $out[ $id ] ); // la segreteria ha chiesto di tenerlo ancora
					continue;
				}
				$out[ $id ]['due'] = $kept[ $id ];
			}
		}
		uasort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['due'], $b['due'] ) ?: $a['id'] <=> $b['id'];
			}
		);
		return $out;
	}

	/** Persone iscritte (iscrizione aperta) o prenotate per il futuro ad attività che richiedono il certificato. @return array<int,true> */
	private static function still_needed( array $person_ids, string $today ): array {
		$person_ids = array_values( array_unique( array_filter( $person_ids ) ) );
		$acts       = Certificates::required_ids();
		if ( ! $person_ids || ! $acts ) {
			return array();
		}
		$db  = self::db();
		$pin = implode( ',', array_map( 'intval', $person_ids ) );
		$ain = implode( ',', array_map( 'intval', $acts ) );
		$ids = $db->get_col( 'SELECT DISTINCT person_id FROM ' . Db::t( 'enrollments' ) . " WHERE end_month IS NULL AND person_id IN ($pin) AND activity_id IN ($ain)" ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- solo numeri interi
		$ids = array_merge( $ids, $db->get_col( $db->prepare( 'SELECT DISTINCT b.person_id FROM ' . Db::t( 'bookings' ) . ' b JOIN ' . Db::t( 'sessions' ) . " s ON s.id = b.session_id WHERE b.status = 'booked' AND s.cancelled_at IS NULL AND s.session_date >= %s AND b.person_id IN ($pin) AND s.activity_id IN ($ain)", $today ) ) ?: array() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- solo numeri interi
		return array_fill_keys( array_map( 'intval', $ids ), true );
	}

	/** Lavoro giornaliero: cancella i certificati arrivati al loro giorno. @return int quanti */
	public static function purge( ?string $today = null ): int {
		$today = $today ?? Db::today();
		$n     = 0;
		foreach ( self::candidates( $today ) as $id => $c ) {
			try {
				Certificates::delete( $id ); // riga e file, come «Elimina»
			} catch ( \InvalidArgumentException $e ) {
				continue;
			}
			Audit::log( 'medical.purged', 'medical_cert', $id, array( 'reason' => $c['reason'] ) ); // solo il numero e il motivo
			++$n;
		}
		$kept = self::kept();
		if ( $kept ) { // promemoria di «tienilo» per certificati che non ci sono più o già passati
			$ids  = array_map( 'intval', self::db()->get_col( 'SELECT id FROM ' . Db::t( 'medical_certs' ) ) ?: array() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella del plugin
			$keep = array_intersect_key( $kept, array_flip( $ids ) );
			if ( $keep !== $kept ) {
				update_option( self::KEEP_OPT, $keep, false );
			}
		}
		return $n;
	}

	/** «Tienilo ancora 12 mesi»: rimanda la cancellazione di un certificato. */
	public static function keep( int $id, ?string $today = null ): string {
		if ( ! Certificates::get( $id ) ) {
			throw new \InvalidArgumentException( 'Certificato non trovato.' );
		}
		$until       = self::add_months( $today ?? Db::today(), self::KEEP_MONTHS );
		$kept        = self::kept();
		$kept[ $id ] = $until;
		update_option( self::KEEP_OPT, $kept, false );
		Audit::log( 'medical.kept', 'medical_cert', $id, array( 'until' => $until ) );
		return $until;
	}
}
