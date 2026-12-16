<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\MemberType;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\SocialYear;

defined( 'ABSPATH' ) || exit;

final class ReportsPage {

	public static function render(): void {
		if ( Admin::reports_off( 'Report' ) ) {
			return;
		}
		$mode = Ui::get_str( 'mode' );
		$fiscal = \AssociazioneSemplice\Edition::has( 'fiscal' ); // l'anno fiscale per il commercialista è della licenza fiscale
		$mode   = in_array( $mode, array( 'social', 'solar' ), true ) && ( $fiscal || 'solar' !== $mode ) ? $mode : 'liquidity';
		Ui::header( 'Report' );
		WatchPage::box_html(); // rendiconto provvisorio e avvisi (Pro Fiscale)
		$tabs = array( 'liquidity' => 'Conti e disponibilità', 'social' => 'Anno delle attività' ) + ( $fiscal ? array( 'solar' => 'Anno fiscale (commercialista)' ) : array() );
		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			echo '<a class="nav-tab ' . ( $key === $mode ? 'nav-tab-active' : '' ) . '" href="' . esc_url( Ui::url( 'asem-reports', array( 'mode' => $key ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</h2>';
		if ( 'solar' === $mode ) {
			self::solar();
		} elseif ( 'social' === $mode ) {
			self::social();
		} else {
			self::liquidity();
		}
		Ui::footer();
	}

	/** Conti e liquidità: saldi di oggi, fondi accantonati (per anno solare) e disponibilità reale. */
	private static function liquidity(): void {
		$bal   = Plugin::ledger()->balances( null, true );
		$avail = Plugin::funds()->available();
		echo '<h3>Saldi dei conti</h3><table class="widefat striped"><thead><tr><th>Conto</th><th>Tipo</th><th>Saldo</th></tr></thead><tbody>';
		foreach ( $bal as $b ) {
			echo '<tr><td>' . esc_html( $b['name'] ) . ( null !== $b['closed_at'] ? ' <span class="description">(chiuso)</span>' : '' ) . '</td><td>' . esc_html( \AssociazioneSemplice\Labels::account_types()[ $b['type'] ] ?? $b['type'] ) . '</td><td>' . Ui::money( $b['balance'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<tr><td colspan="2"><strong>Totale saldi</strong></td><td><strong>' . Ui::money( $avail['accounts'] ) . '</strong></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><td colspan="2">Fondi accantonati (rimborsi ai volontari)</td><td>− ' . Ui::money( $avail['funds'] ) . '</td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><td colspan="2"><strong>Disponibilità reale dell\'associazione</strong> <span class="description">(saldi meno fondi)</span></td><td><strong>' . Ui::money( $avail['available'] ) . '</strong></td></tr></tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput

		echo '<h3>Fondi accantonati</h3>';
		$funds = Plugin::funds()->all();
		if ( ! $funds ) {
			echo '<p class="description">Nessun fondo aperto.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>Fondo</th><th>Da rimborsare</th></tr></thead><tbody>';
			foreach ( $funds as $f ) {
				echo '<tr><td>' . esc_html( $f['name'] ) . '</td><td>' . Ui::money( $f['balance'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
		}
		self::funds_by_year();
	}

	/** Per ogni anno fiscale: saldo dall'anno prima, movimenti e saldo che passa all'anno dopo; poi, per anno di competenza, accantonato, già rimborsato o liberato e ancora da rimborsare. */
	public static function funds_by_year(): void {
		$yearly = Plugin::funds()->yearly();
		$tot    = $yearly['totals'];
		echo '<h3>Fondi per anno fiscale</h3>';
		if ( ! $tot ) {
			echo '<p class="description">Nessun accantonamento registrato.</p>';
			return;
		}
		if ( method_exists( Plugin::funds(), 'annual' ) ) { // ogni fondo vive nel suo anno fiscale e comincia con il saldo dall'anno prima (regola del titolare, 4/12/2026)
			echo '<table class="widefat striped"><thead><tr><th>Anno fiscale</th><th>Saldo dall\'anno prima</th><th>Accantonato nell\'anno</th><th>Rimborsato o liberato nell\'anno</th><th>Saldo a fine anno</th><th>Anno</th></tr></thead><tbody>';
			foreach ( Plugin::funds()->annual()['totals'] as $y => $r ) {
				$fy = \AssociazioneSemplice\FiscalYears::get( (int) $y );
				echo '<tr><td>' . esc_html( \AssociazioneSemplice\FiscalYears::label( (int) $y ) ) . '</td><td>' . Ui::money( $r['opening'] ) . '</td><td>' . Ui::money( $r['accrued'] ) . '</td><td>' . Ui::money( $r['out'] ) . '</td><td>' . Ui::money( $r['closing'] ) // phpcs:ignore WordPress.Security.EscapeOutput
					. ( 0 !== $r['closing'] ? ' <span class="description">' . esc_html( \AssociazioneSemplice\Texts::t( 'passa al {anno}', array( 'anno' => \AssociazioneSemplice\FiscalYears::label( (int) $y + 1 ) ) ) ) . '</span>' : '' ) . '</td><td>' . ( $fy ? ( 'open' === $fy['status'] ? 'aperto' : 'chiuso' ) : '—' ) . '</td></tr>';
			}
			echo '</tbody></table><p class="description">Il saldo dall\'anno prima non è in prima nota e non è una spesa dell\'anno: l\'accantonamento è già contato nell\'anno in cui si è fatto. Un reincasso o una nuova spesa veri si registrano come movimenti normali.</p>';
			echo '<h4>Accantonamenti per anno di competenza</h4>';
		}
		echo '<table class="widefat striped"><thead><tr><th>Anno fiscale</th><th>Accantonato</th><th>Rimborsato o liberato</th><th>Da rimborsare</th><th>Anno</th></tr></thead><tbody>';
		foreach ( $tot as $y => $r ) {
			$fy = \AssociazioneSemplice\FiscalYears::get( (int) $y );
			echo '<tr><td>' . (int) $y . '</td><td>' . Ui::money( $r['accrued'] ) . '</td><td>' . Ui::money( $r['settled'] ) . '</td><td>' . ( $r['unsettled'] > 0 ? '<strong class="asem-warn">' . Ui::money( $r['unsettled'] ) . '</strong>' : Ui::money( 0 ) ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput
				. '<td>' . ( $fy ? ( 'open' === $fy['status'] ? 'aperto' : 'chiuso' ) : '—' ) . '</td></tr>';
		}
		$funds = Plugin::funds()->all( true );
		$rows  = self::funds_year_rows( $yearly['per_fund'], $funds, method_exists( Plugin::funds(), 'voided_payouts' ) ? Plugin::funds()->voided_payouts() : array() ); // il Pro nuovo su un gratuito più vecchio: senza il motivo, niente errore
		echo '</tbody></table>' . self::funds_reconcile_note( self::funds_reconcile( $rows, $funds ) ) . self::funds_year_details( $rows ) . '<p class="description">Un rimborso o una liberazione copre prima gli accantonamenti più vecchi. Gli accantonamenti sono mostrati tra le uscite dell\'anno fiscale in cui si registrano, anche se il rimborso non è ancora stato pagato. Nota per il commercialista: nel rendiconto per cassa (Mod. D) una somma accantonata va considerata uscita solo quando il rimborso viene pagato; il dettaglio è in questa tabella.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Le righe che, sommate, danno la tabella «Fondi per anno fiscale»: un fondo per anno, con quanto ha accantonato, quanto è già rimborsato o liberato
	 * e quanto resta da rimborsare. Prima l'anno, poi chi ha ancora da rimborsare, poi il nome.
	 *
	 * @param array   $per_fund fund_id => [anno => accrued, settled, unsettled] (da FundService::yearly()).
	 * @param array[] $funds    fondi aperti e chiusi (id, name, closed_at, balance).
	 * @param array   $voided   fund_id => centesimi dei rimborsi pagati e poi annullati in prima nota (da FundService::voided_payouts()).
	 * @return array[] year, fund_id, name, deleted, closed, balance, voided_payout, accrued, settled, unsettled
	 */
	public static function funds_year_rows( array $per_fund, array $funds, array $voided = array() ): array {
		$by_id = array();
		foreach ( $funds as $f ) {
			$by_id[ (int) $f['id'] ] = $f;
		}
		$rows = array();
		foreach ( $per_fund as $fid => $years ) {
			$f = $by_id[ (int) $fid ] ?? null;
			foreach ( $years as $y => $r ) {
				$rows[] = array(
					'year'      => (int) $y,
					'fund_id'   => (int) $fid,
					'name'          => $f ? (string) $f['name'] : 'Fondo eliminato',
					'deleted'       => ! $f,
					'closed'        => $f && null !== $f['closed_at'],
					'balance'       => $f ? (int) ( $f['balance'] ?? 0 ) : 0,
					'voided_payout' => (int) ( $voided[ (int) $fid ] ?? 0 ),
					'accrued'       => (int) $r['accrued'],
					'settled'       => (int) $r['settled'],
					'unsettled'     => (int) $r['unsettled'],
				);
			}
		}
		usort(
			$rows,
			function ( $a, $b ) {
				return array( $a['year'], $b['unsettled'], $a['name'] ) <=> array( $b['year'], $a['unsettled'], $b['name'] );
			}
		);
		return $rows;
	}

	/** Il dettaglio richiudibile sotto «Fondi per anno fiscale», fondo per fondo. Vuoto se non ci sono righe. */
	public static function funds_year_details( array $rows ): string {
		if ( ! $rows ) {
			return '';
		}
		$html = '';
		foreach ( $rows as $r ) {
			$html .= '<tr><td>' . (int) $r['year'] . '</td><td>' . esc_html( $r['name'] ) . '</td><td>' . esc_html( self::fund_state( $r ) ) . '</td><td>' . Ui::money( $r['accrued'] ) . '</td><td>' . Ui::money( $r['settled'] ) . '</td><td>'
				. ( $r['unsettled'] > 0 ? '<strong class="asem-warn">' . Ui::money( $r['unsettled'] ) . '</strong>' : Ui::money( 0 ) ) . '</td></tr>';
		}
		return '<details class="asem-detail asem-funds-years" style="margin-top:8px"><summary>Dettagli: fondo per fondo (' . count( $rows ) . ')</summary>'
			. '<table class="widefat striped"><thead><tr><th>Anno fiscale</th><th>Fondo</th><th>Stato</th><th>Accantonato</th><th>Rimborsato o liberato</th><th>Da rimborsare</th></tr></thead><tbody>' . $html . '</tbody></table></details>';
	}

	/** Lo stato del fondo nel dettaglio, con il motivo quando resta da rimborsare qualcosa che non compare nelle schede dei fondi aperti. */
	private static function fund_state( array $r ): string {
		if ( $r['deleted'] ) {
			return 'eliminato';
		}
		if ( ! $r['closed'] ) {
			return $r['balance'] < 0 ? 'aperto, sotto zero (' . \AssociazioneSemplice\Money::format( $r['balance'] ) . ')' : 'aperto';
		}
		if ( $r['unsettled'] > 0 ) {
			return $r['voided_payout'] > 0 ? 'liquidato, ma il pagamento del rimborso è stato annullato in prima nota' : 'liquidato, ma resta da rimborsare';
		}
		return 'liquidato';
	}

	/**
	 * Quadratura tra il «Da rimborsare» dell'anno e i saldi dei fondi aperti: la differenza viene da fondi chiusi o eliminati che hanno ancora
	 * somme da rimborsare e da fondi aperti sotto zero (sulla scheda il saldo è negativo, nel da rimborsare contano zero).
	 *
	 * @return array total, open, closed, below_zero (centesimi; total = open + closed + below_zero)
	 */
	public static function funds_reconcile( array $rows, array $funds ): array {
		$open  = 0;
		$below = 0;
		foreach ( $funds as $f ) {
			if ( null === $f['closed_at'] ) {
				$open += (int) ( $f['balance'] ?? 0 );
				if ( (int) ( $f['balance'] ?? 0 ) < 0 ) {
					$below -= (int) $f['balance'];
				}
			}
		}
		$total  = 0;
		$closed = 0;
		foreach ( $rows as $r ) {
			$total += $r['unsettled'];
			if ( $r['closed'] || $r['deleted'] ) {
				$closed += $r['unsettled'];
			}
		}
		return array( 'total' => $total, 'open' => $open, 'closed' => $closed, 'below_zero' => $below );
	}

	/** La riga di quadratura sotto la tabella: solo quando il totale non coincide con i saldi dei fondi aperti. */
	public static function funds_reconcile_note( array $q ): string {
		if ( ! $q['closed'] && ! $q['below_zero'] ) {
			return '';
		}
		$money = array( \AssociazioneSemplice\Money::class, 'format' );
		$parts = array( 'i fondi aperti sommano ' . $money( $q['open'] ) );
		if ( $q['closed'] ) {
			$parts[] = $money( $q['closed'] ) . ' sono di fondi chiusi o eliminati';
		}
		if ( $q['below_zero'] ) {
			$parts[] = $money( $q['below_zero'] ) . ' perché alcuni fondi aperti sono sotto zero: nelle loro schede il saldo è negativo, qui contano zero';
		}
		return '<p class="asem-warn">' . esc_html( 'Da rimborsare in tutto ' . $money( $q['total'] ) . ': ' . implode( '; ', $parts ) . '. Li trovi evidenziati nel dettaglio qui sotto.' ) . '</p>';
	}

	private static function nav( string $mode, int $year, string $label ): void {
		echo '<p><a class="button" href="' . esc_url( Ui::url( 'asem-reports', array( 'mode' => $mode, 'year' => $year - 1 ) ) ) . '">‹</a> <strong>' . esc_html( $label ) . '</strong> '
			. '<a class="button" href="' . esc_url( Ui::url( 'asem-reports', array( 'mode' => $mode, 'year' => $year + 1 ) ) ) . '">›</a></p>';
	}

	private static function solar(): void {
		$year = Ui::get_int( 'year', FiscalYears::current() );
		list( $from, $to ) = FiscalYears::range( $year );
		// Due viste e raccordo: scelta fiscale, solo nel Pro Fiscale (risposta del titolare del 4/12/2026). Nel Pro Contabile una vista sola, il
		// mondo reale: entrate e uscite, con i fondi come per tutti. Il Pro nuovo su un gratuito più vecchio: una vista sola.
		$two  = method_exists( \AssociazioneSemplice\ReportService::class, 'cash_only' ) && \AssociazioneSemplice\Edition::has( 'fiscal' );
		$pure = $two && \AssociazioneSemplice\ReportService::cash_only();
		$cash = $two && ( $pure || 'cassa' === Ui::get_str( 'basis' ) );
		$r    = $two ? Plugin::reports()->period( $from, $to, $cash ) : Plugin::reports()->period( $from, $to );
		self::nav( 'solar', $year, 'Anno fiscale ' . FiscalYears::label( $year ) );
		if ( $two ) { // due viste dalla stessa prima nota (4/12/2026): gestione per competenza e fac simile per cassa per il commercialista
			if ( $pure ) {
				echo '<p class="description">Gestione per cassa pura (Opzioni contabili): il rendiconto conta entrate e uscite quando i soldi entrano ed escono, senza accantonamenti.</p>';
			} else {
				echo '<p>' . ( $cash ? '<a class="button" href="' . esc_url( Ui::url( 'asem-reports', array( 'mode' => 'solar', 'year' => $year ) ) ) . '">Per competenza</a> <strong class="button button-primary">Per cassa</strong>' : '<strong class="button button-primary">Per competenza</strong> <a class="button" href="' . esc_url( Ui::url( 'asem-reports', array( 'mode' => 'solar', 'year' => $year, 'basis' => 'cassa' ) ) ) . '">Per cassa</a>' ) . '</p>'
					. '<p class="description">' . ( $cash ? 'Rendiconto per cassa: solo entrate e uscite di cassa dell\'anno, i rimborsi contano quando si pagano. È il fac simile per il commercialista (Mod. D).' : 'Rendiconto per competenza (la gestione dell\'associazione): la cassa, più gli accantonamenti per i rimborsi dell\'anno, meno le somme liberate, senza i rimborsi già accantonati.' ) . '</p>';
			}
		}
		$fy = \AssociazioneSemplice\FiscalYears::get( $year );
		echo '<p>' . ( $fy ? ( 'open' === $fy['status'] ? '<span class="asem-ok">Anno aperto</span>' : '<strong class="asem-warn">Anno chiuso</strong>' ) : '<span class="description">Anno non creato</span>' ) . ' · ' . Ui::page_link( 'asem-years', 'Anni fiscali' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link già protetto da Ui::page_link
		echo '<p>' . Exports::link( 'period', array( 'from' => $from, 'to' => $to ), 'Esporta rendiconto per cassa (CSV)' ) . ' ' . Exports::link( 'ledger', array( 'from' => $from, 'to' => $to ), 'Esporta prima nota (CSV)' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

		echo '<h3>Saldi dei conti</h3><table class="widefat striped"><thead><tr><th>Conto</th><th>Iniziale</th><th>Entrate</th><th>Uscite</th><th>Giroconti</th><th>Finale</th></tr></thead><tbody>';
		foreach ( $r['accounts'] as $a ) {
			echo '<tr><td>' . esc_html( $a['account']['name'] ) . '</td><td>' . Ui::money( $a['opening'] ) . '</td><td>' . Ui::money( $a['income'] ) . '</td><td>' . Ui::money( $a['expense'] ) . '</td><td>' . Ui::money( $a['transfers'] ) . '</td><td><strong>' . Ui::money( $a['closing'] ) . '</strong></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<tr><td><strong>Totale</strong></td><td>' . Ui::money( $r['opening_total'] ) . '</td><td>' . Ui::money( array_sum( array_column( $r['accounts'], 'income' ) ) ) . '</td><td>' . Ui::money( array_sum( array_column( $r['accounts'], 'expense' ) ) ) . '</td><td></td><td><strong>' . Ui::money( $r['closing_total'] ) . '</strong></td></tr><tr><td colspan="5">Fondi accantonati (rimborsi ai volontari)</td><td>− ' . Ui::money( $r['funds_total'] ) . '</td></tr><tr><td colspan="5"><strong>Disponibilità reale dell\'associazione</strong> <span class="description">(saldi meno fondi)</span></td><td><strong>' . Ui::money( $r['available'] ) . '</strong></td></tr></tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput

		foreach ( array( 'Entrate' => array( $r['income'], $r['total_income'] ), 'Uscite' => array( $r['expenses'], $r['total_expense'] ) ) as $title => $pair ) {
			echo '<h3>' . esc_html( $title ) . '</h3><table class="widefat striped"><thead><tr><th>Voce</th><th>Voce di rendiconto</th><th>Importo</th></tr></thead><tbody>';
			foreach ( $pair[0] as $x ) {
				echo '<tr><td>' . esc_html( $x['name'] ) . '</td><td>' . esc_html( (string) $x['fiscal_group'] ) . '</td><td>' . Ui::money( $x['cents'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '<tr><td colspan="2"><strong>Totale</strong></td><td><strong>' . Ui::money( $pair[1] ) . '</strong></td></tr></tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<p><strong>Avanzo / disavanzo: ' . Ui::money( $r['result'] ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( $two && ! $pure && method_exists( Plugin::reports(), 'reconciliation' ) ) { // prospetto di raccordo tra le due viste (proposta comune Plugin e gestionale, 4/12/2026)
			$rc   = Plugin::reports()->reconciliation( $from, $to );
			$rest = $rc['accrual'] - $rc['cash'] - (int) array_sum( array_column( $rc['lines'], 'cents' ) );
			echo '<h3>Raccordo tra cassa e competenza</h3><table class="widefat striped"><tbody><tr><td>Risultato per cassa</td><td>' . Ui::money( $rc['cash'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			foreach ( $rc['lines'] as $l ) {
				echo '<tr><td>' . esc_html( $l['label'] ) . '</td><td>' . Ui::money( $l['cents'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			if ( 0 !== $rest ) {
				echo '<tr><td>altre rettifiche di competenza</td><td>' . Ui::money( $rest ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '<tr><td><strong>Risultato per competenza</strong></td><td><strong>' . Ui::money( $rc['accrual'] ) . '</strong></td></tr></tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( ! $two && ( $r['fund_accrued'] || $r['fund_released'] ) ) {
			echo '<p class="description">Le uscite comprendono i fondi accantonati nell\'anno (' . esc_html( \AssociazioneSemplice\Money::format( $r['fund_accrued'] ) ) . ')' . ( $r['fund_released'] ? ', al netto di ' . esc_html( \AssociazioneSemplice\Money::format( $r['fund_released'] ) ) . ' liberati' : '' ) . ', anche se il rimborso non è ancora stato pagato; il pagamento del rimborso non si conta una seconda volta. Nota per il commercialista: nel rendiconto per cassa (Mod. D) le somme accantonate vanno considerate uscite solo quando il rimborso viene pagato: trovi il dettaglio nella tabella «Fondi per anno fiscale» qui sotto.</p>';
		}
		self::funds_by_year();
	}

	private static function social(): void {
		$start = Ui::get_int( 'year', (int) Settings::social_year()->start_year );
		$year  = new SocialYear( $start, Settings::start_month() );
		$r     = Plugin::reports()->social_year( $year );
		self::nav( 'social', $start, 'Anno delle attività ' . $year->label() );
		echo '<p>' . Exports::link( 'social', array( 'year' => $start ), 'Esporta report attività (CSV)' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

		echo '<h3>Soci iscritti nell\'anno</h3><table class="widefat striped"><tbody>';
		foreach ( MemberType::member_types() as $t ) {
			echo '<tr><td>' . esc_html( MemberType::label( $t ) ) . '</td><td>' . (int) ( $r['members_by_type'][ $t ] ?? 0 ) . '</td></tr>';
		}
		if ( ! empty( $r['members_by_type'][ MemberType::ATHLETE ] ) ) {
			echo '<tr><td>' . esc_html( MemberType::label( MemberType::ATHLETE ) ) . '</td><td>' . (int) $r['members_by_type'][ MemberType::ATHLETE ] . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>Attività</h3><table class="widefat striped"><thead><tr><th>Attività</th><th>Referente</th><th>Iscritti</th><th>Incassi</th><th>Costi</th><th>Resta all\'associazione</th></tr></thead><tbody>';
		foreach ( $r['activities'] as $a ) {
			echo '<tr><td><a href="' . esc_url( Ui::url( 'asem-activity', array( 'id' => $a['activity']['id'] ) ) ) . '">' . esc_html( $a['activity']['name'] ) . '</a></td><td>' . esc_html( (string) $a['activity']['instructor_name'] ) . '</td><td>' . (int) $a['participants'] . '</td><td>' . Ui::money( $a['income'] ) . '</td><td>' . Ui::money( $a['cost'] ) . '</td><td><strong>' . Ui::money( $a['margin'] ) . '</strong></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';

		$parts = count( $r['fiscal_slices'] ) > 1 ? $r['fiscal_slices'] : array( array( 'label' => '', 'general_income' => $r['general_income'], 'general_expenses' => $r['general_expenses'], 'income' => array_sum( array_column( $r['general_income'], 'cents' ) ), 'expense' => array_sum( array_column( $r['general_expenses'], 'cents' ) ) ) );
		foreach ( $parts as $part ) { // l'anno delle attività attraversa più anni fiscali: entrate e uscite generali divise per anno fiscale, come i conti
			if ( '' !== $part['label'] ) {
				echo '<h3>' . esc_html( $part['label'] ) . '</h3>';
			}
			foreach ( array( 'Entrate generali (non di attività)' => $part['general_income'], 'Uscite generali (non di attività)' => $part['general_expenses'] ) as $title => $list ) {
				echo '<h4>' . esc_html( $title ) . '</h4><table class="widefat striped"><tbody>';
				foreach ( $list as $x ) {
					echo '<tr><td>' . esc_html( $x['name'] ) . '</td><td>' . Ui::money( $x['cents'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				echo '</tbody></table>';
			}
			if ( '' !== $part['label'] ) {
				echo '<p>Totale generali ' . esc_html( $part['label'] ) . ': entrate ' . Ui::money( $part['income'] ) . ' · uscite ' . Ui::money( $part['expense'] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		echo '<p>Totale entrate ' . Ui::money( $r['total_income'] ) . ' · uscite ' . Ui::money( $r['total_expense'] ) . ' · <strong>risultato ' . Ui::money( $r['result'] ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
