<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\BalanceWatch;
use AssociazioneSemplice\BalanceWatchRules;
use AssociazioneSemplice\BudgetRules;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\ExpenseFunds;
use AssociazioneSemplice\Limits;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Contabilità → Rendiconto provvisorio: l'anno fiscale in corso aggiornato al mese concluso, il mese in corso, gli avvisi sulla tendenza e lo
 * storico mensile; più i due elenchi dei fondi (spese documentate non rimborsate, fondi accantonati non documentati).
 */
final class WatchPage {

	private static function date( string $d ): string {
		return ( new \DateTimeImmutable( $d ) )->format( 'd/m/Y' );
	}

	private static function m( int $cents ): string {
		return Ui::money( $cents );
	}

	/**
	 * Dettaglio richiudibile con le spese che formano un totale, raggruppate (per fondo o per volontario), con il totale di ogni gruppo.
	 *
	 * @param array[] $groups label, rows[] (tx_date, description, cents)
	 */
	public static function expense_details( string $title, string $who_label, array $groups ): string {
		if ( ! $groups ) {
			return '';
		}
		$html = '';
		$n    = 0;
		foreach ( $groups as $g ) {
			$sum = 0;
			foreach ( $g['rows'] as $r ) {
				$html .= '<tr><td>' . esc_html( $g['label'] ) . '</td><td>' . esc_html( self::date( (string) $r['tx_date'] ) ) . '</td><td>' . esc_html( (string) $r['description'] ) . '</td><td>' . self::m( (int) $r['cents'] ) . '</td></tr>';
				$sum  += (int) $r['cents'];
				++$n;
			}
			$html .= '<tr><td>' . esc_html( $g['label'] ) . '</td><td colspan="2"><strong>Totale</strong></td><td><strong>' . self::m( $sum ) . '</strong></td></tr>';
		}
		return '<details class="asem-detail asem-expense-details" style="margin-top:8px"><summary>' . esc_html( $title ) . ' (' . $n . ')</summary>'
			. '<table class="widefat striped"><thead><tr><th>' . esc_html( $who_label ) . '</th><th>Data</th><th>Descrizione</th><th>Importo attribuito</th></tr></thead><tbody>' . $html . '</tbody></table></details>';
	}

	// ---------- Avvisi e schede ----------

	/** Righe di avviso chiudibili in Bacheca. */
	public static function alerts(): void {
		if ( ! Edition::has( 'watch' ) || ! current_user_can( Plugin::CAP_OPS ) || ! \AssociazioneSemplice\Employees::page_allowed( 'asem-watch' ) ) {
			return;
		}
		$s = BalanceWatch::status();
		foreach ( $s['alerts'] as $a ) {
			echo Dismiss::html( 'watch-' . $a['kind'] . '-' . $s['year'] . '-' . substr( $s['today'], 0, 7 ), 'warning', '<strong>' . esc_html( BalanceWatchRules::title( $a['kind'] ) ) . '.</strong> ' . esc_html( BalanceWatchRules::message( $a ) ) . ' <a href="' . esc_url( Ui::url( 'asem-watch' ) ) . '">Apri il rendiconto provvisorio</a>.', 7 ); // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
		}
	}

	/** Schede della Bacheca: rendiconto provvisorio e fondi da documentare. */
	public static function dashboard_cards(): void {
		if ( ! Edition::has( 'watch' ) || ! current_user_can( Plugin::CAP_OPS ) || ! \AssociazioneSemplice\Employees::page_allowed( 'asem-watch' ) ) {
			return;
		}
		echo '<div class="asem-card">';
		self::box( BalanceWatch::status(), true );
		echo '</div>';
		self::funds_lists( true );
	}

	/** Il bilancio dell'anno in corso con gli avvisi, per le pagine di report, preventivo e contabilità. */
	public static function box_html(): void {
		if ( ! Edition::has( 'watch' ) || ! current_user_can( Plugin::CAP_OPS ) || ! \AssociazioneSemplice\Employees::page_allowed( 'asem-watch' ) ) {
			return;
		}
		\AssociazioneSemplice\YearEndCheck::show();
		$s = BalanceWatch::status();
		foreach ( $s['alerts'] as $a ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( BalanceWatchRules::title( $a['kind'] ) ) . '.</strong> ' . esc_html( BalanceWatchRules::message( $a ) ) . '</p></div>';
		}
		echo '<div class="asem-card">';
		self::box( $s, true );
		echo '</div>';
	}

