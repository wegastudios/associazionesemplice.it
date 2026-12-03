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

	/** Per ogni anno solare: totale accantonato nei fondi, già rimborsato o liberato e ancora da rimborsare (finché è più di zero, l'anno non si chiude). */
	public static function funds_by_year(): void {
		$yearly = Plugin::funds()->yearly();
		$tot    = $yearly['totals'];
		echo '<h3>Fondi per anno fiscale</h3>';
		if ( ! $tot ) {
			echo '<p class="description">Nessun accantonamento registrato.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Anno fiscale</th><th>Accantonato</th><th>Rimborsato o liberato</th><th>Da rimborsare</th><th>Anno</th></tr></thead><tbody>';
		foreach ( $tot as $y => $r ) {
			$fy = \AssociazioneSemplice\FiscalYears::get( (int) $y );
			echo '<tr><td>' . (int) $y . '</td><td>' . Ui::money( $r['accrued'] ) . '</td><td>' . Ui::money( $r['settled'] ) . '</td><td>' . ( $r['unsettled'] > 0 ? '<strong class="asem-warn">' . Ui::money( $r['unsettled'] ) . '</strong>' : Ui::money( 0 ) ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput
				. '<td>' . ( $fy ? ( 'open' === $fy['status'] ? 'aperto' : 'chiuso' ) : '—' ) . ( $r['unsettled'] > 0 && $fy && 'open' === $fy['status'] ? ' <span class="description">(non si può chiudere finché resta da rimborsare)</span>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table>' . self::funds_year_details( self::funds_year_rows( $yearly['per_fund'], Plugin::funds()->all( true ) ) ) . '<p class="description">Un rimborso o una liberazione copre prima gli accantonamenti più vecchi. Gli accantonamenti sono mostrati tra le uscite dell\'anno fiscale in cui si registrano, anche se il rimborso non è ancora stato pagato. Nota per il commercialista: nel rendiconto per cassa (Mod. D) una somma accantonata va considerata uscita solo quando il rimborso viene pagato; il dettaglio è in questa tabella.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Le righe che, sommate, danno la tabella «Fondi per anno fiscale»: un fondo per anno, con quanto ha accantonato, quanto è già rimborsato o liberato
	 * e quanto resta da rimborsare. Prima l'anno, poi chi ha ancora da rimborsare, poi il nome.
	 *
	 * @param array   $per_fund fund_id => [anno => accrued, settled, unsettled] (da FundService::yearly()).
	 * @param array[] $funds    fondi aperti e chiusi (id, name, closed_at).
	 * @return array[] year, fund_id, name, closed, accrued, settled, unsettled
	 */
	public static function funds_year_rows( array $per_fund, array $funds ): array {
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
					'name'      => $f ? (string) $f['name'] : 'Fondo eliminato',
					'closed'    => $f && null !== $f['closed_at'],
					'accrued'   => (int) $r['accrued'],
					'settled'   => (int) $r['settled'],
					'unsettled' => (int) $r['unsettled'],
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
			$html .= '<tr><td>' . (int) $r['year'] . '</td><td>' . esc_html( $r['name'] ) . '</td><td>' . ( $r['closed'] ? 'liquidato' : 'aperto' ) . '</td><td>' . Ui::money( $r['accrued'] ) . '</td><td>' . Ui::money( $r['settled'] ) . '</td><td>'
				. ( $r['unsettled'] > 0 ? '<strong class="asem-warn">' . Ui::money( $r['unsettled'] ) . '</strong>' : Ui::money( 0 ) ) . '</td></tr>';
		}
		return '<details class="asem-detail asem-funds-years" style="margin-top:8px"><summary>Dettagli: fondo per fondo (' . count( $rows ) . ')</summary>'
			. '<table class="widefat striped"><thead><tr><th>Anno fiscale</th><th>Fondo</th><th>Stato</th><th>Accantonato</th><th>Rimborsato o liberato</th><th>Da rimborsare</th></tr></thead><tbody>' . $html . '</tbody></table></details>';
	}

	private static function nav( string $mode, int $year, string $label ): void {
		echo '<p><a class="button" href="' . esc_url( Ui::url( 'asem-reports', array( 'mode' => $mode, 'year' => $year - 1 ) ) ) . '">‹</a> <strong>' . esc_html( $label ) . '</strong> '
			. '<a class="button" href="' . esc_url( Ui::url( 'asem-reports', array( 'mode' => $mode, 'year' => $year + 1 ) ) ) . '">›</a></p>';
	}

	private static function solar(): void {
		$year = Ui::get_int( 'year', FiscalYears::current() );
		list( $from, $to ) = FiscalYears::range( $year );
		$r    = Plugin::reports()->period( $from, $to );
		self::nav( 'solar', $year, 'Anno fiscale ' . FiscalYears::label( $year ) );
		$fy = \AssociazioneSemplice\FiscalYears::get( $year );
		echo '<p>' . ( $fy ? ( 'open' === $fy['status'] ? '<span class="asem-ok">Anno aperto</span>' : '<strong class="asem-warn">Anno chiuso</strong>' ) : '<span class="description">Anno non creato</span>' ) . ' · <a href="' . esc_url( Ui::url( 'asem-years' ) ) . '">Anni fiscali</a></p>';
		echo '<p>' . Exports::link( 'period', array( 'from' => $from, 'to' => $to ), 'Esporta rendiconto (CSV)' ) . ' ' . Exports::link( 'ledger', array( 'from' => $from, 'to' => $to ), 'Esporta prima nota (CSV)' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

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
		if ( $r['fund_accrued'] || $r['fund_released'] ) {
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
