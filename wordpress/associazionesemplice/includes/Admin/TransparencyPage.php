<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Texts;
use AssociazioneSemplice\Transparency;

defined( 'ABSPATH' ) || exit;

/** Trasparenza dei contributi pubblici (L. 124/2017): voci d'entrata, totale per anno solare, soglia, scadenza e pubblicazione segnata. */
final class TransparencyPage {

	public static function render(): void {
		Ui::header( Texts::t( 'Trasparenza dei contributi pubblici' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'Da far controllare al commercialista: la soglia, il conteggio per cassa nell\'anno solare e cosa pubblicare. Il programma ricorda soltanto la scadenza.' ) ) . '</p></div>';
		$admin = current_user_can( Plugin::CAP );
		if ( $admin ) {
			self::settings_card();
		}
		if ( ! Transparency::enabled() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'La trasparenza è spenta' ) . ( $admin ? '.' : ': la accende un amministratore.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		$cur  = (int) substr( Db::today(), 0, 4 );
		$year = isset( $_GET['year'] ) ? max( 2000, min( $cur, absint( wp_unslash( $_GET['year'] ) ) ) ) : $cur - 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		$y    = Transparency::year( $year );
		$alert = Transparency::alert();
		if ( $alert ) {
			echo '<div class="notice ' . ( $alert['late'] ? 'notice-error' : 'notice-warning' ) . ' inline"><p>' . esc_html( $alert['text'] ) . '</p></div>';
		}
		echo '<form method="get"><input type="hidden" name="page" value="asem-transparency"><p>' . esc_html( Texts::t( 'Anno solare' ) ) . ' <input type="number" name="year" min="2000" max="' . (int) $cur . '" value="' . (int) $year . '" style="width:6em"> <button class="button">' . esc_html( Texts::t( 'Mostra' ) ) . '</button></p></form>';
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Contributi pubblici del {anno}', array( 'anno' => $year ) ) ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><th>' . esc_html( Texts::t( 'Descrizione' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Importo' ) ) . '</th></tr></thead><tbody>';
		if ( ! $y['rows'] ) {
			echo '<tr><td colspan="3">' . esc_html( Texts::t( 'Nessun incasso nelle voci dei contributi pubblici.' ) ) . '</td></tr>';
		}
		foreach ( $y['rows'] as $r ) {
			echo '<tr><td>' . esc_html( mysql2date( 'd/m/Y', $r['date'] ) ) . '</td><td>' . esc_html( $r['description'] ) . '</td><td style="text-align:right">' . esc_html( Money::format( $r['amount'] ) ) . '</td></tr>';
		}
		echo '</tbody><tfoot><tr><th colspan="2">' . esc_html( Texts::t( 'Totale' ) ) . '</th><th style="text-align:right">' . esc_html( Money::format( $y['total'] ) ) . '</th></tr></tfoot></table>';
		echo '<p>' . esc_html( Texts::t( 'Soglia' ) ) . ': ' . esc_html( FiscalRules::show( FiscalRules::TRANSP_THRESHOLD, $y['threshold'] ) ) . ' · '
			. esc_html( $y['must_publish'] ? Texts::t( 'Da pubblicare entro il {data}.', array( 'data' => mysql2date( 'd/m/Y', $y['due'] ) ) ) : Texts::t( 'Sotto la soglia: nessuna pubblicazione obbligatoria.' ) ) . '</p>';
		Ui::form_open( 'asem_transparency_published', Ui::url( 'asem-transparency', array( 'year' => $year ) ) );
		echo Ui::hidden( 'year', $year ) . '<p>' . esc_html( Texts::t( 'Pubblicato sul sito il' ) ) . ' <input type="date" name="published_on" value="' . esc_attr( (string) $y['published_on'] ) . '" max="' . esc_attr( Db::today() ) . '"> <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button> <span class="description">' . esc_html( Texts::t( 'Vuoto = non ancora pubblicato.' ) ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		Ui::form_close();
		echo '</div>';
		Ui::footer();
	}

	private static function settings_card(): void {
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Impostazioni' ) ) . '</h2>';
		Ui::form_open( 'asem_transparency_settings', Ui::url( 'asem-transparency' ) );
		echo '<p><label><input type="checkbox" name="transparency_on" value="1"' . checked( ! empty( Settings::get( 'transparency_on' ) ), true, false ) . '> <strong>' . esc_html( Texts::t( 'Accendi il promemoria della trasparenza' ) ) . '</strong></label>' . ( empty( Settings::get( 'transparency_on' ) ) ? ' <span class="description">' . esc_html( Texts::t( 'Spento di partenza.' ) ) . '</span>' : '' ) . '</p>';
		echo '<p>' . esc_html( Texts::t( 'Voci d\'entrata dei contributi pubblici (da pubbliche amministrazioni):' ) ) . '</p>';
		$cats = Transparency::categories();
		if ( ! $cats ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Nessuna voce d\'entrata.' ) ) . '</p>';
		}
		foreach ( $cats as $c ) {
			echo '<label style="display:block"><input type="checkbox" name="categories[]" value="' . (int) $c['id'] . '"' . checked( $c['public'], true, false ) . '> ' . esc_html( $c['name'] ) . '</label>';
		}
		echo '<p class="description">' . esc_html( Texts::t( 'Soglia e scadenza si cambiano nelle Regole fiscali.' ) ) . ' <a href="' . esc_url( Ui::url( 'asem-fiscal-rules' ) ) . '">' . esc_html( Texts::t( 'Regole fiscali' ) ) . ' →</a></p><p><button class="button button-primary">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';
	}
}