	// ---------- Il bilancio ----------

	/** Rendiconto provvisorio + mese in corso + tendenza. */
	private static function box( array $s, bool $link ): void {
		echo '<h2>Rendiconto dell\'anno fiscale ' . esc_html( $s['label'] ) . '</h2>';
		echo '<p class="description">Dal ' . esc_html( self::date( $s['from'] ) ) . ' al ' . esc_html( self::date( $s['to'] ) ) . '. Prima nota, senza giroconti né movimenti annullati; i fondi accantonati per i rimborsi contano come uscite.</p>';
		if ( $s['provisional'] ) {
			$p = $s['provisional'];
			echo '<h3>Provvisorio, aggiornato al ' . esc_html( self::date( $s['prov_to'] ) ) . '</h3>';
			echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th></th><th>Consuntivo</th>' . ( $s['budget'] ? '<th>Preventivo (' . (int) $s['completed_months'] . '/12 dell\'anno)</th>' : '' ) . '</tr></thead><tbody>';
			echo '<tr><td>Entrate</td><td>' . self::m( $p['income'] ) . '</td>' . ( $s['budget'] ? '<td>' . self::m( $s['budget']['share_income'] ) . '</td>' : '' ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<tr><td>Uscite</td><td>' . self::m( $p['expense'] ) . '</td>' . ( $s['budget'] ? '<td>' . self::m( $s['budget']['share_expense'] ) . '</td>' : '' ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<tr><td><strong>Risultato</strong></td><td><strong>' . self::m( $p['result'] ) . '</strong></td>' . ( $s['budget'] ? '<td><strong>' . self::m( $s['budget']['share_income'] - $s['budget']['share_expense'] ) . '</strong></td>' : '' ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '</tbody></table>';
			if ( ! $s['budget'] && Edition::has( 'budget' ) ) {
				echo '<p class="description">Non c\'è un preventivo per quest\'anno: <a href="' . esc_url( Ui::url( 'asem-budget', array( 'new' => 1 ) ) ) . '">crealo</a> per mettere a confronto previsto e speso.</p>';
			}
		} else {
			echo '<p class="description">Il primo mese dell\'anno fiscale non è ancora concluso: il rendiconto provvisorio compare a fine mese.</p>';
		}
		$mo = $s['month'];
		echo '<h3>Mese in corso (dal ' . esc_html( self::date( $mo['from'] ) ) . ' a oggi)</h3><p>Entrate ' . self::m( $mo['income'] ) . ' · uscite ' . self::m( $mo['expense'] ) . ' · <strong>risultato ' . self::m( $mo['result'] ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( $s['enough'] && $s['projection'] ) {
			echo '<h3>Stima a fine anno</h3><p>Di questo passo: entrate ' . self::m( $s['projection']['income'] ) . ' · uscite ' . self::m( $s['projection']['expense'] ) . ' · <strong>risultato ' . self::m( $s['projection']['income'] - $s['projection']['expense'] ) . '</strong>. <span class="description">Stima proporzionale ai giorni trascorsi; si ricalcola a ogni apertura.</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			$n = Limits::get( 'watch_min_months' );
			echo '<p class="description">La stima di fine anno compare dopo ' . (int) $n . ( 1 === $n ? ' mese' : ' mesi' ) . ' dall\'inizio dell\'anno fiscale (si cambia da Impostazioni → Limiti e soglie).</p>';
		}
		if ( $link ) {
			echo '<p><a href="' . esc_url( Ui::url( 'asem-watch' ) ) . '">Dettaglio e storico mensile →</a></p>';
		}
	}

	public static function render(): void {
		Ui::header( 'Rendiconto provvisorio' );
		\AssociazioneSemplice\YearEndCheck::show();
		$s = BalanceWatch::status();
		foreach ( $s['alerts'] as $a ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( BalanceWatchRules::title( $a['kind'] ) ) . '.</strong> ' . esc_html( BalanceWatchRules::message( $a ) ) . '</p></div>';
		}
		echo '<div class="asem-card">';
		self::box( $s, false );
		echo '</div>';

		if ( ! empty( $s['provisional_rows'] ) ) {
			$labels = BudgetRules::status_labels();
			echo '<h2>Voce per voce, contro il preventivo</h2><table class="widefat striped"><thead><tr><th>Voce</th><th>Tipo</th><th>Previsto (mesi conclusi)</th><th>Consuntivo</th><th>Differenza a favore</th><th>Stato</th></tr></thead><tbody>';
			foreach ( $s['provisional_rows'] as $r ) {
				echo '<tr><td>' . esc_html( $r['name'] ) . '</td><td>' . ( 'income' === $r['type'] ? 'Entrata' : 'Uscita' ) . '</td><td>' . self::m( $r['planned'] ) . '</td><td>' . self::m( $r['actual'] ) . '</td><td>' . self::m( $r['diff'] ) . '</td><td>' . esc_html( $labels[ $r['status'] ] ?? '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
		}

		// Discrepanze di fine anno: da verificare, o approvate a mano per portarle al nuovo anno
		$disc = \AssociazioneSemplice\Discrepancies::all( $s['year'] );
		if ( $disc ) {
			$labels = \AssociazioneSemplice\Discrepancies::LABELS;
			echo '<h2 id="asem-disc">Discrepanze da verificare</h2><p class="description">Ognuna si corregge dal link, oppure si approva a mano per portarla al nuovo anno (con una nota). Un\'approvazione vale finché la discrepanza resta com\'è: se cambia importo torna da verificare. Le approvate non fanno avvisi né fermano la chiusura dell\'anno.</p>';
			echo '<table class="widefat striped"><thead><tr><th>Tipo</th><th>Voce</th><th>Importo</th><th>Situazione</th></tr></thead><tbody>';
			foreach ( $disc as $d ) {
				echo '<tr><td>' . esc_html( $labels[ $d['kind'] ] ?? $d['kind'] ) . '</td><td><a href="' . esc_url( $d['url'] ) . '">' . esc_html( '' !== $d['desc'] ? $d['desc'] : '—' ) . '</a></td><td>' . self::m( (int) $d['cents'] ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				if ( $d['approved'] ) {
					$a = $d['approval'];
					echo esc_html( 'approvata il ' . mysql2date( 'd/m/Y', $a['approved_at'] ) . ( $a['who'] ? ' da ' . $a['who'] : '' ) . ' (anno ' . $a['fiscal_year'] . ')' . ( '' !== $a['note'] ? ': ' . $a['note'] : '' ) ) . ' ';
					Ui::form_open( 'asem_discrepancy_revoke', Ui::url( 'asem-watch' ), false, 'asem-inline' );
					echo Ui::hidden( 'id', (int) $a['id'] ) . '<button class="button button-small">Revoca l\'approvazione</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
					Ui::form_close();
				} else {
					Ui::form_open( 'asem_discrepancy_approve', Ui::url( 'asem-watch' ), false, 'asem-inline' );
					echo Ui::hidden( 'kind', $d['kind'] ) . Ui::hidden( 'ref', $d['ref'] ) . Ui::hidden( 'cents', (int) $d['cents'] ) . Ui::hidden( 'year', (int) $s['year'] ) . '<input type="text" name="note" placeholder="Nota (facoltativa)" maxlength="255"> <button class="button button-small" data-confirm="Approvare questa discrepanza e portarla al nuovo anno?">Approva</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
					Ui::form_close();
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		// Quadratura rimborsi e spese per persona
		$ry = Ui::get_int( 'ry', $s['year'] );
		echo '<h2 id="asem-recon">Rimborsi e spese documentate per persona</h2><p class="description">Chi ha ricevuto rimborsi dai fondi deve averli coperti con spese documentate: conviene controllarlo ogni mese, a fine anno è necessario. Differenza = rimborsato − documentato: se è positiva mancano documenti (da regolarizzare); se è negativa ci sono spese documentate non ancora rimborsate.</p>';
		echo '<form method="get"><input type="hidden" name="page" value="asem-watch"><p><label>Anno fiscale <select name="ry" data-asem-autosubmit>';
		for ( $y = $s['year']; $y >= $s['year'] - 5; $y-- ) {
			echo '<option value="' . (int) $y . '"' . selected( $ry, $y, false ) . '>' . esc_html( \AssociazioneSemplice\FiscalYears::label( $y ) ) . '</option>';
		}
		echo '</select></label> <a class="button" href="' . esc_url( WatchExports::url( 'recon', array( 'year' => $ry ) ) ) . '">Scarica per Excel</a> <a class="button" href="' . esc_url( WatchExports::url( 'recon_pdf', array( 'year' => $ry ) ) ) . '">Scarica PDF per il rendiconto</a></p></form>';
		$recon = \AssociazioneSemplice\FundReconciliation::rows( $ry );
		echo '<table class="widefat striped"><thead><tr><th>Persona</th><th>Rimborsato dai fondi</th><th>Spese documentate attribuite</th><th>Differenza</th><th>Situazione</th></tr></thead><tbody>';
		if ( ! $recon ) {
			echo '<tr><td colspan="5">Nessun rimborso né spesa documentata in questo anno fiscale.</td></tr>';
		}
		foreach ( $recon as $r ) {
			echo '<tr><td><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $r['person_id'] ) ) ) . '">' . esc_html( $r['name'] ) . '</a></td><td>' . self::m( $r['reimbursed'] ) . '</td><td>' . self::m( $r['documented'] ) . '</td><td><strong>' . self::m( $r['diff'] ) . '</strong></td><td>' . esc_html( \AssociazioneSemplice\FundReconciliation::status_label( $r['status'] ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';

		// Storico mensile
		$years = BalanceWatch::snapshot_years();
		$year  = Ui::get_int( 'year', $years ? $years[0] : $s['year'] );
		echo '<h2>Storico mensile</h2><p class="description">A ogni fine mese viene salvata la situazione del consuntivo contro il preventivo: non cambia più, anche se poi si correggono dei movimenti. Le situazioni «ricostruite» sono state salvate dopo la prima settimana del mese successivo.</p>';
		if ( $years ) {
			echo '<form method="get"><input type="hidden" name="page" value="asem-watch"><p><label>Anno fiscale <select name="year" data-asem-autosubmit>';
			foreach ( $years as $y ) {
				echo '<option value="' . (int) $y . '"' . selected( $year, $y, false ) . '>' . esc_html( (string) $y ) . '</option>';
			}
			echo '</select></label> <a class="button" href="' . esc_url( WatchExports::url( 'snapshots', array( 'year' => $year ) ) ) . '">Scarica per Excel</a> <a class="button" href="' . esc_url( WatchExports::url( 'snapshots' ) ) . '">Esporta tutto</a></p></form>';
		}
		$snaps = $years ? BalanceWatch::snapshots( $year ) : array();
		echo '<table class="widefat striped"><thead><tr><th>Mese</th><th>Entrate del mese</th><th>Uscite del mese</th><th>Entrate dall\'inizio</th><th>Uscite dall\'inizio</th><th>Risultato dall\'inizio</th><th>Preventivo (entrate / uscite)</th><th>Origine</th></tr></thead><tbody>';
		if ( ! $snaps ) {
			echo '<tr><td colspan="8">Nessuna situazione salvata: la prima arriva a fine mese.</td></tr>';
		}
		foreach ( $snaps as $x ) {
			$plan = null === $x['planned_income_cents'] ? '—' : self::m( (int) $x['planned_income_cents'] ) . ' / ' . self::m( (int) $x['planned_expense_cents'] );
			echo '<tr><td>' . esc_html( (string) $x['month'] ) . '</td><td>' . self::m( (int) $x['month_income_cents'] ) . '</td><td>' . self::m( (int) $x['month_expense_cents'] ) . '</td><td>' . self::m( (int) $x['ytd_income_cents'] ) . '</td><td>' . self::m( (int) $x['ytd_expense_cents'] ) . '</td><td><strong>' . self::m( (int) $x['ytd_income_cents'] - (int) $x['ytd_expense_cents'] ) . '</strong></td><td>' . $plan . '</td><td>' . ( 'monthly' === $x['source'] ? 'fine mese' : 'ricostruita' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
		Ui::form_open( 'asem_watch_snapshot', Ui::url( 'asem-watch' ), false, 'asem-inline' );
		echo '<p><button class="button">Salva ora la situazione dei mesi conclusi mancanti</button> <span class="description">Succede da sé ogni giorno; il pulsante serve se è appena stato acceso il salvataggio o dopo un blocco del sito.</span></p>';
		Ui::form_close();
		Ui::footer();
	}

	// ---------- Fondi: i due elenchi ----------

	/** Spese documentate non rimborsate e fondi accantonati non documentati (versione corta nella Bacheca). */
	public static function funds_lists( bool $compact = false ): void {
		if ( ! Edition::has( 'watch' ) || ! current_user_can( Plugin::CAP_OPS ) || ! \AssociazioneSemplice\Employees::page_allowed( 'asem-watch' ) ) {
			return;
		}
		$spese = ExpenseFunds::uncovered_expenses();
		$fondi = ExpenseFunds::undocumented_funds();
		$back  = Ui::url( $compact ? 'asem' : 'asem-accounts' );
		if ( $compact && ! $spese && ! $fondi && ! ExpenseFunds::credits() ) {
			return;
		}
		$limit = $compact ? 5 : 500;
		echo '<div class="asem-card"><h2>Spese documentate non rimborsate' . ( $spese ? ' (' . count( $spese ) . ')' : '' ) . '</h2>';
		echo '<p class="description">Spese con scontrino o fattura allegati e un beneficiario, che non risultano ancora attribuite a nessun fondo (o solo in parte).' . ( $compact ? '' : ' <a href="' . esc_url( WatchExports::url( 'uncovered' ) ) . '">Scarica per Excel</a>' ) . '</p>';
		if ( ! $spese ) {
			echo '<p>Nessuna.</p>';
		} else {
			$cands = array_values(
				array_filter(
					ExpenseFunds::coverage(),
					function ( $f ) {
						return $f['missing'] > 0;
					}
				)
			);
			echo '<table class="widefat striped"><thead><tr><th>Data</th><th>Beneficiario</th><th>Descrizione</th><th>Importo</th><th>Non attribuito</th>' . ( $compact ? '' : '<th></th>' ) . '</tr></thead><tbody>';
			foreach ( array_slice( $spese, 0, $limit ) as $r ) {
				$p = ! empty( $r['person_id'] ) ? Plugin::people()->get( (int) $r['person_id'] ) : null;
				echo '<tr><td>' . esc_html( self::date( $r['tx_date'] ) ) . '</td><td>' . esc_html( $p ? trim( $p['first_name'] . ' ' . $p['last_name'] ) : '' ) . '</td><td>' . esc_html( (string) $r['description'] ) . '</td><td>' . self::m( (int) $r['amount_cents'] ) . '</td><td><strong>' . self::m( (int) $r['remaining'] ) . '</strong></td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				if ( ! $compact ) {
					echo '<td>';
					if ( $cands ) {
						$opts = array();
						foreach ( $cands as $f ) {
							$opts[ (string) $f['id'] ] = $f['name'] . ( null === $f['closed_at'] ? '' : ' (liquidato)' ) . ' — da documentare ' . Money::format( (int) $f['missing'] );
						}
						Ui::form_open( 'asem_expense_fund_attach', $back, false, 'asem-inline' );
						echo Ui::hidden( 'tx_id', (int) $r['id'] ) . '<select name="fund_id">' . Ui::options( $opts, null, '— scegli il fondo —' ) . '</select> <button class="button button-small">Attribuisci</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
						Ui::form_close();
					}
					echo '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table>' . ( $compact && count( $spese ) > $limit ? '<p><a href="' . esc_url( Ui::url( 'asem-accounts' ) ) . '">Vedi tutte →</a></p>' : '' );
		}
		echo '</div>';

		echo '<div class="asem-card"><h2>Fondi accantonati non documentati' . ( $fondi ? ' (' . count( $fondi ) . ')' : '' ) . '</h2>';
		echo '<p class="description">Fondi (aperti o già liquidati) per cui le spese documentate non coprono ancora quanto accantonato.' . ( $compact ? '' : ' <a href="' . esc_url( WatchExports::url( 'undocumented' ) ) . '">Scarica per Excel</a>' ) . '</p>';
		if ( ! $fondi ) {
			echo '<p>Nessuno.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>Fondo</th><th>Stato</th><th>Accantonato</th><th>Documentato</th><th>Da documentare</th></tr></thead><tbody>';
			foreach ( array_slice( $fondi, 0, $limit ) as $f ) {
				echo '<tr><td>' . esc_html( $f['name'] ) . '</td><td>' . ( null === $f['closed_at'] ? 'aperto' : 'liquidato' ) . '</td><td>' . self::m( (int) $f['accrued'] ) . '</td><td>' . self::m( (int) $f['documented'] ) . '</td><td><strong>' . self::m( (int) $f['missing'] ) . '</strong></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>' . ( $compact && count( $fondi ) > $limit ? '<p><a href="' . esc_url( Ui::url( 'asem-accounts' ) ) . '">Vedi tutti →</a></p>' : '' );
			if ( ! $compact ) {
				$by_fund = ExpenseFunds::documented_by_fund();
				$groups  = array();
				foreach ( $fondi as $f ) {
					if ( ! empty( $by_fund[ (int) $f['id'] ] ) ) {
						$groups[] = array( 'label' => (string) $f['name'], 'rows' => $by_fund[ (int) $f['id'] ] );
					}
				}
				echo self::expense_details( 'Dettagli: spese documentate per fondo', 'Fondo', $groups ); // phpcs:ignore WordPress.Security.EscapeOutput -- costruito con esc_html
			}
		}
		echo '</div>';

		$crediti = ExpenseFunds::credits();
		if ( $crediti ) {
			echo '<div class="asem-card"><h2>Volontari in credito (' . count( $crediti ) . ')</h2><p class="description">Questi volontari hanno anticipato spese dell\'associazione oltre quanto accantonato nei loro fondi, ad esempio per eventi che incasseranno più avanti. È normale: la spesa resta attribuita a loro e per un periodo restano in credito. Il credito si chiude da solo con i prossimi incassi dei loro corsi, oppure versando una somma nel loro fondo da un conto o da un altro fondo («Accantona» nella scheda del fondo). Per dividere la spesa su altri fondi, annulla l\'attribuzione qui sotto e attribuiscila a un altro fondo.</p>';
			echo '<table class="widefat striped"><thead><tr><th>Volontario</th><th>Accantonato</th><th>Spese documentate</th><th>Credito</th></tr></thead><tbody>';
			foreach ( array_slice( $crediti, 0, $limit ) as $c ) {
				echo '<tr><td>' . esc_html( $c['name'] ) . '</td><td>' . self::m( (int) $c['accrued'] ) . '</td><td>' . self::m( (int) $c['documented'] ) . '</td><td><strong>' . self::m( (int) $c['credit'] ) . '</strong></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
			if ( ! $compact ) {
				$by_fund = ExpenseFunds::documented_by_fund();
				$cov     = ExpenseFunds::coverage();
				$groups  = array();
				foreach ( array_slice( $crediti, 0, $limit ) as $c ) {
					$rows = array();
					foreach ( $cov as $f ) {
						if ( (int) $f['person_id'] === (int) $c['person_id'] ) {
							$rows = array_merge( $rows, $by_fund[ (int) $f['id'] ] ?? array() );
						}
					}
					usort(
						$rows,
						function ( $a, $b ) {
							return array( $a['tx_date'], $a['tx_id'] ) <=> array( $b['tx_date'], $b['tx_id'] );
						}
					);
					if ( $rows ) {
						$groups[] = array( 'label' => (string) $c['name'], 'rows' => $rows );
					}
				}
				echo self::expense_details( 'Dettagli: le spese dei volontari in credito', 'Volontario', $groups ); // phpcs:ignore WordPress.Security.EscapeOutput -- costruito con esc_html
			}
			echo '</div>';
		}

		if ( ! $compact ) {
			$recent = ExpenseFunds::recent( 20 );
			echo '<div class="asem-card"><h2>Attribuzioni recenti</h2><p class="description">Le spese attribuite ai fondi, da sole o a mano. Annullando, la spesa torna nell\'elenco sopra e non viene riattribuita da sola.</p>';
			if ( ! $recent ) {
				echo '<p>Nessuna.</p>';
			} else {
				echo '<table class="widefat striped"><thead><tr><th>Data</th><th>Descrizione</th><th>Importo</th><th>Attribuita a</th><th></th></tr></thead><tbody>';
				foreach ( $recent as $r ) {
					$parts = array();
					foreach ( $r['parts'] as $x ) {
						$parts[] = $x['fund'] . ' (' . Money::format( (int) $x['cents'] ) . ', ' . ( ExpenseFunds::AUTO === $x['source'] ? 'automatica' : 'a mano' ) . ')';
					}
					echo '<tr><td>' . esc_html( self::date( $r['tx_date'] ) ) . '</td><td>' . esc_html( (string) $r['description'] ) . '</td><td>' . self::m( (int) $r['amount_cents'] ) . '</td><td>' . esc_html( implode( ' + ', $parts ) ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput
					Ui::form_open( 'asem_expense_fund_undo', $back, false, 'asem-inline' );
					echo Ui::hidden( 'tx_id', (int) $r['tx_id'] ) . '<button class="button button-small" data-confirm="Annullare l\'attribuzione di questa spesa ai fondi?">Annulla</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
					Ui::form_close();
					echo '</td></tr>';
				}
				echo '</tbody></table>';
			}
			echo '</div>';
		}
	}
}
