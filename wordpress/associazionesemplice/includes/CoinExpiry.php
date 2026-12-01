<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Moneta a fine anno sociale (decisione del titolare 1/12/2026, testi approvati da Audit): l'associazione sceglie se la moneta resta valida
 * (di partenza) o se quella non usata scade. Vale per i saldi dei soci e per la parte in moneta dei fondi degli istruttori.
 *  - La scadenza vale dalla prima chiusura dell'anno sociale dopo l'accensione: i saldi degli anni passati non scadono all'indietro.
 *  - Scadere = una voce nuova «Scaduti…» nel libro della moneta (mai cancellare), niente in prima nota né nel rendiconto; una volta per
 *    persona (o fondo) e anno.
 *  - Una sola email 30 giorni prima, per persona e anno (al genitore per il minore), anche se poi il saldo cambia.
 *  - «Riattiva» (segreteria, con motivo, tutto o in parte, una volta sola): voce nuova nell'anno aperto, come moneta nuova ma senza incasso.
 */
final class CoinExpiry {

	const SETTING     = 'coin_expiry';      // 1 = la moneta non usata scade a fine anno sociale
	const FROM        = 'coin_expiry_from'; // giorno in cui la scelta è stata accesa: scadono solo gli anni che finiscono dopo
	const NOTICE_DAYS = 30;
	const KIND        = 'expire';
	const KIND_BACK   = 'revive';
	const BATCH       = 200;

	private static function db(): \wpdb {
		return Db::db();
	}

	public static function on(): bool {
		return ! empty( Settings::get( self::SETTING ) );
	}

	/** Accende o spegne la scadenza; all'accensione ricorda il giorno (la regola vale dalla prossima chiusura dell'anno sociale). */
	public static function set( bool $on ): void {
		if ( $on && ! self::on() ) {
			update_option( 'asem_' . self::FROM, Db::today(), false );
		}
		Settings::update( array( self::SETTING => $on ? 1 : 0 ) );
		Audit::log( 'credits.expiry_set', 'settings', 0, array( 'on' => $on ? 1 : 0 ) );
	}

	private static function from(): string {
		return (string) get_option( 'asem_' . self::FROM, '' );
	}

	/** L'anno sociale che chiude nel giorno indicato (quello appena finito), se la scadenza vale per lui. */
	public static function year_to_close( string $today ): ?SocialYear {
		if ( ! self::on() || '' === self::from() ) {
			return null;
		}
		$prev = Settings::social_year( $today )->previous();
		$end  = $prev->end()->format( 'Y-m-d' );
		return $end >= self::from() && $end < $today ? $prev : null; // finito dopo l'accensione: mai all'indietro
	}

	public static function label( SocialYear $y ): string {
		return 'Scaduti a fine anno sociale ' . $y->label();
	}

	/** La prossima scadenza (fine dell'anno sociale in corso), se la scelta è accesa. */
	public static function next_end( string $today ): ?string {
		return self::on() ? Settings::social_year( $today )->end()->format( 'Y-m-d' ) : null;
	}

	/** Lavoro giornaliero: avviso un mese prima e scadenza il primo giorno del nuovo anno sociale. */
	public static function job(): void {
		$today = Db::today();
		self::notify( $today );
		self::expire( $today );
	}

