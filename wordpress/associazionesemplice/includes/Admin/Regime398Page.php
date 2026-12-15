<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Regime398;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Prospetto L. 398/1991: opzione, voci per tipo di provento, mesi, trimestri con versamento segnato, contatore del limite. */
final class Regime398Page {

	public static function render(): void {
		Ui::header( Texts::t( 'Regime L. 398/1991' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'Da far controllare al commercialista prima di usarlo. Il programma passa i proventi per tipo e ricorda le scadenze: detrazione forfettaria, IVA da versare, reddito e dichiarazione li calcola il commercialista.' ) ) . '</p></div>';
		$admin = current_user_can( Plugin::CAP );
		if ( $admin ) {
			self::settings_card();
		}
		if ( ! Regime398::enabled() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Il prospetto della L. 398 è spento' ) . ( $admin ? '.' : ': lo accende un amministratore.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		foreach ( Regime398::alerts() as $a ) {
			echo '<div class="notice ' . ( $a['danger'] ? 'notice-error' : 'notice-warning' ) . ' inline"><p>' . esc_html( $a['text'] ) . '</p></div>';
		}
		$cur  = (int) substr( Db::today(), 0, 4 );
		$year = isset( $_GET['year'] ) ? max( 2000, min( $cur, absint( wp_unslash( $_GET['year'] ) ) ) ) : $cur; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		$y    = Regime398::year( $year );
		echo '<form method="get"><input type="hidden" name="page" value="asem-l398"><p>' . esc_html( Texts::t( 'Anno solare' ) ) . ' <input type="number" name="year" min="2000" max="' . (int) $cur . '" value="' . (int) $year . '" style="width:6em"> <button class="button">' . esc_html( Texts::t( 'Mostra' ) ) . '</button> '
			. '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=asem_l398_csv&year=' . $year ), 'asem_l398_csv' ) ) . '">' . esc_html( Texts::t( 'Esporta CSV' ) ) . '</a></p></form>';
		$labels = Regime398::kind_labels();
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Proventi commerciali {anno}, al netto dell\'IVA', array( 'anno' => $year ) ) ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Mese' ) ) . '</th>';
		foreach ( $labels as $l ) {
			echo '<th style="text-align:right">' . esc_html( $l ) . '</th>';
		}
		echo '<th style="text-align:right">' . esc_html( Texts::t( 'IVA' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Progressivo' ) ) . '</th></tr></thead><tbody>';
		foreach ( $y['months'] as $m ) {
			echo '<tr' . ( $m['in_regime'] ? '' : ' class="asem-muted"' ) . '><td>' . esc_html( date_i18n( 'F', (int) strtotime( $m['month'] . '-01' ) ) ) . '</td>';
			foreach ( array_keys( $labels ) as $k ) {
				echo '<td style="text-align:right">' . esc_html( Money::format( (int) ( $m['kinds'][ $k ]['taxable'] ?? 0 ) ) ) . '</td>';
			}
			echo '<td style="text-align:right">' . esc_html( Money::format( $m['vat'] ) ) . '</td><td style="text-align:right">' . esc_html( Money::format( $m['cumulative'] ) ) . '</td></tr>';
		}
		echo '</tbody></table><p>' . esc_html( Texts::t( 'Totale {anno}: {totale} su un limite di {limite}.', array( 'anno' => $year, 'totale' => Money::format( $y['proceeds'] ), 'limite' => Money::format( $y['limits']['cap'] ) ) ) )
			. ( $y['ends_from'] ? ' <strong class="asem-neg">' . esc_html( Texts::t( 'Limite superato: il regime cessa da {mese}.', array( 'mese' => date_i18n( 'F Y', (int) strtotime( $y['ends_from'] . '-01' ) ) ) ) ) . '</strong>' : '' ) . '</p>';
		if ( Regime398::NEAR === $y['counter'] && ! $y['dismissed'] ) {
			Ui::form_open( 'asem_l398_dismiss', Ui::url( 'asem-l398', array( 'year' => $year ) ) );
			echo Ui::hidden( 'year', $year ) . '<p><button class="button">' . esc_html( Texts::t( 'Chiudi l\'avviso per quest\'anno' ) ) . '</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			Ui::form_close();
		}
		echo '</div><div class="asem-card"><h2>' . esc_html( Texts::t( 'Versamenti trimestrali' ) ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Trimestre' ) ) . '</th><th>' . esc_html( Texts::t( 'Scadenza' ) ) . '</th><th>' . esc_html( Texts::t( 'Versato il' ) ) . '</th></tr></thead><tbody>';
		foreach ( $y['quarters'] as $q ) {
			echo '<tr><td>' . (int) $q['quarter'] . 'º</td><td>' . esc_html( mysql2date( 'd/m/Y', $q['due'] ) ) . '</td><td>';
			if ( $q['in_regime'] && $q['ended'] ) {
				Ui::form_open( 'asem_l398_paid', Ui::url( 'asem-l398', array( 'year' => $year ) ), false, 'asem-inline' );
				echo Ui::hidden( 'year', $year ) . Ui::hidden( 'quarter', $q['quarter'] ) . '<input type="date" name="paid_on" value="' . esc_attr( (string) $q['paid_on'] ) . '" max="' . esc_attr( Db::today() ) . '"> <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
			} else {
				echo '<span class="description">' . esc_html( $q['in_regime'] ? Texts::t( 'trimestre in corso' ) : Texts::t( 'fuori dal regime' ) ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		Ui::footer();
	}

	private static function settings_card(): void {
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Impostazioni' ) ) . '</h2>';
		if ( ! Regime398::eligible() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Per la L. 398 serve la partita IVA: inseriscila nei dati dell\'ente.' ) ) . '</p>';
		}
		Ui::form_open( 'asem_l398_settings', Ui::url( 'asem-l398' ) );
		echo '<p><label><input type="checkbox" name="l398_on" value="1"' . checked( ! empty( Settings::get( 'l398_on' ) ), true, false ) . '> <strong>' . esc_html( Texts::t( 'Accendi il prospetto della L. 398' ) ) . '</strong></label>' . ( empty( Settings::get( 'l398_on' ) ) ? ' <span class="description">' . esc_html( Texts::t( 'Spento di partenza.' ) ) . '</span>' : '' ) . '</p>';
		echo '<p>' . esc_html( Texts::t( 'In regime dal' ) ) . ' <input type="date" name="l398_since" value="' . esc_attr( (string) Regime398::since() ) . '"> <span class="description">' . esc_html( Texts::t( 'Data dell\'opzione; vuoto = l\'ente non è in 398.' ) ) . '</span></p>';
		echo '<p>' . esc_html( Texts::t( 'Tipo di provento di ogni voce d\'entrata:' ) ) . '</p><table class="form-table">';
		$opts = array( '' => Texts::t( 'Non è un provento 398' ) ) + Regime398::kind_labels();
		foreach ( Regime398::categories() as $c ) {
			echo '<tr><th>' . esc_html( $c['name'] ) . '</th><td><select name="kinds[' . (int) $c['id'] . ']">' . wp_kses( Ui::options( $opts, (string) $c['kind'] ), \AssociazioneSemplice\Html::allowed() ) . '</select></td></tr>';
		}
		echo '</table><p class="description">' . esc_html( Texts::t( 'Limite e soglie degli avvisi si cambiano nelle Regole fiscali.' ) ) . '</p><p><button class="button button-primary">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';
	}

	/** CSV del prospetto dell'anno per il commercialista (admin-post asem_l398_csv). */
	public static function register(): void {
		add_action( 'admin_post_asem_l398_csv', array( __CLASS__, 'csv' ) );
	}

	public static function csv(): void {
		if ( ! current_user_can( Plugin::CAP_OPS ) || ! Regime398::enabled() ) {
			wp_die( esc_html( Texts::t( 'Il prospetto della L. 398 è spento' ) ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'asem_l398_csv' );
		$year = isset( $_GET['year'] ) ? absint( wp_unslash( $_GET['year'] ) ) : 0;
		$y    = Regime398::year( $year ? $year : (int) substr( Db::today(), 0, 4 ) );
		$cols = array( array( 'label' => 'mese' ) );
		foreach ( Regime398::kind_labels() as $l ) {
			$cols[] = array( 'label' => $l );
		}
		$cols = array_merge( $cols, array( array( 'label' => 'IVA' ), array( 'label' => 'progressivo' ), array( 'label' => 'in regime' ) ) );
		$rows = array();
		foreach ( $y['months'] as $m ) {
			$r = array( $m['month'] );
			foreach ( array_keys( Regime398::kind_labels() ) as $k ) {
				$r[] = Money::plain( (int) ( $m['kinds'][ $k ]['taxable'] ?? 0 ) );
			}
			$rows[] = array_merge( $r, array( Money::plain( $m['vat'] ), Money::plain( $m['cumulative'] ), $m['in_regime'] ? 'si' : 'no' ) );
		}
		\AssociazioneSemplice\Audit::log( 'export.l398', 'settings', null, array( 'year' => $y['year'] ) );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="legge-398-' . (int) $y['year'] . '.csv"' );
		\AssociazioneSemplice\Download::csv( \AssociazioneSemplice\Docs::csv( $cols, $rows ) );
		exit;
	}
}
