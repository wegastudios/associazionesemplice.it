<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Fondi: quote accantonate dai pagamenti di corsi ed eventi per rimborsare il volontario ("Rimborso Mario — Yoga").
 * Il pagamento resta nel conto in cui è entrato (la cassa torna con il contante contato): il fondo è un accantonamento
 * e la disponibilità reale dell'associazione è la somma dei saldi meno i fondi.
 * Saldo di un fondo = quote accantonate dai pagamenti non annullati − quote liberate − rimborsi pagati.
 * Dalla schema 86 un fondo può tenere anche la moneta interna (colonna «coins» dei movimenti, con cents a zero): la quota dei mesi di corso pagati nella
 * moneta. Non è denaro: non entra nei saldi dei conti, nella disponibilità reale né nel rendiconto; diventa euro solo con la conversione della segreteria.
 */
class FundService {

	/** Inizio della descrizione di un movimento che toglie una quota accantonata (lezione annullata, cancellazione, prenotazione annullata). */
	const UNDO_NOTE = 'Annullo dell\'accantonamento:';

	private function db(): \wpdb {
		return Db::db();
	}

	private function balance_sql( string $where = '1=1' ): string {
		$e     = Db::t( 'fund_entries' );
		$t     = Db::t( 'transactions' );
		$coins = Plugin::schema_ready() ? "SUM(CASE WHEN e.kind = 'share' THEN e.coins ELSE -e.coins END)" : '0'; // a schema a metà la colonna può mancare
		return "SELECT e.fund_id, SUM(CASE WHEN e.kind = 'share' THEN e.cents ELSE -e.cents END) AS bal, $coins AS coins FROM $e e "
			. "LEFT JOIN $t t ON t.id = e.tx_id WHERE (e.tx_id IS NULL OR t.voided_at IS NULL) AND $where GROUP BY e.fund_id";
	}

	/** Fondi con il saldo (di default solo quelli aperti). @return array[] fondo + 'balance' (centesimi) + 'coins' (moneta interna accantonata) */
	public function all( bool $with_closed = false ): array {
		$funds = $this->db()->get_results( 'SELECT * FROM ' . Db::t( 'funds' ) . ( $with_closed ? '' : ' WHERE closed_at IS NULL' ) . ' ORDER BY name', ARRAY_A ) ?: array();
		$bal   = array();
		$coins = array();
		foreach ( $this->db()->get_results( $this->balance_sql(), ARRAY_A ) ?: array() as $r ) {
			$bal[ (int) $r['fund_id'] ]   = (int) $r['bal'];
			$coins[ (int) $r['fund_id'] ] = (int) $r['coins'];
		}
		foreach ( $funds as &$f ) {
			$f['balance'] = $bal[ (int) $f['id'] ] ?? 0;
			$f['coins']   = $coins[ (int) $f['id'] ] ?? 0;
		}
		return $funds;
	}