	/**
	 * Scadenza dei saldi (a lotti): per ogni socio il saldo alla fine dell'anno (non più di quello di adesso), una voce sola per persona e anno.
	 *
	 * @return int voci scritte in questo giro
	 */
	public static function expire( string $today ): int {
		$y = self::year_to_close( $today );
		if ( ! $y || get_option( 'asem_coin_expired_' . $y->label() ) ) {
			return 0;
		}
		$db  = self::db();
		$t   = Db::t( 'credit_entries' );
		$end = $y->end()->format( 'Y-m-d' ) . ' 23:59:59';
		$key = (int) $y->start()->format( 'Y' );
		$lab = self::label( $y );
		$n   = 0;
		$rows = $db->get_results( $db->prepare( "SELECT person_id, SUM(delta) AS bal FROM $t WHERE created_at <= %s AND person_id NOT IN ( SELECT person_id FROM $t WHERE kind = %s AND ref_type = 'year' AND ref_id = %d ) GROUP BY person_id HAVING bal > 0 ORDER BY person_id LIMIT %d", $end, self::KIND, $key, self::BATCH ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
		foreach ( $rows as $r ) {
			$amt = min( (int) $r['bal'], Credits::balance( (int) $r['person_id'] ) );
			if ( $amt > 0 ) {
				Credits::book( (int) $r['person_id'], -$amt, self::KIND, $lab, 'year', $key );
				++$n;
			} else {
				Credits::book( (int) $r['person_id'], 0, self::KIND, $lab, 'year', $key ); // niente da far scadere: segnato, non si ripete
			}
		}
		if ( count( $rows ) < self::BATCH ) {
			$n += self::expire_funds( $y );
			update_option( 'asem_coin_expired_' . $y->label(), Db::now(), false );
			Audit::log( 'credits.expired', 'settings', 0, array( 'year' => $y->label() ) );
		}
		return $n;
	}

	/** La parte in moneta dei fondi degli istruttori, una volta per fondo e anno. */
	private static function expire_funds( SocialYear $y ): int {
		$db   = self::db();
		$note = self::label( $y );
		$n    = 0;
		foreach ( Plugin::funds()->all() as $f ) {
			$coins = (int) ( $f['coins'] ?? 0 );
			if ( $coins <= 0 || (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'fund_entries' ) . ' WHERE fund_id = %d AND kind = %s AND note = %s', (int) $f['id'], self::KIND, $note ) ) > 0 ) {
				continue;
			}
			$db->insert( Db::t( 'fund_entries' ), array( 'fund_id' => (int) $f['id'], 'kind' => self::KIND, 'cents' => 0, 'coins' => $coins, 'entry_date' => Db::today(), 'note' => $note, 'created_at' => Db::now() ) );
			++$n;
		}
		return $n;
	}

