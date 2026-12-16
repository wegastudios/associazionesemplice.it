<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Ricevute di pagamento e attestazioni annuali dei versamenti, in PDF.
 *
 * Una ricevuta è un incasso (tutte le righe con lo stesso `receipt_id`; per i movimenti vecchi senza codice, la singola riga).
 * Il numero progressivo (N/AAAA, per anno fiscale dell'ente) si assegna alla prima emissione e non cambia più, nemmeno dopo un annullo.
 * Alla prima emissione i dati si fotografano (colonna `data`): la ricevuta emessa si rigenera sempre uguale, anche se poi cambiano il nome, il codice
 * fiscale o le impostazioni. Se un incasso (o una sola delle sue righe) è annullato, la ricevuta emessa risulta annullata: resta consultabile, in PDF
 * marcato «ANNULLATA» con data e motivo, e il suo numero non torna libero. Un incasso di un esercizio chiuso non riceve un numero nuovo.
 * Se dopo l'annullo di una riga ne restano altre, si può emettere una ricevuta SOSTITUTIVA: numero nuovo (serie dell'anno fiscale della data di
 * emissione), data di oggi, dati fotografati di oggi, collegata a quella annullata (`replaces_id`) e con il riferimento scritto nel PDF.
 * Le vede chi amministra e chi ha pagato (o il socio che ospita chi ha pagato).
 */
final class Receipts {

	const MONTHS = array( 1 => 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre' );

	public static function register(): void {
		foreach ( array( 'asem_receipt' => 'handle_receipt', 'asem_statement' => 'handle_statement' ) as $a => $m ) {
			add_action( 'admin_post_' . $a, array( __CLASS__, $m ) );
			add_action( 'admin_post_nopriv_' . $a, Csrf::nopriv( array( __CLASS__, $m ), array( Csrf::class, 'to_login' ) ) );
		}
		add_action( 'admin_post_asem_receipt_zip', array( __CLASS__, 'handle_zip' ) ); // solo amministratori, anche questo con nonce
		add_action( 'asem_tx_voided', array( __CLASS__, 'on_void' ), 10, 2 ); // l'annullo di un incasso annulla anche la ricevuta già emessa (resta traccia, non si cancella)
	}

	// ---------- Dati ----------

	public static function clean_key( string $key ): string {
		return (string) preg_replace( '/[^A-Za-z0-9\-]/', '', $key );
	}

	/** Codice di una ricevuta a partire da una riga di movimento. */
	public static function key_of( array $tx ): string {
		return ! empty( $tx['receipt_id'] ) ? (string) $tx['receipt_id'] : 'tx' . (int) $tx['id'];
	}

	/** Righe di incasso (non annullate) di una ricevuta, con voce, attività, data dell'evento e beneficiario. */
	public static function rows( string $key ): array {
		$key = self::clean_key( $key );
		if ( '' === $key ) {
			return array();
		}
		$db  = Db::db();
		$sql = 'SELECT t.*, c.name AS category_name, c.kind AS category_kind, a.name AS activity_name, s.session_date, bp.first_name AS b_first, bp.last_name AS b_last '
			. 'FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
			. 'LEFT JOIN ' . Db::t( 'activities' ) . ' a ON a.id = t.activity_id LEFT JOIN ' . Db::t( 'sessions' ) . ' s ON s.id = t.session_id '
			. 'LEFT JOIN ' . Db::t( 'people' ) . " bp ON bp.id = t.person_id WHERE t.type = 'income' AND t.voided_at IS NULL AND ";
		if ( preg_match( '/^tx(\d+)$/', $key, $m ) ) {
			$sql = $db->prepare( $sql . 't.id = %d AND t.receipt_id IS NULL ORDER BY t.id', (int) $m[1] );
		} elseif ( preg_match( '/^sub\d+$/', $key ) ) { // ricevuta sostitutiva: le sue righe sono quelle fotografate all'emissione (una annullata poi non compare più)
			$ids = self::data_of( self::record( $key ) )['tx_ids'] ?? array();
			if ( ! $ids ) {
				return array();
			}
			$ids = array_map( 'intval', $ids );
			$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$sql = $db->prepare( $sql . "t.id IN ($in) ORDER BY t.id", $ids ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- i segnaposto sono %d, uno per id
		} else {
			$sql = $db->prepare( $sql . 't.receipt_id = %s ORDER BY t.id', $key );
		}
		return $db->get_results( $sql, ARRAY_A ) ?: array();
	}

	/** Chi ha pagato (persona), o null se l'incasso non è intestato a nessuno. */
	public static function payer( array $rows ): ?array {
		foreach ( $rows as $r ) {
			$pid = (int) ( $r['payer_person_id'] ?: $r['person_id'] );
			if ( $pid ) {
				return Plugin::people()->get( $pid );
			}
		}
		return null;
	}

	/** Posti ceduti prima della 1.5.0: la ricevuta già emessa, se c'è, deve essere valida e intestata a chi si sta per scrivere come pagante. */
	public static function ceded_payer_ok( $ok, array $tx, int $payer ): bool {
		$rec = $ok ? self::record( self::key_of( $tx ) ) : null;
		if ( ! $rec ) {
			return (bool) $ok;
		}
		$who = (int) ( self::data_of( $rec )['payer_id'] ?? 0 );
		return null === $rec['voided_at'] && ( ! $who || $who === $payer );
	}

	/**
	 * Ricevute di una persona (come chi ha pagato), dalla più recente. Con $hide_voided (le viste rivolte al socio) una ricevuta annullata e non ancora
	 * sostituita non compare; se c'è la sostitutiva compare solo quella.
	 *
	 * @return array[] key, date, cents, what
	 */
	public static function list_for_payer( int $person_id, int $limit = 30, bool $hide_voided = false ): array {
		$db   = Db::db();
		$rows = $db->get_results(
			$db->prepare(
				'SELECT t.id, t.tx_date, t.amount_cents, t.receipt_id, c.name AS category_name FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
				. "WHERE t.type = 'income' AND t.voided_at IS NULL AND COALESCE(t.payer_person_id, t.person_id) = %d ORDER BY t.tx_date DESC, t.id DESC LIMIT 500",
				$person_id
			),
			ARRAY_A
		) ?: array();
		$out = array();
		foreach ( $rows as $r ) {
			$k = self::key_of( $r );
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'key' => self::effective_key( $k ), 'date' => $r['tx_date'], 'cents' => 0, 'what' => array() );
			}
			$out[ $k ]['cents'] += (int) $r['amount_cents'];
			$out[ $k ]['what'][ $r['category_name'] ] = true;
		}
		$list = array();
		foreach ( $out as $o ) {
			if ( $hide_voided && self::is_void( $o['key'] ) ) {
				continue;
			}
			$o['what'] = implode( ', ', array_keys( $o['what'] ) );
			$list[]    = $o;
		}
		return array_slice( $list, 0, max( 0, $limit ) );
	}

	/** Anni (solari) in cui una persona ha versato qualcosa, dal più recente. @return int[] */
	public static function years_for_payer( int $person_id ): array {
		$db = Db::db();
		return array_map(
			'intval',
			$db->get_col(
				$db->prepare(
					'SELECT DISTINCT YEAR(tx_date) AS y FROM ' . Db::t( 'transactions' ) . " WHERE type = 'income' AND voided_at IS NULL AND COALESCE(payer_person_id, person_id) = %d ORDER BY y DESC",
					$person_id
				)
			) ?: array()
		);
	}

	// ---------- Permessi e indirizzi ----------

	/** La ricevuta emessa risulta annullata (anche se una riga è stata annullata dopo l'emissione e il segno non è ancora scritto). Mai emessa o ancora valida: false. */
	public static function is_void( string $key ): bool {
		$key = self::clean_key( $key );
		$rec = self::record( $key );
		if ( ! $rec ) {
			return false;
		}
		if ( null !== $rec['voided_at'] ) {
			return true;
		}
		$data = self::data_of( $rec );
		if ( ! isset( $data['tx_ids'] ) ) {
			return false;
		}
		$live = array_map( 'intval', array_column( self::rows( $key ), 'id' ) );
		$old  = array_map( 'intval', (array) $data['tx_ids'] );
		sort( $live );
		sort( $old );
		return $live !== $old;
	}

