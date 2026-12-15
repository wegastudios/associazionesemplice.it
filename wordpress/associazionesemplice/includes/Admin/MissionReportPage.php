<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\MissionReport;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Relazione di missione (Mod. C): un testo per ogni punto del modello, per anno fiscale; l'anno chiuso si legge soltanto. */
final class MissionReportPage {

	public static function render(): void {
		Ui::header( Texts::t( 'Relazione di missione' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'Da far controllare al commercialista: titoli e ordine dei punti seguono il Mod. C del D.M. 5/3/2020. La relazione serve agli enti del Terzo settore che redigono il bilancio per competenza (sopra la soglia di legge).' ) ) . '</p></div>';
		$admin = current_user_can( Plugin::CAP );
		if ( $admin ) {
			Ui::form_open( 'asem_mission_settings', Ui::url( 'asem-mission' ) );
			echo '<p><label><input type="checkbox" name="mission_report_on" value="1"' . checked( ! empty( Settings::get( 'mission_report_on' ) ), true, false ) . '> <strong>' . esc_html( Texts::t( 'Usa la relazione di missione' ) ) . '</strong></label>' . ( empty( Settings::get( 'mission_report_on' ) ) ? ' <span class="description">' . esc_html( Texts::t( 'Spenta di partenza.' ) ) . '</span>' : '' ) . ' <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
			Ui::form_close();
		}
		if ( ! MissionReport::enabled() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'La relazione di missione è spenta' ) . ( $admin ? '.' : ': la accende un amministratore.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		$years = array_map( 'intval', array_column( FiscalYears::all(), 'year' ) );
		$cur   = FiscalYears::current();
		if ( ! in_array( $cur, $years, true ) ) {
			array_unshift( $years, $cur );
		}
		$year = isset( $_GET['year'] ) ? absint( wp_unslash( $_GET['year'] ) ) : ( $years[1] ?? $cur ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura; di partenza l'anno appena finito
		if ( ! in_array( $year, $years, true ) ) {
			$year = $cur;
		}
		echo '<form method="get"><input type="hidden" name="page" value="asem-mission"><p>' . esc_html( Texts::t( 'Anno fiscale' ) ) . ' <select name="year">';
		foreach ( $years as $y ) {
			echo '<option value="' . (int) $y . '"' . selected( $y, $year, false ) . '>' . esc_html( FiscalYears::label( $y ) ) . '</option>';
		}
		echo '</select> <button class="button">' . esc_html( Texts::t( 'Mostra' ) ) . '</button></p></form>';
		$closed = MissionReport::closed( $year );
		$texts  = MissionReport::texts( $year );
		$filled = count( array_filter( $texts ) );
		echo '<p>' . esc_html( Texts::t( 'Punti scritti: {n} di {tot}.', array( 'n' => $filled, 'tot' => count( MissionReport::SECTIONS ) ) ) ) . ( $closed ? ' <strong>' . esc_html( Texts::t( 'Anno chiuso: la relazione si legge soltanto.' ) ) . '</strong>' : '' ) . '</p>';
		if ( ! $closed ) {
			Ui::form_open( 'asem_mission_save', Ui::url( 'asem-mission', array( 'year' => $year ) ) );
			echo Ui::hidden( 'year', $year ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		}
		foreach ( MissionReport::SECTIONS as $k => $s ) {
			echo '<div class="asem-card"><h3>' . esc_html( Texts::t( $s[0] ) ) . '</h3><p class="description">' . esc_html( Texts::t( $s[1] ) ) . '</p>';
			if ( $closed ) {
				echo '' !== $texts[ $k ] ? '<p style="white-space:pre-wrap">' . esc_html( $texts[ $k ] ) . '</p>' : '<p class="description">' . esc_html( Texts::t( 'Non compilato.' ) ) . '</p>';
			} else {
				echo '<textarea name="texts[' . esc_attr( $k ) . ']" rows="4" class="large-text" maxlength="' . (int) MissionReport::MAX_LENGTH . '">' . esc_textarea( $texts[ $k ] ) . '</textarea>';
			}
			echo '</div>';
		}
		if ( ! $closed ) {
			echo '<p><button class="button button-primary">' . esc_html( Texts::t( 'Salva la relazione' ) ) . '</button></p>';
			Ui::form_close();
		}
		Ui::footer();
	}
}