	/** Chi riceve l'avviso: i soci con un saldo positivo. @return array<int,int> persona => saldo */
	private static function holders( int $limit = 500 ): array {
		$out = array();
		foreach ( self::db()->get_results( self::db()->prepare( 'SELECT person_id, SUM(delta) AS bal FROM ' . Db::t( 'credit_entries' ) . ' GROUP BY person_id HAVING bal > 0 ORDER BY person_id LIMIT %d', $limit ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella del plugin
			$out[ (int) $r['person_id'] ] = (int) $r['bal'];
		}
		return $out;
	}

	/** Riepilogo per la pagina AssoCrediti: data, quanti soci, quanta moneta, giorno dell'avviso. @return array{end:string,people:int,coins:int,notice:string}|null */
	public static function summary( string $today ): ?array {
		$end = self::next_end( $today );
		if ( null === $end ) {
			return null;
		}
		$h = self::holders( 100000 );
		return array( 'end' => $end, 'people' => count( $h ), 'coins' => array_sum( $h ), 'notice' => gmdate( 'Y-m-d', strtotime( $end . ' -' . self::NOTICE_DAYS . ' days' ) ) );
	}

	/** Una sola email per persona e anno, dal trentesimo giorno prima della fine dell'anno sociale. @return int email mandate */
	public static function notify( string $today ): int {
		$end = self::next_end( $today );
		if ( null === $end || $today < gmdate( 'Y-m-d', strtotime( $end . ' -' . self::NOTICE_DAYS . ' days' ) ) || $today > $end ) {
			return 0;
		}
		$opt  = 'asem_coin_expiry_mailed_' . $end;
		$sent = (array) get_option( $opt, array() );
		$n    = 0;
		foreach ( self::holders() as $pid => $bal ) {
			if ( isset( $sent[ $pid ] ) ) {
				continue;
			}
			$sent[ $pid ] = 1; // anche se l'invio non va o il saldo poi cambia: una sola per persona e anno
			$p  = Plugin::people()->get( $pid );
			$to = $p ? Reminders::recipient( $p ) : null;
			if ( ! $to ) {
				continue;
			}
			$date = wp_date( 'd/m/Y', strtotime( $end ) );
			$mail = trim( (string) Settings::get( 'secretary_email' ) );
			Texts::mail(
				(string) $to['email'],
				Texts::subject( 'I tuoi ' . CoinName::plural() . ' scadono il ' . $date ),
				'Ciao ' . $to['name'] . ",\n\n" . ( '' !== (string) $to['about'] ? 'per ' . $to['about'] . ' ' : '' ) . 'hai ancora ' . CoinName::n( $bal ) . ' da usare. Come stabilito da ' . Settings::get( 'association_name' ) . ', la moneta non usata scade alla fine dell\'anno sociale, il ' . $date . '. Puoi usarla entro quel giorno per corsi, eventi e risorse.' . ( '' !== $mail ? "\n\nPer domande scrivi alla segreteria: " . $mail : '' )
			);
			++$n;
		}
		update_option( $opt, $sent, false );
		return $n;
	}

	/** Le voci «Scaduti» di una persona ancora riattivabili. @return array[] voce + 'left' (quanto si può ancora riattivare) */
	public static function revivable( int $person_id ): array {
		$db  = self::db();
		$out = array();
		foreach ( $db->get_results( $db->prepare( 'SELECT * FROM ' . Db::t( 'credit_entries' ) . ' WHERE person_id = %d AND kind = %s AND delta < 0 ORDER BY id DESC', $person_id, self::KIND ), ARRAY_A ) ?: array() as $e ) {
			if ( ! self::revived( (int) $e['id'] ) ) {
				$e['left'] = -(int) $e['delta'];
				$out[]     = $e;
			}
		}
		return $out;
	}

	/** Tutte le scadenze dei soci ancora riattivabili, le più recenti prima, con il nome. @return array[] */
	public static function revivable_all( int $limit = 100 ): array {
		$db  = self::db();
		$t   = Db::t( 'credit_entries' );
		$out = array();
		foreach ( $db->get_results( $db->prepare( "SELECT e.*, p.first_name, p.last_name FROM $t e JOIN " . Db::t( 'people' ) . " p ON p.id = e.person_id WHERE e.kind = %s AND e.delta < 0 AND NOT EXISTS ( SELECT 1 FROM $t r WHERE r.kind = %s AND r.ref_type = %s AND r.ref_id = e.id ) ORDER BY e.id DESC LIMIT %d", self::KIND, self::KIND_BACK, self::KIND, $limit ), ARRAY_A ) ?: array() as $e ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nomi di tabella del plugin
			$e['left'] = -(int) $e['delta'];
			$out[]     = $e;
		}
		return $out;
	}

	private static function revived( int $entry_id ): bool {
		return (int) self::db()->get_var( self::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'credit_entries' ) . ' WHERE kind = %s AND ref_type = %s AND ref_id = %d', self::KIND_BACK, self::KIND, $entry_id ) ) > 0;
	}

	/**
	 * «Riattiva»: la moneta scaduta torna nel saldo come nuova, senza incasso (niente in prima nota), una volta sola per voce, tutta o in parte.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function revive( int $entry_id, int $qty, string $reason ): int {
		$reason = trim( sanitize_text_field( $reason ) );
		if ( '' === $reason ) {
			throw new \InvalidArgumentException( 'Scrivi il motivo della riattivazione.' );
		}
		$db = self::db();
		$e  = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'credit_entries' ) . ' WHERE id = %d AND kind = %s', $entry_id, self::KIND ), ARRAY_A );
		if ( ! $e || (int) $e['delta'] >= 0 ) {
			throw new \InvalidArgumentException( 'Scadenza non trovata.' );
		}
		if ( self::revived( $entry_id ) ) {
			throw new \InvalidArgumentException( 'Questa scadenza è già stata riattivata.' );
		}
		$max = -(int) $e['delta'];
		if ( $qty < 1 || $qty > $max ) {
			throw new \InvalidArgumentException( 'Puoi riattivare al massimo ' . CoinName::n( $max ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$id = Credits::book( (int) $e['person_id'], $qty, self::KIND_BACK, mb_substr( 'Riattivati da «' . $e['label'] . '» — motivo: ' . $reason, 0, 190 ), self::KIND, $entry_id );
		Audit::log( 'credits.revived', 'person', (int) $e['person_id'], array( 'entry' => $entry_id, 'qty' => $qty ) );
		return $id;
	}

	/** Le scadenze dei fondi ancora riattivabili. @return array[] */
	public static function fund_revivable( int $fund_id ): array {
		$db  = self::db();
		$out = array();
		foreach ( $db->get_results( $db->prepare( 'SELECT * FROM ' . Db::t( 'fund_entries' ) . ' WHERE fund_id = %d AND kind = %s ORDER BY id DESC', $fund_id, self::KIND ), ARRAY_A ) ?: array() as $e ) {
			if ( ! self::fund_revived( $e ) ) {
				$out[] = $e;
			}
		}
		return $out;
	}