	/**
	 * Chi può vedere una ricevuta. La ricevuta annullata la vede solo chi gestisce (segreteria, amministratori, dipendenti con permesso): al socio,
	 * al tutore e a chi ha pagato risponde come se non esistesse (stesso esito di un codice sbagliato), anche per i link già mandati per email.
	 */
	public static function can_view( string $key ): bool {
		$rows = self::rows( $key );
		if ( $rows && ! current_user_can( Plugin::CAP_OPS ) && self::is_void( $key ) ) {
			return false;
		}
		if ( ! $rows ) { // una ricevuta annullata resta consultabile: chi può vederla lo dicono i suoi dati fotografati
			$rec  = self::record( $key );
			$data = $rec && null !== $rec['voided_at'] ? self::data_of( $rec ) : array();
			if ( ! $data ) {
				return false;
			}
			return current_user_can( Plugin::CAP_OPS ); // al socio la ricevuta annullata non si mostra: per lui non esiste
		}
		if ( current_user_can( Plugin::CAP_OPS ) ) {
			return true;
		}
		$payer = self::payer( $rows );
		return $payer && current_user_can( 'asem_view_payments', (int) $payer['id'] ); // solo l'interessato o il suo tutore: l'ospitante non vede codice fiscale e pagamenti di un ospite
	}

	public static function can_statement( int $person_id ): bool {
		return $person_id > 0 && ( current_user_can( Plugin::CAP_OPS ) || current_user_can( 'asem_view_payments', $person_id ) );
	}

	public static function url( string $key ): string {
		$key = self::clean_key( $key );
		return Csrf::url( add_query_arg( array( 'action' => 'asem_receipt', 'key' => $key ), admin_url( 'admin-post.php' ) ), 'asem_receipt_' . $key );
	}

	public static function statement_url( int $person_id, int $year ): string {
		return Csrf::url( add_query_arg( array( 'action' => 'asem_statement', 'person' => $person_id, 'year' => $year ), admin_url( 'admin-post.php' ) ), 'asem_statement_' . $person_id . '_' . $year );
	}

	// ---------- Numerazione ----------

