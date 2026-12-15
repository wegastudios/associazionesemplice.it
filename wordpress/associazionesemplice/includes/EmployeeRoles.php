<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Ruoli con nome dei dipendenti, creati dall'ente (come i ruoli personalizzati del gestionale): un nome, le aree tolte e la sola lettura. Un dipendente
 * con un ruolo prende i permessi del ruolo (cambiando il ruolo cambiano per tutti quelli che lo hanno). C'è sempre il ruolo pronto
 * «Commercialista o revisore»: sola lettura sulle aree di soci, contabilità, documenti e assemblee.
 */
final class EmployeeRoles {

	const OPTION     = 'asem_employee_roles';
	const ACCOUNTANT = 'commercialista';
	const MAX        = 30;

	/** Ruolo pronto per commercialista o revisore. */
	private static function builtin(): array {
		return array(
			'name'     => Texts::t( 'Commercialista o revisore (sola lettura)' ),
			'denied'   => array( EmployeeRules::HEALTH, EmployeeRules::COURSES, EmployeeRules::EVENTS, EmployeeRules::RESOURCES, EmployeeRules::COMMS, EmployeeRules::INVENTORY, EmployeeRules::CONVENTIONS ),
			'readonly' => true,
			'builtin'  => true,
		);
	}

	/** @return array<string,array{name:string,denied:string[],readonly:bool,builtin?:bool}> */
	public static function all(): array {
		$out   = array( self::ACCOUNTANT => self::builtin() );
		$saved = get_option( self::OPTION, array() );
		foreach ( is_array( $saved ) ? $saved : array() as $id => $r ) {
			if ( is_array( $r ) && '' !== (string) ( $r['name'] ?? '' ) && self::ACCOUNTANT !== (string) $id ) {
				$out[ sanitize_key( (string) $id ) ] = array(
					'name'     => (string) $r['name'],
					'denied'   => EmployeeRules::sanitize_denied( $r['denied'] ?? array() ),
					'readonly' => ! empty( $r['readonly'] ),
				);
			}
		}
		return $out;
	}

	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * Crea o cambia un ruolo dell'ente.
	 *
	 * @param string[] $given aree che il ruolo ha (le altre sono tolte)
	 * @return string identificativo del ruolo
	 * @throws \InvalidArgumentException
	 */
	public static function save( string $id, string $name, array $given, bool $readonly ): string {
		$name = trim( wp_strip_all_tags( $name ) );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( Texts::t( 'Dai un nome al ruolo.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( self::ACCOUNTANT === $id ) {
			throw new \InvalidArgumentException( Texts::t( 'Il ruolo pronto non si cambia: creane uno nuovo.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		if ( '' === $id || ! isset( $saved[ $id ] ) ) {
			if ( count( $saved ) >= self::MAX ) {
				throw new \InvalidArgumentException( Texts::t( 'Ci sono già troppi ruoli: togline uno che non serve.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			$id = 'r' . substr( md5( $name . microtime() ), 0, 8 );
		}
		$saved[ $id ] = array(
			'name'     => mb_substr( $name, 0, 80 ),
			'denied'   => array_values( array_diff( EmployeeRules::enforced_keys(), array_map( 'strval', $given ) ) ),
			'readonly' => $readonly,
		);
		update_option( self::OPTION, $saved, false );
		Employees::reset_cache();
		Audit::log( 'employee.role_saved', 'employee_role', null, array( 'role' => $id, 'name' => $saved[ $id ]['name'], 'readonly' => $readonly ) );
		return $id;
	}

	/** Toglie un ruolo dell'ente: chi lo aveva torna ai suoi permessi di prima. */
	public static function delete( string $id ): void {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) || ! isset( $saved[ $id ] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Ruolo non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		unset( $saved[ $id ] );
		update_option( self::OPTION, $saved, false );
		Employees::reset_cache();
		Audit::log( 'employee.role_deleted', 'employee_role', null, array( 'role' => $id ) );
	}

	/**
	 * In sola lettura si apre e si scarica tutto quello che le aree permettono, ma non si salva niente: passano solo le azioni che leggono.
	 */
	public static function read_only_allows( string $action ): bool {
		return in_array( $action, SchemaGuard::READ_ONLY, true ) || '_csv' === substr( $action, -4 ) || 'asem_minute_signed' === $action;
	}
}
