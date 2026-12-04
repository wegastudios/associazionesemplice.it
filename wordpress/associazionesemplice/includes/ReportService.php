<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Due viste sugli stessi movimenti:
 *  - rendiconto per cassa di un periodo (anno solare, per il commercialista);
 *  - valutazione dell'anno sociale (cosa rende ogni attività e cosa resta all'associazione).
 */
class ReportService {

	private function db(): \wpdb {
		return Db::db();
	}

	/**
	 * Gestione per cassa pura (opzione dell'ente, 4/12/2026): il rendiconto per competenza coincide con quello per cassa. I fondi continuano a
	 * dire quanto si deve ai volontari, ma non entrano nel rendiconto.
	 *
	 * Perimetro del titolare (4/12/2026): la scelta tra competenza e cassa è della contabilità avanzata (Pro Contabile e oltre). Nella base
	 * l'unica cosa per competenza sono i fondi, sempre: senza la contabilità avanzata l'opzione non vale.
	 */
	public static function cash_only(): bool {
		return ! empty( Settings::get( 'cash_basis' ) ) && Edition::has( 'reports' );
	}

	/**
	 * Rendiconto di un periodo: saldi per conto, entrate e uscite per voce di rendiconto, avanzo. Due viste dalla stessa prima nota (4/12/2026):
	 *  - per competenza (gestione, di partenza): la cassa, più gli accantonamenti dei fondi, meno le liberazioni, senza i rimborsi già
	 *    accantonati, più le rettifiche di anni precedenti; 'cash_result' e 'difference' danno la quadratura con la cassa;
	 *  - per cassa pura ($cash, fac simile del Mod. D per il commercialista): solo entrate e uscite di cassa del periodo.
	 */
	public function period( string $from, string $to, bool $cash = false ): array {
		$cash     = $cash || self::cash_only();
		$ledger   = Plugin::ledger();
		$before   = $ledger->balances( ( new \DateTimeImmutable( $from ) )->modify( '-1 day' )->format( 'Y-m-d' ), true );
		$sums     = $this->account_sums( $from, $to );
		$accounts = array();
		foreach ( $before as $a ) {
			$own = $sums[ (int) $a['id'] ] ?? array();
			if ( null !== $a['closed_at'] && 0 === (int) $a['balance'] && ! $own ) {
				continue; // conto chiuso e senza movimenti nel periodo
			}
			$income    = 0;
			$expense   = 0;
			$transfers = 0;
			foreach ( $own as $type => $cents ) {
				if ( 'income' === $type ) {
					$income += $cents;
				} elseif ( 'expense' === $type ) {
					$expense += $cents;
				} else {
					$transfers += Labels::sign( (string) $type ) * $cents;
				}
			}
			$accounts[] = array(
				'account' => $a, 'opening' => $a['balance'], 'income' => $income, 'expense' => $expense, 'transfers' => $transfers,
				'closing' => $a['balance'] + $income - $expense + $transfers,
			);
		}

		// Rimborsi dei fondi: la spesa è già contata quando si accantona (nell'anno dell'incasso), quindi il pagamento del rimborso non si conta una seconda volta
		$adj     = $cash ? self::NO_ADJUST : $this->competence_adjust( $from, $to );
		$payouts = $cash ? array() : array_merge( array_keys( Plugin::funds()->payout_transactions() ), $adj['skip_tx'] );
		$fiscal = $this->fiscal_groups();
		$decorate = function ( array $list ) use ( $fiscal ) {
			foreach ( $list as &$l ) {
				$l['fiscal_group'] = $fiscal[ $l['name'] ] ?? null;
			}
			return $list;
		};
		$income   = $decorate( $this->category_totals( $from, $to, 'income' ) );
		$expenses = $decorate( $this->category_totals( $from, $to, 'expense', false, $payouts ) );
		$expenses = $cash ? $expenses : $this->accrual_lines( $from, $to, $expenses, $adj, $fiscal );
		$ti = array_sum( array_column( $income, 'cents' ) );
		$te = array_sum( array_column( $expenses, 'cents' ) );

		$funds = Plugin::funds()->available( $to );
		$cash_result = $cash ? $ti - $te : $this->period_result( $from, $to, true );

		return array(
			'from' => $from, 'to' => $to, 'accounts' => $accounts, 'income' => $income, 'expenses' => $expenses,
			'total_income' => $ti, 'total_expense' => $te, 'result' => $ti - $te,
			'opening_total' => array_sum( array_column( $accounts, 'opening' ) ),
			'closing_total' => array_sum( array_column( $accounts, 'closing' ) ),
			'fund_accrued'  => $cash ? 0 : Plugin::funds()->accrued_in( $from, $to ),
			'fund_released' => $cash ? 0 : Plugin::funds()->released_in( $from, $to ),
			'funds_total'   => $funds['funds'],
			'available'     => array_sum( array_column( $accounts, 'closing' ) ) - $funds['funds'],
			'basis'         => $cash ? 'cassa' : 'competenza',
			'cash_result'   => $cash_result,
			'difference'    => $cash_result - ( $ti - $te ), // quadratura: differenza tra cassa e competenza = variazione dei fondi per rimborsi
		);
	}