	/** La riga della ricevuta emessa (numero, dati fotografati, eventuale annullo), oppure null se non è mai stata emessa. */
	public static function record( string $key ): ?array {
		$db  = Db::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'receipts' ) . ' WHERE receipt_key = %s', $key ), ARRAY_A );
		return $row ?: null;
	}

	/**
	 * Le righe di più ricevute insieme, come {@see record()} (stesse colonne) ma con una sola lettura.
	 *
	 * @param string[] $keys
	 * @return array<string,?array> codice => riga (null se non è mai stata emessa)
	 */
	public static function records_for( array $keys ): array {
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		$out  = array_fill_keys( $keys, null );
		if ( ! $keys ) {
			return $out;
		}
		$db  = Db::db();
		$in  = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$sql = $db->prepare( 'SELECT * FROM ' . Db::t( 'receipts' ) . " WHERE receipt_key IN ($in)", $keys ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- segnaposto %s, uno per codice
		foreach ( $db->get_results( $sql, ARRAY_A ) ?: array() as $r ) {
			$out[ (string) $r['receipt_key'] ] = $r;
		}
		return $out;
	}

	/**
	 * Segna come annullata la ricevuta emessa di un incasso. La riga e il numero restano: è un annullamento tracciato, non una cancellazione.
	 *
	 * @return bool true se la ricevuta c'era e non era già annullata
	 */
	public static function mark_voided( string $key, string $reason = '' ): bool {
		$db = Db::db();
		$n  = $db->query(
			$db->prepare(
				'UPDATE ' . Db::t( 'receipts' ) . ' SET voided_at = %s, voided_by = %d, void_reason = %s WHERE receipt_key = %s AND voided_at IS NULL',
				Db::now(),
				get_current_user_id(),
				mb_substr( '' === trim( $reason ) ? 'Incasso annullato' : trim( $reason ), 0, 255 ),
				$key
			)
		);
		if ( $n ) {
			$rec = self::record( $key );
			Audit::log( 'receipt.voided', 'receipt', $rec ? (int) $rec['id'] : 0, array( 'number' => $rec ? $rec['number'] . '/' . $rec['year'] : '' ) );
			try { // il PDF «ANNULLATA» si fissa subito (con il suo, già fissato all'emissione, che resta com'è); se non riesce lo si fissa alla prima lettura o col completamento
				if ( $rec ) {
					self::fix_pdfs( $rec );
				}
			} catch ( \Throwable $e ) {
				error_log( 'Associazione Semplice: PDF della ricevuta annullata non fissato: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
		return (bool) $n;
	}

	// ---------- PDF definitivi ----------

	/**
	 * Fissa i PDF che mancano di una ricevuta emessa (quello emesso e, se è annullata, quello «ANNULLATA») dai dati fotografati, senza cambiarli.
	 * Un PDF già fissato non si tocca mai. Se l'impronta dei dati non coincide con quella registrata all'emissione non si fissa nulla.
	 *
	 * @param array $rec riga della ricevuta (tutte le colonne)
	 * @return string[] tipi fissati ora (ReceiptFiles::ISSUED, ReceiptFiles::VOID)
	 */
	public static function fix_pdfs( array $rec ): array {
		$out  = array();
		$need = array();
		if ( ! ReceiptFiles::has( $rec, ReceiptFiles::ISSUED ) ) {
			$need[] = ReceiptFiles::ISSUED;
		}
		if ( null !== ( $rec['voided_at'] ?? null ) && ! ReceiptFiles::has( $rec, ReceiptFiles::VOID ) ) {
			$need[] = ReceiptFiles::VOID;
		}
		if ( ! $need || ! self::data_intact( $rec ) ) {
			return $out;
		}
		$data = self::data_of( $rec );
		foreach ( $need as $kind ) {
			if ( ReceiptFiles::store( $rec, $kind, self::render( $data, ReceiptFiles::VOID === $kind ? $rec : null ) ) ) {
				$out[] = $kind;
			}
		}
		return $out;
	}

	/**
	 * Una ricevuta emessa prima che si salvassero i dati (senza fotografia e senza PDF): fotografa ORA i dati vivi, poi ne fissa il PDF. I dati sono quelli
	 * di oggi, non quelli dell'emissione. Le ricevute annullate o senza più righe di incasso si saltano (restano come sono).
	 *
	 * @param array $rec riga della ricevuta (tutte le colonne)
	 * @return bool true se i dati sono stati fotografati e il PDF fissato
	 */
	public static function snapshot_today( array $rec ): bool {
		if ( null !== ( $rec['voided_at'] ?? null ) || ! empty( $rec['data'] ) || ReceiptFiles::has( $rec, ReceiptFiles::ISSUED ) ) {
			return false;
		}
		$key  = (string) $rec['receipt_key'];
		$rows = self::rows( $key );
		if ( ! $rows ) {
			return false;
		}
		self::issued( $key, $rows ); // fotografa i dati vivi (il numero c'è già: non se ne assegna uno nuovo)
		$cur = self::record( $key );
		if ( ! $cur || null !== $cur['voided_at'] || ! self::data_of( $cur ) ) {
			return false;
		}
		return (bool) self::fix_pdfs( $cur );
	}

	/** I dati fotografati ci sono e coincidono con l'impronta scritta all'emissione? (Senza impronta, per le ricevute più vecchie, basta che ci siano.) */
	public static function data_intact( array $rec ): bool {
		if ( ! self::data_of( $rec ) ) {
			return false;
		}
		$hash = (string) ( $rec['content_hash'] ?? '' );
		return '' === $hash || hash_equals( $hash, hash( 'sha256', (string) $rec['data'] ) );
	}

	/**
	 * Rifà il PDF mancante o alterato di una ricevuta, SOLO dai dati fotografati e solo se la loro impronta coincide (azione esplicita di un amministratore).
	 * Il file alterato resta accanto, messo da parte; l'operazione è scritta nel registro azioni con le due impronte.
	 *
	 * @param string $kind ReceiptFiles::ISSUED o ReceiptFiles::VOID
	 * @throws \InvalidArgumentException
	 */
	public static function regenerate_pdf( string $key, string $kind ): void {
		$rec = self::record( self::clean_key( $key ) );
		if ( ! $rec || ! in_array( $kind, ReceiptFiles::kinds(), true ) || ! ReceiptFiles::has( $rec, $kind ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Questa ricevuta non ha ancora un PDF definitivo: non c\'è nulla da rifare.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$st = ReceiptFiles::state( $rec, $kind );
		if ( 'locked' === $st ) {
			throw new \InvalidArgumentException( Texts::t( 'Il PDF di questa ricevuta è cifrato e questo sito non riesce ad aprirlo. Per non perdere il file non viene rifatto: sistema prima la chiave da Strumenti → Copia di sicurezza → «Cifratura dei file riservati».' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! in_array( $st, array( 'missing', 'altered' ), true ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Il PDF di questa ricevuta è a posto: non serve rifarlo.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ReceiptFiles::VOID === $kind && null === $rec['voided_at'] ) {
			throw new \InvalidArgumentException( Texts::t( 'Questa ricevuta non è annullata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! self::data_intact( $rec ) || '' === (string) $rec['content_hash'] ) {
			throw new \InvalidArgumentException( Texts::t( 'I dati salvati di questa ricevuta risultano modificati dopo l\'emissione: il PDF non viene rifatto, per non mostrare dati diversi da quelli emessi. Ripristina il file da una copia di sicurezza.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$old = ReceiptFiles::replace( $rec, $kind, self::render( self::data_of( $rec ), ReceiptFiles::VOID === $kind ? $rec : null ) );
		$new = self::record( (string) $rec['receipt_key'] );
		$c   = ReceiptFiles::columns( $kind );
		Audit::log( 'receipt.pdf_regenerated', 'receipt', (int) $rec['id'], array( 'number' => $rec['number'] . '/' . $rec['year'], 'kind' => $kind, 'old_sha256' => $old, 'new_sha256' => $new ? (string) $new[ $c[1] ] : '' ) );
	}

	/** Azione `asem_tx_voided`: la ricevuta emessa per l'incasso annullato risulta annullata. */
	public static function on_void( int $tx_id, string $reason = '' ): void {
		$db  = Db::db();
		$rid = $db->get_var( $db->prepare( 'SELECT receipt_id FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $tx_id ) );
		self::mark_voided( $rid ? (string) $rid : 'tx' . $tx_id, $reason );
		foreach ( $db->get_results( 'SELECT receipt_key, data FROM ' . Db::t( 'receipts' ) . ' WHERE replaces_id IS NOT NULL AND voided_at IS NULL', ARRAY_A ) ?: array() as $sub ) { // anche una sostitutiva che contiene la riga annullata non vale più
			$d = json_decode( (string) $sub['data'], true );
			if ( is_array( $d ) && in_array( $tx_id, array_map( 'intval', (array) ( $d['tx_ids'] ?? array() ) ), true ) ) {
				self::mark_voided( (string) $sub['receipt_key'], $reason );
			}
		}
	}

	/** I dati fotografati di una ricevuta emessa (array vuoto se non ci sono). */
	public static function data_of( ?array $rec ): array {
		if ( ! $rec || empty( $rec['data'] ) ) {
			return array();
		}
		$d = json_decode( (string) $rec['data'], true );
		return is_array( $d ) ? $d : array();
	}

	/** La ricevuta sostitutiva di una ricevuta annullata (null se non è stata emessa). */
	public static function replacement_of( int $receipt_id ): ?array {
		$db  = Db::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'receipts' ) . ' WHERE replaces_id = %d', $receipt_id ), ARRAY_A );
		return $row ?: null;
	}

	/** La ricevuta annullata che questa sostituisce (null se non è una sostitutiva). */
	public static function replaced_by_this( array $rec ): ?array {
		if ( empty( $rec['replaces_id'] ) ) {
			return null;
		}
		$db  = Db::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'receipts' ) . ' WHERE id = %d', (int) $rec['replaces_id'] ), ARRAY_A );
		return $row ?: null;
	}

	/** Codice della ricevuta che oggi vale per questo incasso: segue le sostitutive fino all'ultima (se non ce ne sono, è lo stesso codice). */
	public static function effective_key( string $key ): string {
		for ( $i = 0; $i < 20; $i++ ) {
			$rec = self::record( $key );
			if ( ! $rec || null === $rec['voided_at'] ) {
				return $key;
			}
			$next = self::replacement_of( (int) $rec['id'] );
			if ( ! $next ) {
				return $key;
			}
			$key = (string) $next['receipt_key'];
		}
		return $key;
	}

	/** Ricevute annullate di chi ha pagato (con l'eventuale sostitutiva), dalla più recente. @return array[] rec (riga), key, replaced_by (riga o null) */
	public static function voided_for_payer( int $person_id ): array {
		$db   = Db::db();
		$rows = $db->get_results(
			$db->prepare( 'SELECT * FROM ' . Db::t( 'receipts' ) . ' WHERE voided_at IS NOT NULL AND data LIKE %s ORDER BY voided_at DESC, id DESC LIMIT 50', '%"payer_id":' . (int) $person_id . ',%' ),
			ARRAY_A
		) ?: array();
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( 'rec' => $r, 'key' => (string) $r['receipt_key'], 'replaced_by' => self::replacement_of( (int) $r['id'] ) );
		}
		return $out;
	}

	/**
	 * Perché NON si può emettere la sostitutiva di una ricevuta annullata (stringa vuota = si può). Regole: la ricevuta dev'essere annullata e senza
	 * sostitutiva; devono restare righe; le righe rimaste devono essere di un esercizio aperto E la data di emissione (oggi) cadere in un esercizio aperto
	 * («il chiuso è chiuso»: nessuna ricevuta nuova per incassi di anni chiusi).
	 */
	public static function replacement_problem( string $key ): string {
		$key = self::clean_key( $key );
		$rec = self::record( $key );
		if ( ! $rec || null === $rec['voided_at'] ) {
			return 'Questa ricevuta non è annullata: non serve una sostitutiva.';
		}
		$have = self::replacement_of( (int) $rec['id'] );
		if ( $have ) {
			return 'Esiste già la ricevuta sostitutiva n. ' . $have['number'] . '/' . $have['year'] . '.';
		}
		$rows = self::rows( $key );
		if ( ! $rows ) {
			return 'Non restano voci incassate: non c\'è nessuna ricevuta sostitutiva da emettere.';
		}
		foreach ( $rows as $r ) {
			$y = YearLock::closed_year_of( (string) $r['tx_date'] );
			if ( null !== $y ) {
				return 'Ricevuta sostitutiva non emessa. ' . FiscalYears::closed_message( $y );
			}
		}
		$y = YearLock::closed_year_of( Db::today() );
		if ( null !== $y ) {
			return FiscalYears::closed_message( $y );
		}
		return '';
	}

	/**
	 * Emette la ricevuta sostitutiva per le righe rimaste dopo l'annullo di una o più righe: numero nuovo (serie dell'anno fiscale di oggi), data di
	 * oggi, dati fotografati di oggi (intestatario, codice fiscale, intestazione e piè di pagina dell'ente), collegata alla ricevuta annullata.
	 *
	 * @param string $key codice della ricevuta annullata (anche una sostitutiva a sua volta annullata)
	 * @return array{key:string,number:string,replaces:string}
	 * @throws \InvalidArgumentException
	 */
	public static function issue_replacement( string $key ): array {
		$key     = self::clean_key( $key );
		$problem = self::replacement_problem( $key );
		if ( '' !== $problem ) {
			throw new \InvalidArgumentException( $problem ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$old   = (array) self::record( $key );
		$rows  = self::rows( $key );
		$today = Db::today();
		$nkey  = 'sub' . (int) $old['id'];
		$db    = Db::db();
		$num   = self::number_for( $nkey, $today, (int) $old['id'] );
		try {
			$data = self::capture(
				$rows,
				$num,
				$today,
				array(
					'number'    => (int) $old['number'],
					'year'      => (int) $old['year'],
					'voided_at' => substr( (string) $old['voided_at'], 0, 10 ),
				)
			);
		} catch ( \Throwable $e ) { // se i dati non si fotografano, il numero non resta assegnato a una ricevuta vuota
			$db->delete( Db::t( 'receipts' ), array( 'receipt_key' => $nkey ) );
			throw $e;
		}
		$json = (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
		$db->query( $db->prepare( 'UPDATE ' . Db::t( 'receipts' ) . " SET data = %s, content_hash = %s WHERE receipt_key = %s AND (data IS NULL OR data = '')", $json, hash( 'sha256', $json ), $nkey ) );
		$new = self::record( $nkey );
		Audit::log( 'receipt.replacement_issued', 'receipt', $new ? (int) $new['id'] : 0, array( 'number' => $num['number'] . '/' . $num['year'], 'replaces' => $old['number'] . '/' . $old['year'] ) );
		try { // la sostitutiva è un documento nuovo: il suo PDF si fissa subito
			if ( $new ) {
				self::fix_pdfs( $new );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Associazione Semplice: PDF della ricevuta sostitutiva non fissato: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return array( 'key' => $nkey, 'number' => $num['number'] . '/' . $num['year'], 'replaces' => $old['number'] . '/' . $old['year'] );
	}

	/**
	 * Numero progressivo della ricevuta: si assegna alla prima emissione, per ANNO FISCALE dell'ente (con inizio a gennaio coincide con l'anno
	 * solare), sotto blocco, e non si riassegna mai (la riga non si cancella). Per un incasso di un esercizio chiuso non si emette un numero
	 * nuovo: finirebbe dentro un anno chiuso. Una ricevuta già emessa si ritrova sempre.
	 *
	 * @return array{number:int,year:int}
	 * @throws \InvalidArgumentException
	 */
	public static function number_for( string $key, string $date, ?int $replaces = null ): array {
		$db   = Db::db();
		$tbl  = Db::t( 'receipts' );
		$have = $db->get_row( $db->prepare( "SELECT number, year FROM $tbl WHERE receipt_key = %s", $key ), ARRAY_A );
		if ( $have ) {
			return array( 'number' => (int) $have['number'], 'year' => (int) $have['year'] );
		}
		YearLock::assert_date_open( $date );
		$year = FiscalYears::year_of( $date );
		$lname = Db::lock_name( 'asem_receipt_number' ); // nome unico per sito: il blocco vale per tutto il server MySQL
		$lock  = (int) $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 5)', $lname ) );
		try {
			$have = $db->get_row( $db->prepare( "SELECT number, year FROM $tbl WHERE receipt_key = %s", $key ), ARRAY_A );
			if ( $have ) {
				return array( 'number' => (int) $have['number'], 'year' => (int) $have['year'] );
			}
			$next = 1 + (int) $db->get_var( $db->prepare( "SELECT MAX(number) FROM $tbl WHERE year = %d", $year ) );
			$new = array( 'receipt_key' => $key, 'year' => $year, 'number' => $next, 'issued_at' => Db::now(), 'issued_by' => get_current_user_id() ?: null );
			if ( $replaces ) {
				$new['replaces_id'] = $replaces; // sostitutiva: il numero è nuovo, il collegamento alla ricevuta annullata è unico
			}
			if ( ! $db->insert( $tbl, $new ) ) {
				throw new \RuntimeException( 'Il numero della ricevuta non è stato assegnato: riprova.' );
			}
			if ( ! $replaces ) {
				Audit::log( 'receipt.issued', 'receipt', (int) $db->insert_id, array( 'number' => $next . '/' . $year ) );
			}
			return array( 'number' => $next, 'year' => $year );
		} finally {
			if ( $lock ) {
				$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $lname ) );
			}
		}
	}

	// ---------- Testi ----------

	private static function d( string $ymd ): string {
		return ( new \DateTimeImmutable( $ymd ) )->format( 'd/m/Y' );
	}

	private static function month_label( string $ym ): string {
		return ( self::MONTHS[ (int) substr( $ym, 5, 2 ) ] ?? '' ) . ' ' . substr( $ym, 0, 4 );
	}

	/**
	 * Come compare chi partecipa nel documento di chi paga: se un socio ha prenotato per un altro socio adulto solo il numero di tessera; gli ospiti, i minori
	 * di chi paga e ogni altro incasso pagato per qualcuno (Cassa per più persone) col nome, come sempre. Senza più la prenotazione si resta prudenti.
	 */
	private static function beneficiary( array $r, array $payer ): string {
		$name = trim( $r['b_first'] . ' ' . $r['b_last'] );
		if ( empty( $r['session_id'] ) ) {
			$e = ! empty( $r['competence_month'] ) && ! empty( $r['activity_id'] ) ? Plugin::activities()->enrollment_row( (int) $r['activity_id'], (int) $r['person_id'] ) : null;
			if ( ! $e || ActivityService::month_payer( $e, (string) $r['competence_month'] ) !== (int) $payer['id'] ) {
				return $name; // non è il mese di un altro socio iscritto da chi paga
			}
			$p = Plugin::people()->get( (int) $r['person_id'] );
			return $p ? ActivityService::participant_name( $p, (int) $payer['id'] ) : 'altro partecipante';
		}
		$b = Plugin::activities()->booking( (int) $r['session_id'], (int) $r['person_id'] );
		if ( $b && empty( $b['transferred_from'] ) && (int) ( $b['booked_by'] ?? 0 ) !== (int) $payer['id'] ) { // posto ceduto: chi ha pagato legge di chi lo riceve quanto leggerebbe avendolo prenotato per lui
			return $name;
		}
		$p = Plugin::people()->get( (int) $r['person_id'] );
		return $p ? ActivityService::participant_name( $p, (int) $payer['id'] ) : 'altro partecipante';
	}

	/** Descrizione di una riga di incasso, per chi legge la ricevuta ($for_payer falso: per la segreteria, sempre col nome). */
	public static function describe( array $r, ?array $payer, bool $for_payer = true ): string {
		switch ( $r['category_kind'] ) {
			case 'membership':
				$what = ( ! empty( $r['category_id'] ) && Athletes::category_id() === (int) $r['category_id'] ? Athletes::fee_name( MemberType::ATHLETE ) : 'Quota associativa' ) . ( $r['social_year'] ? ' ' . $r['social_year'] : '' );
				break;
			case 'activity_fee':
				if ( ! empty( $r['session_date'] ) ) {
					$what = 'Contributo evento: ' . $r['activity_name'] . ' (' . self::d( $r['session_date'] ) . ')';
				} elseif ( ! empty( $r['competence_month'] ) ) {
					$what = 'Contributo corso: ' . $r['activity_name'] . ' — ' . self::month_label( $r['competence_month'] );
				} else {
					$what = 'Contributo: ' . ( $r['activity_name'] ?: $r['category_name'] );
				}
				break;
			case 'donation':
				if ( ! empty( $r['activity_name'] ) ) { // evento o corso di un socio incassato come erogazione liberale (opzione fiscale): resta chiaro a cosa si riferisce
					$for  = ! empty( $r['session_date'] ) ? 'evento ' . $r['activity_name'] . ' (' . self::d( $r['session_date'] ) . ')' : ( ! empty( $r['competence_month'] ) ? 'corso ' . $r['activity_name'] . ' — ' . self::month_label( $r['competence_month'] ) : $r['activity_name'] );
					$what = $r['category_name'] . ' per ' . $for;
					break;
				}
				// no break: l'erogazione liberale senza attività si descrive come le altre entrate
			default:
				$what = $r['category_name'] . ( in_array( $r['category_kind'], array( 'donation', 'other_income' ), true ) && '' !== trim( (string) $r['description'] ) ? ' — ' . $r['description'] : '' );
		}
		$ben = (int) $r['person_id'];
		if ( $ben && $payer && $ben !== (int) $payer['id'] && ! empty( $r['b_first'] ) ) {
			$what .= ' — per ' . ( $for_payer ? self::beneficiary( $r, $payer ) : trim( $r['b_first'] . ' ' . $r['b_last'] ) );
		}
		return $what;
	}

	private static function president_name(): string {
		foreach ( Plugin::people()->board() as $b ) {
			if ( BoardRole::PRESIDENT === $b['board_role'] ) {
				return trim( $b['first_name'] . ' ' . $b['last_name'] );
			}
		}
		return '';
	}

	/** Imponibile e IVA delle righe di una ricevuta, per aliquota (solo le righe con IVA). @return array<int,array{net:int,vat:int}> */
	public static function vat_breakdown( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			if ( null === ( $r['vat_rate'] ?? null ) || '' === $r['vat_rate'] || (int) ( $r['vat_cents'] ?? 0 ) <= 0 ) {
				continue;
			}
			$rate = (int) $r['vat_rate'];
			$out[ $rate ] = $out[ $rate ] ?? array( 'net' => 0, 'vat' => 0 );
			$out[ $rate ]['vat'] += (int) $r['vat_cents'];
			$out[ $rate ]['net'] += (int) $r['amount_cents'] - (int) $r['vat_cents'];
		}
		ksort( $out );
		return $out;
	}

	private static function header( Pdf $pdf ): float {
		return self::header_with( $pdf, (string) Settings::get( 'association_name' ), (string) Settings::get( 'tax_code' ), Fiscal::vat_applies() ? (string) Settings::get( 'vat_number' ) : '' );
	}

	private static function header_with( Pdf $pdf, string $name, string $cf, string $vat ): float {
		$pdf->text( 50, 62, '' !== $name ? $name : 'Associazione', 17, true );
		if ( '' !== $cf || '' !== $vat ) {
			$pdf->text( 50, 80, trim( ( '' !== $cf ? 'Codice fiscale: ' . $cf : '' ) . ( '' !== $cf && '' !== $vat ? ' · ' : '' ) . ( '' !== $vat ? 'Partita IVA: ' . $vat : '' ) ), 10 );
		}
		$pdf->line( 50, 92, Pdf::W - 50, 92, 1.2 );
		return 118;
	}

	private static function footer( Pdf $pdf, float $y ): void {
		self::footer_with( $pdf, $y, (string) Settings::get( 'receipt_footer' ) );
	}

	private static function footer_with( Pdf $pdf, float $y, string $foot ): void {
		if ( '' !== $foot ) {
			foreach ( Pdf::wrap( $foot, Pdf::W - 100, 9 ) as $line ) {
				$pdf->text( 50, $y, $line, 9 );
				$y += 12;
			}
		}
	}

	// ---------- Ricevuta ----------

	/** Metodi di pagamento tracciabili (valgono per la detrazione); contanti e «altro» no. */
	const TRACKED_METHODS = array( 'bank_transfer', 'pos', 'check', 'stripe', 'paypal', 'sumup', 'woocommerce' );

	/**
	 * La ricevuta di un minore va intestata a un genitore: chi opera sul sito (o chi ha pagato, se è un genitore), con i codici fiscali di tutti i genitori
	 * e, per i ragazzi dai 5 ai 18 anni, l'indicazione se il pagamento è tracciato (serve per la detrazione delle spese sportive).
	 *
	 * @param array|null $payer     chi ha pagato
	 * @param array|null $ward      a chi si riferisce il pagamento
	 * @param array      $guardians i genitori o tutori del minore (con is_operative)
	 * @param string     $method_label  come si chiama il metodo di pagamento
	 * @param string[]   $kinds     tipi di voce della ricevuta (category_kind)
	 * @return array{holder:?array,lines:string[],note:string}
	 */
	public static function minor_block( ?array $payer, ?array $ward, array $guardians, string $date, string $method, string $method_label, array $kinds ): array {
		$none = array( 'holder' => $payer, 'lines' => array(), 'note' => '' );
		if ( ! $ward || ! $guardians || ! Age::is_minor( $ward['birth_date'] ?? null, $date ) ) {
			return $none;
		}
		$holder = $guardians[0];
		foreach ( $guardians as $g ) {
			if ( ! empty( $g['is_operative'] ) ) {
				$holder = $g;
				break;
			}
		}
		if ( $payer ) {
			foreach ( $guardians as $g ) {
				if ( (int) $g['id'] === (int) $payer['id'] ) {
					$holder = $g; // ha pagato l'altro genitore: la ricevuta è sua
				}
			}
		}
		$lines = array();
		foreach ( $guardians as $g ) {
			if ( (int) $g['id'] !== (int) $holder['id'] ) {
				$lines[] = 'Altro genitore o tutore: ' . trim( $g['first_name'] . ' ' . $g['last_name'] ) . ', C.F. ' . ( ! empty( $g['tax_code'] ) ? $g['tax_code'] : 'non indicato' );
			}
		}
		$lines[] = 'Per conto di ' . trim( $ward['first_name'] . ' ' . $ward['last_name'] ) . ', C.F. ' . ( ! empty( $ward['tax_code'] ) ? $ward['tax_code'] : 'non indicato' ) . ', data di nascita ' . Age::display( $ward['birth_date'] );
		$note  = '';
		$years = Age::years( $ward['birth_date'], $date );
		if ( null !== $years && $years >= 5 && $years <= 18 && array_intersect( $kinds, array( 'activity_fee', 'membership' ) ) ) {
			$note = in_array( $method, self::TRACKED_METHODS, true )
				? 'Pagamento tracciato (' . $method_label . '): idoneo alla detrazione delle spese sportive per ragazzi dai 5 ai 18 anni (art. 15, c. 1, lett. i-quinquies, TUIR).'
				: 'Pagamento non tracciato (' . $method_label . '): non consente la detrazione delle spese sportive per ragazzi dai 5 ai 18 anni.';
		}
		return array( 'holder' => $holder, 'lines' => $lines, 'note' => $note );
	}

	/**
	 * Fotografa i dati di una ricevuta al momento dell'emissione: da qui in poi il PDF si disegna solo da questi, non dai dati vivi.
	 *
	 * @param array[] $rows righe di incasso (vedi {@see Receipts::rows()})
	 * @param array   $num  numero e anno (vedi {@see Receipts::number_for()})
	 */
	private static function capture( array $rows, array $num, ?string $issue_date = null, ?array $replaces = null ): array {
		$payer   = self::payer( $rows );
		$date    = $issue_date ?: (string) $rows[0]['tx_date']; // la sostitutiva porta la data di emissione (oggi); la data dell'incasso resta in `paid_on`
		$kinds   = array_values( array_unique( array_column( $rows, 'category_kind' ) ) );
		$method  = (string) $rows[0]['method'];
		$mlabel  = Labels::methods()[ $method ] ?? $method;
		$ward_id = (int) $rows[0]['person_id'];
		$ward    = $ward_id ? Plugin::people()->get( $ward_id ) : $payer;
		$minor   = self::minor_block( $payer, $ward, $ward ? Guardians::of( (int) $ward['id'] ) : array(), $date, $method, $mlabel, $kinds );
		$holder  = $minor['holder'];
		$lines   = array();
		$total   = 0;
		foreach ( $rows as $r ) {
			$total   += (int) $r['amount_cents'];
			$lines[] = array( 'what' => self::describe( $r, $payer ), 'cents' => (int) $r['amount_cents'] );
		}
		$vat_rows = array();
		foreach ( self::vat_breakdown( $rows ) as $rate => $b ) {
			$vat_rows[] = array( 'rate' => (int) $rate, 'net' => (int) $b['net'], 'vat' => (int) $b['vat'] );
		}
		$sub = $replaces ? array( 'paid_on' => (string) $rows[0]['tx_date'], 'replaces' => $replaces ) : array(); // solo la sostitutiva: data dell'incasso e ricevuta annullata che sostituisce
		return $sub + array(
			'v'          => 1,
			'number'     => (int) $num['number'],
			'year'       => (int) $num['year'],
			'date'       => $date,
			'title'      => array( 'donation' ) === $kinds ? 'RICEVUTA DI EROGAZIONE LIBERALE' : 'RICEVUTA DI PAGAMENTO',
			'assoc_name' => (string) Settings::get( 'association_name' ),
			'assoc_cf'   => (string) Settings::get( 'tax_code' ),
			'assoc_vat'  => Fiscal::vat_applies() ? (string) Settings::get( 'vat_number' ) : '',
			'holder'     => $holder ? array( 'name' => Plugin::people()->full_name( $holder ), 'tax_code' => (string) ( $holder['tax_code'] ?? '' ) ) : null,
			'extra'      => array_values( $minor['lines'] ),
			'note'       => (string) $minor['note'],
			'lines'      => $lines,
			'total'      => $total,
			'vat_rows'   => $vat_rows,
			'method'     => $mlabel,
			'ref'        => (string) ( $rows[0]['document_ref'] ?? '' ),
			'president'  => self::president_name(),
			'footer'     => (string) Settings::get( 'receipt_footer' ),
			'payer_id'   => $payer ? (int) $payer['id'] : 0,
			'payer_last' => $payer ? (string) $payer['last_name'] : '',
			'tx_ids'     => array_map( 'intval', array_column( $rows, 'id' ) ),
		);
	}

	/**
	 * Le ricevute emesse sono immutabili: i dati fotografati alla prima emissione (colonna `data`) e il loro hash. Una ricevuta emessa prima che
	 * esistesse la fotografia si fotografa alla prima lettura (con i dati di quel momento).
	 *
	 * @return array{0:array,1:string} dati e hash
	 */
	private static function issued( string $key, array $rows ): array {
		$db  = Db::db();
		$tbl = Db::t( 'receipts' );
		$rec = self::record( $key );
		if ( $rec && null !== $rec['voided_at'] ) { // già annullata: si legge dai dati fotografati
			return array( self::data_of( $rec ), (string) $rec['content_hash'], $rec );
		}
		if ( $rec && ! empty( $rec['data'] ) ) {
			$data = json_decode( (string) $rec['data'], true );
			if ( is_array( $data ) && isset( $data['tx_ids'] ) ) {
				$live = array_map( 'intval', array_column( $rows, 'id' ) );
				$old  = array_map( 'intval', $data['tx_ids'] );
				sort( $live );
				sort( $old );
				if ( $live !== $old ) { // una delle righe è stata annullata dopo l'emissione: la ricevuta emessa non vale più
					self::mark_voided( $key, 'Incasso annullato' );
					return array( $data, (string) $rec['content_hash'], self::record( $key ) );
				}
				return array( $data, (string) $rec['content_hash'], null );
			}
		}
		if ( preg_match( '/^sub\d+$/', $key ) ) { // una sostitutiva nasce solo da issue_replacement(): senza i suoi dati non si ricostruisce
			throw new \InvalidArgumentException( 'Ricevuta non trovata (o incasso annullato).' );
		}
		$num  = self::number_for( $key, (string) $rows[0]['tx_date'] ); // se è nuova assegna il numero (un anno fiscale chiuso non ne riceve di nuovi)
		$data = self::capture( $rows, $num );
		$json = (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
		$hash = hash( 'sha256', $json );
		$db->query( $db->prepare( "UPDATE $tbl SET data = %s, content_hash = %s WHERE receipt_key = %s AND (data IS NULL OR data = '')", $json, $hash, $key ) );
		$rec = self::record( $key );
		if ( $rec && ! empty( $rec['data'] ) && is_array( json_decode( (string) $rec['data'], true ) ) ) { // se un'altra richiesta è arrivata prima, vale la sua fotografia
			return array( json_decode( (string) $rec['data'], true ), (string) $rec['content_hash'], null );
		}
		return array( $data, $hash, null );
	}

	/**
	 * La ricevuta in PDF. Se è annullata (l'incasso o una sua riga è stato annullato) il PDF è lo stesso di quando è stata emessa, marcato «ANNULLATA»
	 * con data e motivo dell'annullo: si legge sempre uguale.
	 *
	 * @return array pdf (byte), filename, number (stringa N/AAAA), payer (persona o null), hash (della fotografia), voided (bool)
	 *  @throws \InvalidArgumentException */
	public static function build( string $key ): array {
		$key  = self::clean_key( $key );
		$rows = self::rows( $key );
		$rec  = self::record( $key );
		if ( ! $rows && ! ( $rec && null !== $rec['voided_at'] ) ) {
			self::mark_voided( $key, 'Incasso annullato' ); // se la ricevuta era stata emessa, l'annullo resta scritto
			$rec = self::record( $key );
			if ( ! $rec || null === $rec['voided_at'] ) {
				throw new \InvalidArgumentException( 'Ricevuta non trovata (o incasso annullato).' );
			}
		}
		list( $s, $hash, $void ) = self::issued( $key, $rows );
		if ( ! $s ) {
			throw new \InvalidArgumentException( 'Ricevuta annullata: i suoi dati non sono più disponibili.' ); // emessa prima che si fotografassero i dati e poi annullata
		}
		$label = $s['number'] . '/' . $s['year'];
		$payer = $s['payer_id'] ? Plugin::people()->get( (int) $s['payer_id'] ) : null;
		$who   = '' !== (string) $s['payer_last'] ? Text::normalize( $s['payer_last'] ) : 'ricevuta';
		// Il PDF è definitivo: si fissa alla prima emissione (o all'annullo) e da lì si serve sempre il file salvato, controllandone l'impronta.
		$cur = self::record( $key );
		if ( $cur ) {
			try {
				self::fix_pdfs( $cur );
			} catch ( \Throwable $e ) {
				error_log( 'Associazione Semplice: PDF della ricevuta non fissato: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			$cur = self::record( $key );
		}
		$voided = $cur && null !== $cur['voided_at'];
		$kind   = $voided ? ReceiptFiles::VOID : ReceiptFiles::ISSUED;
		if ( $cur && ReceiptFiles::has( $cur, $kind ) ) {
			$pdf = ReceiptFiles::read( $cur, $kind ); // file mancante o alterato: errore chiaro, mai un PDF rifatto in silenzio
		} else { // non si è riusciti a salvare il file (permessi del disco): si serve il PDF disegnato dai dati fotografati, che sono quelli emessi
			if ( $cur && ! self::data_intact( $cur ) ) {
				throw new \InvalidArgumentException( Texts::t( 'I dati salvati della ricevuta n. {n} risultano modificati dopo l\'emissione: per sicurezza non viene mostrata. Avvisa un amministratore.', array( 'n' => $label ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			$pdf = self::render( $s, $voided ? $cur : $void );
		}
		return array( 'pdf' => $pdf, 'filename' => 'ricevuta-' . $s['number'] . '-' . $s['year'] . ( $voided || $void ? '-annullata' : '' ) . '-' . preg_replace( '/[^a-z0-9]/', '', $who ) . '.pdf', 'number' => $label, 'payer' => $payer, 'hash' => $hash, 'voided' => $voided || (bool) $void, 'pdf_sha256' => hash( 'sha256', $pdf ), 'stored' => (bool) ( $cur && ReceiptFiles::has( $cur, $kind ) ) );
	}

	/** Disegna il PDF della ricevuta dai soli dati fotografati (e, se annullata, dalla riga dell'annullo: data e motivo). */
	public static function render( array $s, ?array $void = null ): string {
		$label  = $s['number'] . '/' . $s['year'];
		$date   = (string) $s['date'];
		Pdf::$filter = array( Texts::class, 'plain' ); // testi personalizzati nel PDF
		$pdf    = new Pdf();
		$y      = self::header_with( $pdf, (string) $s['assoc_name'], (string) $s['assoc_cf'], (string) $s['assoc_vat'] );
		$pdf->text( 50, $y, (string) $s['title'], 14, true );
		$pdf->text( Pdf::W - 50, $y, 'N. ' . $label, 14, true, 'R' );
		$y += 20;
		$pdf->text( 50, $y, 'Data: ' . self::d( $date ), 11 );
		if ( ! empty( $s['replaces'] ) ) { // sostitutiva: da dove nasce
			$rp = (array) $s['replaces'];
			foreach ( Pdf::wrap( sprintf( 'Sostituisce la ricevuta n. %1$d/%2$d annullata il %3$s.', (int) $rp['number'], (int) $rp['year'], self::d( (string) $rp['voided_at'] ) ), Pdf::W - 100, 10 ) as $l ) {
				$y += 15;
				$pdf->text( 50, $y, $l, 10 );
			}
			if ( ! empty( $s['paid_on'] ) && (string) $s['paid_on'] !== $date ) {
				$y += 15;
				$pdf->text( 50, $y, sprintf( 'Incasso del %s', self::d( (string) $s['paid_on'] ) ), 10 );
			}
		}
		if ( $void ) { // ricevuta annullata: marchio ben visibile, con data e motivo (stessi dati a ogni lettura)
			$y += 38;
			$pdf->color( 'B00020' );
			$pdf->text( 50, $y, 'RICEVUTA ANNULLATA', 28, true );
			$pdf->color();
			$y += 8;
			foreach ( Pdf::wrap( 'Non ha valore. Annullata il ' . self::d( substr( (string) $void['voided_at'], 0, 10 ) ) . ( '' !== trim( (string) $void['void_reason'] ) ? '. Motivo: ' . trim( (string) $void['void_reason'] ) : '' ) . '.', Pdf::W - 100, 10 ) as $l ) {
				$y += 14;
				$pdf->text( 50, $y, $l, 10 );
			}
		}
		$y += 30;
		$pdf->text( 50, $y, 'Ricevuto da', 9 );
		$y += 15;
		$holder = $s['holder'];
		if ( $holder ) {
			$pdf->text( 50, $y, (string) $holder['name'], 12, true );
			$y += 15;
			if ( '' !== (string) $holder['tax_code'] ) {
				$pdf->text( 50, $y, 'Codice fiscale: ' . $holder['tax_code'], 10 );
				$y += 14;
			}
			foreach ( $s['extra'] as $line ) {
				foreach ( Pdf::wrap( $line, Pdf::W - 100, 10 ) as $l ) {
					$pdf->text( 50, $y, $l, 10 );
					$y += 14;
				}
			}
		} else {
			$pdf->text( 50, $y, '—', 12 );
			$y += 15;
		}
		$y += 14;
		$pdf->rect( 50, $y - 12, Pdf::W - 100, 20 );
		$pdf->text( 56, $y + 2, 'Descrizione', 10, true );
		$pdf->text( Pdf::W - 56, $y + 2, 'Importo', 10, true, 'R' );
		$y    += 24;
		$total = (int) $s['total'];
		foreach ( $s['lines'] as $r ) {
			$cents = (int) $r['cents'];
			$lines = Pdf::wrap( (string) $r['what'], Pdf::W - 100 - 110, 11 );
			foreach ( $lines as $i => $line ) {
				$pdf->text( 56, $y, $line, 11 );
				if ( 0 === $i ) {
					$pdf->text( Pdf::W - 56, $y, Money::format( $cents ), 11, false, 'R' );
				}
				$y += 15;
			}
			$y += 3;
		}
		$pdf->line( 50, $y - 6, Pdf::W - 50, $y - 6 );
		$y += 8;
		$pdf->text( 56, $y, 'Totale', 12, true );
		$pdf->text( Pdf::W - 56, $y, Money::format( $total ), 12, true, 'R' );
		$y += 18;
		foreach ( $s['vat_rows'] as $b ) { // imponibile e IVA contenuta, per aliquota
			$pdf->text( 56, $y, 'di cui imponibile ' . $b['rate'] . '%: ' . Money::format( (int) $b['net'] ) . ' · IVA: ' . Money::format( (int) $b['vat'] ), 10 );
			$y += 14;
		}
		$y += 6;
		$pdf->text( 56, $y, 'Pagato con: ' . $s['method'], 10 );
		if ( '' !== (string) $s['ref'] ) {
			$y += 14;
			$pdf->text( 56, $y, 'Riferimento: ' . $s['ref'], 10 );
		}
		if ( '' !== (string) $s['note'] ) {
			foreach ( Pdf::wrap( (string) $s['note'], Pdf::W - 112, 10 ) as $l ) {
				$y += 14;
				$pdf->text( 56, $y, $l, 10 );
			}
		}
		$y += 60;
		$pdf->text( Pdf::W - 60, $y, 'Per l\'associazione', 10, false, 'R' );
		$pres = (string) $s['president'];
		$y   += 34;
		$pdf->line( Pdf::W - 230, $y, Pdf::W - 60, $y );
		if ( '' !== $pres ) {
			$pdf->text( Pdf::W - 60, $y + 13, 'Il Presidente ' . $pres, 9, false, 'R' );
		}
		self::footer_with( $pdf, 770, (string) $s['footer'] );
		$bytes       = $pdf->output();
		Pdf::$filter = null;
		return $bytes;
	}

	// ---------- Attestazione annuale ----------

	/** @return array pdf, filename, total_cents
	 *  @throws \InvalidArgumentException */
	public static function statement( int $person_id, int $year ): array {
		$person = Plugin::people()->get( $person_id );
		if ( ! $person ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		$db   = Db::db();
		$rows = $db->get_results(
			$db->prepare(
				'SELECT t.*, c.name AS category_name, c.kind AS category_kind, a.name AS activity_name, s.session_date, bp.first_name AS b_first, bp.last_name AS b_last '
				. 'FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id LEFT JOIN ' . Db::t( 'activities' ) . ' a ON a.id = t.activity_id '
				. 'LEFT JOIN ' . Db::t( 'sessions' ) . ' s ON s.id = t.session_id LEFT JOIN ' . Db::t( 'people' ) . ' bp ON bp.id = t.person_id '
				. "WHERE t.type = 'income' AND t.voided_at IS NULL AND COALESCE(t.payer_person_id, t.person_id) = %d AND YEAR(t.tx_date) = %d ORDER BY t.tx_date, t.id",
				$person_id,
				$year
			),
			ARRAY_A
		) ?: array();
		if ( ! $rows ) {
			throw new \InvalidArgumentException( 'Nessun versamento nel ' . $year . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$groups = array( 'membership' => 'Quote associative', 'activity_fee' => 'Contributi per attività ed eventi', 'donation' => 'Erogazioni liberali' );
		$sums   = array();
		$total  = 0;
		Pdf::$filter = array( Texts::class, 'plain' );
		$pdf    = new Pdf();
		$y      = self::header( $pdf );
		$pdf->text( 50, $y, 'ATTESTAZIONE DEI VERSAMENTI · ANNO ' . $year, 14, true );
		$y += 24;
		$pdf->text( 50, $y, 'Si attesta che ' . Plugin::people()->full_name( $person ) . ( ! empty( $person['tax_code'] ) ? ' (C.F. ' . $person['tax_code'] . ')' : '' ) . ' ha versato nel ' . $year . ':', 11 );
		$y += 28;
		$head = function ( Pdf $pdf, float $y ) {
			$pdf->rect( 50, $y - 12, Pdf::W - 100, 20 );
			$pdf->text( 56, $y + 2, 'Data', 10, true );
			$pdf->text( 120, $y + 2, 'Descrizione', 10, true );
			$pdf->text( Pdf::W - 56, $y + 2, 'Importo', 10, true, 'R' );
			return $y + 24;
		};
		$y = $head( $pdf, $y );
		foreach ( $rows as $r ) {
			if ( $y > 740 ) {
				self::footer( $pdf, 800 );
				$pdf->add_page();
				$y = $head( $pdf, 70 );
			}
			$cents = (int) $r['amount_cents'];
			$total += $cents;
			$g = $groups[ $r['category_kind'] ] ?? 'Altri versamenti';
			if ( 'membership' === $r['category_kind'] && Athletes::category_id() === (int) $r['category_id'] ) {
				$g = 'Quote di tesseramento sportivo';
			}
			$sums[ $g ] = ( $sums[ $g ] ?? 0 ) + $cents;
			$lines = Pdf::wrap( self::describe( $r, $person ), Pdf::W - 120 - 110, 10 );
			foreach ( $lines as $i => $line ) {
				if ( 0 === $i ) {
					$pdf->text( 56, $y, self::d( $r['tx_date'] ), 10 );
					$pdf->text( Pdf::W - 56, $y, Money::format( $cents ), 10, false, 'R' );
				}
				$pdf->text( 120, $y, $line, 10 );
				$y += 13;
			}
			$y += 2;
		}
		if ( $y > 640 ) {
			self::footer( $pdf, 800 );
			$pdf->add_page();
			$y = 80;
		}
		$pdf->line( 50, $y - 4, Pdf::W - 50, $y - 4 );
		$y += 14;
		foreach ( $sums as $g => $c ) {
			$pdf->text( 56, $y, $g, 11 );
			$pdf->text( Pdf::W - 56, $y, Money::format( $c ), 11, false, 'R' );
			$y += 16;
		}
		$pdf->text( 56, $y + 4, 'Totale versato nel ' . $year, 12, true );
		$pdf->text( Pdf::W - 56, $y + 4, Money::format( $total ), 12, true, 'R' );
		$y += 50;
		$pdf->text( 50, $y, 'Emessa il ' . self::d( current_time( 'Y-m-d' ) ), 10 );
		$pres = self::president_name();
		$pdf->text( Pdf::W - 60, $y, 'Per l\'associazione', 10, false, 'R' );
		$pdf->line( Pdf::W - 230, $y + 34, Pdf::W - 60, $y + 34 );
		if ( '' !== $pres ) {
			$pdf->text( Pdf::W - 60, $y + 47, 'Il Presidente ' . $pres, 9, false, 'R' );
		}
		self::footer( $pdf, 800 );
		Pdf::$filter = null;
		return array( 'pdf' => $pdf->output(), 'filename' => 'attestazione-' . $year . '-' . preg_replace( '/[^a-z0-9]/', '', Text::normalize( $person['last_name'] ) ) . '.pdf', 'total_cents' => $total );
	}

	// ---------- Invio per email ----------

	/** Manda la ricevuta in PDF all'email di chi ha pagato. @throws \InvalidArgumentException */
	public static function email( string $key, ?callable $compose = null ): void {
		$r = self::build( $key );
		if ( ! empty( $r['voided'] ) ) {
			throw new \InvalidArgumentException( 'La ricevuta è annullata: non si può inviare. Se restano voci, emetti la ricevuta sostitutiva.' );
		}
		$payer = $r['payer'];
		$to    = $payer && ! empty( $payer['email'] ) ? (string) $payer['email'] : '';
		if ( '' === $to && $payer && ! empty( $payer['host_person_id'] ) ) {
			$host = Plugin::people()->get( (int) $payer['host_person_id'] );
			$to   = $host && ! empty( $host['email'] ) ? (string) $host['email'] : '';
		}
		if ( '' === $to && $payer && class_exists( Guardians::class ) ) { // un minore senza email: la ricevuta va al tutore
			foreach ( Guardians::recipients( $payer ) as $g ) {
				$to = (string) $g['email'];
				break;
			}
		}
		if ( '' === $to || ! is_email( $to ) ) {
			throw new \InvalidArgumentException( 'Chi ha pagato non ha un\'email, e nemmeno il socio che lo ospita: aggiungila e riprova.' );
		}
		$base = PrivateFolder::temp_dir(); // il PDF in chiaro (nome e cognome, codice fiscale) sta dentro la cartella riservata, mai in quella temporanea del server
		$dir  = '' !== $base ? $base . '/asem-' . bin2hex( random_bytes( 12 ) ) : ''; // cartella con nome casuale: non indovinabile né sostituibile da altri
		if ( '' === $dir || ! wp_mkdir_p( $dir ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Email non inviata: la ricevuta non si può preparare. Controlla i permessi della cartella dei file riservati.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$dst = $dir . '/' . $r['filename'];
		try {
			chmod( $dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			if ( false === file_put_contents( $dst, $r['pdf'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- allegato temporaneo, tolto subito dopo
				throw new \InvalidArgumentException( Texts::t( 'Email non inviata: il PDF non si può salvare. Controlla lo spazio e i permessi della cartella dei file riservati.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			$subject = \AssociazioneSemplice\Texts::subject( 'Ricevuta n. ' . $r['number'] );
			$body    = 'Ciao ' . ( $payer ? $payer['first_name'] : '' ) . ",\n\nin allegato trovi la ricevuta n. " . $r['number'] . " del tuo pagamento.\n\nGrazie.";
			if ( $compose ) { // testo diverso dal solito (ad esempio il ringraziamento per una donazione): [oggetto, messaggio]
				list( $subject, $body ) = $compose( $r );
			}
			$ok = \AssociazioneSemplice\Texts::mail( $to, $subject, $body, array(), array( $dst ) );
		} finally { // anche se l'invio lancia un errore il PDF in chiaro non resta sul disco
			wp_delete_file( $dst );
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		if ( ! $ok ) {
			throw new \InvalidArgumentException( 'Email non inviata: controlla le impostazioni di posta del sito.' );
		}
		Audit::log( 'receipt.emailed', 'receipt', 0, array( 'number' => $r['number'] ) );
	}

	// ---------- Download ----------

	private static function send_pdf( string $bytes, string $filename ): void {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="' . preg_replace( '/[^A-Za-z0-9._-]+/', '_', $filename ) . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput -- file binario
		exit;
	}

	/** Il socio che scarica PDF ha un limite ogni 10 minuti; la segreteria no. */
	private static function throttle_member(): void {
		if ( current_user_can( Plugin::CAP_OPS ) ) {
			return;
		}
		$me = Access::current_person();
		if ( ! $me ) {
			return;
		}
		try {
			MemberThrottle::hit( 'pdf', (int) $me['id'], 'member_receipt_per_10min' );
		} catch ( \InvalidArgumentException $e ) {
			wp_die( esc_html( $e->getMessage() ), 429 );
		}
	}

	public static function handle_receipt(): void {
		$key = isset( $_GET['key'] ) ? self::clean_key( sanitize_text_field( wp_unslash( $_GET['key'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		Csrf::check( 'asem_receipt_' . $key );
		if ( ! self::can_view( $key ) ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		self::throttle_member();
		try {
			$r = self::build( $key );
		} catch ( \InvalidArgumentException $e ) {
			// Il dettaglio tecnico lo vede solo la segreteria; il socio un avviso semplice.
			$msg = $e->getMessage();
			if ( ! current_user_can( Plugin::CAP_OPS ) ) {
				$msg = Contacts::complete()
					? Texts::t( 'Al momento questa ricevuta non è disponibile. Scrivi alla segreteria: {email}, tel. {telefono}.', array( 'email' => Contacts::email(), 'telefono' => Contacts::phone() ) )
					: Texts::t( 'Al momento questa ricevuta non è disponibile. Scrivi alla segreteria.' );
			}
			wp_die( esc_html( $msg ), 404 );
		}
		self::send_pdf( $r['pdf'], $r['filename'] );
	}

	public static function zip_url( int $year ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => 'asem_receipt_zip', 'year' => $year ), admin_url( 'admin-post.php' ) ), 'asem_receipt_zip_' . $year );
	}

	/** Scarico dei PDF fissati di un anno fiscale in un file ZIP (solo amministratori). */
	public static function handle_zip(): void {
		$year = isset( $_GET['year'] ) ? absint( $_GET['year'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce controllato sotto
		if ( ! current_user_can( Plugin::CAP ) || ! Edition::has( 'receipts' ) ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		check_admin_referer( 'asem_receipt_zip_' . $year );
		try {
			$z = ReceiptFiles::zip_year( $year );
		} catch ( \RuntimeException $e ) {
			wp_die( esc_html( $e->getMessage() ), 500 );
		}
		ignore_user_abort( true );
		register_shutdown_function(
			function () use ( $z ) {
				if ( is_file( $z['path'] ) ) {
					wp_delete_file( $z['path'] );
				}
			}
		);
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="ricevute-' . $year . '.zip"' );
		header( 'Content-Length: ' . filesize( $z['path'] ) );
		readfile( $z['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- lettura in streaming di un file temporaneo
		wp_delete_file( $z['path'] );
		exit;
	}

	public static function handle_statement(): void {
		$pid  = isset( $_GET['person'] ) ? (int) $_GET['person'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$year = isset( $_GET['year'] ) ? (int) $_GET['year'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		Csrf::check( 'asem_statement_' . $pid . '_' . $year );
		if ( ! self::can_statement( $pid ) ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		self::throttle_member();
		try {
			$r = self::statement( $pid, $year );
		} catch ( \InvalidArgumentException $e ) {
			wp_die( esc_html( $e->getMessage() ), 404 );
		}
		self::send_pdf( $r['pdf'], $r['filename'] );
	}
}