	private static function fund_revived( array $e ): bool {
		return (int) self::db()->get_var( self::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'fund_entries' ) . " WHERE kind = 'share' AND note LIKE %s", '%[scadenza ' . (int) $e['id'] . ']%' ) ) > 0; // in qualunque fondo: un fondo liquidato riattiva in un altro
	}

	/**
	 * Dove torna la moneta riattivata di un fondo (come nel gestionale): nel fondo stesso se è ancora aperto; se è stato liquidato, nel fondo aperto
	 * dello stesso referente e attività; se non c'è, in un fondo nuovo con lo stesso nome.
	 */
	private static function fund_for_revive( int $fund_id ): int {
		$db = self::db();
		$f  = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'funds' ) . ' WHERE id = %d', $fund_id ), ARRAY_A );
		if ( ! $f ) {
			throw new \InvalidArgumentException( 'Fondo non trovato.' );
		}
		if ( null === $f['closed_at'] ) {
			return $fund_id;
		}
		$open = (int) $db->get_var( $db->prepare( 'SELECT id FROM ' . Db::t( 'funds' ) . ' WHERE closed_at IS NULL AND activity_id <=> %s AND person_id <=> %s ORDER BY id LIMIT 1', $f['activity_id'], $f['person_id'] ) );
		if ( $open ) {
			return $open;
		}
		$db->insert( Db::t( 'funds' ), array( 'name' => $f['name'], 'activity_id' => $f['activity_id'], 'person_id' => $f['person_id'], 'created_at' => Db::now() ) );
		$id = (int) $db->insert_id;
		Audit::log( 'fund.created', 'fund', $id, array( 'from_revive' => $fund_id ) );
		return $id;
	}

	/** «Riattiva» per un fondo: la parte in moneta torna nel fondo, una volta sola, tutta o in parte. @throws \InvalidArgumentException */
	public static function revive_fund( int $entry_id, int $qty, string $reason ): void {
		$reason = trim( sanitize_text_field( $reason ) );
		if ( '' === $reason ) {
			throw new \InvalidArgumentException( 'Scrivi il motivo della riattivazione.' );
		}
		$db = self::db();
		$e  = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'fund_entries' ) . ' WHERE id = %d AND kind = %s', $entry_id, self::KIND ), ARRAY_A );
		if ( ! $e ) {
			throw new \InvalidArgumentException( 'Scadenza non trovata.' );
		}
		if ( self::fund_revived( $e ) ) {
			throw new \InvalidArgumentException( 'Questa scadenza è già stata riattivata.' );
		}
		if ( $qty < 1 || $qty > (int) $e['coins'] ) {
			throw new \InvalidArgumentException( 'Puoi riattivare al massimo ' . CoinName::n( (int) $e['coins'] ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$to = self::fund_for_revive( (int) $e['fund_id'] ); // fondo liquidato: nel fondo aperto dello stesso referente e attività, o in uno nuovo
		$db->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $to, 'kind' => 'share', 'cents' => 0, 'coins' => $qty, 'entry_date' => Db::today(), 'note' => mb_substr( 'Riattivati da «' . $e['note'] . '» [scadenza ' . $entry_id . '] — motivo: ' . $reason, 0, 190 ), 'created_at' => Db::now() ) );
		Audit::log( 'credits.fund_revived', 'fund', $to, array( 'entry' => $entry_id, 'qty' => $qty, 'from_fund' => (int) $e['fund_id'] ) );
	}
}
