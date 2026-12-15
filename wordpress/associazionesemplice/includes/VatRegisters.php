<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Registri IVA e riepilogo periodico (Pro, funzione «vat»), come nel gestionale. Spenti di partenza. DA FAR CONTROLLARE AI CONSULENTI.
 *
 * I tre registri si leggono dalla prima nota, per data del movimento, senza tabelle proprie (fonti come nel gestionale: DPR 633/72 artt. 23,
 * 24 e 25; dal 1/1/2027 TU IVA artt. 86, 87 e 88, da far controllare):
 * - vendite: gli incassi con l'aliquota e un riferimento di fattura (che comincia con «FE» o «Fatt»), le uscite nella stessa forma come note di credito;
 * - corrispettivi: gli altri incassi con l'aliquota, sommati per giorno e aliquota;
 * - acquisti: le spese con l'aliquota; conta l'IVA detraibile: la percentuale scritta sulla spesa in uso promiscuo, poi il pro-rata dell'anno;
 * - reverse charge: spese senza IVA in prima nota, in un elenco a parte fuori dal riepilogo ({@see ExpenseVat}).
 * Liquidazione mensile o trimestrale (DPR 100/98 art. 1; DPR 542/99 art. 7): versamento entro il 16 del mese dopo o del secondo mese dopo il
 * trimestre, il quarto entro il 16 marzo; agosto al 20; sabati e festivi al primo giorno lavorativo.
 * La liquidazione definitiva è del commercialista (decisione del titolare, 3/12/2026): qui un riepilogo indicativo (IVA a debito, a credito,
 * credito dal periodo prima) e la scadenza come promemoria. Niente interessi, rinvii, acconto né dichiarazione. La liquidazione chiusa resta
 * com'era.
 * Le scelte stanno nell'opzione OPTION (compresa nelle copie di sicurezza). Importi in centesimi; percentuali in centesimi di punto.
 */
final class VatRegisters {

	const OPTION    = 'asem_vat_registers';
	const MONTHLY   = 'monthly';
	const QUARTERLY = 'quarterly';
	const CLOSED    = 'closed';
	const TO_CLOSE  = 'to_close';
	const RUNNING   = 'running';
	const FUTURE    = 'future';
	const UNUSED    = 'unused'; // periodo finito prima del primo movimento con l'IVA: niente da chiudere né da ricordare
	const WARN_DAYS = 10;

	public static function enabled(): bool {
		return Edition::has( 'vat' ) && ! empty( Settings::get( 'vat_registers_on' ) ) && ! empty( Settings::get( 'has_vat' ) );
	}

	// ---------- Regole pure ----------

	/** La scadenza effettiva: agosto al 20, poi sabato, domenica e festivi nazionali al primo giorno lavorativo. */
	public static function due_date( string $date ): string {
		$d = new \DateTimeImmutable( $date );
		if ( '08' === $d->format( 'm' ) && (int) $d->format( 'd' ) <= 20 ) {
			$d = $d->setDate( (int) $d->format( 'Y' ), 8, 20 );
		}
		while ( (int) $d->format( 'N' ) >= 6 || isset( RedDays::FIXED[ $d->format( 'm-d' ) ] ) || $d->format( 'Y-m-d' ) === ( new \DateTimeImmutable( RedDays::easter( (int) $d->format( 'Y' ) ) ) )->modify( '+1 day' )->format( 'Y-m-d' ) ) {
			$d = $d->modify( '+1 day' );
		}
		return $d->format( 'Y-m-d' );
	}