	/**
	 * Prospetto di raccordo cassa ↔ competenza (proposta comune Plugin e gestionale, 4/12/2026): dal risultato per cassa, riga per riga, al
	 * risultato per competenza. Le righe con importo zero non compaiono.
	 *
	 * @return array{cash:int,lines:array<int,array{label:string,cents:int}>,accrual:int}
	 */
	public function reconciliation( string $from, string $to ): array {
		$funds = Plugin::funds();
		$paid  = 0;
		$ids   = array_keys( $funds->payout_transactions() );
		if ( $ids ) {
			$paid = (int) $this->db()->get_var( $this->db()->prepare( 'SELECT COALESCE(SUM(amount_cents), 0) FROM ' . Db::t( 'transactions' ) . ' WHERE voided_at IS NULL AND tx_date BETWEEN %s AND %s AND id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- id interi
		}
		$lines = array(
			array( 'label' => 'meno gli accantonamenti per i rimborsi dell\'anno', 'cents' => -$funds->accrued_in( $from, $to ) ),
			array( 'label' => 'più le somme liberate dai fondi', 'cents' => $funds->released_in( $from, $to ) ),
			array( 'label' => 'più i rimborsi pagati nell\'anno e già accantonati', 'cents' => $paid ),
			array( 'label' => 'meno i rimborsi pagati oltre l\'accantonato, nell\'anno della quota venuta meno', 'cents' => -$funds->payout_excess_in( $from, $to ) ),
		);
		// Rimborsi spese approvati (Pro): due righe, come chiesto dal Fiscale (4/12/2026). Il netto è adjust_cents; «carried» sono i pagamenti
		// dell'anno di competenza di anni precedenti, già contati per competenza nel loro anno.
		$adj     = $this->competence_adjust( $from, $to );
		$carried = (int) $adj['carried'];
		$lines[] = array( 'label' => 'meno i rimborsi spese approvati di competenza dell\'anno e non pagati nell\'anno', 'cents' => -( $this->adjust_cents( $from, $to, $adj ) + $carried ) );
		$lines[] = array( 'label' => 'più i rimborsi spese pagati nell\'anno ma di competenza di anni precedenti', 'cents' => $carried );
		$cash = $this->period_result( $from, $to, true );
		return array(
			'cash'    => $cash,
			'lines'   => array_values(
				array_filter(
					$lines,
					function ( $l ) {
						return 0 !== $l['cents'];
					}
				)
			),
			'accrual' => $this->period_result( $from, $to ),
		);
	}

	const NO_ADJUST = array( 'skip_tx' => array(), 'lines' => array(), 'rettifiche' => array(), 'carried' => 0 );

	/**
	 * Rettifiche di competenza delle estensioni, per esempio i rimborsi spese dei volontari approvati (Pro, 4/12/2026): movimenti di cassa da
	 * non contare nel periodo, righe di uscita da aggiungere (con il nome della voce, che resta nella sua voce di rendiconto) e rettifiche di
	 * anni chiusi per anno di competenza. «carried»: dei movimenti esclusi, quanto è di competenza di un altro periodo (serve al raccordo).
	 *
	 * @return array{skip_tx:int[],lines:array<int,array{name:string,cents:int}>,rettifiche:array<int,int>,carried:int}
	 */
	public function competence_adjust( string $from, string $to ): array {
		$adj = function_exists( 'apply_filters' ) ? (array) apply_filters( 'asem_competence_adjust', self::NO_ADJUST, $from, $to ) : self::NO_ADJUST;
		return array(
			'skip_tx'    => array_map( 'intval', (array) ( $adj['skip_tx'] ?? array() ) ),
			'lines'      => array_values( (array) ( $adj['lines'] ?? array() ) ),
			'rettifiche' => (array) ( $adj['rettifiche'] ?? array() ),
			'carried'    => (int) ( $adj['carried'] ?? 0 ),
		);
	}

	/** Le uscite in più (o in meno) per competenza rispetto alla cassa che vengono dalle estensioni, nel periodo. */
	public function adjust_cents( string $from, string $to, array $adj ): int {
		$sum = array_sum( array_map( 'intval', array_column( $adj['lines'], 'cents' ) ) ) + array_sum( array_map( 'intval', $adj['rettifiche'] ) );
		if ( $adj['skip_tx'] ) {
			$sum -= (int) $this->db()->get_var( $this->db()->prepare( 'SELECT COALESCE(SUM(amount_cents), 0) FROM ' . Db::t( 'transactions' ) . ' WHERE voided_at IS NULL AND type = %s AND tx_date BETWEEN %s AND %s AND id IN (' . implode( ',', array_map( 'intval', $adj['skip_tx'] ) ) . ')', 'expense', $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- id interi
		}
		return $sum;
	}

	/** Le righe di competenza dei fondi e delle estensioni che si aggiungono alle uscite di cassa (senza i rimborsi già accantonati). */
	private function accrual_lines( string $from, string $to, array $expenses, array $adj = self::NO_ADJUST, array $fiscal = array() ): array {
		foreach ( $adj['lines'] as $l ) { // stessa voce della prima nota: la riga si somma, così resta nella sua voce di rendiconto
			$name = (string) ( $l['name'] ?? '' );
			$at   = array_search( $name, array_column( $expenses, 'name' ), true );
			if ( false === $at ) {
				$expenses[] = array( 'name' => $name, 'cents' => (int) $l['cents'], 'fiscal_group' => $fiscal[ $name ] ?? null );
			} else {
				$expenses[ $at ]['cents'] += (int) $l['cents'];
			}
		}
		// Fondi accantonati: sono uscite dell'anno in cui si accantonano, anche se il rimborso non è ancora stato pagato
		$fund_accrued  = Plugin::funds()->accrued_in( $from, $to );
		$fund_released = Plugin::funds()->released_in( $from, $to );
		// Gestione per competenza (4/12/2026): ciò che riguarda un anno chiuso va nel primo anno aperto, in una riga a parte con l'anno
		$rettifiche = Plugin::funds()->stored_rettifiche_in( $from, $to );
		if ( 0 !== $fund_accrued - $fund_released - array_sum( $rettifiche ) ) {
			$expenses[] = array( 'name' => 'Accantonamenti per rimborsi (fondi)', 'cents' => $fund_accrued - $fund_released - array_sum( $rettifiche ), 'fiscal_group' => null );
		}
		// Rimborsi pagati oltre gli accantonamenti ancora validi: la parte in più è un'uscita dell'anno della quota venuta meno
		$excess = Plugin::funds()->payout_excess_lines( $from, $to );
		if ( $excess['current'] > 0 ) {
			$expenses[] = array( 'name' => 'Rimborsi pagati oltre l\'accantonato (fondi)', 'cents' => $excess['current'], 'fiscal_group' => null );
		}
		foreach ( $excess['rettifiche'] as $y => $c ) {
			$rettifiche[ $y ] = ( $rettifiche[ $y ] ?? 0 ) + $c;
		}
		foreach ( $adj['rettifiche'] as $y => $c ) {
			$rettifiche[ (int) $y ] = ( $rettifiche[ (int) $y ] ?? 0 ) + (int) $c;
		}
		ksort( $rettifiche );
		foreach ( $rettifiche as $y => $c ) {
			if ( 0 !== $c ) {
				$expenses[] = array( 'name' => Texts::t( 'Rettifiche di anni precedenti (anno {anno})', array( 'anno' => FiscalYears::label( (int) $y ) ) ), 'cents' => $c, 'fiscal_group' => null );
			}
		}
		return $expenses;
	}

	/** Somme del periodo per conto e tipo di movimento (stessi movimenti dell'elenco di prima nota). @return array<int,array<string,int>> conto => tipo => centesimi */
	private function account_sums( string $from, string $to ): array {
		$sql = 'SELECT t.account_id, t.type, SUM(t.amount_cents) AS s FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'accounts' ) . ' a ON a.id = t.account_id JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
			. 'WHERE t.voided_at IS NULL AND t.tx_date BETWEEN %s AND %s GROUP BY t.account_id, t.type';
		$out = array();
		foreach ( $this->db()->get_results( $this->db()->prepare( $sql, $from, $to ), ARRAY_A ) ?: array() as $r ) {
			$out[ (int) $r['account_id'] ][ (string) $r['type'] ] = (int) $r['s'];
		}
		return $out;
	}

	/**
	 * Totali del periodo per voce di rendiconto, per un tipo di movimento, nell'ordine in cui le voci compaiono in prima nota.
	 *
	 * @param int[] $exclude_ids movimenti da non contare
	 * @return array[] elenco di array( 'name' => , 'cents' => )
	 */
	private function category_totals( string $from, string $to, string $type, bool $general_only = false, array $exclude_ids = array() ): array {
		// Storni (dall'1/12/2026): un'uscita su una voce d'entrata è la restituzione di un incasso; si sottrae dalla sua entrata e non è un costo.
		$rev = "c.kind IN ('" . implode( "','", array_map( 'esc_sql', Labels::reversal_kinds() ) ) . "')";
		$sum = 'income' === $type ? "SUM(CASE WHEN t.type = 'income' THEN t.amount_cents ELSE -t.amount_cents END)" : 'SUM(t.amount_cents)';
		$sql = 'SELECT t.category_id, c.name, ' . $sum . ' AS s, MIN(CONCAT(t.tx_date, \' \', LPAD(t.id, 20, \'0\'))) AS first_row FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'accounts' ) . ' a ON a.id = t.account_id JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
			. 'WHERE t.voided_at IS NULL AND t.tx_date BETWEEN %s AND %s AND '
			. ( 'income' === $type ? "( t.type = %s OR ( t.type = 'expense' AND $rev ) )" : ( 'expense' === $type ? "t.type = %s AND NOT $rev" : 't.type = %s' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tipi di voce fissi del plugin
		if ( $general_only ) {
			$sql .= ' AND (t.activity_id IS NULL OR t.activity_id = 0)';
		}
		if ( $exclude_ids ) {
			$sql .= ' AND t.id NOT IN (' . implode( ',', array_map( 'intval', $exclude_ids ) ) . ')';
		}
		$sql .= ' GROUP BY t.category_id, c.name ORDER BY first_row';
		$out  = array();
		foreach ( $this->db()->get_results( $this->db()->prepare( $sql, $from, $to, $type ), ARRAY_A ) ?: array() as $r ) {
			$out[] = array( 'name' => $r['name'], 'cents' => (int) $r['s'] );
		}
		return $out;
	}

	/**
	 * Entrate, uscite e risultato dell'anno fiscale in corso (per cassa): i conti seguono l'anno fiscale, non l'anno delle attività.
	 *
	 * @return array{label:string,income:int,expense:int,result:int}
	 */
	public function fiscal_totals(): array {
		$m  = Settings::membership_start_month();
		$fy = FiscalYears::year_for( Db::today(), $m );
		list( $from, $to ) = FiscalYears::range_for( $fy, $m );
		$in  = array_sum( array_column( $this->category_totals( $from, $to, 'income' ), 'cents' ) );
		$out = array_sum( array_column( $this->category_totals( $from, $to, 'expense' ), 'cents' ) );
		return array( 'label' => 1 === $m ? (string) $fy : $fy . '/' . ( $fy + 1 ), 'income' => (int) $in, 'expense' => (int) $out, 'result' => (int) ( $in - $out ) );
	}


	/** Solo il risultato del periodo (entrate meno uscite; per competenza con i fondi, per cassa senza), con la stessa regola del rendiconto ma senza costruirlo. */
	public function period_result( string $from, string $to, bool $cash = false ): int {
		$cash    = $cash || self::cash_only();
		$payouts = $cash ? array() : array_keys( Plugin::funds()->payout_transactions() );
		$sql     = 'SELECT COALESCE(SUM(t.amount_cents), 0) FROM ' . Db::t( 'transactions' ) . ' t '
			. 'JOIN ' . Db::t( 'accounts' ) . ' a ON a.id = t.account_id JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id '
			. 'WHERE t.voided_at IS NULL AND t.tx_date BETWEEN %s AND %s AND t.type = %s';
		$income  = (int) $this->db()->get_var( $this->db()->prepare( $sql, $from, $to, 'income' ) );
		if ( $payouts ) {
			$sql .= ' AND t.id NOT IN (' . implode( ',', array_map( 'intval', $payouts ) ) . ')';
		}
		$expense = (int) $this->db()->get_var( $this->db()->prepare( $sql, $from, $to, 'expense' ) );
		if ( $cash ) {
			return $income - $expense;
		}
		$funds   = Plugin::funds();
		return $income - ( $expense + $funds->accrued_in( $from, $to ) - $funds->released_in( $from, $to ) + $funds->payout_excess_in( $from, $to ) + $this->adjust_cents( $from, $to, $this->competence_adjust( $from, $to ) ) );
	}

	private function fiscal_groups(): array {
		$out = array();
		foreach ( Plugin::ledger()->categories() as $c ) {
			$out[ $c['name'] ] = $c['fiscal_group'];
		}
		return $out;
	}

	/** Valutazione dell'anno sociale: per attività incassi - costi, più entrate/uscite generali e numero soci. */
	public function social_year( SocialYear $year ): array {
		$activities = Plugin::activities()->for_year( $year->label() );
		$ids        = array_map( 'intval', array_column( $activities, 'id' ) );
		$by_activity = array();
		if ( $ids ) {
			$rev  = "c.kind IN ('" . implode( "','", array_map( 'esc_sql', Labels::reversal_kinds() ) ) . "')";
			$sql  = "SELECT t.activity_id, CASE WHEN t.type = 'expense' AND $rev THEN 'reversal' ELSE t.type END AS type, SUM(t.amount_cents) AS s FROM " . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id'
				. ' WHERE t.voided_at IS NULL AND t.activity_id IN (' . implode( ',', $ids ) . ') GROUP BY t.activity_id, 2'; // gli storni si sottraggono dagli incassi dell'attività
			foreach ( $this->db()->get_results( $sql, ARRAY_A ) ?: array() as $r ) {
				$by_activity[ (int) $r['activity_id'] ][ $r['type'] ] = (int) $r['s'];
			}
		}
		$summaries    = array();
		$participants = Plugin::activities()->active_participants_many( $activities ); // un solo conteggio per gli eventi e uno per i corsi
		foreach ( $activities as $a ) {
			$income      = ( $by_activity[ (int) $a['id'] ]['income'] ?? 0 ) - ( $by_activity[ (int) $a['id'] ]['reversal'] ?? 0 );
			$cost        = $by_activity[ (int) $a['id'] ]['expense'] ?? 0;
			$summaries[] = array(
				'activity' => $a, 'participants' => $participants[ (int) $a['id'] ] ?? 0,
				'income' => $income, 'cost' => $cost, 'margin' => $income - $cost,
			);
		}

		// Movimenti generali: nel periodo dell'anno sociale, non legati ad attività e non giroconti
		$from = $year->start()->format( 'Y-m-d' );
		$to   = $year->end()->format( 'Y-m-d' );
		$slices = array(); // un blocco per ogni anno fiscale che l'anno delle attività attraversa: i conti seguono l'anno fiscale
		foreach ( self::fiscal_slices( $from, $to, (int) Settings::get( 'fiscal_start_month' ) ) as $s ) {
			$s['general_income']   = $this->category_totals( $s['from'], $s['to'], 'income', true );
			$s['general_expenses'] = $this->category_totals( $s['from'], $s['to'], 'expense', true );
			$s['income']           = array_sum( array_column( $s['general_income'], 'cents' ) );
			$s['expense']          = array_sum( array_column( $s['general_expenses'], 'cents' ) );
			$slices[]              = $s;
		}
		$gi = $this->category_totals( $from, $to, 'income', true ); // voci generali di tutto il periodo (il totale complessivo)
		$ge = $this->category_totals( $from, $to, 'expense', true );
		$ti = array_sum( array_column( $summaries, 'income' ) ) + array_sum( array_column( $gi, 'cents' ) );
		$te = array_sum( array_column( $summaries, 'cost' ) ) + array_sum( array_column( $ge, 'cents' ) );

		return array(
			'year' => $year, 'activities' => $summaries, 'members_by_type' => Plugin::people()->count_by_type_for_year( $year ),
			'general_income' => $gi, 'general_expenses' => $ge, 'fiscal_slices' => $slices, 'total_income' => $ti, 'total_expense' => $te, 'result' => $ti - $te,
		);
	}

	/**
	 * Gli anni fiscali toccati da un periodo, ognuno col suo pezzo di periodo (regola pura). Se il periodo sta in un solo anno fiscale il blocco è uno.
	 *
	 * @return array[] label («Anno fiscale 2025 (set–dic)»), fiscal_year, from, to, whole (l'anno fiscale è intero)
	 */
	public static function fiscal_slices( string $from, string $to, int $fiscal_start_month ): array {
		$out = array();
		$fy  = FiscalYears::year_for( $from, $fiscal_start_month );
		$end = FiscalYears::year_for( $to, $fiscal_start_month );
		$mon = array( 1 => 'gen', 2 => 'feb', 3 => 'mar', 4 => 'apr', 5 => 'mag', 6 => 'giu', 7 => 'lug', 8 => 'ago', 9 => 'set', 10 => 'ott', 11 => 'nov', 12 => 'dic' );
		for ( ; $fy <= $end && count( $out ) < 5; $fy++ ) {
			list( $a, $b ) = FiscalYears::range_for( $fy, $fiscal_start_month );
			$s     = max( $a, $from );
			$e     = min( $b, $to );
			$whole = ( $s === $a && $e === $b );
			$name  = 1 === $fiscal_start_month ? (string) $fy : $fy . '/' . ( $fy + 1 );
			$out[] = array(
				'label'       => 'Anno fiscale ' . $name . ( $whole ? '' : ' (' . $mon[ (int) substr( $s, 5, 2 ) ] . '–' . $mon[ (int) substr( $e, 5, 2 ) ] . ')' ),
				'fiscal_year' => $fy,
				'from'        => $s,
				'to'          => $e,
				'whole'       => $whole,
			);
		}
		return $out;
	}
}