	/** Gli ultimi movimenti di un fondo, dal più recente (con «voided» se l'incasso collegato è annullato). @return array[] */
	public function entries( int $fund_id, int $limit = 30 ): array {
		$e = Db::t( 'fund_entries' );
		$t = Db::t( 'transactions' );
		return $this->db()->get_results( $this->db()->prepare( "SELECT e.*, (t.voided_at IS NOT NULL) AS voided FROM $e e LEFT JOIN $t t ON t.id = e.tx_id WHERE e.fund_id = %d ORDER BY e.entry_date DESC, e.id DESC LIMIT %d", $fund_id, max( 1, $limit ) ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle interne
	}

	/**
	 * Accantona nel fondo del volontario la quota in moneta interna di un mese di corso pagato nella moneta (nessun incasso in prima nota, nessun euro).
	 *
	 * @return int moneta accantonata (0 se il corso non ha un volontario o la quota è zero)
	 */
	public function attribute_coins( array $activity, int $coins, string $date, string $note, ?int &$entry_id = null ): int {
		$entry_id = 0;
		if ( $coins <= 0 || empty( $activity['instructor_person_id'] ) ) {
			return 0;
		}
		$fund     = $this->open_fund_for( (int) $activity['id'], $activity );
		$ok       = $this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund, 'kind' => 'share', 'cents' => 0, 'coins' => $coins, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 190 ), 'created_at' => Db::now() ) );
		$entry_id = $ok ? (int) $this->db()->insert_id : 0;
		return $ok ? $coins : 0;
	}

	/** Toglie dal fondo una quota in moneta interna (annullo dell'accantonamento), mai più di quanta ce n'è. @return int moneta tolta */
	public function take_back_coins( int $fund_id, int $coins, string $date, string $note, ?int &$entry_id = null ): int {
		$entry_id = 0;
		$f        = $fund_id > 0 && $coins > 0 ? $this->get( $fund_id ) : null;
		if ( ! $f || null !== $f['closed_at'] ) {
			return 0;
		}
		$coins = min( $coins, max( 0, (int) $f['coins'] ) );
		if ( $coins <= 0 ) {
			return 0;
		}
		$ok       = $this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'release', 'cents' => 0, 'coins' => $coins, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 255 ), 'created_at' => Db::now() ) );
		$entry_id = $ok ? (int) $this->db()->insert_id : 0;
		return $ok ? $coins : 0;
	}

	/**
	 * Converte in euro la moneta interna del fondo: la segreteria decide la cifra. Due movimenti: esce la moneta, entra l'importo in euro, che da lì si
	 * liquida come sempre. È l'unico punto in cui la moneta del fondo diventa euro.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function convert_coins( int $fund_id, int $coins, int $cents, string $date ): void {
		$f = $this->get( $fund_id );
		if ( ! $f || null !== $f['closed_at'] ) {
			throw new \InvalidArgumentException( 'Fondo non trovato o già chiuso.' );
		}
		if ( $coins <= 0 || $coins > (int) $f['coins'] ) {
			throw new \InvalidArgumentException( 'Puoi convertire da 1 fino a ' . CoinName::n( (int) $f['coins'] ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( $cents <= 0 ) {
			throw new \InvalidArgumentException( 'Indica in euro quanto vale la conversione.' );
		}
		YearLock::assert_date_open( $date ); // l'importo in euro entra nel fondo: come un accantonamento, non in un anno fiscale chiuso
		Plugin::ledger()->in_batch(
			function () use ( $fund_id, $coins, $cents, $date ) {
				$note = 'Conversione ' . CoinName::plural() . ': ' . CoinName::n( $coins ) . ' = ' . Money::format( $cents );
				$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'release', 'cents' => 0, 'coins' => $coins, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 255 ), 'created_at' => Db::now() ) );
				$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'share', 'cents' => $cents, 'coins' => 0, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 255 ), 'created_at' => Db::now() ) );
				Audit::log( 'fund.coins_converted', 'fund', $fund_id, array( 'coins' => $coins, 'cents' => $cents ) );
			}
		);
	}

	/**
	 * Fa uscire dal fondo la moneta interna data al volontario (chi la accredita sul suo saldo è il chiamante, nella stessa operazione).
	 *
	 * @throws \InvalidArgumentException
	 */
	public function coins_paid_out( int $fund_id, int $coins, string $date, string $note ): void {
		$f = $this->get( $fund_id );
		if ( ! $f || null !== $f['closed_at'] ) {
			throw new \InvalidArgumentException( 'Fondo non trovato o già chiuso.' );
		}
		if ( $coins <= 0 || $coins > (int) $f['coins'] ) {
			throw new \InvalidArgumentException( 'Puoi accreditare da 1 fino a ' . CoinName::n( (int) $f['coins'] ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'payout', 'cents' => 0, 'coins' => $coins, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 255 ), 'created_at' => Db::now() ) );
	}

	public function get( int $id ): ?array {
		foreach ( $this->all( true ) as $f ) {
			if ( (int) $f['id'] === $id ) {
				return $f;
			}
		}
		return null;
	}

	/** Totale accantonato nei fondi (a oggi o fino a una data inclusa). Un fondo sotto zero conta zero: non è denaro da togliere alla disponibilità (regola del titolare, 3/12/2026). */
	public function total( ?string $up_to = null ): int {
		$where = null === $up_to ? '1=1' : $this->db()->prepare( 'e.entry_date <= %s', $up_to );
		return (int) array_sum(
			array_map(
				function ( $r ) {
					return max( 0, (int) $r['bal'] );
				},
				$this->db()->get_results( $this->balance_sql( $where ), ARRAY_A ) ?: array()
			)
		);
	}

	/** Disponibilità reale: saldi dei conti meno i fondi (a oggi o a una data). */
	public function available( ?string $up_to = null ): array {
		$accounts = (int) array_sum( array_column( Plugin::ledger()->balances( $up_to, true ), 'balance' ) );
		$funds    = $this->total( $up_to );
		return array( 'accounts' => $accounts, 'funds' => $funds, 'available' => $accounts - $funds );
	}

	/** Il fondo aperto del volontario di un corso, senza crearlo (0 se non c'è). */
	public function instructor_fund_id( int $activity_id ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( 'SELECT id FROM ' . Db::t( 'funds' ) . ' WHERE activity_id = %d AND closed_at IS NULL ORDER BY id LIMIT 1', $activity_id ) );
	}

	/** Le quote accantonate sugli incassi di una persona per un mese di un corso. @return array{fund_id:int,cents:int} */
	public function share_for_course_month( int $activity_id, int $person_id, string $month ): array {
		$r = $this->db()->get_row(
			$this->db()->prepare(
				'SELECT e.fund_id, SUM(e.cents) AS cents FROM ' . Db::t( 'fund_entries' ) . ' e JOIN ' . Db::t( 'transactions' ) . " t ON t.id = e.tx_id AND t.voided_at IS NULL WHERE e.kind = 'share' AND t.activity_id = %d AND t.person_id = %d AND COALESCE(t.competence_month, DATE_FORMAT(t.tx_date, '%%Y-%%m')) = %s GROUP BY e.fund_id ORDER BY cents DESC LIMIT 1",
				$activity_id,
				$person_id,
				$month
			),
			ARRAY_A
		);
		return array( 'fund_id' => $r ? (int) $r['fund_id'] : 0, 'cents' => $r ? (int) $r['cents'] : 0 );
	}

	private function open_fund_for( int $activity_id, array $activity ): int {
		$id = (int) $this->db()->get_var( $this->db()->prepare( 'SELECT id FROM ' . Db::t( 'funds' ) . ' WHERE activity_id = %d AND closed_at IS NULL ORDER BY id LIMIT 1', $activity_id ) );
		if ( $id ) {
			return $id;
		}
		$vol  = ! empty( $activity['instructor_person_id'] ) ? Plugin::people()->get( (int) $activity['instructor_person_id'] ) : null;
		$name = 'Rimborso ' . ( $vol ? trim( $vol['first_name'] . ' ' . $vol['last_name'] ) : 'volontario' ) . ' — ' . $activity['name'];
		$this->db()->insert( Db::t( 'funds' ), array( 'name' => mb_substr( $name, 0, 200 ), 'activity_id' => $activity_id, 'person_id' => $vol ? (int) $vol['id'] : null, 'created_at' => Db::now() ) );
		$id = (int) $this->db()->insert_id;
		Audit::log( 'fund.created', 'fund', $id );
		return $id;
	}

	/** Accantona la quota di un pagamento ricevuto (incasso $tx_id di $line_cents su $activity). @return int centesimi accantonati */
	public function attribute( int $tx_id, array $activity, int $line_cents, string $date, ?int $override = null ): int {
		$cents = null !== $override ? min( max( 0, $override ), $line_cents ) : FundShare::cents( (string) ( $activity['fund_mode'] ?? '' ), (int) ( $activity['fund_value'] ?? 0 ), $line_cents ); // $override: prenotazioni «ospite» (PriceLists::fund_override)
		if ( $cents <= 0 || empty( $activity['instructor_person_id'] ) ) {
			return 0;
		}
		$fund = $this->open_fund_for( (int) $activity['id'], $activity );
		$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund, 'kind' => 'share', 'cents' => $cents, 'tx_id' => $tx_id, 'entry_date' => $date, 'note' => 'Parte del pagamento', 'created_at' => Db::now() ) );
		return $cents;
	}

	/**
	 * Come {@see FundService::attribute()}, per un'attività pagata in crediti (nessun incasso in prima nota): la quota va al fondo del volontario
	 * e resta accantonata finché non si libera o si rimborsa. @return int centesimi accantonati
	 */
	public function attribute_credits( array $activity, int $base_cents, string $date, string $note, ?int &$entry_id = null ): int {
		$entry_id = 0;
		$cents    = FundShare::cents( (string) ( $activity['fund_mode'] ?? '' ), (int) ( $activity['fund_value'] ?? 0 ), $base_cents );
		if ( $cents <= 0 || empty( $activity['instructor_person_id'] ) ) {
			return 0;
		}
		$fund = $this->open_fund_for( (int) $activity['id'], $activity );
		$ok       = $this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund, 'kind' => 'share', 'cents' => $cents, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 190 ), 'created_at' => Db::now() ) );
		$entry_id = $ok ? (int) $this->db()->insert_id : 0;
		return $ok ? $cents : 0;
	}

	/**
	 * Accantona in un fondo scelto la quota di un pagamento (o di una prenotazione pagata in crediti, senza incasso in prima nota).
	 * Con $tx_id la quota segue l'incasso: se l'incasso si annulla, sparisce anche la quota.
	 *
	 * @return int centesimi accantonati (0 se il fondo non c'è, è estinto o l'importo è zero)
	 */
	public function share_to_fund( int $fund_id, int $cents, string $date, ?int $tx_id, string $note, ?int &$entry_id = null ): int {
		$entry_id = 0;
		$f        = $fund_id > 0 && $cents > 0 ? $this->get( $fund_id ) : null;
		if ( ! $f || null !== $f['closed_at'] ) {
			return 0;
		}
		$ok       = $this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'share', 'cents' => $cents, 'tx_id' => $tx_id, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 255 ), 'created_at' => Db::now() ) );
		$entry_id = $ok ? (int) $this->db()->insert_id : 0;
		return $ok ? $cents : 0;
	}

	/** Restituisce alla disponibilità una quota accantonata senza incasso (ad esempio crediti riaccreditati); mai più del saldo del fondo. @return int centesimi liberati */
	public function take_back( int $fund_id, int $cents, string $date, string $note, ?int &$entry_id = null ): int {
		$entry_id = 0;
		$f        = $fund_id > 0 && $cents > 0 ? $this->get( $fund_id ) : null;
		if ( ! $f || null !== $f['closed_at'] ) {
			return 0;
		}
		$cents = min( $cents, max( 0, (int) $f['balance'] ) );
		if ( $cents <= 0 ) {
			return 0;
		}
		if ( 0 !== strpos( $note, self::UNDO_NOTE ) ) { // la descrizione visibile del movimento dice sempre che è l'annullo di un accantonamento («Annullo dell'accantonamento: lezione annullata…»)
			$note = self::UNDO_NOTE . ' ' . ( '' !== $note ? mb_strtolower( mb_substr( $note, 0, 1 ) ) . mb_substr( $note, 1 ) : 'quota tolta dal fondo' );
		}
		$ok       = $this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'release', 'cents' => $cents, 'entry_date' => $date, 'note' => mb_substr( $note, 0, 255 ), 'created_at' => Db::now() ) );
		$entry_id = $ok ? (int) $this->db()->insert_id : 0;
		return $ok ? $cents : 0;
	}

	/** Crea un fondo a mano (ad esempio "Gita sociale"): facoltativamente con una somma già accantonata. */
	public function create( string $name, int $initial_cents = 0, ?int $person_id = null, string $date = '' ): int {
		$name = trim( $name );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( 'Dai un nome al fondo.' );
		}
		if ( $initial_cents < 0 ) {
			throw new \InvalidArgumentException( 'L\'importo non può essere negativo.' );
		}
		if ( $person_id && ! Plugin::people()->get( $person_id ) ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		$this->db()->insert( Db::t( 'funds' ), array( 'name' => mb_substr( $name, 0, 200 ), 'person_id' => $person_id ?: null, 'created_at' => Db::now() ) );
		$id = (int) $this->db()->insert_id;
		Audit::log( 'fund.created', 'fund', $id );
		if ( $initial_cents > 0 ) {
			$this->deposit( $id, $initial_cents, '' !== $date ? $date : Db::today(), 'Somma iniziale' );
		}
		return $id;
	}

	/** Accantona a mano una somma in un fondo (si sottrae dalla disponibilità reale). */
	public function deposit( int $fund_id, int $cents, string $date, string $note = '' ): void {
		$f = $this->get( $fund_id );
		if ( ! $f || null !== $f['closed_at'] ) {
			throw new \InvalidArgumentException( 'Fondo non trovato o già chiuso.' );
		}
		if ( $cents <= 0 ) {
			throw new \InvalidArgumentException( 'Indica un importo maggiore di zero.' );
		}
		YearLock::assert_date_open( $date ); // un accantonamento a una data di un anno fiscale chiuso cambierebbe il suo rendiconto
		$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'share', 'cents' => $cents, 'entry_date' => $date, 'note' => mb_substr( '' !== $note ? $note : 'Somma accantonata', 0, 255 ), 'created_at' => Db::now() ) );
		Audit::log( 'fund.deposited', 'fund', $fund_id, array( 'cents' => $cents ) );
	}

	/** Movimenti dei fondi (quelli di pagamenti annullati non contano), con l'anno solare in cui sono stati registrati. @return array[] fund_id, kind, cents, year */
	private function year_entries(): array {
		$e = Db::t( 'fund_entries' );
		$t = Db::t( 'transactions' );
		return $this->db()->get_results(
			"SELECT e.fund_id, e.kind, e.cents, YEAR(DATE_SUB(e.entry_date, INTERVAL " . ( FiscalYears::start_month() - 1 ) . " MONTH)) AS year FROM $e e LEFT JOIN $t t ON t.id = e.tx_id WHERE (e.tx_id IS NULL OR t.voided_at IS NULL) ORDER BY e.entry_date, e.id",
			ARRAY_A
		) ?: array();
	}

	/**
	 * Per ogni fondo e per ogni anno solare: accantonato, già rimborsato o liberato, ancora da rimborsare.
	 *
	 * @return array ['per_fund' => [fund_id => [anno => [accrued, settled, unsettled]]], 'totals' => [anno => [...]]]
	 */
	public function yearly(): array {
		$by = array();
		foreach ( $this->year_entries() as $r ) {
			$by[ (int) $r['fund_id'] ][] = $r;
		}
		$per = array();
		foreach ( $by as $fid => $rows ) {
			$per[ $fid ] = FundYears::by_year( $rows );
		}
		return array( 'per_fund' => $per, 'totals' => FundYears::totals( $per ) );
	}

	/**
	 * Fondi per anno fiscale (regola del titolare, 4/12/2026): ogni fondo vive nel suo anno fiscale. Comincia con il «saldo dall'anno prima»,
	 * che non è in prima nota e non è una spesa del nuovo anno (l'accantonamento è già contato nell'anno in cui si è fatto); a fine anno il
	 * saldo passa da solo all'anno dopo. Un reincasso o una nuova spesa veri si registrano come movimenti normali.
	 *
	 * @return array ['per_fund' => [fund_id => [anno => [opening, accrued, out, closing]]], 'totals' => [anno => [...]]] (centesimi)
	 */
	public function annual(): array {
		$by    = array();
		$first = null;
		foreach ( $this->year_entries() as $r ) {
			$y   = (int) $r['year'];
			$fid = (int) $r['fund_id'];
			$k   = 'share' === $r['kind'] ? 'accrued' : 'out';
			$by[ $fid ][ $y ][ $k ] = ( $by[ $fid ][ $y ][ $k ] ?? 0 ) + (int) $r['cents'];
			$first = null === $first ? $y : min( $first, $y );
		}
		$per = array();
		$tot = array();
		if ( null === $first ) {
			return array( 'per_fund' => $per, 'totals' => $tot );
		}
		$last = max( FiscalYears::current(), max( array_map( 'max', array_map( 'array_keys', $by ) ) ) );
		foreach ( $by as $fid => $years ) {
			$bal = 0;
			for ( $y = min( array_keys( $years ) ); $y <= $last; $y++ ) {
				$acc = (int) ( $years[ $y ]['accrued'] ?? 0 );
				$out = (int) ( $years[ $y ]['out'] ?? 0 );
				if ( 0 === $bal && 0 === $acc && 0 === $out ) {
					continue; // un fondo a zero senza movimenti non compare in quell'anno
				}
				$row               = array( 'opening' => $bal, 'accrued' => $acc, 'out' => $out, 'closing' => $bal + $acc - $out );
				$per[ $fid ][ $y ] = $row;
				foreach ( $row as $k => $c ) {
					$tot[ $y ][ $k ] = ( $tot[ $y ][ $k ] ?? 0 ) + $c;
				}
				$bal = $row['closing'];
			}
		}
		ksort( $tot );
		return array( 'per_fund' => $per, 'totals' => $tot );
	}

	/** Quanto resta da rimborsare degli accantonamenti fatti fino a quell'anno solare (compreso): se è più di zero, quell'anno non si chiude. */
	public function unsettled_until_year( int $year ): int {
		$sum = 0;
		foreach ( $this->yearly()['totals'] as $y => $r ) {
			if ( (int) $y <= $year ) {
				$sum += (int) $r['unsettled'];
			}
		}
		return $sum;
	}

	/** Totale accantonato (quote dei pagamenti e somme messe a mano) con data nel periodo. */
	public function accrued_in( string $from, string $to ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( $this->sum_sql( "e.kind = 'share'" ), $from, $to ) );
	}

	/** Totale liberato (tornato nella disponibilità dell'associazione) con data nel periodo. */
	public function released_in( string $from, string $to ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( $this->sum_sql( "e.kind = 'release'" ), $from, $to ) );
	}

	private function sum_sql( string $kind_cond ): string {
		$e = Db::t( 'fund_entries' );
		$t = Db::t( 'transactions' );
		return "SELECT COALESCE(SUM(e.cents), 0) FROM $e e LEFT JOIN $t t ON t.id = e.tx_id WHERE (e.tx_id IS NULL OR t.voided_at IS NULL) AND $kind_cond AND e.entry_date BETWEEN %s AND %s";
	}

	/** Rimborsi pagati e poi annullati in prima nota: il fondo resta chiuso ma la somma torna da rimborsare. @return array<int,int> fund_id => centesimi */
	public function voided_payouts(): array {
		$e   = Db::t( 'fund_entries' );
		$t   = Db::t( 'transactions' );
		$out = array();
		foreach ( $this->db()->get_results( "SELECT e.fund_id, SUM(e.cents) AS cents FROM $e e JOIN $t t ON t.id = e.tx_id AND t.voided_at IS NOT NULL WHERE e.kind = 'payout' GROUP BY e.fund_id", ARRAY_A ) ?: array() as $r ) {
			$out[ (int) $r['fund_id'] ] = (int) $r['cents'];
		}
		return $out;
	}

	// ---------- Regola del titolare (3/12/2026): rimborso annullato, rimborso oltre l'accantonato, «Porta a zero» ----------

	/** Movimenti di prima nota che pagano un rimborso di fondo (letti una volta per richiesta: l'annullo di un import ne annulla centinaia). @var array<int,true>|null */
	private static $payout_tx = null;

	/**
	 * Azione `asem_tx_voided`: se in prima nota si annulla l'uscita del rimborso di un fondo, il fondo si riapre con quella somma, che si paga di
	 * nuovo o si libera dalla sua scheda (come i rimborsi spese, che tornano «Approvato, da pagare»).
	 */
	public static function on_tx_voided( $tx_id ): void {
		$db = Db::db();
		$e  = Db::t( 'fund_entries' );
		if ( null === self::$payout_tx ) {
			self::$payout_tx = array_fill_keys( array_map( 'intval', $db->get_col( "SELECT tx_id FROM $e WHERE kind = 'payout' AND tx_id IS NOT NULL" ) ?: array() ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna
		}
		if ( ! isset( self::$payout_tx[ (int) $tx_id ] ) ) {
			return;
		}
		foreach ( $db->get_col( $db->prepare( "SELECT DISTINCT fund_id FROM $e WHERE kind = 'payout' AND tx_id = %d", (int) $tx_id ) ) ?: array() as $fid ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna
			self::reopen( (int) $fid, 'fund.reopened_payout_voided', array( 'tx' => (int) $tx_id ) );
		}
	}

	private static function reopen( int $fund_id, string $event, array $data ): bool {
		$db = Db::db();
		$n  = (int) $db->query( $db->prepare( 'UPDATE ' . Db::t( 'funds' ) . ' SET closed_at = NULL WHERE id = %d AND closed_at IS NOT NULL', $fund_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna
		if ( $n ) {
			Audit::log( $event, 'fund', $fund_id, $data );
		}
		return $n > 0;
	}

	/** Opzione che segna fatta la riapertura dei fondi chiusi con il rimborso annullato prima della regola. */
	const REOPEN_DONE = 'asem_funds_voided_payouts_reopened';

	/**
	 * Casi passati (una volta sola, dopo l'aggiornamento): si riaprono i fondi chiusi il cui rimborso è stato annullato in prima nota e che hanno
	 * ancora una somma da rimborsare. Ogni riapertura resta nel registro delle attività. @return int fondi riaperti
	 */
	public static function reopen_voided_payouts(): int {
		$n      = 0;
		$voided = Plugin::funds()->voided_payouts();
		foreach ( Plugin::funds()->all( true ) as $f ) {
			if ( null !== $f['closed_at'] && (int) $f['balance'] > 0 && isset( $voided[ (int) $f['id'] ] ) ) {
				$n += self::reopen( (int) $f['id'], 'fund.reopened_payout_voided_past', array( 'cents' => (int) $f['balance'] ) ) ? 1 : 0;
			}
		}
		return $n;
	}

	/** Da `admin_init`: la riapertura dei casi passati, una volta sola, a tabelle pronte. */
	public static function maybe_reopen_voided_payouts(): void {
		if ( get_option( self::REOPEN_DONE ) || ! Plugin::schema_ready() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		self::reopen_voided_payouts();
		update_option( self::REOPEN_DONE, 1, false );
	}

	/** Inizio della nota dei movimenti di fondo registrati in un anno aperto per conto di un anno chiuso: il rendiconto li mostra a parte. */
	const RETTIFICA = 'Rettifica di anni precedenti (anno ';

	/**
	 * Dove va un importo di competenza di una data (regola del titolare, 4/12/2026: gestione per competenza, il chiuso resta chiuso): nella data
	 * stessa se il suo anno fiscale è aperto; se è chiuso, nel primo giorno del primo anno aperto dopo, come rettifica di anni precedenti.
	 *
	 * @return array{date:string,year:?int} year = anno fiscale di competenza quando l'importo diventa una rettifica, altrimenti null
	 */
	public static function competence_date( string $date ): array {
		$closed = YearLock::closed_year_of( $date );
		if ( null === $closed ) {
			return array( 'date' => $date, 'year' => null );
		}
		$y = $closed + 1;
		while ( $y < $closed + 100 && YearLock::is_closed_date( FiscalYears::range( $y )[0] ) ) {
			++$y;
		}
		return array( 'date' => FiscalYears::range( $y )[0], 'year' => $closed );
	}

	/** Nota per un movimento di fondo registrato come rettifica di un anno chiuso. */
	private static function rettifica_note( ?int $year, string $note ): string {
		return mb_substr( null === $year ? $note : self::RETTIFICA . FiscalYears::label( $year ) . '): ' . $note, 0, 255 );
	}

	/** Movimenti di tutti i fondi (o di uno), in ordine di data, con gli accantonamenti di incassi annullati segnati. @return array<int,array<int,array>> fund_id => righe */
	private function entries_by_fund( int $fund_id = 0 ): array {
		$e     = Db::t( 'fund_entries' );
		$t     = Db::t( 'transactions' );
		$fy    = Db::t( 'fiscal_years' );
		$m     = FiscalYears::start_month() - 1;
		$where = $fund_id > 0 ? $this->db()->prepare( ' WHERE e.fund_id = %d', $fund_id ) : '';
		$rows  = $this->db()->get_results( "SELECT e.id, e.fund_id, e.kind, e.cents, e.tx_id, e.entry_date, (e.tx_id IS NOT NULL AND t.voided_at IS NOT NULL) AS voided, fy.year AS closed_year FROM $e e LEFT JOIN $t t ON t.id = e.tx_id LEFT JOIN $fy fy ON fy.year = YEAR(DATE_SUB(e.entry_date, INTERVAL $m MONTH)) AND fy.status = 'closed'$where ORDER BY e.entry_date, e.id", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- tabelle interne, filtro preparato
		$by    = array();
		foreach ( $rows as $r ) {
			$by[ (int) $r['fund_id'] ][] = $r;
		}
		return $by;
	}

	/**
	 * Le uscite di un fondo (liberazioni e rimborsi) oltre gli accantonamenti ancora validi. Gli accantonamenti validi coprono le uscite in ordine
	 * di data; ogni parte scoperta prende la data della quota venuta meno (accantonamenti di incassi annullati, dal più vecchio), cioè l'anno in cui
	 * il referente ha lavorato. Se non ci sono quote annullate a cui attribuirla (dati vecchi), resta la data dell'uscita.
	 *
	 * @return array<int,array{kind:string,tx_id:int,cents:int,date:string}>
	 */
	private static function uncovered( array $list ): array {
		$left = 0;
		$pool = array();
		foreach ( $list as $r ) {
			if ( 'share' !== $r['kind'] ) {
				continue;
			}
			if ( (int) $r['voided'] ) {
				$pool[] = array( 'cents' => (int) $r['cents'], 'date' => (string) $r['entry_date'], 'closed' => $r['closed_year'] ?? null );
			} else {
				$left += (int) $r['cents'];
			}
		}
		$out = array();
		foreach ( $list as $r ) {
			if ( 'share' === $r['kind'] || (int) $r['voided'] || (int) $r['cents'] <= 0 ) {
				continue;
			}
			$covered = min( max( 0, $left ), (int) $r['cents'] );
			$left   -= $covered;
			$rest    = (int) $r['cents'] - $covered;
			while ( $rest > 0 ) {
				if ( $pool ) {
					$take = min( $rest, $pool[0]['cents'] );
					$date = $pool[0]['date'];
					$shut = $pool[0]['closed'];
					$pool[0]['cents'] -= $take;
					if ( $pool[0]['cents'] <= 0 ) {
						array_shift( $pool );
					}
				} else {
					$take = $rest;
					$date = (string) $r['entry_date'];
					$shut = $r['closed_year'] ?? null;
				}
				$out[] = array( 'kind' => (string) $r['kind'], 'tx_id' => (int) $r['tx_id'], 'cents' => $take, 'date' => $date, 'closed' => null === $shut ? null : (int) $shut );
				$rest -= $take;
			}
		}
		return $out;
	}

	/**
	 * Rimborsi pagati oltre gli accantonamenti ancora validi (per esempio perché poi sono stati annullati gli incassi): la parte in più è
	 * un'uscita dell'anno della quota venuta meno, non dell'anno del pagamento (gestione per competenza, 4/12/2026), così un pagamento vero
	 * non sparisce dal rendiconto e resta nell'anno della prestazione.
	 *
	 * @return array<int,array{cents:int,date:string,pieces:array<int,array{cents:int,date:string}>}> id del movimento di prima nota => parte in più, data della prima parte e parti per data
	 */
	public function payout_excess(): array {
		$out = array();
		foreach ( $this->entries_by_fund() as $list ) {
			foreach ( self::uncovered( $list ) as $u ) {
				if ( 'payout' !== $u['kind'] || $u['tx_id'] <= 0 ) {
					continue;
				}
				if ( ! isset( $out[ $u['tx_id'] ] ) ) {
					$out[ $u['tx_id'] ] = array( 'cents' => 0, 'date' => $u['date'], 'pieces' => array() );
				}
				$out[ $u['tx_id'] ]['cents']   += $u['cents'];
				$out[ $u['tx_id'] ]['pieces'][] = array( 'cents' => $u['cents'], 'date' => $u['date'], 'closed' => $u['closed'] );
			}
		}
		return $out;
	}

	/** Parte dei rimborsi pagati oltre l'accantonato che conta nel periodo (rettifiche di anni chiusi comprese): si somma alle uscite del rendiconto. */
	public function payout_excess_in( string $from, string $to ): int {
		$l = $this->payout_excess_lines( $from, $to );
		return $l['current'] + array_sum( $l['rettifiche'] );
	}

	/** Come payout_excess_in, separando le rettifiche di anni chiusi. @return array{current:int,rettifiche:array<int,int>} anno di competenza => centesimi */
	public function payout_excess_lines( string $from, string $to ): array {
		$out = array( 'current' => 0, 'rettifiche' => array() );
		foreach ( $this->payout_excess() as $x ) {
			foreach ( $x['pieces'] as $p ) {
				$c = null === ( $p['closed'] ?? null ) ? array( 'date' => $p['date'], 'year' => null ) : self::competence_date( $p['date'] ); // lo stato dell'anno arriva con i movimenti: niente query in più
				if ( $c['date'] < $from || $c['date'] > $to ) {
					continue;
				}
				if ( null === $c['year'] ) {
					$out['current'] += $p['cents'];
				} else {
					$out['rettifiche'][ $c['year'] ] = ( $out['rettifiche'][ $c['year'] ] ?? 0 ) + $p['cents'];
				}
			}
		}
		return $out;
	}

	/**
	 * Accantonamenti e liberazioni del periodo registrati come rettifica di un anno chiuso: il rendiconto li mostra a parte, con l'anno.
	 *
	 * @return array<int,int> anno di competenza => centesimi (accantonamenti in più, liberazioni in meno)
	 */
	public function stored_rettifiche_in( string $from, string $to ): array {
		$e    = Db::t( 'fund_entries' );
		$t    = Db::t( 'transactions' );
		$rows = $this->db()->get_results( $this->db()->prepare( "SELECT e.kind, e.cents, e.note FROM $e e LEFT JOIN $t t ON t.id = e.tx_id WHERE (e.tx_id IS NULL OR t.voided_at IS NULL) AND e.kind IN ('share','release') AND e.note LIKE %s AND e.entry_date BETWEEN %s AND %s", $this->db()->esc_like( self::RETTIFICA ) . '%', $from, $to ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle interne
		$out  = array();
		foreach ( $rows as $r ) {
			if ( ! preg_match( '/^' . preg_quote( self::RETTIFICA, '/' ) . '(\d{4})/u', (string) $r['note'], $m ) ) {
				continue;
			}
			$y         = (int) $m[1];
			$out[ $y ] = ( $out[ $y ] ?? 0 ) + ( 'share' === $r['kind'] ? 1 : -1 ) * (int) $r['cents'];
		}
		return $out;
	}

	/**
	 * «Porta a zero» un fondo sotto zero (casi passati: un evento eliminato ha tolto gli accantonamenti ma non le liberazioni o i rimborsi già
	 * fatti). Registra la differenza come accantonamento alle date di competenza delle parti scoperte, cioè delle quote venute meno: è una
	 * pulizia, l'anno a cui va la spesa non cambia. Se quell'anno è chiuso, l'accantonamento va nel primo anno aperto come rettifica.
	 * Si fa solo a mano. Il secondo parametro non si usa più (c'era quando la data si sceglieva). @return int centesimi registrati
	 *
	 * @throws \InvalidArgumentException
	 */
	public function bring_to_zero( int $fund_id, string $unused_date = '' ): int {
		unset( $unused_date );
		$f = $this->get( $fund_id );
		if ( ! $f || (int) $f['balance'] >= 0 ) {
			throw new \InvalidArgumentException( 'Il fondo non è sotto zero.' );
		}
		$cents  = -(int) $f['balance'];
		$by_day = array();
		foreach ( self::uncovered( $this->entries_by_fund( $fund_id )[ $fund_id ] ?? array() ) as $u ) {
			$by_day[ $u['date'] ] = ( $by_day[ $u['date'] ] ?? 0 ) + $u['cents'];
		}
		$missing = $cents - array_sum( $by_day );
		if ( $missing > 0 ) { // non dovrebbe succedere: per sicurezza la differenza va a oggi
			$by_day[ Db::today() ] = ( $by_day[ Db::today() ] ?? 0 ) + $missing;
		}
		foreach ( $by_day as $day => $c ) {
			$at = self::competence_date( (string) $day );
			YearLock::assert_date_open( $at['date'] );
			$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'share', 'cents' => $c, 'coins' => 0, 'entry_date' => $at['date'], 'note' => self::rettifica_note( $at['year'], 'Portato a zero: rimborsi o liberazioni oltre l\'accantonato' ), 'created_at' => Db::now() ) );
		}
		Audit::log( 'fund.brought_to_zero', 'fund', $fund_id, array( 'cents' => $cents, 'dates' => array_keys( $by_day ) ) );
		return $cents;
	}

	/**
	 * Libera quanto resta in un fondo alle date degli accantonamenti che restano (i più recenti, perché le uscite coprono prima i più vecchi):
	 * la somma torna all'associazione nell'anno in cui era stata accantonata. Se quell'anno è chiuso, nel primo anno aperto come rettifica.
	 * @return int centesimi liberati
	 *
	 * @throws \InvalidArgumentException
	 */
	public function release_rest_at_competence( int $fund_id, string $note ): int {
		$f = $this->get( $fund_id );
		if ( ! $f || null !== $f['closed_at'] || (int) $f['balance'] <= 0 ) {
			return 0;
		}
		$rest   = (int) $f['balance'];
		$by_day = array();
		$list   = array_reverse( $this->entries_by_fund( $fund_id )[ $fund_id ] ?? array() );
		foreach ( $list as $r ) {
			if ( $rest <= 0 ) {
				break;
			}
			if ( 'share' !== $r['kind'] || (int) $r['voided'] || (int) $r['cents'] <= 0 ) {
				continue;
			}
			$take                       = min( $rest, (int) $r['cents'] );
			$by_day[ $r['entry_date'] ] = ( $by_day[ $r['entry_date'] ] ?? 0 ) + $take;
			$rest                      -= $take;
		}
		if ( $rest > 0 ) {
			$by_day[ Db::today() ] = ( $by_day[ Db::today() ] ?? 0 ) + $rest;
		}
		$at_list = array();
		foreach ( $by_day as $day => $c ) {
			$at = self::competence_date( (string) $day );
			YearLock::assert_date_open( $at['date'] );
			$at_list[] = array( $at, $c );
		}
		$done = 0;
		foreach ( $at_list as $x ) {
			$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'release', 'cents' => $x[1], 'entry_date' => $x[0]['date'], 'note' => self::rettifica_note( $x[0]['year'], $note ), 'created_at' => Db::now() ) );
			$done += $x[1];
		}
		Audit::log( 'fund.released', 'fund', $fund_id, array( 'cents' => $done, 'dates' => array_keys( $by_day ) ) );
		return $done;
	}

	/** Uscite di rimborso già conteggiate come accantonamento: id del movimento => centesimi (per non contarle due volte nel rendiconto dell'anno in cui si pagano). */
	public function payout_transactions(): array {
		$e   = Db::t( 'fund_entries' );
		$t   = Db::t( 'transactions' );
		$out = array();
		foreach ( $this->db()->get_results( "SELECT e.tx_id, e.cents FROM $e e JOIN $t t ON t.id = e.tx_id AND t.voided_at IS NULL WHERE e.kind = 'payout'", ARRAY_A ) ?: array() as $r ) {
			$out[ (int) $r['tx_id'] ] = (int) $r['cents'];
		}
		return $out;
	}

	/** Libera parte del fondo: torna nella disponibilità dell'associazione (nessun movimento di cassa). */
	public function release( int $fund_id, int $cents, string $date, string $note = '' ): void {
		$f = $this->get( $fund_id );
		if ( ! $f || null !== $f['closed_at'] ) {
			throw new \InvalidArgumentException( 'Fondo non trovato o già chiuso.' );
		}
		if ( $cents <= 0 || $cents > $f['balance'] ) {
			throw new \InvalidArgumentException( 'Puoi liberare da zero fino a ' . Money::format( $f['balance'] ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		YearLock::assert_date_open( $date ); // come l'accantonamento: la quota liberata in un anno fiscale chiuso ne cambierebbe il rendiconto
		$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'release', 'cents' => $cents, 'entry_date' => $date, 'note' => mb_substr( '' !== $note ? $note : 'Somma liberata', 0, 255 ), 'created_at' => Db::now() ) );
		Audit::log( 'fund.released', 'fund', $fund_id, array( 'cents' => $cents ) );
	}

	/**
	 * Estingue il fondo: registra in prima nota l'uscita del rimborso (dal conto indicato) e chiude il fondo.
	 *
	 * @return int id dell'uscita in prima nota (0 se il fondo era a zero)
	 */
	public function settle( int $fund_id, int $account_id, string $method, string $date ): int {
		// Sotto blocco (due richieste insieme non pagano due volte lo stesso rimborso) e in un'unica transazione (uscita, voce del fondo e chiusura: tutto o niente).
		return (int) Db::with_lock(
			'asem_fund_settle_' . $fund_id,
			function () use ( $fund_id, $account_id, $method, $date ) {
				$ledger = Plugin::ledger();
				return $ledger->in_batch(
					function () use ( $ledger, $fund_id, $account_id, $method, $date ) {
						$f = $this->get( $fund_id );
						if ( ! $f || null !== $f['closed_at'] ) {
							throw new \InvalidArgumentException( 'Fondo non trovato o già chiuso.' );
						}
						if ( (int) ( $f['coins'] ?? 0 ) > 0 ) { // la moneta non si perde chiudendo il fondo
							throw new \InvalidArgumentException( 'Nel fondo restano ' . CoinName::n( (int) $f['coins'] ) . ': prima convertili in euro o accreditali al volontario, poi chiudi il fondo.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
						}
						$tx_id = 0;
						if ( $f['balance'] > 0 ) {
							$tx_id = $ledger->record_expense(
								array(
									'date' => $date, 'account_id' => $account_id, 'method' => $method, 'category_id' => $ledger->category_id_of_kind( $f['person_id'] ? 'member_reimbursement' : 'general_cost' ),
									'amount_cents' => $f['balance'], 'activity_id' => $f['activity_id'] ? (int) $f['activity_id'] : null, 'person_id' => $f['person_id'] ? (int) $f['person_id'] : null,
									'description' => mb_substr( $f['name'] . ' (fondo estinto)', 0, 255 ),
								)
							);
							$this->db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $fund_id, 'kind' => 'payout', 'cents' => $f['balance'], 'tx_id' => $tx_id, 'entry_date' => $date, 'note' => 'Rimborso pagato', 'created_at' => Db::now() ) );
							self::$payout_tx = null; // un nuovo rimborso: chi annulla nella stessa richiesta lo deve vedere
						}
						$this->db()->update( Db::t( 'funds' ), array( 'closed_at' => Db::now() ), array( 'id' => $fund_id ) );
						Audit::log( 'fund.settled', 'fund', $fund_id, array( 'cents' => $f['balance'], 'tx' => $tx_id ) );
						return $tx_id;
					}
				);
			}
		);
	}
}
