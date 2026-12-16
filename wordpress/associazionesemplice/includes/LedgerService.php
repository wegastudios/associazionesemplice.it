<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Prima nota, conti e cassa.
 *
 * Regole:
 *  - importi in centesimi, sempre positivi; il segno viene dal tipo di movimento;
 *  - il saldo di un conto è calcolato (saldo iniziale + movimenti), mai memorizzato: alla chiusura di un anno fiscale si salva solo la somma dei
 *    movimenti fino al suo ultimo giorno, e i saldi sommano da lì in poi;
 *  - i movimenti non si modificano: si annullano (voided_at + motivo) e si reinseriscono;
 *  - un giroconto sono due righe con lo stesso transfer_id: non è né entrata né uscita;
 *  - un incasso con più voci sono più righe con lo stesso receipt_id.
 */
class LedgerService {

	private function db(): \wpdb {
		return Db::db();
	}

	// ---------- Conti e categorie ----------

	/** Conti aperti (di default) oppure anche quelli chiusi. */
	public function accounts( bool $with_closed = false ): array {
		return $this->db()->get_results( 'SELECT * FROM ' . Db::t( 'accounts' ) . ' WHERE deleted_at IS NULL' . ( $with_closed ? '' : ' AND closed_at IS NULL' ) . ' ORDER BY sort_order, name', ARRAY_A ) ?: array();
	}

	/** Un conto aperto (i conti chiusi non accettano nuovi movimenti). */
	public function account( int $id ): ?array {
		$row = $this->account_any( $id );
		return $row && null === $row['closed_at'] ? $row : null;
	}

	/** Un conto anche se chiuso. */
	public function account_any( int $id ): ?array {
		if ( null !== $this->bulk && isset( $this->bulk['acc'][ $id ] ) ) {
			return $this->bulk['acc'][ $id ];
		}
		$row = $this->db()->get_row( $this->db()->prepare( 'SELECT * FROM ' . Db::t( 'accounts' ) . ' WHERE id = %d AND deleted_at IS NULL', $id ), ARRAY_A );
		if ( $row && null !== $this->bulk ) {
			$this->bulk['acc'][ $id ] = $row;
		}
		return $row ?: null;
	}

	/** @var array|null conti e voci già lette durante {@see LedgerService::bulk()} (null = nessuna memoria attiva) */
	private $bulk = null;

	/**
	 * Esegue $fn per un lavoro lungo su molti movimenti (importazione, annullo di un'importazione): conti, voci e anni fiscali già letti si
	 * ricordano fino alla fine di $fn, invece di rileggerli a ogni movimento. Non vale per chi cambia conti o voci mentre lavora.
	 *
	 * @return mixed
	 */
	public function bulk( callable $fn ) {
		$prev       = $this->bulk;
		$this->bulk = $prev ?? array( 'acc' => array(), 'cat' => array() );
		try {
			return FiscalYears::memo( $fn );
		} finally {
			$this->bulk = $prev;
		}
	}

