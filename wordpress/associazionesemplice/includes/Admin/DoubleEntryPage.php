<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\ChartOfAccounts;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\DoubleEntry;
use AssociazioneSemplice\Download;
use AssociazioneSemplice\Employees;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Partita doppia: piano dei conti, libro giornale, mastrini, bilancio di verifica e le altre schede ({@see DoubleEntryForms}), con le esportazioni CSV. */
final class DoubleEntryPage {

	const TABS = array(
		'giornale' => 'Libro giornale',
		'mastrini' => 'Mastrini',
		'verifica' => 'Bilancio di verifica',
		'assestamento' => 'Assestamento',
		'beni'     => 'Beni e ammortamenti',
		'bilancio' => 'Stato patrimoniale e rendiconto gestionale',
		'piano'    => 'Piano dei conti e partenza',
	);

	public static function register(): void {
		add_action( 'admin_post_asem_double_entry_csv', array( __CLASS__, 'handle_csv' ) );
	}

	public static function csv_url( int $year, string $what ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => 'asem_double_entry_csv', 'year' => $year, 'what' => $what ), admin_url( 'admin-post.php' ) ), 'asem_double_entry_csv' );
	}

	public static function handle_csv(): void {
		if ( ! ( current_user_can( Plugin::CAP ) || Employees::is_employee( wp_get_current_user() ) ) || ! Employees::page_allowed( 'asem-double-entry' ) || ! DoubleEntry::enabled() ) {
			wp_die( esc_html( Texts::t( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.' ) ), 403 );
		}
		check_admin_referer( 'asem_double_entry_csv' );
		$year = isset( $_GET['year'] ) ? absint( wp_unslash( $_GET['year'] ) ) : FiscalYears::current();
		$name = array( 'giornale' => 'libro-giornale', 'verifica' => 'bilancio-di-verifica', 'bilancio' => 'stato-patrimoniale-e-rendiconto-gestionale', 'beni' => 'registro-dei-beni' );
		$what = isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : 'giornale';
		$what = isset( $name[ $what ] ) ? $what : 'giornale';
		if ( ! in_array( $year, DoubleEntry::years(), true ) ) {
			wp_die( esc_html( Texts::t( 'L\'anno scelto non è tenuto in partita doppia.' ) ), 404 );
		}
		if ( 'bilancio' === $what ) {
			$csv = \AssociazioneSemplice\FinancialStatements::csv( $year );
		} elseif ( 'beni' === $what ) {
			$csv = \AssociazioneSemplice\AssetRegister::csv( $year );
		} else {
			$csv = 'verifica' === $what ? DoubleEntry::trial_csv( $year ) : DoubleEntry::journal_csv( $year );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name[ $what ] . '-' . $year . '.csv"' );
		Download::bytes( $csv );
		exit;
	}

	public static function render(): void {
		Ui::header( Texts::t( 'Partita doppia' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'Da far controllare al commercialista prima di usarla: piano dei conti sugli schemi del D.M. 5/3/2020 e conto di partenza di ogni categoria. Le scritture si ricavano dalla prima nota, che resta la fonte: si corregge lì.' ) ) . '</p></div>';
		$admin = current_user_can( Plugin::CAP );
		if ( $admin ) {
			Ui::form_open( 'asem_double_entry_on', Ui::url( 'asem-double-entry' ) );
			echo '<p><label><input type="checkbox" name="double_entry_on" value="1"' . checked( ! empty( Settings::get( 'double_entry_on' ) ), true, false ) . '> <strong>' . esc_html( Texts::t( 'Usa la partita doppia' ) ) . '</strong></label>' . ( empty( Settings::get( 'double_entry_on' ) ) ? ' <span class="description">' . esc_html( Texts::t( 'Spenta di partenza.' ) ) . '</span>' : '' ) . ' <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
			Ui::form_close();
		}
		if ( ! DoubleEntry::enabled() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'La partita doppia è spenta' ) . ( $admin ? '.' : ': la accende un amministratore.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo lettura
		$years = DoubleEntry::years();
		$year  = isset( $_GET['year'] ) && in_array( absint( wp_unslash( $_GET['year'] ) ), $years, true ) ? absint( wp_unslash( $_GET['year'] ) ) : $years[0];
		$tab   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'giornale';
		$tab   = isset( self::TABS[ $tab ] ) ? $tab : 'giornale';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ChartOfAccounts::CASH;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::TABS as $k => $label ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( Ui::url( 'asem-double-entry', array( 'tab' => $k, 'year' => $year ) ) ) . '">' . esc_html( Texts::t( $label ) ) . '</a>';
		}
		echo '</nav>';
		if ( 'piano' !== $tab ) {
			echo '<form method="get"><input type="hidden" name="page" value="asem-double-entry"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><p>' . esc_html( Texts::t( 'Anno fiscale' ) ) . ' <select name="year">';
			foreach ( $years as $y ) {
				echo '<option value="' . (int) $y . '"' . selected( $y, $year, false ) . '>' . esc_html( FiscalYears::label( $y ) ) . '</option>';
			}
			echo '</select>';
			if ( 'mastrini' === $tab ) {
				echo ' <select name="code">';
				foreach ( DoubleEntry::chart() as $a ) {
					echo '<option value="' . esc_attr( $a['code'] ) . '"' . selected( $a['code'], $code, false ) . '>' . esc_html( $a['code'] . ' · ' . $a['name'] ) . '</option>';
				}
				echo '</select>';
			}
			echo ' <button class="button">' . esc_html( Texts::t( 'Mostra' ) ) . '</button></p></form>';
		}
		$names = DoubleEntry::names();
		if ( 'giornale' === $tab ) {
			echo '<p><a class="button" href="' . esc_url( self::csv_url( $year, 'giornale' ) ) . '">' . esc_html( Texts::t( 'Scarica il libro giornale (CSV)' ) ) . '</a></p>';
			echo '<table class="widefat"><thead><tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><th>' . esc_html( Texts::t( 'Descrizione' ) ) . '</th><th>' . esc_html( Texts::t( 'Conto' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Dare' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Avere' ) ) . '</th></tr></thead><tbody>';
			$journal = DoubleEntry::journal( $year );
			if ( ! $journal ) {
				echo '<tr><td colspan="5">' . esc_html( Texts::t( 'Nessuna scrittura nell\'anno.' ) ) . '</td></tr>';
			}
			foreach ( $journal as $e ) {
				$first = true;
				foreach ( $e['lines'] as $l ) {
					echo '<tr' . ( $first ? ' style="border-top:2px solid #c3c4c7"' : '' ) . '><td>' . ( $first ? esc_html( mysql2date( 'd/m/Y', $e['date'] ) ) : '' ) . '</td><td>' . ( $first ? esc_html( $e['description'] . ( '' !== $e['ref'] ? ' · ' . $e['ref'] : '' ) ) : '' ) . '</td>'
						. '<td>' . esc_html( $l['code'] . ' · ' . ( $names[ $l['code'] ] ?? $l['code'] ) . ( '' !== DoubleEntry::detail( $l ) ? ' (' . DoubleEntry::detail( $l ) . ')' : '' ) ) . '</td><td style="text-align:right">' . ( $l['debit'] ? esc_html( Money::format( $l['debit'] ) ) : '' ) . '</td><td style="text-align:right">' . ( $l['credit'] ? esc_html( Money::format( $l['credit'] ) ) : '' ) . '</td></tr>';
					$first = false;
				}
			}
			echo '</tbody></table>';
		} elseif ( 'mastrini' === $tab ) {
			echo '<h2>' . esc_html( $code . ' · ' . ( $names[ $code ] ?? $code ) ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><th>' . esc_html( Texts::t( 'Descrizione' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Dare' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Avere' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Saldo' ) ) . '</th></tr></thead><tbody>';
			$rows = DoubleEntry::ledger( $year, $code );
			if ( ! $rows ) {
				echo '<tr><td colspan="5">' . esc_html( Texts::t( 'Nessun movimento su questo conto nell\'anno.' ) ) . '</td></tr>';
			}
			foreach ( $rows as $r ) {
				echo '<tr><td>' . esc_html( mysql2date( 'd/m/Y', $r['date'] ) ) . '</td><td>' . esc_html( $r['description'] . ( '' !== $r['detail'] ? ' (' . $r['detail'] . ')' : '' ) ) . '</td><td style="text-align:right">' . ( $r['debit'] ? esc_html( Money::format( $r['debit'] ) ) : '' ) . '</td><td style="text-align:right">' . ( $r['credit'] ? esc_html( Money::format( $r['credit'] ) ) : '' ) . '</td><td style="text-align:right">' . esc_html( Money::format( $r['balance'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		} elseif ( 'verifica' === $tab ) {
			$t = DoubleEntry::trial_balance( $year );
			echo '<p><a class="button" href="' . esc_url( self::csv_url( $year, 'verifica' ) ) . '">' . esc_html( Texts::t( 'Scarica il bilancio di verifica (CSV)' ) ) . '</a></p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Conto' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Dare' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Avere' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Saldo' ) ) . '</th></tr></thead><tbody>';
			foreach ( $t['rows'] as $r ) {
				echo '<tr><td><a href="' . esc_url( Ui::url( 'asem-double-entry', array( 'tab' => 'mastrini', 'year' => $year, 'code' => $r['code'] ) ) ) . '">' . esc_html( $r['code'] ) . '</a> · ' . esc_html( $r['name'] ) . '</td><td style="text-align:right">' . esc_html( Money::format( $r['debit'] ) ) . '</td><td style="text-align:right">' . esc_html( Money::format( $r['credit'] ) ) . '</td><td style="text-align:right">' . esc_html( Money::format( $r['balance'] ) ) . '</td></tr>';
			}
			echo '</tbody><tfoot><tr><th>' . esc_html( Texts::t( 'Totali' ) ) . '</th><th style="text-align:right">' . esc_html( Money::format( $t['debit'] ) ) . '</th><th style="text-align:right">' . esc_html( Money::format( $t['credit'] ) ) . '</th><th></th></tr></tfoot></table>';
			echo '<p>' . ( $t['debit'] === $t['credit'] ? esc_html( Texts::t( 'Dare e avere coincidono.' ) ) : '<strong class="asem-neg">' . esc_html( Texts::t( 'Dare e avere non coincidono: segnalalo all\'assistenza.' ) ) . '</strong>' ) . ' ' . esc_html( Texts::t( 'Risultato dell\'anno (ricavi meno costi): {risultato}.', array( 'risultato' => Money::format( $t['result'] ) ) ) ) . '</p>';
		} elseif ( 'assestamento' === $tab ) {
			DoubleEntryForms::entries( $year );
		} elseif ( 'beni' === $tab ) {
			DoubleEntryForms::assets( $year, $admin );
		} elseif ( 'bilancio' === $tab ) {
			DoubleEntryForms::statements( $year );
		} else {
			self::render_chart( $admin );
		}
		Ui::footer();
	}

	private static function render_chart( bool $admin ): void {
		$natures = array( ChartOfAccounts::ASSET => Texts::t( 'Attivo' ), ChartOfAccounts::LIABILITY => Texts::t( 'Passivo' ), ChartOfAccounts::COST => Texts::t( 'Costo' ), ChartOfAccounts::REVENUE => Texts::t( 'Ricavo' ) );
		if ( $admin ) {
			DoubleEntryForms::start();
			echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Conto di ogni categoria della prima nota' ) ) . '</h2>';
			Ui::form_open( 'asem_double_entry_categories', Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ) );
			$economic = array_filter(
				DoubleEntry::chart(),
				function ( $a ) {
					return ChartOfAccounts::is_economic( $a['code'] );
				}
			);
			echo '<table class="widefat striped"><tbody>';
			foreach ( DoubleEntry::categories() as $c ) {
				echo '<tr><td>' . esc_html( $c['name'] ) . '</td><td><select name="cat[' . (int) $c['id'] . ']"><option value="">' . esc_html( Texts::t( 'di partenza: {codice}', array( 'codice' => \AssociazioneSemplice\ChartOfAccounts::default_for_category( (int) $c['id'], (string) $c['kind'], (bool) $c['income'] ) ) ) ) . '</option>';
				foreach ( $economic as $a ) {
					echo '<option value="' . esc_attr( $a['code'] ) . '"' . selected( $c['chosen'] ? $c['code'] : '', $a['code'], false ) . '>' . esc_html( $a['code'] . ' · ' . $a['name'] ) . '</option>';
				}
				echo '</select></td></tr>';
			}
			echo '</tbody></table><p><button class="button button-primary">' . esc_html( Texts::t( 'Salva i conti delle categorie' ) ) . '</button></p>';
			Ui::form_close();
			echo '</div>';
		}
		echo '<h2>' . esc_html( Texts::t( 'Piano dei conti' ) ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Codice' ) ) . '</th><th>' . esc_html( Texts::t( 'Conto' ) ) . '</th><th>' . esc_html( Texts::t( 'Natura' ) ) . '</th><th></th></tr></thead><tbody>';
		$section = '';
		foreach ( DoubleEntry::chart() as $a ) {
			if ( $a['section'] !== $section ) {
				$section = $a['section'];
				echo '<tr><th colspan="4">' . esc_html( ( 0 === strpos( $section, 'SP' ) ? Texts::t( 'Stato patrimoniale' ) : Texts::t( 'Rendiconto gestionale' ) ) . ' · ' . Texts::t( ChartOfAccounts::SECTIONS[ $section ] ) ) . '</th></tr>';
			}
			echo '<tr><td>' . esc_html( $a['code'] ) . '</td><td>' . ( $a['sub'] ? '&nbsp;&nbsp;↳ ' : '' ) . esc_html( $a['name'] ) . '</td><td>' . esc_html( $natures[ $a['nature'] ] ) . '</td><td>';
			if ( $admin && $a['sub'] ) {
				Ui::form_open( 'asem_double_entry_sub_remove', Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ), false, 'asem-inline' );
				echo Ui::hidden( 'code', $a['code'] ) . '<button class="button-link-delete" data-confirm="' . esc_attr( Texts::t( 'Togliere questo sottoconto?' ) ) . '">' . esc_html( Texts::t( 'togli' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $admin ) {
			echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Nuovo sottoconto' ) ) . '</h2>';
			Ui::form_open( 'asem_double_entry_sub_add', Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ) );
			echo '<p><select name="parent">';
			foreach ( ChartOfAccounts::base() as $a ) {
				echo '<option value="' . esc_attr( $a['code'] ) . '">' . esc_html( $a['code'] . ' · ' . $a['name'] ) . '</option>';
			}
			echo '</select> <input type="text" name="name" maxlength="120" required placeholder="' . esc_attr( Texts::t( 'nome del sottoconto' ) ) . '"> <button class="button">' . esc_html( Texts::t( 'Aggiungi' ) ) . '</button></p>';
			Ui::form_close();
			echo '</div>';
		}
	}
}
