<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Texts;
use AssociazioneSemplice\VatRegisters;

defined( 'ABSPATH' ) || exit;

/** Registri IVA (vendite, corrispettivi, acquisti) e riepilogo periodico per il commercialista. */
final class VatRegistersPage {

	public static function render(): void {
		Ui::header( Texts::t( 'Registri IVA' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'Da far controllare al commercialista prima di usarli. I registri si leggono dalla prima nota; il riepilogo del periodo è indicativo: la liquidazione definitiva, gli interessi, l\'acconto e la dichiarazione li fa il commercialista.' ) ) . '</p></div>';
		$admin = current_user_can( Plugin::CAP );
		if ( $admin ) {
			Ui::form_open( 'asem_vat_registers_on', Ui::url( 'asem-vat-registers' ) );
			echo '<p><label><input type="checkbox" name="vat_registers_on" value="1"' . checked( ! empty( Settings::get( 'vat_registers_on' ) ), true, false ) . '> <strong>' . esc_html( Texts::t( 'Usa i registri IVA' ) ) . '</strong></label>' . ( ! VatRegisters::enabled() ? ' <span class="description">' . esc_html( Texts::t( 'Spenti di partenza; serve la partita IVA nei dati dell\'ente.' ) ) . '</span>' : '' ) . ' <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
			Ui::form_close();
		}
		if ( ! VatRegisters::enabled() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'I registri IVA sono spenti' ) . ( $admin ? '.' : ': li accende un amministratore.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		foreach ( VatRegisters::alerts() as $a ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $a ) . '</p></div>';
		}
		$cur  = (int) substr( Db::today(), 0, 4 );
		$year = isset( $_GET['year'] ) ? max( 2000, min( $cur, absint( wp_unslash( $_GET['year'] ) ) ) ) : $cur; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		$y    = VatRegisters::year( $year );
		echo '<form method="get"><input type="hidden" name="page" value="asem-vat-registers"><p>' . esc_html( Texts::t( 'Anno solare' ) ) . ' <input type="number" name="year" min="2000" max="' . (int) $cur . '" value="' . (int) $year . '" style="width:6em"> <button class="button">' . esc_html( Texts::t( 'Mostra' ) ) . '</button> '
			. '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=asem_vat_registers_csv&year=' . $year ), 'asem_vat_registers_csv' ) ) . '">' . esc_html( Texts::t( 'Esporta CSV' ) ) . '</a></p></form>';

		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Impostazioni del {anno}', array( 'anno' => $year ) ) ) . '</h2>';
		Ui::form_open( 'asem_vat_year_save', Ui::url( 'asem-vat-registers', array( 'year' => $year ) ) );
		echo Ui::hidden( 'year', $year ) . '<p>' . esc_html( Texts::t( 'Periodicità' ) ) . ' <select name="regime">' . wp_kses( Ui::options( array( VatRegisters::MONTHLY => Texts::t( 'Mensile' ), VatRegisters::QUARTERLY => Texts::t( 'Trimestrale' ) ), $y['regime'] ), \AssociazioneSemplice\Html::allowed() ) . '</select> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			. esc_html( Texts::t( 'credito di partenza €' ) ) . ' <input type="text" name="opening" inputmode="decimal" size="10" value="' . esc_attr( Money::plain( $y['opening'] ) ) . '"> '
			. esc_html( Texts::t( 'pro-rata %' ) ) . ' <input type="text" name="prorata" inputmode="decimal" size="6" value="' . esc_attr( null === $y['prorata'] ? '' : rtrim( rtrim( number_format( $y['prorata'] / 100, 2, '.', '' ), '0' ), '.' ) ) . '" placeholder="' . esc_attr( Texts::t( 'nessuno' ) ) . '"> <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';

		$rows = VatRegisters::settlements( $year );
		$st   = array( VatRegisters::CLOSED => Texts::t( 'Chiusa' ), VatRegisters::TO_CLOSE => Texts::t( 'Da chiudere' ), VatRegisters::RUNNING => Texts::t( 'In corso' ), VatRegisters::FUTURE => Texts::t( 'Futura' ), VatRegisters::UNUSED => Texts::t( 'Nessun movimento con IVA' ) );
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Riepilogo per periodo' ) ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Periodo' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'IVA vendite' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'IVA corrispettivi' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'IVA acquisti detraibile' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Credito dal periodo prima' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Saldo indicativo' ) ) . '</th><th>' . esc_html( Texts::t( 'Scadenza' ) ) . '</th><th>' . esc_html( Texts::t( 'Stato' ) ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$s = $r['settlement'];
			echo '<tr><td><a href="' . esc_url( Ui::url( 'asem-vat-registers', array( 'year' => $year, 'period' => $r['period']['key'] ) ) ) . '">' . esc_html( $r['period']['label'] ) . '</a></td>';
			foreach ( array( 'sales', 'fees', 'purchases' ) as $k ) {
				echo '<td style="text-align:right">' . esc_html( Money::format( $r['totals'][ $k ] ) ) . '</td>';
			}
			echo '<td style="text-align:right">' . ( $s ? esc_html( Money::format( $s['carried_in'] ) ) : '' ) . '</td><td style="text-align:right">' . ( $s ? esc_html( $s['payable'] > 0 ? Money::format( $s['payable'] ) . ' ' . Texts::t( 'a debito' ) : Money::format( $s['carried_out'] ) . ' ' . Texts::t( 'a credito' ) ) : '' ) . '</td>'
				. '<td>' . esc_html( mysql2date( 'd/m/Y', $r['period']['due'] ) ) . '</td><td>' . esc_html( $st[ $r['status'] ] ) . ( $r['changed'] ? ' <span class="asem-warn">' . esc_html( Texts::t( '(prima nota cambiata dopo la chiusura)' ) ) . '</span>' : '' ) . '</td><td>';
			if ( VatRegisters::TO_CLOSE === $r['status'] ) {
				Ui::form_open( 'asem_vat_close', Ui::url( 'asem-vat-registers', array( 'year' => $year ) ), false, 'asem-inline' );
				echo Ui::hidden( 'year', $year ) . Ui::hidden( 'period', $r['period']['key'] ) . '<button class="button">' . esc_html( Texts::t( 'Chiudi' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
			} elseif ( VatRegisters::CLOSED === $r['status'] ) {
				Ui::form_open( 'asem_vat_paid', Ui::url( 'asem-vat-registers', array( 'year' => $year ) ), false, 'asem-inline' );
				echo Ui::hidden( 'year', $year ) . Ui::hidden( 'period', $r['period']['key'] ) . esc_html( Texts::t( 'versato il' ) ) . ' <input type="date" name="paid_on" value="' . esc_attr( (string) $r['paid_on'] ) . '" max="' . esc_attr( Db::today() ) . '"> <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
				Ui::form_open( 'asem_vat_reopen', Ui::url( 'asem-vat-registers', array( 'year' => $year ) ), false, 'asem-inline' );
				echo Ui::hidden( 'year', $year ) . Ui::hidden( 'period', $r['period']['key'] ) . ' <button class="button-link" data-confirm="' . esc_attr( Texts::t( 'Riaprire questa liquidazione? Si riapre solo l\'ultima chiusa.' ) ) . '">' . esc_html( Texts::t( 'riapri' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		$period = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		foreach ( $rows as $r ) {
			if ( $r['period']['key'] === $period ) {
				self::registers( $r['period'], $y['prorata'] );
			}
		}
		Ui::footer();
	}

	private static function registers( array $p, ?int $prorata ): void {
		$regs   = VatRegisters::registers( $p['from'], $p['to'], $prorata );
		$titles = array( 'sales' => Texts::t( 'Registro delle fatture emesse' ), 'fees' => Texts::t( 'Registro dei corrispettivi' ), 'purchases' => Texts::t( 'Registro degli acquisti' ) );
		foreach ( $titles as $k => $title ) {
			echo '<div class="asem-card"><h2>' . esc_html( $title . ' — ' . $p['label'] ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><th>' . esc_html( Texts::t( 'Riferimento' ) ) . '</th><th>' . esc_html( Texts::t( 'Descrizione' ) ) . '</th><th>' . esc_html( Texts::t( 'Aliquota' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Imponibile' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'IVA' ) ) . '</th>' . ( 'purchases' === $k ? '<th style="text-align:right">' . esc_html( Texts::t( 'Detraibile' ) ) . '</th>' : '' ) . '<th style="text-align:right">' . esc_html( Texts::t( 'Totale' ) ) . '</th></tr></thead><tbody>';
			if ( ! $regs[ $k ] ) {
				echo '<tr><td colspan="8">' . esc_html( Texts::t( 'Nessuna riga.' ) ) . '</td></tr>';
			}
			foreach ( array_merge( $regs[ $k ], array() ) as $l ) {
				self::line( $l, 'purchases' === $k, mysql2date( 'd/m/Y', $l['date'] ), $l['ref'], $l['description'] . ( $l['credit_note'] ? ' ' . Texts::t( '(nota di credito)' ) : '' ) );
			}
			foreach ( VatRegisters::by_rate( $regs[ $k ] ) as $l ) {
				self::line( $l, 'purchases' === $k, '', '', Texts::t( 'Totale aliquota' ), true );
			}
			echo '</tbody></table></div>';
		}
		$reverse = \AssociazioneSemplice\ExpenseVat::reverse_charges( $p['from'], $p['to'] );
		if ( $reverse ) {
			echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Reverse charge' ) . ' — ' . $p['label'] ) . '</h2><p class="description">' . esc_html( Texts::t( 'La prima nota non ha l\'IVA di queste spese e il riepilogo non le conta: la integra il commercialista.' ) ) . '</p><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><th>' . esc_html( Texts::t( 'Riferimento' ) ) . '</th><th>' . esc_html( Texts::t( 'Descrizione' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Totale' ) ) . '</th></tr></thead><tbody>';
			foreach ( $reverse as $l ) {
				echo '<tr><td>' . esc_html( mysql2date( 'd/m/Y', $l['date'] ) ) . '</td><td>' . esc_html( $l['ref'] ) . '</td><td>' . esc_html( $l['description'] ) . '</td><td style="text-align:right">' . esc_html( Money::format( $l['total'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
	}

	private static function line( array $l, bool $purchase, string $date, string $ref, string $desc, bool $bold = false ): void {
		$c = static function ( int $v ) use ( $bold ): string {
			return '<td style="text-align:right">' . ( $bold ? '<strong>' : '' ) . esc_html( Money::format( $v ) ) . ( $bold ? '</strong>' : '' ) . '</td>';
		};
		echo '<tr><td>' . esc_html( $date ) . '</td><td>' . esc_html( $ref ) . '</td><td>' . esc_html( $desc ) . '</td><td>' . (int) $l['rate'] . '%</td>' . $c( $l['taxable'] ) . $c( $l['vat'] ) . ( $purchase ? $c( $l['deductible'] ) : '' ) . $c( $l['total'] ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- celle già protette
	}

	/** CSV dei tre registri dell'anno (admin-post asem_vat_registers_csv). */
	public static function register(): void {
		add_action( 'admin_post_asem_vat_registers_csv', array( __CLASS__, 'csv' ) );
	}

	public static function csv(): void {
		if ( ! current_user_can( Plugin::CAP_OPS ) || ! VatRegisters::enabled() ) {
			wp_die( esc_html( Texts::t( 'I registri IVA sono spenti' ) ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'asem_vat_registers_csv' );
		$year = isset( $_GET['year'] ) ? absint( wp_unslash( $_GET['year'] ) ) : (int) substr( Db::today(), 0, 4 );
		$regs = VatRegisters::registers( $year . '-01-01', $year . '-12-31', VatRegisters::year( $year )['prorata'] );
		$cols = array();
		foreach ( array( 'registro', 'data', 'riferimento', 'descrizione', 'aliquota', 'imponibile', 'iva', 'detraibile', 'totale', 'nota di credito' ) as $l ) {
			$cols[] = array( 'label' => $l );
		}
		$rows = array();
		foreach ( array( 'sales' => 'vendite', 'fees' => 'corrispettivi', 'purchases' => 'acquisti' ) as $k => $name ) {
			foreach ( $regs[ $k ] as $l ) {
				$rows[] = array( $name, $l['date'], $l['ref'], $l['description'], $l['rate'], Money::plain( $l['taxable'] ), Money::plain( $l['vat'] ), Money::plain( $l['deductible'] ), Money::plain( $l['total'] ), $l['credit_note'] ? 'si' : '' );
			}
		}
		foreach ( \AssociazioneSemplice\ExpenseVat::reverse_charges( $year . '-01-01', $year . '-12-31' ) as $l ) {
			$rows[] = array( 'reverse charge', $l['date'], $l['ref'], $l['description'], '', Money::plain( $l['total'] ), Money::plain( 0 ), Money::plain( 0 ), Money::plain( $l['total'] ), '' );
		}
		\AssociazioneSemplice\Audit::log( 'export.vat_registers', 'settings', null, array( 'year' => $year ) );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="registri-iva-' . (int) $year . '.csv"' );
		\AssociazioneSemplice\Download::csv( \AssociazioneSemplice\Docs::csv( $cols, $rows ) );
		exit;
	}
}
