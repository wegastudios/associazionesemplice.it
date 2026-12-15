<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\Html;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\SportFlatRefunds;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Registro dei rimborsi forfettari ai volontari sportivi: righe dell'anno, totale del mese per persona contro il tetto. */
final class SportFlatRefundsPage {

	public static function render(): void {
		Ui::header( Texts::t( 'Rimborsi forfettari ai volontari sportivi' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'Da far controllare al commercialista: tetto mensile e regole del D.Lgs. 36/2021 art. 29. È un registro: i rimborsi non entrano in prima nota da soli e oltre il tetto il programma avvisa, non blocca.' ) ) . '</p></div>';
		$admin = current_user_can( Plugin::CAP );
		if ( $admin ) {
			Ui::form_open( 'asem_sport_flat_on', Ui::url( 'asem-sport-flat' ) );
			echo '<p><label><input type="checkbox" name="sport_flat_on" value="1"' . checked( ! empty( Settings::get( 'sport_flat_on' ) ), true, false ) . '> <strong>' . esc_html( Texts::t( 'Usa il registro dei rimborsi forfettari' ) ) . '</strong></label>' . ( empty( Settings::get( 'sport_flat_on' ) ) ? ' <span class="description">' . esc_html( Texts::t( 'Spento di partenza.' ) ) . '</span>' : '' ) . ' <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
			Ui::form_close();
		}
		if ( ! SportFlatRefunds::enabled() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Il registro dei rimborsi forfettari è spento' ) . ( $admin ? '.' : ': lo accende un amministratore.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		$cur  = (int) substr( Db::today(), 0, 4 );
		$year = isset( $_GET['year'] ) ? max( 2000, min( $cur, absint( wp_unslash( $_GET['year'] ) ) ) ) : $cur; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		echo '<p>' . esc_html( Texts::t( 'Tetto mensile per persona: {tetto}.', array( 'tetto' => Money::format( FiscalRules::int( FiscalRules::SPORT_FLAT ) ) ) ) ) . ' <a href="' . esc_url( Ui::url( 'asem-fiscal-rules' ) ) . '">' . esc_html( Texts::t( 'Regole fiscali' ) ) . ' →</a></p>';
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Nuovo rimborso' ) ) . '</h2>';
		Ui::form_open( 'asem_sport_flat_add', Ui::url( 'asem-sport-flat', array( 'year' => $year ) ) );
		echo wp_kses(
			'<table class="form-table"><tr><th>' . esc_html( Texts::t( 'Volontario' ) ) . '</th><td>' . Ui::person_select( 'person_id', Plugin::people()->search_light(), null, null, '', true ) . '</td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><td><input type="date" name="paid_on" value="' . esc_attr( Db::today() ) . '" required></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Evento' ) ) . '</th><td><input type="text" name="event" class="regular-text" maxlength="120" required></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Delibera' ) ) . '</th><td><input type="text" name="resolution" class="regular-text" maxlength="120" placeholder="' . esc_attr( Texts::t( 'per esempio: consiglio del 10/01' ) ) . '"></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Importo €' ) ) . '</th><td><input type="text" name="amount" inputmode="decimal" size="10" required></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Note' ) ) . '</th><td><input type="text" name="notes" class="regular-text" maxlength="255"></td></tr></table>'
			. '<p><button class="button button-primary">' . esc_html( Texts::t( 'Registra' ) ) . '</button></p>',
			Html::allowed()
		);
		Ui::form_close();
		echo '</div><form method="get"><input type="hidden" name="page" value="asem-sport-flat"><p>' . esc_html( Texts::t( 'Anno' ) ) . ' <input type="number" name="year" min="2000" max="' . (int) $cur . '" value="' . (int) $year . '" style="width:6em"> <button class="button">' . esc_html( Texts::t( 'Mostra' ) ) . '</button></p></form>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><th>' . esc_html( Texts::t( 'Volontario' ) ) . '</th><th>' . esc_html( Texts::t( 'Evento' ) ) . '</th><th>' . esc_html( Texts::t( 'Delibera' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Importo' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Totale del mese' ) ) . '</th><th></th></tr></thead><tbody>';
		$rows = SportFlatRefunds::rows( $year );
		if ( ! $rows ) {
			echo '<tr><td colspan="7">' . esc_html( Texts::t( 'Nessun rimborso registrato.' ) ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( mysql2date( 'd/m/Y', $r['paid_on'] ) ) . '</td><td>' . esc_html( $r['person'] ) . '</td><td>' . esc_html( $r['event'] ) . ( '' !== $r['notes'] ? '<br><span class="description">' . esc_html( $r['notes'] ) . '</span>' : '' ) . '</td><td>' . esc_html( $r['resolution'] ) . '</td><td style="text-align:right">' . esc_html( Money::format( $r['cents'] ) ) . '</td>'
				. '<td style="text-align:right">' . ( $r['over_cap'] ? '<strong class="asem-neg">' . esc_html( Money::format( $r['month_cents'] ) . ' ' . Texts::t( 'oltre il tetto di {tetto}', array( 'tetto' => Money::format( $r['cap_cents'] ) ) ) ) . '</strong>' : esc_html( Money::format( $r['month_cents'] ) ) ) . '</td><td>';
			Ui::form_open( 'asem_sport_flat_delete', Ui::url( 'asem-sport-flat', array( 'year' => $year ) ), false, 'asem-inline' );
			echo Ui::hidden( 'id', $r['id'] ) . '<button class="button-link-delete" data-confirm="' . esc_attr( Texts::t( 'Eliminare questo rimborso?' ) ) . '">' . esc_html( Texts::t( 'elimina' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			Ui::form_close();
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		Ui::footer();
	}
}
