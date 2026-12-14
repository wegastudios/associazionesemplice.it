<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Registro dei rimborsi forfettari ai volontari sportivi (D.Lgs. 36/2021 art. 29), come nel gestionale. Pro, funzione «affiliations», spento
 * di partenza. Data, evento, delibera, importo e note; per ogni persona il totale del mese contro il tetto mensile, che è una regola fiscale
 * dell'ente ({@see FiscalRules::SPORT_FLAT}): oltre il tetto si avvisa e basta, non si blocca niente. I rimborsi NON entrano in prima nota né
 * nei calcoli del lavoro sportivo finché i consulenti non dicono se concorrono alle soglie. DA FAR CONTROLLARE AI CONSULENTI.
 * Le righe stanno nell'opzione OPTION (compresa nelle copie di sicurezza); con la persona eliminata o resa anonima si cancellano.
 */
final class SportFlatRefunds {

	const OPTION = 'asem_sport_flat_refunds';

	public static function enabled(): bool {
		return Edition::has( 'affiliations' ) && ! empty( Settings::get( 'sport_flat_on' ) );
	}

	/** @return array<int,array> tutte le righe salvate */
	private static function all(): array {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? array_values( array_filter( $v, 'is_array' ) ) : array();
	}

	private static function put( array $rows ): void {
		update_option( self::OPTION, array_values( $rows ), false );
	}

	/** @throws \InvalidArgumentException */
	public static function add( int $person_id, string $paid_on, string $event, string $resolution, int $cents, string $notes ): string {
		$p = Plugin::people()->get( $person_id );
		if ( ! $p || ! empty( $p['deleted_at'] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Persona non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! LoanRules::is_date( $paid_on ) ) {
			throw new \InvalidArgumentException( Texts::t( 'La data del rimborso non è valida.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$event = mb_substr( trim( sanitize_text_field( $event ) ), 0, 120 );
		if ( '' === $event ) {
			throw new \InvalidArgumentException( Texts::t( 'Indica l\'evento per cui è il rimborso.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $cents <= 0 ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'importo deve essere maggiore di zero.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$id     = substr( md5( uniqid( (string) $person_id, true ) ), 0, 12 );
		$rows   = self::all();
		$rows[] = array( 'id' => $id, 'person_id' => $person_id, 'paid_on' => $paid_on, 'event' => $event, 'resolution' => mb_substr( trim( sanitize_text_field( $resolution ) ), 0, 120 ), 'cents' => $cents, 'notes' => mb_substr( trim( sanitize_text_field( $notes ) ), 0, 255 ), 'created_at' => Db::now(), 'created_by' => get_current_user_id() );
		self::put( $rows );
		Audit::log( 'sport.flat_refund_added', 'person', $person_id, array( 'cents' => $cents, 'paid_on' => $paid_on ) );
		return $id;
	}

	/** @throws \InvalidArgumentException */
	public static function delete( string $id ): void {
		$rows = self::all();
		foreach ( $rows as $i => $r ) {
			if ( (string) $r['id'] === $id ) {
				unset( $rows[ $i ] );
				self::put( $rows );
				Audit::log( 'sport.flat_refund_deleted', 'person', (int) $r['person_id'], array() );
				return;
			}
		}
		throw new \InvalidArgumentException( Texts::t( 'Rimborso non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
	}

	/**
	 * Le righe dell'anno solare con il totale del mese della stessa persona e il tetto in vigore quel giorno.
	 *
	 * @return array<int,array{id:string,person_id:int,person:string,paid_on:string,event:string,resolution:string,cents:int,notes:string,month_cents:int,cap_cents:int,over_cap:bool}>
	 */
	public static function rows( int $year ): array {
		$items = array_values(
			array_filter(
				self::all(),
				function ( $r ) use ( $year ) {
					return (int) substr( (string) $r['paid_on'], 0, 4 ) === $year;
				}
			)
		);
		usort(
			$items,
			function ( $a, $b ) {
				return strcmp( $a['paid_on'] . $a['created_at'], $b['paid_on'] . $b['created_at'] );
			}
		);
		$month = array();
		foreach ( $items as $r ) {
			$k           = $r['person_id'] . '|' . substr( $r['paid_on'], 0, 7 );
			$month[ $k ] = ( $month[ $k ] ?? 0 ) + (int) $r['cents'];
		}
		$out = array();
		foreach ( $items as $r ) {
			$total = $month[ $r['person_id'] . '|' . substr( $r['paid_on'], 0, 7 ) ];
			$cap   = FiscalRules::int( FiscalRules::SPORT_FLAT, (string) $r['paid_on'] );
			$p     = Plugin::people()->get( (int) $r['person_id'] );
			$out[] = array(
				'id'          => (string) $r['id'],
				'person_id'   => (int) $r['person_id'],
				'person'      => $p ? trim( $p['last_name'] . ' ' . $p['first_name'] ) : '',
				'paid_on'     => (string) $r['paid_on'],
				'event'       => (string) $r['event'],
				'resolution'  => (string) $r['resolution'],
				'cents'       => (int) $r['cents'],
				'notes'       => (string) $r['notes'],
				'month_cents' => $total,
				'cap_cents'   => $cap,
				'over_cap'    => $total > $cap,
			);
		}
		return $out;
	}

	/** Persona eliminata o resa anonima: i suoi rimborsi si cancellano con lei. @param int|string $person_id */
	public static function person_deleted( $person_id ): void {
		$rows = self::all();
		$left = array_filter(
			$rows,
			function ( $r ) use ( $person_id ) {
				return (int) $r['person_id'] !== (int) $person_id;
			}
		);
		if ( count( $left ) !== count( $rows ) ) {
			self::put( $left );
		}
	}

	/** Dati della persona per l'esportazione privacy. */
	public static function privacy_export( $data, $person_id ) {
		$mine = array();
		foreach ( self::all() as $r ) {
			if ( (int) $r['person_id'] === (int) $person_id ) {
				$mine[] = array( 'data' => $r['paid_on'], 'evento' => $r['event'], 'delibera' => $r['resolution'], 'importo' => Money::plain( (int) $r['cents'] ), 'note' => $r['notes'] );
			}
		}
		if ( $mine && is_array( $data ) ) {
			$data['rimborsi_forfettari_sport'] = $mine;
		}
		return $data;
	}
}