	private function check_account_fields( string $name, string $type ): string {
		$name = trim( $name );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( 'Dai un nome al conto.' );
		}
		if ( ! isset( Labels::account_types()[ $type ] ) ) {
			throw new \InvalidArgumentException( 'Tipo di conto non valido.' );
		}
		return $name;
	}

	public function add_account( string $name, string $type, int $opening_cents ): int {
		$name = $this->check_account_fields( $name, $type );
		$this->db()->insert( Db::t( 'accounts' ), array( 'name' => $name, 'type' => $type, 'opening_cents' => $opening_cents, 'sort_order' => count( $this->accounts( true ) ) ) );
		return (int) $this->db()->insert_id;
	}

	/** Rinomina e cambia tipo e saldo di partenza: i saldi si ricalcolano da soli. Nome e tipo sono bloccati se il conto ha movimenti in un esercizio chiuso. */
	public function update_account( int $id, string $name, string $type, int $opening_cents ): void {
		$old = $this->account_any( $id );
		if ( ! $old ) {
			throw new \InvalidArgumentException( 'Conto non trovato.' );
		}
		$name = $this->check_account_fields( $name, $type );
		if ( $old['name'] !== $name || $old['type'] !== $type ) {
			// il nome e il tipo finiscono nella fotografia del rendiconto: con movimenti in un esercizio chiuso non si cambiano più
			YearLock::assert_rows_open( 'transactions', 'tx_date', $this->db()->prepare( 'account_id = %d AND voided_at IS NULL', $id ) );
		}
		if ( (int) $old['opening_cents'] !== $opening_cents ) {
			YearLock::assert_none_closed(); // il saldo iniziale cambia anche i saldi degli anni fiscali chiusi
		}
		$this->db()->update( Db::t( 'accounts' ), array( 'name' => $name, 'type' => $type, 'opening_cents' => $opening_cents ), array( 'id' => $id ) );
		$details = array();
		foreach ( array( 'name' => $name, 'type' => $type ) as $k => $v ) {
			if ( $old[ $k ] !== $v ) {
				$details[ $k ] = array( $old[ $k ], $v );
			}
		}
		if ( (int) $old['opening_cents'] !== $opening_cents ) {
			$details['opening_cents'] = array( (int) $old['opening_cents'], $opening_cents );
		}
		Audit::log( 'account.updated', 'account', $id, $details );
	}

	/**
	 * Commissione di incasso del conto (per esempio un POS fisico): fisso in centesimi + percentuale in punti base (150 = 1,50%).
	 * Se è impostato, a ogni incasso registrato in segreteria o sul posto su quel conto si registra in prima nota la spesa corrispondente.
	 */
	public function set_account_fee( int $id, int $fixed_cents, int $bp ): void {
		if ( ! $this->account_any( $id ) ) {
			throw new \InvalidArgumentException( 'Conto non trovato.' );
		}
		$fixed_cents = max( 0, min( 2000, $fixed_cents ) );
		$bp          = max( 0, min( 2500, $bp ) );
		$this->db()->update( Db::t( 'accounts' ), array( 'fee_fixed_cents' => $fixed_cents, 'fee_bp' => $bp ), array( 'id' => $id ) );
		Audit::log( 'account.fee_set', 'account', $id, array( 'fixed_cents' => $fixed_cents, 'bp' => $bp ) );
	}

	/** Registra come spesa il costo di incasso del conto sull'importo incassato; 0 se il conto non ne ha. Non blocca mai l'incasso già fatto. */
	public function book_account_fee( int $account_id, string $date, int $charged_cents, string $method, string $ref = '' ): int {
		$acc = $this->account_any( $account_id );
		if ( ! $acc ) {
			return 0;
		}
		$fee = PaymentConfig::fee_cents( $charged_cents, (int) ( $acc['fee_fixed_cents'] ?? 0 ), (int) ( $acc['fee_bp'] ?? 0 ) );
		if ( $fee <= 0 ) {
			return 0;
		}
		try {
			$this->record_expense(
				array(
					'date'         => $date,
					'account_id'   => $account_id,
					'method'       => $method,
					'category_id'  => $this->category_id_of_kind( 'general_cost' ),
					'amount_cents' => $fee,
					'description'  => 'Commissione di incasso (stima) — ' . $acc['name'],
					'document_ref' => $ref,
				)
			);
			return $fee;
		} catch ( \Throwable $e ) {
			Audit::log( 'account.fee_failed', 'account', $account_id, array( 'error' => mb_substr( $e->getMessage(), 0, 120 ) ) );
			return 0;
		}
	}

	/** Chiude un conto: deve essere a zero (altrimenti sposta prima i soldi con un giroconto). */
	public function close_account( int $id ): void {
		$acc = $this->account( $id );
		if ( ! $acc ) {
			throw new \InvalidArgumentException( 'Conto non trovato o già chiuso.' );
		}
		$balance = 0;
		foreach ( $this->balances() as $b ) {
			if ( (int) $b['id'] === $id ) {
				$balance = $b['balance'];
			}
		}
		if ( 0 !== $balance ) {
			throw new \InvalidArgumentException( 'Il conto ha ancora ' . Money::format( $balance ) . ': spostali con un giroconto (o rettifica il saldo) prima di chiuderlo.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$this->db()->update( Db::t( 'accounts' ), array( 'closed_at' => Db::now() ), array( 'id' => $id ) );
		Audit::log( 'account.closed', 'account', $id );
	}

	public function reopen_account( int $id ): void {
		if ( ! $this->account_any( $id ) ) {
			throw new \InvalidArgumentException( 'Conto non trovato.' );
		}
		$this->db()->update( Db::t( 'accounts' ), array( 'closed_at' => null ), array( 'id' => $id ) );
		Audit::log( 'account.reopened', 'account', $id );
	}

	/** Conto "Stripe" / "PayPal" in cui entrano gli incassi online (creato al primo pagamento). */
	public function online_account( string $provider ): int {
		$names = (array) apply_filters( 'asem_online_account_names', array( 'paypal' => 'PayPal', 'sumup' => 'SumUp', 'woocommerce' => 'WooCommerce' ) ); // un'estensione con altri metodi online aggiunge il nome del suo conto
		$name  = $names[ $provider ] ?? 'Stripe';
		foreach ( $this->accounts() as $a ) {
			if ( $a['name'] === $name ) {
				return (int) $a['id'];
			}
		}
		return $this->add_account( $name, 'other', 0 );
	}

	public function categories(): array {
		return $this->db()->get_results( 'SELECT * FROM ' . Db::t( 'categories' ) . ' WHERE deleted_at IS NULL ORDER BY name', ARRAY_A ) ?: array();
	}

	public function category( int $id ): ?array {
		if ( null !== $this->bulk && isset( $this->bulk['cat'][ $id ] ) ) {
			return $this->bulk['cat'][ $id ];
		}
		$row = $this->db()->get_row( $this->db()->prepare( 'SELECT * FROM ' . Db::t( 'categories' ) . ' WHERE id = %d AND deleted_at IS NULL', $id ), ARRAY_A );
		if ( $row && null !== $this->bulk ) {
			$this->bulk['cat'][ $id ] = $row;
		}
		return $row ?: null;
	}

	public function category_id_of_kind( string $kind ): int {
		if ( null !== $this->bulk && isset( $this->bulk['kind'][ $kind ] ) ) {
			return $this->bulk['kind'][ $kind ];
		}
		$id = (int) $this->db()->get_var( $this->db()->prepare( 'SELECT id FROM ' . Db::t( 'categories' ) . ' WHERE kind = %s AND id <> %d AND deleted_at IS NULL ORDER BY id LIMIT 1', $kind, Athletes::category_id() ) ); // la voce dei tesserati è della stessa natura ma non è quella dei soci
		if ( $id && null !== $this->bulk ) {
			$this->bulk['kind'][ $kind ] = $id;
		}
		return $id;
	}

	/** Conto più adatto alla modalità di pagamento: contanti->cassa, POS->conto POS, altro->banca. */
	public function default_account_for( string $method ): ?array {
		$wanted = 'cash' === $method ? 'cash' : ( 'pos' === $method ? 'pos' : 'bank' );
		$all    = $this->accounts();
		foreach ( $all as $a ) {
			if ( $a['type'] === $wanted ) {
				return $a;
			}
		}
		return $all[0] ?? null;
	}

	// ---------- Saldi ----------

	private function deltas( ?string $up_to ): array {
		$key = null === $up_to ? '' : $up_to;
		if ( RequestMemo::has( 'ledger_deltas', $key ) ) { // la somma su tutta la storia dei movimenti si fa una volta per richiesta e data (si svuota da sola a ogni scrittura sui movimenti)
			return (array) RequestMemo::get( 'ledger_deltas', $key );
		}
		$out = SharedMemo::remember( // con una cache degli oggetti persistente la somma vale anche per le richieste dopo, finché nessuno scrive un movimento
			'ledger_deltas',
			$key,
			function () use ( $up_to ): array {
				return $this->sum_deltas( $up_to );
			}
		);
		return (array) RequestMemo::put( 'ledger_deltas', $key, $out, array( Db::t( 'transactions' ) ) );
	}

	/** Movimento con il segno del saldo (SQL): entrate e giroconti in entrata in più, il resto in meno. */
	const SIGNED_SQL = "CASE WHEN type IN ('income','transfer_in') THEN amount_cents ELSE -amount_cents END";

	/**
	 * Somma dei movimenti di ogni conto fino a una data (null = tutti). Gli anni fiscali chiusi non cambiano più («il chiuso è chiuso»): alla chiusura
	 * si salva la somma fino al loro ultimo giorno e qui si sommano solo i movimenti dopo. Il risultato è identico alla somma su tutta la storia.
	 *
	 * @return array<int,int> conto => somma
	 */
	private function sum_deltas( ?string $up_to ): array {
		$db       = $this->db();
		$closings = $this->closings();
		$latest   = $closings ? (int) array_key_first( $closings ) : 0;
		if ( $latest && null === $closings[ $latest ]['d'] && ( null === $up_to || $up_to >= $closings[ $latest ]['to'] ) ) {
			return $this->fill_closing( $latest, $closings[ $latest ]['to'], $up_to ); // ultimo anno chiuso senza somma salvata (chiuso prima della 75, o somma cancellata): si calcola una volta e si salva
		}
		$snap = self::closing_pick( $closings, $up_to );
		$sql  = 'SELECT account_id, SUM(' . self::SIGNED_SQL . ') AS delta FROM ' . Db::t( 'transactions' ) . ' WHERE voided_at IS NULL';
		if ( null !== $snap ) {
			$sql .= $db->prepare( ' AND tx_date > %s', $snap['to'] );
		}
		if ( null !== $up_to ) {
			$sql .= $db->prepare( ' AND tx_date <= %s', $up_to );
		}
		$out = null !== $snap ? $snap['d'] : array();
		foreach ( $db->get_results( $sql . ' GROUP BY account_id', ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tabella interna, le date sono già passate da prepare()
			$out[ (int) $r['account_id'] ] = (int) ( $out[ (int) $r['account_id'] ] ?? 0 ) + (int) $r['delta'];
		}
		return $out;
	}

	/** Una sola lettura di tutta la storia che dà insieme la somma fino a $up_to e quella fino alla fine dell'anno $year, che si salva. */
	private function fill_closing( int $year, string $to, ?string $up_to ): array {
		$db   = $this->db();
		$sql  = $db->prepare( 'SELECT account_id, SUM(CASE WHEN tx_date <= %s THEN ' . self::SIGNED_SQL . ' ELSE 0 END) AS head, SUM(' . self::SIGNED_SQL . ') AS delta FROM ' . Db::t( 'transactions' ) . ' WHERE voided_at IS NULL', $to ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tabella e espressione interne
		if ( null !== $up_to ) {
			$sql .= $db->prepare( ' AND tx_date <= %s', $up_to );
		}
		$head = array();
		$out  = array();
		foreach ( $db->get_results( $sql . ' GROUP BY account_id', ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- già preparata sopra
			$head[ (int) $r['account_id'] ] = (int) $r['head'];
			$out[ (int) $r['account_id'] ]  = (int) $r['delta'];
		}
		$db->update( Db::t( 'fiscal_years' ), array( 'closing_sums' => self::closing_encode( $to, $head ) ), array( 'year' => $year, 'status' => 'closed' ) );
		return $out;
	}

	/**
	 * Gli anni fiscali chiusi, dal più recente, con la somma salvata alla chiusura: anno => ['to' => ultimo giorno, 'd' => conto => somma, o null se manca].
	 * Vuoto finché lo schema non è pronto (la colonna potrebbe non esserci ancora): allora si somma tutta la storia, come prima.
	 *
	 * @return array<int,array{to:string,d:?array}>
	 */
	private function closings(): array {
		if ( ! Plugin::schema_ready() ) {
			return array();
		}
		if ( RequestMemo::has( 'ledger_closings', '' ) ) {
			return (array) RequestMemo::get( 'ledger_closings', '' );
		}
		$out = array();
		foreach ( $this->db()->get_results( 'SELECT year, closing_sums FROM ' . Db::t( 'fiscal_years' ) . " WHERE status = 'closed' ORDER BY year DESC", ARRAY_A ) ?: array() as $r ) {
			$c                     = self::closing_decode( $r['closing_sums'] );
			$out[ (int) $r['year'] ] = $c ?? array( 'to' => FiscalYears::range( (int) $r['year'] )[1], 'd' => null );
		}
		return (array) RequestMemo::put( 'ledger_closings', '', $out, array( Db::t( 'fiscal_years' ) ) );
	}

	/** Alla chiusura dell'anno fiscale: salva la somma dei movimenti di ogni conto fino al suo ultimo giorno (dentro la transazione della chiusura). */
	public function save_closing_sums( int $year ): void {
		if ( ! Plugin::schema_ready() ) {
			return; // a schema pronto la si calcola alla prima lettura
		}
		$db  = $this->db();
		$to  = FiscalYears::range( $year )[1];
		$sum = array();
		foreach ( $db->get_results( $db->prepare( 'SELECT account_id, SUM(' . self::SIGNED_SQL . ') AS delta FROM ' . Db::t( 'transactions' ) . ' WHERE voided_at IS NULL AND tx_date <= %s GROUP BY account_id', $to ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tabella e espressione interne
			$sum[ (int) $r['account_id'] ] = (int) $r['delta'];
		}
		$db->update( Db::t( 'fiscal_years' ), array( 'closing_sums' => self::closing_encode( $to, $sum ) ), array( 'year' => $year ) );
	}

	/**
	 * Un movimento scritto o annullato con data $date: le somme salvate degli anni chiusi che finiscono in quel giorno o dopo non valgono più e si
	 * cancellano (si rifanno alla prima lettura). Di norma non succede mai: negli anni chiusi non si scrive; serve per un anno aperto più vecchio di uno chiuso.
	 */
	private function forget_closings_from( string $date ): void {
		$date  = substr( $date, 0, 10 );
		$years = array();
		foreach ( $this->closings() as $year => $c ) {
			if ( null !== $c['d'] && $c['to'] >= $date ) {
				$years[] = (int) $year;
			}
		}
		if ( $years ) {
			$this->db()->query( 'UPDATE ' . Db::t( 'fiscal_years' ) . ' SET closing_sums = NULL WHERE year IN (' . implode( ',', $years ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- anni interi
		}
	}

	/** Cancella tutte le somme salvate alla chiusura (per esempio dopo il ripristino di una copia): si rifanno alla prima lettura. */
	public static function forget_closing_sums(): void {
		if ( Plugin::schema_ready() ) {
			Db::db()->query( 'UPDATE ' . Db::t( 'fiscal_years' ) . ' SET closing_sums = NULL WHERE closing_sums IS NOT NULL' );
		}
	}

	/** Testo salvato con l'anno chiuso: ultimo giorno, poi «conto:somma» separati da virgole (regola pura). */
	public static function closing_encode( string $to, array $sums ): string {
		$parts = array();
		foreach ( $sums as $acc => $cents ) {
			$parts[] = (int) $acc . ':' . (int) $cents;
		}
		return $to . '|' . implode( ',', $parts );
	}

	/** Legge il testo di {@see LedgerService::closing_encode()}; null se manca o non è nel formato atteso (allora si ricalcola). @return array{to:string,d:array<int,int>}|null */
	public static function closing_decode( $raw ): ?array {
		if ( ! is_string( $raw ) || ! preg_match( '/^(\d{4}-\d{2}-\d{2})\|((?:\d+:-?\d+(?:,\d+:-?\d+)*)?)$/', $raw, $m ) ) {
			return null;
		}
		$d = array();
		foreach ( '' === $m[2] ? array() : explode( ',', $m[2] ) as $pair ) {
			list( $acc, $cents ) = explode( ':', $pair );
			if ( isset( $d[ (int) $acc ] ) ) {
				return null;
			}
			$d[ (int) $acc ] = (int) $cents;
		}
		return array( 'to' => $m[1], 'd' => $d );
	}

	/**
	 * Fra le chiusure con la somma salvata, quella più recente che finisce entro $up_to (null = la più recente); null = nessuna, si somma tutta la storia.
	 *
	 * @param array<int,array{to:string,d:?array}> $closings
	 */
	public static function closing_pick( array $closings, ?string $up_to ): ?array {
		$best = null;
		foreach ( $closings as $c ) {
			if ( null !== $c['d'] && ( null === $up_to || $c['to'] <= $up_to ) && ( null === $best || $c['to'] > $best['to'] ) ) {
				$best = $c;
			}
		}
		return $best;
	}

	/** Conti con il saldo calcolato (a oggi, oppure fino a una data inclusa). */
	public function balances( ?string $up_to = null, bool $with_closed = false ): array {
		$deltas = $this->deltas( $up_to );
		$out    = array();
		foreach ( $this->accounts( $with_closed ) as $a ) {
			$a['balance'] = (int) $a['opening_cents'] + ( $deltas[ (int) $a['id'] ] ?? 0 );
			$out[]        = $a;
		}
		return $out;
	}

	public function expected_balance( int $account_id, string $up_to ): int {
		foreach ( $this->balances( $up_to ) as $a ) {
			if ( (int) $a['id'] === $account_id ) {
				return $a['balance'];
			}
		}
		return 0;
	}

	// ---------- Registrazione ----------

	private function assert_date( string $d ): void {
		$dt = \DateTime::createFromFormat( 'Y-m-d', $d );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $d || (int) $dt->format( 'Y' ) < 1900 || (int) $dt->format( 'Y' ) > 2100 ) { // solo contro gli errori di digitazione
			throw new \InvalidArgumentException( 'Data non valida.' );
		}
	}

	/** Tetto di un importo (10 milioni di euro) e di righe per incasso: solo contro gli errori di digitazione. */
	const MAX_CENTS = 1000000000;
	const MAX_LINES = 200;

	private function assert_amount_cap( int $cents ): void {
		if ( $cents > self::MAX_CENTS ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'importo è troppo alto: controlla di non aver scritto uno zero in più.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
	}

	/** Controlla il conto e restituisce la modalità di pagamento: se non è indicata, la decide il conto (cassa = contanti, conto = bonifico, POS = carta). */
	private function assert_account_method( int $account_id, string $method ): string {
		$account = $this->account( $account_id );
		if ( ! $account ) {
			throw new \InvalidArgumentException( $this->account_any( $account_id ) ? 'Il conto è chiuso: riaprilo per registrare movimenti.' : 'Conto non valido.' );
		}
		if ( '' === trim( $method ) ) {
			return Labels::method_for_account( (string) $account['type'] );
		}
		if ( ! isset( Labels::methods()[ $method ] ) ) {
			throw new \InvalidArgumentException( 'Modalità di pagamento non valida.' );
		}
		return $method;
	}

	private function tx_defaults( array $extra ): array {
		return array_merge(
			array(
				'description' => '', 'created_by' => get_current_user_id() ?: null, 'created_at' => Db::now(),
			),
			$extra
		);
	}

	private function insert_tx( array $row ): int {
		foreach ( array( 'description', 'document_ref' ) as $k ) { // testi semplici: niente tag, da qualunque strada arrivino (modulo, import)
			if ( isset( $row[ $k ] ) && is_string( $row[ $k ] ) ) {
				$row[ $k ] = Text::plain( $row[ $k ] );
			}
		}
		if ( ! $this->db()->insert( Db::t( 'transactions' ), $this->tx_defaults( $row ) ) ) {
			throw new \RuntimeException( 'Movimento non salvato: riprova.' );
		}
		$id = (int) $this->db()->insert_id;
		$this->forget_closings_from( (string) $row['tx_date'] );
		Audit::log( 'tx.created', 'transaction', $id, array( 'type' => $row['type'], 'cents' => (int) $row['amount_cents'], 'account' => (int) $row['account_id'] ) );
		if ( in_array( (string) $row['type'], array( 'expense', 'transfer_out' ), true ) ) {
			Overdraft::touch( (int) $row['account_id'] ); // conto sotto zero: solo un avviso dopo il salvataggio, mai un blocco
		}
		return $id;
	}

	/** Profondità della transazione in corso: una transazione dentro un'altra si unisce alla prima (altrimenti MySQL conferma subito la prima). */
	private $tx_depth = 0;

	/**
	 * Dentro la transazione: blocca la riga della persona (chi arriva insieme aspetta) e rilegge dal database, senza copie in memoria, se ha già la tessera di quell'anno.
	 *
	 * @throws \InvalidArgumentException se la tessera c'è già
	 */
	private function lock_membership_year( int $person_id, string $social_year, int $n ): void {
		$db = $this->db();
		$db->get_var( $db->prepare( 'SELECT id FROM ' . Db::t( 'people' ) . ' WHERE id = %d FOR UPDATE', $person_id ) );
		$has = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'memberships' ) . ' WHERE person_id = %d AND social_year = %s AND deleted_at IS NULL FOR UPDATE', $person_id, $social_year ) );
		if ( $has > 0 ) {
			throw new \InvalidArgumentException( Texts::t( 'Voce {n}: il socio ha già la tessera {anno}.', array( 'n' => $n, 'anno' => $social_year ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
	}

	/**
	 * Ogni voce di un incasso a mano non può superare quanto resta da pagare (quota associativa, contributo del corso nel mese, contributo dell'evento
	 * per quella data): ciò che è già stato incassato, sconti compresi, e le altre voci dello stesso incasso contano. Dove non si sa cosa sia dovuto
	 * (nessuna iscrizione o prenotazione, contributo non definito) non si blocca nulla. Va chiamato dentro la transazione: le righe delle attività si
	 * bloccano, così due incassi insieme sulla stessa voce non passano entrambi.
	 *
	 * @throws \InvalidArgumentException con quanto resta da pagare
	 */
	private function assert_within_due( array $prepared, string $date ): void {
		$db = $this->db();
		foreach ( $prepared as $p ) {
			if ( $p['activity_id'] ) {
				$db->get_var( $db->prepare( 'SELECT id FROM ' . Db::t( 'activities' ) . ' WHERE id = %d FOR UPDATE', (int) $p['activity_id'] ) );
			}
		}
		$added = array(); // già in questo incasso, per voce
		foreach ( $prepared as $i => $p ) {
			$person = $p['person'];
			if ( ! $person ) {
				continue;
			}
			$pid  = (int) $person['id'];
			$key  = '';
			$left = null;
			if ( 'membership' === $p['cat']['kind'] ) {
				$fee = Levels::fee_for( $person );
				if ( $fee > 0 ) {
					$key  = 'q|' . $pid . '|' . $p['social_year'];
					$left = max( 0, $fee - Plugin::people()->membership_paid( $pid, (string) $p['social_year'] ) );
				}
			} elseif ( $p['activity_id'] && $p['session_id'] ) {
				$key  = 'e|' . $p['session_id'] . '|' . $pid;
				$left = Plugin::activities()->booking_left( (int) $p['session_id'], $pid );
			} elseif ( $p['activity_id'] ) {
				$month = ! empty( $p['line']['competence_month'] ) ? (string) $p['line']['competence_month'] : substr( $date, 0, 7 );
				$key   = 'c|' . $p['activity_id'] . '|' . $pid . '|' . $month;
				$left  = Plugin::activities()->enrollment_left( (int) $p['activity_id'], $pid, $month );
			}
			if ( null === $left ) {
				continue;
			}
			$left  -= (int) ( $added[ $key ] ?? 0 );
			$total  = (int) $p['cents'] + (int) $p['discount'];
			$added[ $key ] = (int) ( $added[ $key ] ?? 0 ) + $total;
			if ( $total > $left ) {
				if ( $left <= 0 ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: risulta già pagata per intero.', array( 'n' => $i + 1 ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: l\'importo supera quanto resta da pagare. Restano da pagare {resto}.', array( 'n' => $i + 1, 'resto' => Money::format( $left ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
		}
	}

	private function in_transaction( callable $fn ) {
		if ( $this->tx_depth > 0 ) {
			return $fn();
		}
		$this->tx_depth++;
		if ( false === $this->db()->query( 'START TRANSACTION' ) ) {
			$this->tx_depth--;
			throw new \RuntimeException( 'Non riesco ad avviare l\'operazione: riprova.' );
		}
		try {
			$res = $fn();
			if ( false === $this->db()->query( 'COMMIT' ) ) { // un commit non riuscito non deve sembrare riuscito
				throw new \RuntimeException( 'L\'operazione non è stata confermata dal database: riprova.' );
			}
			return $res;
		} catch ( \Throwable $e ) {
			$this->db()->query( 'ROLLBACK' );
			throw $e;
		} finally {
			$this->tx_depth--;
		}
	}

	/**
	 * Incasso da una persona: una o più voci, un solo conto e una sola modalità.
	 *
	 * @param array $d date, account_id, method, person_id?, document_ref?, lines[]: category_id, amount_cents,
	 *                 activity_id?, competence_month?, social_year?, description?
	 * @return int numero di righe registrate
	 */
	public function record_receipt( array $d ): int {
		$date = (string) ( $d['date'] ?? '' );
		$this->assert_date( $date );
		FiscalYears::assert_open_for_date( $date );
		$d['method'] = $this->assert_account_method( (int) ( $d['account_id'] ?? 0 ), (string) ( $d['method'] ?? '' ) );
		$lines = $d['lines'] ?? array();
		if ( ! $lines ) {
			throw new \InvalidArgumentException( 'Aggiungi almeno una voce all\'incasso.' );
		}
		if ( count( $lines ) > self::MAX_LINES ) {
			throw new \InvalidArgumentException( Texts::t( 'Troppe voci in un solo incasso: dividilo in più incassi.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$payer = ! empty( $d['person_id'] ) ? Plugin::people()->get( (int) $d['person_id'] ) : null; // chi paga
		if ( ! empty( $d['person_id'] ) && ! $payer ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}

		// Validazione completa prima di scrivere
		$prepared    = array();
		$quota_years = array(); // quote già viste in questo incasso (stesso socio e stesso anno): la tessera nasce solo dopo, a movimento scritto
		foreach ( $lines as $i => $l ) {
			$n      = $i + 1;
			// Ogni voce vale per un beneficiario: di norma chi paga, ma si può pagare per altri (familiari, ospiti, altri soci)
			$person = $payer;
			if ( ! empty( $l['person_id'] ) && ( ! $payer || (int) $l['person_id'] !== (int) $payer['id'] ) ) {
				$person = Plugin::people()->get( (int) $l['person_id'] );
				if ( ! $person ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: persona non trovata.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
			}
			$cat  = $this->category( (int) ( $l['category_id'] ?? 0 ) );
			$cents = (int) ( $l['amount_cents'] ?? 0 );
			$this->assert_amount_cap( $cents );
			if ( ! $cat || ! Labels::category_kinds()[ $cat['kind'] ][1] || 'adjustment' === $cat['kind'] ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: categoria non valida per un incasso.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			$discount = max( 0, (int) ( $l['discount_cents'] ?? 0 ) ); // sconto, promozione o arrotondamento: la voce conta come pagata anche se si incassa meno
			if ( $cents < 0 || ( $cents <= 0 && $discount <= 0 ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: importo non valido.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			if ( ! empty( $l['competence_month'] ) && ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $l['competence_month'] ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: mese di competenza non valido.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			if ( ! empty( $l['reservation_id'] ) && ! apply_filters( 'asem_reservation_active', false, (int) $l['reservation_id'] ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: la prenotazione della risorsa non è più attiva.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			$activity_id = ! empty( $l['activity_id'] ) ? (int) $l['activity_id'] : null;
			$session_id  = ! empty( $l['session_id'] ) ? (int) $l['session_id'] : null;
			$activity    = $activity_id ? Plugin::activities()->get( $activity_id ) : null;
			if ( $activity_id && ! $activity ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: attività non trovata.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			if ( $activity_id && ! $person ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: indica chi paga il contributo dell\'attività.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			if ( $session_id && ! $activity_id ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: hai scelto una data ma non l\'evento. Indica l\'evento.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			if ( $activity && ActivityKind::uses_sessions( $activity['kind'] ) ) {
				// Eventi: il contributo si paga per una data a cui la persona è prenotata
				$session = $session_id ? Plugin::activities()->session( $session_id ) : null;
				if ( ! $session || (int) $session['activity_id'] !== $activity_id ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: indica a quale data dell\'evento si riferisce il contributo.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				if ( ! Plugin::activities()->has_active_booking( $session_id, (int) $person['id'] ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: la persona non è prenotata a questa data.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				$bk = Plugin::activities()->booking( $session_id, (int) $person['id'] );
				if ( $bk && empty( $l['participant_pays'] ) && $payer && (int) $payer['id'] === (int) $person['id'] && MemberType::has_card( (string) $person['type'] ) && ActivityService::owed_by_another( $bk ) && ! Guardians::is_guardian_of( ActivityService::debtor_id( $bk ), (int) $person['id'] ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: il contributo è a carico di chi ha prenotato: incassalo da quella persona.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
			} elseif ( $session_id ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce {n}: un corso non ha date, indica il mese di competenza.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			$social_year = null;
			$free_year   = null;
			if ( 'membership' === $cat['kind'] ) {
				if ( ! $person ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: indica di quale socio è la quota associativa.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				if ( ! MemberType::has_card( $person['type'] ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: un ospite o un genitore/tutore non è socio e non paga la quota associativa.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				if ( MemberType::ATHLETE === $person['type'] ) {
					$cat = $this->category( Athletes::ensure_category() ); // la quota di un tesserato non è una quota associativa: ha la sua voce
				} elseif ( (int) $cat['id'] === Athletes::category_id() ) {
					$cat = $this->category( $this->category_id_of_kind( 'membership' ) );
				}
				if ( MemberType::is_auto_renewed( $person['type'] ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: il socio fondatore ha la tessera sempre rinnovata.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				if ( Plugin::people()->is_suspended( (int) $person['id'] ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: il socio è sospeso (inattivo): riattivalo a mano dalla sua scheda prima di incassare la quota.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				// La quota va all'anno più recente creato; se non è quello in corso, l'anno in corso è in omaggio (a chi non è un socio scaduto).
				$plan        = Plugin::people()->membership_plan( (int) $person['id'], $date );
				$social_year = ! empty( $l['social_year'] ) ? (string) $l['social_year'] : $plan['year'];
				if ( ! preg_match( '#^(19|20)\d{2}(/(19|20)\d{2})?$#', $social_year ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: anno della tessera non valido.', array( 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				if ( Plugin::people()->has_membership( (int) $person['id'], $social_year ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: il socio ha già la tessera {anno}.', array( 'n' => $n, 'anno' => $social_year ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				$quota_key = (int) $person['id'] . '|' . $social_year;
				if ( isset( $quota_years[ $quota_key ] ) ) {
					throw new \InvalidArgumentException( Texts::t( 'Voce {n}: il socio ha già la tessera {anno}.', array( 'n' => $n, 'anno' => $social_year ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				$quota_years[ $quota_key ] = true;
				$free_year   = $social_year === $plan['year'] ? $plan['free'] : null;
				if ( $free_year ) {
					$free_key = (int) $person['id'] . '|' . $free_year;
					if ( isset( $quota_years[ $free_key ] ) ) {
						// una riga precedente di questo incasso paga già quell'anno (forzata a mano): si rifiuta la riga che lo darebbe in omaggio, prima di scrivere
						throw new \InvalidArgumentException( Texts::t( 'Voce {n}: il socio ha già la tessera {anno}.', array( 'n' => $n, 'anno' => $free_year ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
					}
					$quota_years[ $free_key ] = true; // una riga successiva sullo stesso anno in omaggio è rifiutata
				}
			}
			// Opzione fiscale (spenta di default): eventi e corsi pagati da un socio si incassano come erogazione liberale; i non soci restano contributi
			$as_donation = false;
			if ( 'activity_fee' === $cat['kind'] && $activity && $payer && Fiscal::member_events_donation() && MemberType::is_member( (string) $payer['type'] ) ) {
				$donation = $this->category( $this->category_id_of_kind( 'donation' ) );
				if ( $donation ) {
					$cat         = $donation;
					$as_donation = true;
				}
			}
			// IVA: esplicita se indicata, altrimenti quella della quota associativa o dell'attività (solo se l'ente applica l'IVA); un'erogazione liberale resta fuori campo IVA
				$vat_rate = null;
				if ( Fiscal::vat_applies() && ! $as_donation ) {
					if ( array_key_exists( 'vat_rate', $l ) ) {
						$vat_rate = Fiscal::clean_rate( $l['vat_rate'] );
					} elseif ( 'membership' === $cat['kind'] ) {
						$vat_rate = Fiscal::membership_rate();
					} elseif ( $activity ) {
						$vat_rate = Fiscal::activity_rate( $activity );
					}
				}
				if ( null !== $vat_rate && Fiscal::EXCLUDED === (string) ( $l['vat_mode'] ?? '' ) ) {
					$cents = Fiscal::gross_from_input( $cents, $vat_rate, Fiscal::EXCLUDED ); // importo scritto IVA esclusa: si incassa con l'IVA
				}
				$prepared[] = array( 'vat_rate' => $vat_rate, 'cat' => $cat, 'cents' => $cents, 'discount' => $discount, 'activity_id' => $activity_id, 'session_id' => $session_id, 'reservation_id' => ! empty( $l['reservation_id'] ) ? (int) $l['reservation_id'] : null, 'social_year' => $social_year, 'free_year' => $free_year, 'person' => $person, 'line' => $l );
		}

		$receipt_id = wp_generate_uuid4();
		return $this->in_transaction(
			function () use ( $prepared, $d, $date, $payer, $receipt_id ) {
				foreach ( $prepared as $p ) { // corso a lezioni: il primo incasso fissa le lezioni del mese
					$course = $p['activity_id'] && ! $p['session_id'] && ! empty( $p['line']['competence_month'] ) ? Plugin::activities()->get( (int) $p['activity_id'] ) : null;
					if ( $course && CourseMonths::applies( $course ) ) {
						CourseMonths::fix( $course, (string) $p['line']['competence_month'], 'payment' );
						if ( $p['person'] ) { // importo a favore di una lezione annullata: si scala da questo mese
							Plugin::activities()->apply_credits( $course, (int) $p['person']['id'], (string) $p['line']['competence_month'] );
						}
					}
				}
					if ( ! empty( $d['check_due'] ) ) {
						$this->assert_within_due( $prepared, $date ); // incasso a mano: non si incassa più del dovuto
					}
				foreach ( $prepared as $i => $p ) { // la tessera si ricontrolla qui, con la persona bloccata: due richieste insieme non incassano la quota due volte
					if ( 'membership' === $p['cat']['kind'] && $p['person'] ) {
						$this->lock_membership_year( (int) $p['person']['id'], (string) $p['social_year'], (int) $i + 1 );
					}
				}
				foreach ( $prepared as $p ) {
					$tx_id = $this->insert_tx(
						array(
							'tx_date'          => $date,
							'type'             => 'income',
							'amount_cents'     => $p['cents'],
							'account_id'       => (int) $d['account_id'],
							'method'           => $d['method'],
							'category_id'      => (int) $p['cat']['id'],
							'activity_id'      => $p['activity_id'],
							'session_id'       => $p['session_id'],
							'reservation_id'   => $p['reservation_id'],
							'person_id'        => $p['person'] ? (int) $p['person']['id'] : null,
							'payer_person_id'  => $payer && $p['person'] && (int) $payer['id'] !== (int) $p['person']['id'] ? (int) $payer['id'] : null,
							'description'      => mb_substr( (string) ( $p['line']['description'] ?? '' ) . ( $p['discount'] > 0 ? ' · sconto ' . Money::format( $p['discount'] ) . ( '' !== trim( (string) ( $p['line']['discount_note'] ?? '' ) ) ? ' (' . trim( (string) $p['line']['discount_note'] ) . ')' : '' ) : '' ), 0, 255 ),
							'discount_cents'   => $p['discount'],
							'vat_rate'         => $p['vat_rate'],
							'vat_cents'        => Fiscal::vat_of( (int) $p['cents'], $p['vat_rate'] ),
							'competence_month' => ! empty( $p['line']['competence_month'] ) ? $p['line']['competence_month'] : null,
							'social_year'      => $p['social_year'],
							'document_ref'     => ! empty( $d['document_ref'] ) ? mb_substr( trim( $d['document_ref'] ), 0, 80 ) : null,
							'receipt_id'       => $receipt_id,
						)
					);
					if ( 'membership' === $p['cat']['kind'] ) {
						$missing = Plugin::people()->membership_missing( $p['person'], (string) $p['social_year'] ); // quota a rate: la tessera arriva al saldo (se il limite è attivo)
						if ( $missing > 0 ) {
							Audit::log( 'membership.partial', 'person', (int) $p['person']['id'], array( 'social_year' => $p['social_year'], 'missing_cents' => $missing, 'transaction' => $tx_id ) );
						} else {
							Plugin::people()->set_membership( (int) $p['person']['id'], $p['social_year'], true, 'payment', $tx_id );
							if ( ! empty( $p['free_year'] ) ) {
								Plugin::people()->set_membership( (int) $p['person']['id'], (string) $p['free_year'], true, 'promo', $tx_id ); // anno in corso in omaggio (se si annulla l'incasso, salta anche questo)
							}
						}
					}
					if ( ! empty( $p['reservation_id'] ) ) {
						do_action( 'asem_reservation_receipt', $tx_id, (int) $p['reservation_id'], (int) $p['cents'], $date ); // un'estensione accantona la quota di una risorsa
					}
					if ( $p['activity_id'] ) {
						$activity = Plugin::activities()->get( (int) $p['activity_id'] );
						if ( $activity ) {
							$booking = $p['session_id'] && $p['person'] ? Plugin::activities()->booking( (int) $p['session_id'], (int) $p['person']['id'] ) : null;
							Plugin::funds()->attribute( $tx_id, $activity, $p['cents'], $date, PriceLists::fund_override( $booking, (int) $p['cents'] ) ); // quota per il rimborso del volontario (se prevista); ospiti: vedi PriceLists
						}
					}
				}
				return count( $prepared );
			}
		);
	}

	/** @param array $d date, account_id, method, category_id, amount_cents, activity_id?, person_id?, description?, document_ref? */
	public function record_expense( array $d ): int {
		$date = (string) ( $d['date'] ?? '' );
		$this->assert_date( $date );
		FiscalYears::assert_open_for_date( $date );
		$d['method'] = $this->assert_account_method( (int) ( $d['account_id'] ?? 0 ), (string) ( $d['method'] ?? '' ) );
		$cat      = $this->category( (int) ( $d['category_id'] ?? 0 ) );
		$reversal = ! empty( $d['reversal'] ) && $cat && in_array( $cat['kind'], Labels::reversal_kinds(), true ); // storno: restituzione di un incasso sulla sua stessa voce d'entrata
		if ( ! $cat || ( ! $reversal && ( ! Labels::category_kinds()[ $cat['kind'] ][2] || 'adjustment' === $cat['kind'] ) ) ) {
			throw new \InvalidArgumentException( 'Categoria non valida per una spesa.' );
		}
		if ( (int) ( $d['amount_cents'] ?? 0 ) <= 0 ) {
			throw new \InvalidArgumentException( 'Importo non valido.' );
		}
		$this->assert_amount_cap( (int) $d['amount_cents'] );
		if ( ! empty( $d['activity_id'] ) && ! Plugin::activities()->get( (int) $d['activity_id'] ) ) {
			throw new \InvalidArgumentException( 'Attività non trovata.' );
		}
		$vat_rate = Fiscal::vat_applies() && array_key_exists( 'vat_rate', $d ) ? Fiscal::clean_rate( $d['vat_rate'] ) : null;
		$d['amount_cents'] = Fiscal::gross_from_input( (int) $d['amount_cents'], $vat_rate, (string) ( $d['vat_mode'] ?? '' ) ); // se l'importo è scritto IVA esclusa si paga con l'IVA
		$tx_id = $this->insert_tx(
			array(
				'vat_rate'     => $vat_rate,
				'vat_cents'    => Fiscal::vat_of( (int) $d['amount_cents'], $vat_rate ),
				'tx_date'      => $date,
				'type'         => 'expense',
				'amount_cents' => (int) $d['amount_cents'],
				'account_id'   => (int) $d['account_id'],
				'method'       => $d['method'],
				'category_id'  => (int) $cat['id'],
				'activity_id'  => ! empty( $d['activity_id'] ) ? (int) $d['activity_id'] : null,
				'person_id'    => ! empty( $d['person_id'] ) ? (int) $d['person_id'] : null,
				'description'  => mb_substr( trim( (string) ( $d['description'] ?? '' ) ), 0, 255 ),
				'document_ref' => ! empty( $d['document_ref'] ) ? mb_substr( trim( $d['document_ref'] ), 0, 80 ) : null,
			)
		);
		do_action( 'asem_expense_recorded', $tx_id, $d ); // un'estensione può collegare la spesa ai fondi (i documenti arrivano dopo: vedi `asem_attachments_added`)
		return $tx_id;
	}

	/** Giroconto tra due conti (versamento contanti in banca, accredito POS...). */
	public function record_transfer( string $date, int $from_id, int $to_id, int $cents, string $method, string $description = '' ): string {
		$this->assert_date( $date );
		FiscalYears::assert_open_for_date( $date );
		if ( $from_id === $to_id ) {
			throw new \InvalidArgumentException( 'Scegli due conti diversi.' );
		}
		$m_out = $this->assert_account_method( $from_id, $method );
		$m_in  = $this->assert_account_method( $to_id, $method );
		if ( $cents <= 0 ) {
			throw new \InvalidArgumentException( 'Importo non valido.' );
		}
		$this->assert_amount_cap( $cents );
		$cat      = $this->category_id_of_kind( 'adjustment' ); // segnaposto neutro per le righe di giroconto
		$transfer = wp_generate_uuid4();
		$this->in_transaction(
			function () use ( $date, $from_id, $to_id, $cents, $m_out, $m_in, $description, $cat, $transfer ) {
				foreach ( array( array( 'transfer_out', $from_id, $m_out ), array( 'transfer_in', $to_id, $m_in ) ) as $leg ) {
					$this->insert_tx(
						array(
							'tx_date' => $date, 'type' => $leg[0], 'amount_cents' => $cents, 'account_id' => $leg[1], 'method' => $leg[2],
							'category_id' => $cat, 'description' => mb_substr( $description, 0, 255 ), 'transfer_id' => $transfer,
						)
					);
				}
			}
		);
		return $transfer;
	}

	/** Annulla (senza cancellare) un movimento; per i giroconti annulla entrambe le righe. */
	public function void( int $tx_id, string $reason ): void {
		$tbl = Db::t( 'transactions' );
		$tx  = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM $tbl WHERE id = %d AND voided_at IS NULL", $tx_id ), ARRAY_A );
		if ( ! $tx ) {
			throw new \InvalidArgumentException( 'Movimento non trovato o già annullato.' );
		}
		FiscalYears::assert_open_for_date( (string) $tx['tx_date'] ); // un anno fiscale chiuso non si modifica
		$ids  = array( $tx_id );
		$accs = array( (int) $tx['account_id'] );
		if ( ! empty( $tx['transfer_id'] ) ) {
			$legs = $this->db()->get_results( $this->db()->prepare( "SELECT id, account_id FROM $tbl WHERE transfer_id = %s AND voided_at IS NULL", $tx['transfer_id'] ), ARRAY_A ) ?: array();
			$ids  = array_map( 'intval', array_column( $legs, 'id' ) );
			$accs = array_map( 'intval', array_column( $legs, 'account_id' ) );
		}
		$reason = '' === trim( $reason ) ? 'Annullato' : mb_substr( trim( $reason ), 0, 255 );
		$this->in_transaction(
			function () use ( $ids, $reason, $tbl, $tx ) {
				$this->forget_closings_from( (string) $tx['tx_date'] ); // le righe di un giroconto hanno la stessa data
				foreach ( $ids as $id ) {
					$this->db()->update( $tbl, array( 'voided_at' => Db::now(), 'void_reason' => $reason ), array( 'id' => $id ) );
					Plugin::people()->remove_membership_of_transaction( $id );
					Plugin::people()->recheck_membership_after_void( $id );
					Audit::log( 'tx.voided', 'transaction', $id, array( 'reason' => $reason ) );
					do_action( 'asem_tx_voided', $id, $reason ); // chi emette documenti sul movimento (le ricevute) segna l'annullo, senza cancellare nulla
				}
			}
		);
		foreach ( $accs as $acc ) {
			Overdraft::touch( $acc ); // annullare un incasso abbassa il saldo: solo un avviso
		}
	}

	// ---------- Verifica cassa ----------

	/**
	 * Confronta il saldo dell'app con quello reale. Con $adjust crea la rettifica che riallinea l'app.
	 *
	 * @return int differenza (reale - app) in centesimi
	 */
	public function record_cash_count( int $account_id, string $date, int $counted_cents, bool $adjust, ?string $notes = null ): int {
		$this->assert_date( $date );
		if ( $adjust ) {
			FiscalYears::assert_open_for_date( $date );
		}
		$account = $this->account( $account_id );
		if ( ! $account ) {
			throw new \InvalidArgumentException( $this->account_any( $account_id ) ? 'Il conto è chiuso: riaprilo per registrare movimenti.' : 'Conto non valido.' );
		}
		return $this->in_transaction(
			function () use ( $account, $account_id, $date, $counted_cents, $adjust, $notes ) {
				$expected = $this->expected_balance( $account_id, $date );
				$diff     = $counted_cents - $expected;
				$adj_id   = null;
				if ( $adjust && 0 !== $diff ) {
					$adj_id = $this->insert_tx(
						array(
							'tx_date' => $date, 'type' => $diff > 0 ? 'income' : 'expense', 'amount_cents' => abs( $diff ),
							'account_id' => $account_id, 'method' => 'cash' === $account['type'] ? 'cash' : 'other',
							'category_id' => $this->category_id_of_kind( 'adjustment' ), 'description' => 'Rettifica da verifica saldo',
						)
					);
				}
				$this->db()->insert(
					Db::t( 'cash_counts' ),
					array(
						'account_id' => $account_id, 'count_date' => $date, 'counted_cents' => $counted_cents, 'expected_cents' => $expected,
						'difference_cents' => $diff, 'adjustment_tx_id' => $adj_id, 'notes' => $notes, 'created_at' => Db::now(),
					)
				);
				Audit::log( 'cashcount.recorded', 'account', $account_id, array( 'difference' => $diff, 'adjusted' => null !== $adj_id ) );
				return $diff;
			}
		);
	}

	// ---------- Lettura ----------

	/**
	 * Prima nota con i nomi risolti. $asc = ordine cronologico (per gli export).
	 * $after (solo in ordine cronologico) = [data, id] dell'ultimo movimento già letto: la pagina riparte subito dopo, senza scorrere quelli di prima
	 * (con $limit si leggono le esportazioni a blocchi, ognuno costa quanto il suo numero di righe).
	 *
	 * @param array{0:string,1:int}|null $after
	 */
	public function rows( string $from, string $to, ?int $account_id = null, bool $asc = false, int $limit = 0, int $offset = 0, ?array $after = null, array $filter = array() ): array {
		$sql  = 'SELECT t.*, a.name AS account_name, c.name AS category_name, c.kind AS category_kind, CONCAT(p.first_name, " ", p.last_name) AS person_name, '
			. 'p.card_number AS person_card, act.name AS activity_name, CONCAT(pp.first_name, " ", pp.last_name) AS payer_name FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'accounts' ) . ' a ON a.id = t.account_id '
			. 'JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
			. 'LEFT JOIN ' . Db::t( 'people' ) . ' p ON p.id = t.person_id '
			. 'LEFT JOIN ' . Db::t( 'people' ) . ' pp ON pp.id = t.payer_person_id '
			. 'LEFT JOIN ' . Db::t( 'activities' ) . ' act ON act.id = t.activity_id '
			. 'WHERE t.voided_at IS NULL AND t.tx_date BETWEEN %s AND %s';
		$args = array( $from, $to );
		if ( $account_id ) {
			$sql   .= ' AND t.account_id = %d';
			$args[] = $account_id;
		}
		list( $fsql, $fargs ) = self::filter_sql( $filter );
		$sql .= $fsql;
		$args = array_merge( $args, $fargs );
		if ( $asc && null !== $after ) {
			$sql   .= ' AND (t.tx_date > %s OR (t.tx_date = %s AND t.id > %d))';
			$args[] = (string) $after[0];
			$args[] = (string) $after[0];
			$args[] = (int) $after[1];
		}
		$sql .= $asc ? ' ORDER BY t.tx_date, t.id' : ' ORDER BY t.tx_date DESC, t.id DESC';
		if ( $limit > 0 ) { // una pagina: stesso ordine di sempre, solo una porzione
			$sql   .= ' LIMIT %d OFFSET %d';
			$args[] = $limit;
			$args[] = max( 0, $offset );
		}
		return $this->db()->get_results( $this->db()->prepare( $sql, $args ), ARRAY_A ) ?: array();
	}

	/**
	 * Numero dei movimenti, entrate e uscite di un periodo (e conto) calcolati dal database su TUTTI i movimenti, non sulla pagina mostrata.
	 * Stesso insieme di righe di rows(): non annullati, nel periodo, con conto e voce esistenti. I giroconti contano come movimenti ma non come entrate né uscite.
	 *
	 * @return array{count:int,income:int,expense:int}
	 */
	public function totals( string $from, string $to, ?int $account_id = null, array $filter = array() ): array {
		$sql  = 'SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN t.type = \'income\' THEN t.amount_cents ELSE 0 END), 0) AS income, COALESCE(SUM(CASE WHEN t.type = \'expense\' THEN t.amount_cents ELSE 0 END), 0) AS expense FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'accounts' ) . ' a ON a.id = t.account_id '
			. 'JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
			. 'WHERE t.voided_at IS NULL AND t.tx_date BETWEEN %s AND %s';
		$args = array( $from, $to );
		if ( $account_id ) {
			$sql   .= ' AND t.account_id = %d';
			$args[] = $account_id;
		}
		list( $fsql, $fargs ) = self::filter_sql( $filter );
		$sql .= $fsql;
		$args = array_merge( $args, $fargs );
		$r = $this->db()->get_row( $this->db()->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni, valori preparati
		return array( 'count' => (int) ( $r['n'] ?? 0 ), 'income' => (int) ( $r['income'] ?? 0 ), 'expense' => (int) ( $r['expense'] ?? 0 ) );
	}

	// ---------- Import storico ----------

	/** Esegue più operazioni in un'unica transazione del database (tutto o niente). */
	public function in_batch( callable $fn ) {
		return $this->in_transaction( $fn );
	}

	/**
	 * Movimento da import (Excel/CSV): entra in prima nota così com'è, senza i controlli di un incasso dal vivo
	 * (le regole sono già state applicate dal piano di importazione).
	 *
	 * @param array $d date, type (income|expense), cents, account_id, method, category_id, activity_id?, person_id?, description?, ref?, month?
	 * @return int id del movimento
	 */
	public function import_row( array $d ): int {
		$this->assert_date( (string) $d['date'] );
		FiscalYears::assert_open_for_date( (string) $d['date'] );
		$d['method'] = $this->assert_account_method( (int) $d['account_id'], (string) $d['method'] );
		if ( ! in_array( $d['type'], array( 'income', 'expense' ), true ) || (int) $d['cents'] <= 0 ) {
			throw new \InvalidArgumentException( 'Movimento non valido.' );
		}
		$cat = $this->category( (int) $d['category_id'] );
		if ( ! $cat ) {
			throw new \InvalidArgumentException( 'Voce non valida.' );
		}
		$who   = 'membership' === $cat['kind'] && ! empty( $d['person_id'] ) ? Plugin::people()->get( (int) $d['person_id'] ) : null;
		$sport = $who && MemberType::ATHLETE === $who['type'];
		if ( $sport ) {
			$cat = $this->category( Athletes::ensure_category() ); // la quota importata di un tesserato va nella sua voce
		}
		return $this->insert_tx(
			array(
				'tx_date'          => $d['date'],
				'type'             => $d['type'],
				'amount_cents'     => (int) $d['cents'],
				'account_id'       => (int) $d['account_id'],
				'method'           => $d['method'],
				'category_id'      => (int) $cat['id'],
				'activity_id'      => ! empty( $d['activity_id'] ) ? (int) $d['activity_id'] : null,
				'person_id'        => ! empty( $d['person_id'] ) ? (int) $d['person_id'] : null,
				'description'      => mb_substr( trim( (string) ( $d['description'] ?? '' ) ), 0, 255 ),
				'competence_month' => ! empty( $d['month'] ) ? $d['month'] : null,
				'social_year'      => 'membership' === $cat['kind'] ? Athletes::card_year( $sport ? MemberType::ATHLETE : '', (string) $d['date'] )->label() : null,
				'import_batch'     => ! empty( $d['batch'] ) ? (int) $d['batch'] : null,
				'document_ref'     => ! empty( $d['ref'] ) ? mb_substr( trim( (string) $d['ref'] ), 0, 80 ) : null,
			)
		);
	}

	/** Segna le righe di un giroconto come arrivate da un import (per poterlo annullare in blocco). */
	public function tag_transfer( string $transfer_id, int $batch ): void {
		$this->db()->update( Db::t( 'transactions' ), array( 'import_batch' => $batch ), array( 'transfer_id' => $transfer_id ) );
	}

	/** Sposta il saldo iniziale di un conto (serve a non cambiare il saldo attuale dopo l'import di movimenti storici). */
	public function shift_opening( int $account_id, int $delta ): void {
		if ( 0 === $delta ) {
			return;
		}
		YearLock::assert_none_closed(); // il saldo iniziale cambia anche i saldi degli anni fiscali chiusi
		$this->db()->query( $this->db()->prepare( 'UPDATE ' . Db::t( 'accounts' ) . ' SET opening_cents = opening_cents + %d WHERE id = %d', $delta, $account_id ) );
		Audit::log( 'account.opening_shifted', 'account', $account_id, array( 'delta_cents' => $delta ) );
	}

	/** Movimenti (non annullati, non giroconti) tra due date, per riconoscere i doppioni: chiave => quanti. */
	public function import_keys( string $from, string $to ): array {
		$rows = $this->db()->get_results(
			$this->db()->prepare(
				'SELECT tx_date, account_id, type, amount_cents, description, document_ref FROM ' . Db::t( 'transactions' )
				. " WHERE voided_at IS NULL AND type IN ('income','expense') AND tx_date BETWEEN %s AND %s",
				$from,
				$to
			),
			ARRAY_A
		) ?: array();
		$out = array();
		foreach ( $rows as $r ) {
			$k         = LedgerImport::key( $r['tx_date'], (string) (int) $r['account_id'], $r['type'], (int) $r['amount_cents'], (string) $r['description'], (string) $r['document_ref'] );
			$out[ $k ] = ( $out[ $k ] ?? 0 ) + 1;
		}
		// Giroconti: un'unica chiave per coppia (conto di uscita > conto di entrata)
		$t   = Db::t( 'transactions' );
		$tr  = $this->db()->get_results(
			$this->db()->prepare(
				"SELECT o.tx_date, o.account_id AS from_id, i.account_id AS to_id, o.amount_cents, o.description FROM $t o JOIN $t i ON i.transfer_id = o.transfer_id AND i.type = 'transfer_in' "
				. "WHERE o.type = 'transfer_out' AND o.voided_at IS NULL AND i.voided_at IS NULL AND o.tx_date BETWEEN %s AND %s",
				$from,
				$to
			),
			ARRAY_A
		) ?: array();
		foreach ( $tr as $r ) {
			$k         = LedgerImport::key( $r['tx_date'], (int) $r['from_id'] . '>' . (int) $r['to_id'], 'transfer', (int) $r['amount_cents'], (string) $r['description'], '' );
			$out[ $k ] = ( $out[ $k ] ?? 0 ) + 1;
		}
		return $out;
	}

	/** Ultime spese (non annullate) registrate da un utente: serve al tesoriere, che non vede il resto della prima nota. */
	public function expenses_by_user( int $user_id, int $limit = 15 ): array {
		$sql = 'SELECT t.*, c.name AS category_name, a.name AS account_name FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id JOIN ' . Db::t( 'accounts' ) . ' a ON a.id = t.account_id '
			. "WHERE t.voided_at IS NULL AND t.type = 'expense' AND t.created_by = %d ORDER BY t.tx_date DESC, t.id DESC LIMIT %d";
		return $this->db()->get_results( $this->db()->prepare( $sql, $user_id, max( 1, $limit ) ), ARRAY_A ) ?: array();
	}

	/** Movimenti (non annullati) di una persona. */
	/**
	 * Filtro della prima nota per persona (chi riguarda il movimento o chi l'ha pagato per lui) e per attività.
	 *
	 * @param array $filter person (id), activity (id)
	 * @return array{0:string,1:array} pezzo di WHERE e valori
	 */
	private static function filter_sql( array $filter ): array {
		$sql  = '';
		$args = array();
		if ( ! empty( $filter['person'] ) ) {
			$sql   .= ' AND (t.person_id = %d OR t.payer_person_id = %d)';
			$args[] = (int) $filter['person'];
			$args[] = (int) $filter['person'];
		}
		if ( ! empty( $filter['activity'] ) ) {
			$sql   .= ' AND t.activity_id = %d';
			$args[] = (int) $filter['activity'];
		}
		return array( $sql, $args );
	}

	public function rows_of_person( int $person_id ): array {
		$sql = 'SELECT t.*, a.name AS account_name, c.name AS category_name, act.name AS activity_name FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'accounts' ) . ' a ON a.id = t.account_id JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
			. 'LEFT JOIN ' . Db::t( 'activities' ) . ' act ON act.id = t.activity_id '
			. 'WHERE t.voided_at IS NULL AND t.person_id = %d ORDER BY t.tx_date DESC, t.id DESC';
		return $this->db()->get_results( $this->db()->prepare( $sql, $person_id ), ARRAY_A ) ?: array();
	}
}