	/** I periodi dell'anno solare. @return array<int,array{key:string,label:string,from:string,to:string,due:string}> */
	public static function periods( int $year, string $regime ): array {
		$out = array();
		if ( self::QUARTERLY === $regime ) {
			for ( $q = 1; $q <= 4; $q++ ) {
				$from  = sprintf( '%04d-%02d-01', $year, $q * 3 - 2 );
				$to    = ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $q * 3 ) ) )->modify( 'last day of this month' )->format( 'Y-m-d' );
				$due   = 4 === $q ? sprintf( '%04d-03-16', $year + 1 ) : ( new \DateTimeImmutable( $from ) )->modify( '+4 months' )->format( 'Y-m-16' );
				$out[] = array( 'key' => sprintf( '%04d-T%d', $year, $q ), 'label' => Texts::t( '{n}º trimestre {anno}', array( 'n' => $q, 'anno' => $year ) ), 'from' => $from, 'to' => $to, 'due' => self::due_date( $due ) );
			}
			return $out;
		}
		for ( $m = 1; $m <= 12; $m++ ) {
			$first = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $m ) );
			$out[] = array( 'key' => $first->format( 'Y-m' ), 'label' => ucfirst( date_i18n( 'F Y', $first->getTimestamp() ) ), 'from' => $first->format( 'Y-m-d' ), 'to' => $first->modify( 'last day of this month' )->format( 'Y-m-d' ), 'due' => self::due_date( $first->modify( 'first day of next month' )->format( 'Y-m-16' ) ) );
		}
		return $out;
	}

	/** Riepilogo indicativo: saldo a debito e credito che passa al periodo dopo (niente interessi né rinvii). */
	public static function settle( int $debit, int $credit, int $carried_in ): array {
		$balance = $debit - $credit - $carried_in;
		return array( 'debit' => $debit, 'credit' => $credit, 'carried_in' => $carried_in, 'balance' => $balance, 'payable' => max( 0, $balance ), 'carried_out' => max( 0, -$balance ) );
	}

	/** IVA detraibile di un acquisto: la percentuale della spesa (vuota = tutta), poi il pro-rata dell'anno (vuoto = nessuno). */
	public static function deductible( int $vat, ?int $prorata_bp, ?int $expense_bp = null ): int {
		$vat = null === $expense_bp ? $vat : (int) round( $vat * $expense_bp / 10000 );
		return null === $prorata_bp ? $vat : (int) round( $vat * $prorata_bp / 10000 );
	}

	/** Un riferimento di fattura (registro vendite) e non un corrispettivo? */
	public static function is_invoice_ref( string $ref ): bool {
		return (bool) preg_match( '/^\s*(FE|Fatt)/i', $ref );
	}

	// ---------- Scelte salvate ----------

	private static function store(): array {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s + array( 'years' => array(), 'settlements' => array() ) : array( 'years' => array(), 'settlements' => array() );
	}

	private static function put( array $s ): void {
		update_option( self::OPTION, $s, false );
	}

	/** Periodicità, credito di partenza e pro-rata dell'anno. Senza scelta: mensile e il credito dell'ultima liquidazione chiusa dell'anno prima. */
	public static function year( int $year ): array {
		$s = self::store();
		if ( isset( $s['years'][ $year ] ) ) {
			$y = $s['years'][ $year ];
			return array( 'regime' => self::QUARTERLY === ( $y['regime'] ?? '' ) ? self::QUARTERLY : self::MONTHLY, 'opening' => (int) ( $y['opening'] ?? 0 ), 'prorata' => isset( $y['prorata'] ) && null !== $y['prorata'] ? (int) $y['prorata'] : null, 'saved' => true );
		}
		$prev = $s['settlements'][ $year - 1 ] ?? array();
		ksort( $prev );
		$last = $prev ? end( $prev ) : null;
		return array( 'regime' => self::MONTHLY, 'opening' => $last ? (int) $last['carried_out'] : 0, 'prorata' => null, 'saved' => false );
	}

	/** @throws \InvalidArgumentException */
	public static function save_year( int $year, string $regime, int $opening, ?int $prorata ): void {
		if ( self::MONTHLY !== $regime && self::QUARTERLY !== $regime ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli la periodicità: mensile o trimestrale.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $opening < 0 || $opening > 100000000000 ) {
			throw new \InvalidArgumentException( Texts::t( 'Credito di partenza non valido.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( null !== $prorata && ( $prorata < 0 || $prorata > 10000 ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Il pro-rata deve stare tra 0% e 100%.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$s   = self::store();
		$now = self::year( $year );
		if ( ( $now['regime'] !== $regime || $now['opening'] !== $opening ) && ! empty( $s['settlements'][ $year ] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'anno {anno} ha già liquidazioni chiuse: per cambiare periodicità o credito di partenza riaprile prima, dall\'ultima.', array( 'anno' => $year ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$s['years'][ $year ] = array( 'regime' => $regime, 'opening' => $opening, 'prorata' => $prorata );
		self::put( $s );
		Audit::log( 'vat.year_saved', 'settings', null, array( 'year' => $year, 'regime' => $regime, 'opening' => $opening, 'prorata' => $prorata ) );
	}

	// ---------- Registri e liquidazioni ----------

	/** Le righe dei tre registri nel periodo. @return array{sales:array,fees:array,purchases:array} */
	public static function registers( string $from, string $to, ?int $prorata = null ): array {
		$db   = Db::db();
		$out  = array( 'sales' => array(), 'fees' => array(), 'purchases' => array() );
		$fees = array();
		foreach ( $db->get_results( $db->prepare( 'SELECT t.id, t.tx_date, t.type, t.amount_cents, t.vat_cents, t.vat_rate, t.document_ref, t.description, c.name AS category FROM ' . Db::t( 'transactions' ) . ' t LEFT JOIN ' . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE t.voided_at IS NULL AND t.type IN ('income','expense') AND t.vat_rate IS NOT NULL AND t.tx_date BETWEEN %s AND %s ORDER BY t.tx_date, t.id", $from, $to ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
			$gross  = (int) $r['amount_cents'];
			$vat    = (int) $r['vat_cents'];
			$ref    = (string) $r['document_ref'];
			$desc   = trim( (string) $r['description'] );
			$income = 'income' === $r['type'];
			$credit = ! $income && self::is_invoice_ref( $ref ) && 0 === strpos( strtoupper( ltrim( $ref ) ), 'FE' ); // una nota di credito di una fattura emessa
			$line   = array( 'id' => (int) $r['id'], 'date' => (string) $r['tx_date'], 'ref' => $ref, 'description' => '' !== $desc ? $desc : (string) $r['category'], 'rate' => (int) $r['vat_rate'], 'taxable' => $gross - $vat, 'vat' => $vat, 'deductible' => $vat, 'total' => $gross, 'credit_note' => $credit );
			if ( $credit ) {
				$line = array( 'taxable' => -$line['taxable'], 'vat' => -$vat, 'deductible' => -$vat, 'total' => -$gross ) + $line;
			}
			if ( $income || $credit ) {
				if ( self::is_invoice_ref( $ref ) ) {
					$out['sales'][] = $line;
				} else {
					$k          = $line['date'] . '|' . $line['rate'];
					$fees[ $k ] = $fees[ $k ] ?? array( 'id' => $k, 'date' => $line['date'], 'ref' => '', 'description' => Texts::t( 'Corrispettivi del giorno' ), 'rate' => $line['rate'], 'taxable' => 0, 'vat' => 0, 'deductible' => 0, 'total' => 0, 'credit_note' => false );
					foreach ( array( 'taxable', 'vat', 'deductible', 'total' ) as $f ) {
						$fees[ $k ][ $f ] += $line[ $f ];
					}
				}
			} else {
				$line['deductible'] = self::deductible( $vat, $prorata, ExpenseVat::bp( (int) $r['id'] ) );
				$out['purchases'][] = $line;
			}
		}
		$out['fees'] = array_values( $fees );
		return $out;
	}

	/** Riepilogo per aliquota di un registro. @return array<int,array{rate:int,taxable:int,vat:int,deductible:int,total:int}> */
	public static function by_rate( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$k         = (int) $l['rate'];
			$out[ $k ] = $out[ $k ] ?? array( 'rate' => $k, 'taxable' => 0, 'vat' => 0, 'deductible' => 0, 'total' => 0 );
			foreach ( array( 'taxable', 'vat', 'deductible', 'total' ) as $f ) {
				$out[ $k ][ $f ] += $l[ $f ];
			}
		}
		krsort( $out );
		return array_values( $out );
	}

	/** IVA dei tre registri (degli acquisti la parte detraibile). @return array{sales:int,fees:int,purchases:int} */
	public static function totals( array $r ): array {
		$out = array( 'sales' => 0, 'fees' => 0, 'purchases' => 0 );
		foreach ( array_keys( $out ) as $k ) {
			foreach ( $r[ $k ] as $l ) {
				$out[ $k ] += 'purchases' === $k ? $l['deductible'] : $l['vat'];
			}
		}
		return $out;
	}

	/** Il giorno del primo movimento con l'IVA (aliquota o reverse charge), o null. */
	private static function first_day(): ?string {
		$t   = Db::t( 'transactions' );
		$day = Db::db()->get_var( "SELECT MIN(tx_date) FROM $t WHERE voided_at IS NULL AND type IN ('income','expense') AND (vat_rate IS NOT NULL OR id IN (SELECT tx_id FROM " . Db::t( 'expense_vat' ) . ' WHERE reverse_charge = 1))' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nomi di tabella interni
		return $day ? (string) $day : null;
	}

	/** Le liquidazioni dell'anno, periodo per periodo: chiuse (con i numeri salvati), da chiudere, in corso, future, o finite prima di cominciare con l'IVA. */
	public static function settlements( int $year, ?string $today = null ): array {
		$today  = $today ?: Db::today();
		$y      = self::year( $year );
		$closed = self::store()['settlements'][ $year ] ?? array();
		$carry  = $y['opening'];
		$starts = array_filter( array_merge( array( self::first_day() ), array_column( $closed, 'from' ) ) );
		$first  = $starts ? (string) min( $starts ) : null; // si comincia dal primo movimento con l'IVA o dalla prima liquidazione chiusa dell'anno, se viene prima (come nel gestionale)
		$out    = array();
		foreach ( self::periods( $year, $y['regime'] ) as $p ) {
			$totals = self::totals( self::registers( $p['from'], $p['to'], $y['prorata'] ) );
			if ( isset( $closed[ $p['key'] ] ) ) {
				$c     = $closed[ $p['key'] ];
				$st    = array( 'sales' => (int) $c['sales'], 'fees' => (int) $c['fees'], 'purchases' => (int) $c['purchases'] );
				$carry = (int) $c['carried_out'];
				$out[] = array( 'period' => $p, 'status' => self::CLOSED, 'totals' => $st, 'settlement' => self::settle( $st['sales'] + $st['fees'], $st['purchases'], (int) $c['carried_in'] ), 'paid_on' => $c['paid_on'] ?? null, 'changed' => $st !== $totals, 'closed_at' => (string) $c['closed_at'] );
				continue;
			}
			if ( $p['from'] > $today ) {
				$out[] = array( 'period' => $p, 'status' => self::FUTURE, 'totals' => $totals, 'settlement' => null, 'paid_on' => null, 'changed' => false, 'closed_at' => null );
				continue;
			}
			if ( $p['to'] < $today && ( null === $first || $p['to'] < $first ) && 0 === $y['opening'] ) { // prima di cominciare; con un credito di partenza si parte da gennaio
				$out[] = array( 'period' => $p, 'status' => self::UNUSED, 'totals' => $totals, 'settlement' => null, 'paid_on' => null, 'changed' => false, 'closed_at' => null );
				continue;
			}
			$s     = self::settle( $totals['sales'] + $totals['fees'], $totals['purchases'], $carry );
			$carry = $s['carried_out'];
			$out[] = array( 'period' => $p, 'status' => $p['to'] < $today ? self::TO_CLOSE : self::RUNNING, 'totals' => $totals, 'settlement' => $s, 'paid_on' => null, 'changed' => false, 'closed_at' => null );
		}
		return $out;
	}

	/** Chiude la liquidazione: solo la prima ancora aperta e solo a periodo finito; i numeri restano com'erano. @throws \InvalidArgumentException */
	public static function close( int $year, string $period, ?string $today = null ): void {
		$row = null;
		foreach ( self::settlements( $year, $today ) as $r ) {
			if ( self::CLOSED === $r['status'] || self::UNUSED === $r['status'] ) {
				continue;
			}
			if ( $r['period']['key'] !== $period ) {
				throw new \InvalidArgumentException( Texts::t( 'Chiudi prima la liquidazione di {periodo}.', array( 'periodo' => mb_strtolower( $r['period']['label'] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			$row = $r;
			break;
		}
		if ( null === $row || self::TO_CLOSE !== $row['status'] ) {
			throw new \InvalidArgumentException( null === $row ? Texts::t( 'Questa liquidazione è già chiusa.' ) : Texts::t( 'Il periodo non è ancora finito.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$s = self::store();
		if ( empty( $s['years'][ $year ] ) ) {
			$y                   = self::year( $year );
			$s['years'][ $year ] = array( 'regime' => $y['regime'], 'opening' => $y['opening'], 'prorata' => $y['prorata'] );
		}
		$st                                   = $row['settlement'];
		$s['settlements'][ $year ][ $period ] = array( 'from' => $row['period']['from'], 'to' => $row['period']['to'], 'due' => $row['period']['due'], 'sales' => $row['totals']['sales'], 'fees' => $row['totals']['fees'], 'purchases' => $row['totals']['purchases'], 'carried_in' => $st['carried_in'], 'payable' => $st['payable'], 'carried_out' => $st['carried_out'], 'paid_on' => null, 'closed_at' => Db::now(), 'closed_by' => get_current_user_id() );
		self::put( $s );
		Audit::log( 'vat.closed', 'settings', null, array( 'period' => $period, 'payable' => $st['payable'] ) );
	}

	/** Riapre l'ultima liquidazione chiusa, e solo quella. @throws \InvalidArgumentException */
	public static function reopen( int $year, string $period ): void {
		$s    = self::store();
		$last = null;
		foreach ( $s['settlements'] as $y => $ps ) {
			foreach ( $ps as $k => $c ) {
				if ( null === $last || (string) $c['to'] > $last[2] ) {
					$last = array( (int) $y, (string) $k, (string) $c['to'] );
				}
			}
		}
		if ( null === $last || $last[0] !== $year || $last[1] !== $period ) {
			throw new \InvalidArgumentException( Texts::t( 'Si riapre solo l\'ultima liquidazione chiusa.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		unset( $s['settlements'][ $year ][ $period ] );
		if ( empty( $s['settlements'][ $year ] ) ) {
			unset( $s['settlements'][ $year ] );
		}
		self::put( $s );
		Audit::log( 'vat.reopened', 'settings', null, array( 'period' => $period ) );
	}

	/** Segna (o toglie) il versamento di una liquidazione chiusa. @throws \InvalidArgumentException */
	public static function paid( int $year, string $period, string $date ): void {
		$s = self::store();
		if ( ! isset( $s['settlements'][ $year ][ $period ] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Chiudi prima la liquidazione.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$date = trim( $date );
		if ( '' !== $date && ( ! LoanRules::is_date( $date ) || $date > Db::today() ) ) {
			throw new \InvalidArgumentException( Texts::t( 'La data del versamento non può essere futura.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$s['settlements'][ $year ][ $period ]['paid_on'] = '' === $date ? null : $date;
		self::put( $s );
		Audit::log( '' === $date ? 'vat.unpaid' : 'vat.paid', 'settings', null, array( 'period' => $period ) );
	}

	/** Promemoria: periodi finiti da chiudere e passare al commercialista, versamenti vicini o scaduti (senza rosso: decisione del 9/12). @return string[] */
	public static function alerts( ?string $today = null ): array {
		$today = $today ?: Db::today();
		if ( ! self::enabled() ) {
			return array();
		}
		$warn = ( new \DateTimeImmutable( $today ) )->modify( '+' . self::WARN_DAYS . ' days' )->format( 'Y-m-d' );
		$out  = array();
		$year = (int) substr( $today, 0, 4 );
		foreach ( array( $year - 1, $year ) as $y ) {
			if ( $y < $year && ! self::year( $y )['saved'] ) {
				continue; // un anno mai usato qui non ricorda niente
			}
			foreach ( self::settlements( $y, $today ) as $r ) {
				$due = $r['period']['due'];
				if ( self::TO_CLOSE === $r['status'] && $due <= $warn ) {
					$out[] = Texts::t( 'IVA: chiudi la liquidazione di {periodo} e passala al commercialista; scadenza del versamento il {data}.', array( 'periodo' => mb_strtolower( $r['period']['label'] ), 'data' => mysql2date( 'd/m/Y', $due ) ) );
				} elseif ( self::CLOSED === $r['status'] && null === $r['paid_on'] && $r['settlement']['payable'] > 0 && $due <= $warn ) {
					$out[] = Texts::t( 'IVA: versamento di {periodo} entro il {data}; l\'importo definitivo lo dà il commercialista. Segnalo quando è fatto.', array( 'periodo' => mb_strtolower( $r['period']['label'] ), 'data' => mysql2date( 'd/m/Y', $due ) ) );
				}
			}
		}
		return $out;
	}
}
