<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\Html;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\SportWork;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Lavoro sportivo: rapporti con la comunicazione da fare, compensi con soglie e ritenuta, altri incarichi dichiarati, riepilogo dell'anno. */
final class SportWorkPage {

	public static function render(): void {
		Ui::header( Texts::t( 'Lavoro sportivo' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'Da far controllare al consulente del lavoro e al commercialista prima di usarlo: soglie, ritenuta e scadenze del D.Lgs. 36/2021. Il programma calcola la base dei contributi, non le aliquote INPS; i compensi non entrano in prima nota da soli.' ) ) . '</p></div>';
		$admin = current_user_can( Plugin::CAP );
		if ( $admin ) {
			Ui::form_open( 'asem_sport_work_on', Ui::url( 'asem-sport-work' ) );
			echo '<p><label><input type="checkbox" name="sport_work_on" value="1"' . checked( ! empty( Settings::get( 'sport_work_on' ) ), true, false ) . '> <strong>' . esc_html( Texts::t( 'Usa il lavoro sportivo' ) ) . '</strong></label>' . ( empty( Settings::get( 'sport_work_on' ) ) ? ' <span class="description">' . esc_html( Texts::t( 'Spento di partenza.' ) ) . '</span>' : '' ) . ' <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
			Ui::form_close();
		}
		if ( ! SportWork::enabled() ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Il lavoro sportivo è spento' ) . ( $admin ? '.' : ': lo accende un amministratore.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		$cur  = (int) substr( Db::today(), 0, 4 );
		$year = isset( $_GET['year'] ) ? max( 2000, min( $cur, absint( wp_unslash( $_GET['year'] ) ) ) ) : $cur; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		$url  = Ui::url( 'asem-sport-work', array( 'year' => $year ) );
		echo '<p>' . esc_html(
			Texts::t(
				'Senza contributi fino a {contributi} l\'anno, fuori dal reddito fino a {reddito}, ritenuta del {ritenuta} sulla parte oltre. I limiti si sommano su tutti gli incarichi sportivi: registra quanto dichiarato dal collaboratore per gli altri.',
				array( 'contributi' => Money::format( FiscalRules::int( FiscalRules::SPORT_CONTRIB ) ), 'reddito' => Money::format( FiscalRules::int( FiscalRules::SPORT_TAX ) ), 'ritenuta' => FiscalRules::percent( FiscalRules::int( FiscalRules::SPORT_WITHHOLDING ) ) . '%' )
			)
		) . ' <a href="' . esc_url( Ui::url( 'asem-fiscal-rules' ) ) . '">' . esc_html( Texts::t( 'Regole fiscali' ) ) . ' →</a></p>';
		$people = Plugin::people()->search_light();

		// Rapporti.
		echo '<h2>' . esc_html( Texts::t( 'Rapporti' ) ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Collaboratore' ) ) . '</th><th>' . esc_html( Texts::t( 'Rapporto' ) ) . '</th><th>' . esc_html( Texts::t( 'Dal' ) ) . '</th><th>' . esc_html( Texts::t( 'Comunicazione RASD' ) ) . '</th><th></th></tr></thead><tbody>';
		$contracts = SportWork::contracts();
		if ( ! $contracts ) {
			echo '<tr><td colspan="5">' . esc_html( Texts::t( 'Nessun rapporto registrato.' ) ) . '</td></tr>';
		}
		foreach ( $contracts as $c ) {
			$role = SportWork::roles()[ $c['role'] ] ?? $c['role'];
			echo '<tr><td>' . esc_html( $c['person'] ) . '</td><td>' . esc_html( ( SportWork::kinds()[ $c['kind'] ] ?? $c['kind'] ) . ' · ' . $role . ( '' !== $c['role_detail'] ? ' (' . $c['role_detail'] . ')' : '' ) ) . ( '' !== $c['fee_note'] ? '<br><span class="description">' . esc_html( $c['fee_note'] ) . '</span>' : '' ) . '</td>'
				. '<td>' . esc_html( mysql2date( 'd/m/Y', $c['starts_on'] ) . ( $c['ends_on'] ? ' – ' . mysql2date( 'd/m/Y', $c['ends_on'] ) : '' ) ) . '</td><td>';
			if ( 'done' === $c['comm_status'] ) {
				echo esc_html( Texts::t( 'fatta il {data}', array( 'data' => mysql2date( 'd/m/Y', $c['communicated_on'] ) ) ) );
			} else {
				echo '<span class="' . ( 'overdue' === $c['comm_status'] ? 'asem-neg' : '' ) . '">' . esc_html( Texts::t( 'entro il {data}', array( 'data' => mysql2date( 'd/m/Y', $c['due_on'] ) ) ) . ( 'overdue' === $c['comm_status'] ? ' · ' . Texts::t( 'in ritardo' ) : '' ) ) . '</span>';
				Ui::form_open( 'asem_sport_work_communicated', $url, false, 'asem-inline' );
				echo Ui::hidden( 'id', (string) $c['id'] ) . ' <input type="date" name="on" value="' . esc_attr( Db::today() ) . '" required> <button class="button button-small">' . esc_html( Texts::t( 'Segna fatta' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
			}
			echo '</td><td>';
			Ui::form_open( 'asem_sport_work_contract_delete', $url, false, 'asem-inline' );
			echo Ui::hidden( 'id', (string) $c['id'] ) . '<button class="button-link-delete" data-confirm="' . esc_attr( Texts::t( 'Eliminare questo rapporto?' ) ) . '">' . esc_html( Texts::t( 'elimina' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			Ui::form_close();
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$kinds = '';
		foreach ( SportWork::kinds() as $k => $l ) {
			$kinds .= '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		$roles = '';
		foreach ( SportWork::roles() as $k => $l ) {
			$roles .= '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		echo '<details class="asem-card"><summary><strong>' . esc_html( Texts::t( 'Nuovo rapporto' ) ) . '</strong></summary>';
		Ui::form_open( 'asem_sport_work_contract', $url );
		echo wp_kses(
			'<table class="form-table"><tr><th>' . esc_html( Texts::t( 'Collaboratore' ) ) . '</th><td>' . Ui::person_select( 'person_id', $people, null, null, '', true ) . '</td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Tipo di rapporto' ) ) . '</th><td><select name="kind">' . $kinds . '</select></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Figura' ) ) . '</th><td><select name="role">' . $roles . '</select> <input type="text" name="role_detail" maxlength="120" placeholder="' . esc_attr( Texts::t( 'dettaglio, facoltativo' ) ) . '"></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Inizio' ) ) . '</th><td><input type="date" name="starts_on" value="' . esc_attr( Db::today() ) . '" required> ' . esc_html( Texts::t( 'fine' ) ) . ' <input type="date" name="ends_on"></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Compenso pattuito' ) ) . '</th><td><input type="text" name="fee_note" class="regular-text" maxlength="255" placeholder="' . esc_attr( Texts::t( 'per esempio: 300 € al mese' ) ) . '"></td></tr></table>'
			. '<p><button class="button button-primary">' . esc_html( Texts::t( 'Registra il rapporto' ) ) . '</button></p>',
			Html::allowed()
		);
		Ui::form_close();
		echo '</details>';

		// Compensi.
		echo '<form method="get"><input type="hidden" name="page" value="asem-sport-work"><h2>' . esc_html( Texts::t( 'Compensi' ) ) . ' <input type="number" name="year" min="2000" max="' . (int) $cur . '" value="' . (int) $year . '" style="width:6em"> <button class="button">' . esc_html( Texts::t( 'Mostra' ) ) . '</button></h2></form>';
		if ( $contracts ) {
			$opts = '';
			foreach ( $contracts as $c ) {
				$opts .= '<option value="' . (int) $c['id'] . '">' . esc_html( $c['person'] . ' · ' . ( SportWork::roles()[ $c['role'] ] ?? $c['role'] ) . ' · ' . mysql2date( 'd/m/Y', $c['starts_on'] ) ) . '</option>';
			}
			Ui::form_open( 'asem_sport_work_payment', $url );
			echo wp_kses( '<p><select name="contract_id">' . $opts . '</select> <input type="date" name="paid_on" value="' . esc_attr( Db::today() ) . '" required> <input type="text" name="amount" inputmode="decimal" size="9" placeholder="' . esc_attr( Texts::t( 'lordo €' ) ) . '" required> <input type="text" name="notes" maxlength="255" placeholder="' . esc_attr( Texts::t( 'note' ) ) . '"> <button class="button button-primary">' . esc_html( Texts::t( 'Registra il compenso' ) ) . '</button></p>', Html::allowed() );
			Ui::form_close();
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Data' ) ) . '</th><th>' . esc_html( Texts::t( 'Collaboratore' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Lordo' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Base contributi' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Imponibile' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Ritenuta' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Netto' ) ) . '</th><th></th></tr></thead><tbody>';
		$pays = SportWork::payments( $year );
		if ( ! $pays ) {
			echo '<tr><td colspan="8">' . esc_html( Texts::t( 'Nessun compenso nell\'anno.' ) ) . '</td></tr>';
		}
		foreach ( $pays as $p ) {
			echo '<tr><td>' . esc_html( mysql2date( 'd/m/Y', $p['paid_on'] ) ) . '</td><td>' . esc_html( $p['person'] . ' · ' . $p['role'] ) . ( '' !== $p['notes'] ? '<br><span class="description">' . esc_html( $p['notes'] ) . '</span>' : '' ) . '</td>';
			foreach ( array( 'gross', 'base', 'taxable', 'withholding', 'net' ) as $k ) {
				echo '<td style="text-align:right">' . esc_html( Money::format( $p[ $k ] ) ) . '</td>';
			}
			echo '<td>';
			Ui::form_open( 'asem_sport_work_payment_delete', $url, false, 'asem-inline' );
			echo Ui::hidden( 'id', (string) $p['id'] ) . '<button class="button-link-delete" data-confirm="' . esc_attr( Texts::t( 'Eliminare questo compenso?' ) ) . '">' . esc_html( Texts::t( 'elimina' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			Ui::form_close();
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		// Riepilogo per persona.
		$bands = array( SportWork::BAND_FREE => Texts::t( 'senza contributi' ), SportWork::BAND_CONTRIBUTIONS => Texts::t( 'con contributi' ), SportWork::BAND_TAXABLE => Texts::t( 'imponibile' ) );
		echo '<h2>' . esc_html( Texts::t( 'Riepilogo {anno}', array( 'anno' => $year ) ) ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html( Texts::t( 'Collaboratore' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Altri incarichi dichiarati' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Compensi qui' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Totale' ) ) . '</th><th>' . esc_html( Texts::t( 'Fascia' ) ) . '</th><th style="text-align:right">' . esc_html( Texts::t( 'Ritenute' ) ) . '</th></tr></thead><tbody>';
		$sum = SportWork::summary( $year );
		if ( ! $sum ) {
			echo '<tr><td colspan="6">' . esc_html( Texts::t( 'Nessun dato nell\'anno.' ) ) . '</td></tr>';
		}
		foreach ( $sum as $s ) {
			echo '<tr><td>' . esc_html( $s['name'] ) . '</td><td style="text-align:right">' . esc_html( Money::format( $s['other'] ) . ( $s['signed_on'] ? ' · ' . Texts::t( 'firmata il {data}', array( 'data' => mysql2date( 'd/m/Y', $s['signed_on'] ) ) ) : '' ) ) . '</td><td style="text-align:right">' . esc_html( Money::format( $s['gross'] ) ) . '</td><td style="text-align:right"><strong>' . esc_html( Money::format( $s['cumulative'] ) ) . '</strong></td><td>' . esc_html( $bands[ $s['band'] ] ) . '</td><td style="text-align:right">' . esc_html( Money::format( $s['withholding'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<details class="asem-card"><summary><strong>' . esc_html( Texts::t( 'Compensi da altri incarichi sportivi (autodichiarazione)' ) ) . '</strong></summary>';
		Ui::form_open( 'asem_sport_work_other', $url );
		echo wp_kses( '<p>' . Ui::person_select( 'person_id', $people, null, null, '', true ) . ' ' . esc_html( Texts::t( 'anno' ) ) . ' <input type="number" name="year" min="2000" max="2100" value="' . (int) $year . '" style="width:6em"> <input type="text" name="amount" inputmode="decimal" size="9" placeholder="' . esc_attr( Texts::t( 'importo €' ) ) . '" required> ' . esc_html( Texts::t( 'firmata il' ) ) . ' <input type="date" name="signed_on" max="' . esc_attr( Db::today() ) . '" required> <button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p><p class="description">' . esc_html( Texts::t( 'Il totale dichiarato sostituisce quello già salvato per lo stesso anno. Ricalcola le fasce di tutti i compensi dell\'anno.' ) ) . '</p>', Html::allowed() );
		Ui::form_close();
		echo '</details>';
		Ui::footer();
	}
}
