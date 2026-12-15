<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Posti ceduti prima della 1.5.0: l'incasso passava a chi riceve il posto senza scrivere chi aveva pagato, e chi lo riceveva poteva aprire la ricevuta
 * dell'altro. Aggiornamento una tantum (decisione del 15/12/2026): negli anni fiscali aperti si scrive il pagante, risalendo dalla prenotazione ceduta,
 * solo quando il passaggio è certo. Importi, date, conti e descrizioni non cambiano; i casi dubbi restano come sono e finiscono nel registro delle azioni.
 */
class CededPayers {

	/** Segnale: il giro è finito. */
	const DONE = 'asem_ceded_payers_done';

	/** Inizio della nota che la cessione aggiunge alla descrizione dell'incasso ({@see ActivityService::transfer_booking()}). */
	const MARK = '[posto ceduto da ';

	/**
	 * Lavoro giornaliero, a lotti.
	 *
	 * @return int incassi sistemati in questo giro
	 */
	public static function migrate( int $limit = 200 ): int {
		if ( get_option( self::DONE ) ) {
			return 0;
		}
		$db   = Db::db();
		$rows = $db->get_results(
			$db->prepare(
				'SELECT t.id, t.tx_date, t.session_id, t.person_id, t.description, t.receipt_id FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'bookings' ) . ' b ON b.session_id = t.session_id AND b.person_id = t.person_id '
				. "WHERE t.type = 'income' AND t.voided_at IS NULL AND COALESCE(t.payer_person_id, 0) = 0 AND COALESCE(b.transferred_from, 0) > 0 AND t.id > %d "
				. 'AND (t.description LIKE %s OR CHAR_LENGTH(t.description) >= 255) ORDER BY t.id LIMIT %d', // una descrizione piena può aver perso la nota: è un caso dubbio
				(int) get_option( self::DONE . '_cursor', 0 ),
				'%' . $db->esc_like( self::MARK ) . '%',
				$limit
			),
			ARRAY_A
		) ?: array();
		$n    = 0;
		foreach ( $rows as $r ) {
			$id = (int) $r['id'];
			update_option( self::DONE . '_cursor', $id, false );
			if ( null !== YearLock::closed_year_of( (string) $r['tx_date'] ) ) {
				continue; // anno fiscale chiuso: non si tocca
			}
			$payer = self::payer_of( $r );
			if ( (int) $r['person_id'] === $payer ) {
				continue; // il posto è tornato a chi aveva pagato: è già giusto così
			}
			if ( ! $payer || ! self::receipt_agrees( $r, $payer ) ) {
				Audit::log( 'booking.payer_unsure', 'transaction', $id, array( 'session' => (int) $r['session_id'], 'person_id' => (int) $r['person_id'] ) );
				continue;
			}
			$db->query( $db->prepare( 'UPDATE ' . Db::t( 'transactions' ) . ' SET payer_person_id = %d WHERE id = %d AND voided_at IS NULL AND COALESCE(payer_person_id, 0) = 0', $payer, $id ) );
			Audit::log( 'booking.payer_restored', 'transaction', $id, array( 'session' => (int) $r['session_id'], 'person_id' => (int) $r['person_id'], 'payer' => $payer ) );
			++$n;
		}
		if ( count( $rows ) < $limit ) {
			update_option( self::DONE, Db::now(), false );
			delete_option( self::DONE . '_cursor' );
		}
		return $n;
	}

	/**
	 * Chi aveva pagato, risalendo una cessione per ogni nota della descrizione: ogni passaggio deve tornare nelle due prenotazioni e nei nomi della nota.
	 * 0 = non è certo.
	 */
	private static function payer_of( array $r ): int {
		$text = (string) $r['description'];
		$hops = (int) preg_match_all( '/\[posto ceduto da [^\]]*\]/u', $text, $m );
		if ( ! $hops || substr_count( $text, self::MARK ) !== $hops ) {
			return 0; // nessuna nota intera, o una tagliata a metà
		}
		$acts  = Plugin::activities();
		$sid   = (int) $r['session_id'];
		$start = (int) $r['person_id'];
		$cur   = $start;
		for ( $i = $hops - 1; $i >= 0; $i-- ) {
			$b    = $acts->booking( $sid, $cur );
			$prev = (int) ( $b['transferred_from'] ?? 0 );
			$from = $prev ? Plugin::people()->get( $prev ) : null;
			$to   = Plugin::people()->get( $cur );
			if ( ! $from || ! $to || self::MARK . self::name( $from ) . ' a ' . self::name( $to ) . ']' !== $m[0][ $i ] ) {
				return 0;
			}
			if ( 0 === $i && $prev === $start ) {
				return $start;
			}
			$pb = $acts->booking( $sid, $prev );
			if ( ! $pb || (int) ( $pb['transferred_to'] ?? 0 ) !== $cur ) {
				return 0;
			}
			$cur = $prev;
		}
		return $cur;
	}

	private static function name( array $p ): string {
		return trim( $p['first_name'] . ' ' . $p['last_name'] );
	}

	/** La ricevuta già emessa, se c'è, deve essere valida e intestata alla stessa persona: un documento uscito con un altro nome non si sposta da solo. */
	private static function receipt_agrees( array $r, int $payer ): bool {
		$db  = Db::db();
		$tbl = Db::t( 'receipts' );
		if ( $tbl !== (string) $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $tbl ) ) ) ) {
			return true; // senza le ricevute non c'è un documento da confrontare
		}
		$key = '' !== (string) $r['receipt_id'] ? (string) $r['receipt_id'] : 'tx' . (int) $r['id'];
		$rec = $db->get_row( $db->prepare( "SELECT data, voided_at FROM $tbl WHERE receipt_key = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella interno
		if ( ! $rec ) {
			return true;
		}
		$data = json_decode( (string) $rec['data'], true );
		$who  = is_array( $data ) ? (int) ( $data['payer_id'] ?? 0 ) : 0;
		return null === $rec['voided_at'] && ( ! $who || $who === $payer );
	}
}
