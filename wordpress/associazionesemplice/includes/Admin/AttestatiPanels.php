<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\AttestatoRules;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\Employees;
use AssociazioneSemplice\EmployeeRules;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Signatures;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/**
 * Attestati di partecipazione (Associazione Semplice Pro) nelle pagine del pannello: riquadro nella scheda del corso o dell'evento, modello del testo
 * e firma del presidente nelle impostazioni, firma nella scheda della persona. Si avvia da {@see ProMenu::register()}; i gestori dei moduli sono in
 * {@see SignatureActions}.
 */
final class AttestatiPanels {

	public static function register(): void {
		add_filter( 'asem_activity_form_rows', array( __CLASS__, 'activity_form_rows' ), 30, 2 );
		add_filter( 'asem_activity_saved', array( __CLASS__, 'activity_saved' ), 30, 3 );
		add_action( 'asem_comms_sections', array( __CLASS__, 'comms_sections' ), 20 );
		add_filter( 'asem_comms_settings', array( __CLASS__, 'comms_settings' ), 20, 2 );
		add_action( 'asem_person_receipts', array( __CLASS__, 'person_panel' ), 50 );
	}

	// ---------- Scheda del corso o dell'evento ----------

	public static function activity_form_rows( array $rows, ?int $activity_id ): array {
		if ( Edition::has( 'attestati' ) ) {
			$rows[] = self::activity_row( $activity_id );
		}
		return $rows;
	}

	/** Salvato un corso o un evento: le impostazioni dell'attestato (il campo nascosto dice che il riquadro c'era nel modulo). */
	public static function activity_saved( array $notes, int $activity_id, array $p ): array {
		if ( ! Edition::has( 'attestati' ) || empty( $p['attestato_present'] ) ) {
			return $notes;
		}
		$on = ! empty( $p['attestato_on'] );
		if ( ! $on && ! self::has_row( $activity_id ) ) {
			return $notes; // un'attività che non l'ha mai voluto non ha bisogno di una riga
		}
		Attestati::set_settings(
			$activity_id,
			array(
				'enabled'          => $on ? 1 : 0,
				'signers'          => (string) ( $p['attestato_signers'] ?? '' ),
				'signer_person_id' => (int) ( $p['attestato_signer_person_id'] ?? 0 ),
				'min_pct'          => $p['attestato_min_pct'] ?? AttestatoRules::DEFAULT_MIN_PCT,
				'custom_text'      => (string) ( $p['attestato_text'] ?? '' ),
			)
		);
		return $notes;
	}

	private static function has_row( int $activity_id ): bool {
		$db = Db::db();
		return (bool) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( Attestati::TABLE_ACTIVITIES ) . ' WHERE activity_id = %d', $activity_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
	}

	/** Riga del modulo di un'attività: «Attestato di partecipazione». */
	public static function activity_row( ?int $activity_id ): string {
		$s = $activity_id ? Attestati::settings( $activity_id ) : AttestatoRules::defaults();
		$a = $activity_id ? Plugin::activities()->get( $activity_id ) : null;
		$h = '<tr><th>' . esc_html( Texts::t( 'Attestato di partecipazione' ) ) . '</th><td>'
			. '<input type="hidden" name="attestato_present" value="1">'
			. '<label><input type="checkbox" name="attestato_on" value="1"' . checked( ! empty( $s['enabled'] ), true, false ) . '> ' . esc_html( Texts::t( 'Rilascia l\'attestato' ) ) . '</label>'
			. '<p class="description">' . esc_html( Texts::t( 'Chi ha abbastanza presenze nel registro può scaricare l\'attestato dalla sua area e la segreteria può mandarlo per email.' ) ) . '</p>'
			. '<p><strong>' . esc_html( Texts::t( 'Chi firma' ) ) . '</strong><br>';
		$labels = array(
			AttestatoRules::SIGNERS_PRESIDENT => Texts::t( 'Presidente' ),
			AttestatoRules::SIGNERS_STAFF     => Texts::t( 'Responsabile' ),
			AttestatoRules::SIGNERS_BOTH      => Texts::t( 'Entrambi' ),
		);
		foreach ( $labels as $val => $label ) {
			$h .= '<label style="margin-right:14px"><input type="radio" name="attestato_signers" value="' . esc_attr( $val ) . '"' . checked( $s['signers'], $val, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		$h .= '</p>';
		if ( $a ) {
			$h .= '<p><label>' . esc_html( Texts::t( 'Responsabile' ) ) . ' <select name="attestato_signer_person_id">'
				. Ui::options( Attestati::staff_choices( $a ), (int) $s['signer_person_id'] ?: null, Texts::t( '— il referente dell\'attività —' ) )
				. '</select></label></p>';
		} else {
			$h .= '<p class="description">' . esc_html( Texts::t( 'Come responsabile firma il referente dell\'attività; dopo averla salvata potrai sceglierne un altro tra il referente e lo staff.' ) ) . '</p>';
		}
		$h .= '<p><label>' . esc_html( Texts::t( 'Presenze minime' ) ) . ' <input type="number" name="attestato_min_pct" min="0" max="100" class="small-text" value="' . (int) $s['min_pct'] . '"> %</label> '
			. '<span class="description">' . esc_html( Texts::t( 'Sotto questa percentuale degli incontri registrati l\'attestato non si rilascia.' ) ) . '</span></p>'
			. '<p><label>' . esc_html( Texts::t( 'Testo di questa attività' ) ) . '<br><textarea name="attestato_text" rows="3" class="large-text" maxlength="' . (int) AttestatoRules::MAX_TEXT . '">' . esc_textarea( (string) $s['custom_text'] ) . '</textarea></label><br>'
			. '<span class="description">' . esc_html( Texts::t( 'Vuoto = modello generale (Impostazioni). Segnaposto:' ) ) . ' ' . self::placeholders_html() . '</span></p>';
		if ( $activity_id ) {
			foreach ( Attestati::warnings( $activity_id ) as $w ) {
				$h .= '<div class="notice notice-warning inline"><p>' . esc_html( $w ) . '</p></div>';
			}
			if ( ! empty( $s['enabled'] ) ) {
				$h .= '<p><a href="' . esc_url( AttestatiPage::url( $activity_id ) ) . '">' . esc_html( Texts::t( 'Partecipanti, scarico e invio degli attestati' ) ) . '</a></p>';
			}
		}
		return $h . '</td></tr>';
	}

	private static function placeholders_html(): string {
		return implode( ' ', array_map( function ( $ph ) {
			return '<code>' . esc_html( $ph ) . '</code>';
		}, AttestatoRules::PLACEHOLDERS ) );
	}

	// ---------- Impostazioni ----------

	/** Modello del testo, riga in fondo e firma del presidente, nella pagina dei promemoria e delle ricevute (accanto alla riga in fondo alle ricevute). */
	public static function comms_sections( array $s ): void {
		if ( ! Edition::has( 'attestati' ) ) {
			return;
		}
		$foot_on = ! isset( $s['attestato_footer_on'] ) || ! empty( $s['attestato_footer_on'] );
		// table-layout:fixed: la tabella resta larga quanto la pagina; senza, a 375 px l'anteprima della firma (max-height) la allargava oltre il bordo
		echo '<h2>' . esc_html( Texts::t( 'Attestati di partecipazione' ) ) . '</h2><table class="form-table" style="table-layout:fixed"><tbody>';
		echo '<tr><th>' . esc_html( Texts::t( 'Testo di partenza' ) ) . '</th><td><textarea name="attestato_text" rows="4" class="large-text" maxlength="' . (int) AttestatoRules::MAX_TEXT . '" placeholder="' . esc_attr( Texts::t( AttestatoRules::DEFAULT_TEXT ) ) . '">' . esc_textarea( (string) ( $s['attestato_text'] ?? '' ) ) . '</textarea>'
			. '<p class="description">' . esc_html( Texts::t( 'È il testo di tutti gli attestati, salvo quelli di un\'attività che ne ha uno proprio. Vuoto = il testo di partenza (quello grigio). Segnaposto:' ) ) . ' ' . self::placeholders_html() . '. ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto
			. esc_html( Texts::t( 'Se gli incontri non hanno gli orari, la frase sulle ore si toglie da sola.' ) ) . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
		echo '<tr><th>' . esc_html( Texts::t( 'Riga in fondo all\'attestato' ) ) . '</th><td><label><input type="checkbox" name="attestato_footer_on" value="1"' . checked( $foot_on, true, false ) . '> ' . esc_html( Texts::t( 'Scrivi la riga in fondo' ) ) . '</label><br>'
			. '<textarea name="attestato_footer" rows="2" class="large-text" maxlength="' . (int) AttestatoRules::MAX_FOOTER . '" placeholder="' . esc_attr( Texts::t( AttestatoRules::DEFAULT_FOOTER ) ) . '">' . esc_textarea( (string) ( $s['attestato_footer'] ?? '' ) ) . '</textarea>'
			. '<p class="description">' . esc_html( Texts::t( 'Di partenza dice che l\'attestato non è un titolo formativo riconosciuto. Vuoto = il testo di partenza.' ) ) . '</p></td></tr>';
		$pres = Attestati::president();
		echo '<tr><th>' . esc_html( Texts::t( 'Firma del presidente' ) ) . '</th><td>';
		if ( $pres ) {
			$back = Ui::url( 'asem-comms' );
			echo '<p><strong>' . esc_html( trim( $pres['first_name'] . ' ' . $pres['last_name'] ) ) . '</strong></p>';
			self::signature_inputs( (int) $pres['id'] );
			add_action( 'admin_footer', function () use ( $pres, $back ) { // i moduli stanno fuori da quello delle impostazioni (non si annidano): i campi vi si legano con form=""
				self::signature_forms( (int) $pres['id'], $back );
			} );
		} else {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'L\'associazione non ha un presidente indicato in anagrafica: l\'attestato esce senza la sua firma. Indicalo nella scheda della persona (carica nel consiglio direttivo).' ) ) . '</p></div>';
		}
		echo '</td></tr></tbody></table>';
	}

	public static function comms_settings( array $vals, array $p ): array {
		if ( Edition::has( 'attestati' ) ) {
			$vals['attestato_text']      = (string) ( $p['attestato_text'] ?? '' );
			$vals['attestato_footer_on'] = ! empty( $p['attestato_footer_on'] ) ? 1 : 0;
			$vals['attestato_footer']    = (string) ( $p['attestato_footer'] ?? '' );
		}
		return $vals;
	}

	// ---------- Scheda della persona ----------

	/** Può firmare gli attestati? Chi ha una carica, i volontari, chi è referente di un'attività o nello staff di un evento, chi ha già una firma. */
	public static function could_sign( array $p ): bool {
		$id = (int) $p['id'];
		if ( ! empty( $p['board_role'] ) || 'volunteer' === (string) $p['type'] || Signatures::has( $id ) ) {
			return true;
		}
		$db = Db::db();
		return (bool) $db->get_var( $db->prepare( 'SELECT 1 FROM ' . Db::t( 'activities' ) . ' WHERE instructor_person_id = %d LIMIT 1', $id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
			|| (bool) $db->get_var( $db->prepare( 'SELECT 1 FROM ' . Db::t( 'activity_staff' ) . ' WHERE person_id = %d LIMIT 1', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella del plugin
	}

	/** Riquadro «Firma per gli attestati» nella scheda della persona. */
	public static function person_panel( array $p ): void {
		if ( ! Edition::has( 'attestati' ) || ! Employees::can( EmployeeRules::PEOPLE ) || ! self::could_sign( $p ) ) {
			return;
		}
		$id = (int) $p['id'];
		echo '<div class="asem-card" id="asem-firma"><h2>' . esc_html( Texts::t( 'Firma per gli attestati' ) ) . '</h2>';
		echo '<p class="description">' . esc_html( Texts::t( 'Serve a chi firma gli attestati di partecipazione: il presidente, i volontari e chi è referente di un corso o di un evento. L\'immagine si salva cifrata e compare solo sull\'attestato.' ) ) . '</p>';
		self::signature_inputs( $id );
		self::signature_forms( $id, Ui::url( 'asem-person', array( 'id' => $id ) ) . '#asem-firma' );
		echo '</div>';
	}

	// ---------- Firma: caricamento, anteprima, cancellazione ----------

	/**
	 * Firma attuale e campi per caricarne una nuova o toglierla. I campi si legano ai moduli di {@see signature_forms()} con form="…": così stanno anche
	 * dentro un'altra pagina di impostazioni, che è già un modulo.
	 */
	public static function signature_inputs( int $person_id ): void {
		$has = Signatures::has( $person_id );
		$png = $has ? Signatures::bytes( $person_id ) : '';
		$up  = 'asem-sig-up-' . $person_id;
		$del = 'asem-sig-del-' . $person_id;
		if ( '' !== $png ) {
			echo '<p>' . self::preview_img( $png, true, Texts::t( 'La firma caricata' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
		} elseif ( $has ) {
			echo '<p class="description">' . esc_html( Texts::t( 'C\'è una firma salvata ma non si riesce ad aprire (chiave di cifratura mancante o file cambiato): caricala di nuovo.' ) ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html( Texts::t( 'Nessuna firma caricata.' ) ) . '</p>';
		}
		if ( ! SignatureActions::can_change( $person_id ) ) { // presidente e vicepresidente: la firma la cambiano solo amministratori e cariche
			echo '<p class="description">' . esc_html( Texts::t( SignatureActions::OFFICERS_NOTE ) ) . '</p>';
			return;
		}
		echo '<p><input type="file" name="file" form="' . esc_attr( $up ) . '" accept=".jpg,.jpeg,.png,image/jpeg,image/png" style="max-width:100%" required> '
			. '<button class="button" form="' . esc_attr( $up ) . '">' . esc_html( Texts::t( 'Carica e guarda l\'anteprima' ) ) . '</button>';
		if ( $has ) {
			echo ' <button class="button-link-delete" form="' . esc_attr( $del ) . '" data-confirm="' . esc_attr( Texts::t( 'Eliminare la firma? Gli attestati futuri usciranno senza.' ) ) . '">' . esc_html( Texts::t( 'Elimina la firma' ) ) . '</button>';
		}
		echo '</p><p class="description">' . esc_html( Texts::t( SignatureActions::GUIDANCE ) ) . '</p>';
	}

	/** I due moduli (caricamento e cancellazione), senza campi propri: li portano {@see signature_inputs()}. */
	public static function signature_forms( int $person_id, string $back ): void {
		foreach ( array( 'asem-sig-up-' => 'asem_signature_preview', 'asem-sig-del-' => 'asem_signature_delete' ) as $prefix => $action ) {
			echo '<form id="' . esc_attr( $prefix . $person_id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( 'asem_signature_preview' === $action ? ' enctype="multipart/form-data"' : '' ) . '>'
				. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="_back" value="' . esc_url( $back ) . '">'
				. '<input type="hidden" name="person_id" value="' . (int) $person_id . '">';
			wp_nonce_field( $action );
			echo '</form>';
		}
	}

	/**
	 * Immagine della firma incorporata nella pagina (data:), mai con un indirizzo: la firma non ha un percorso da aprire.
	 *
	 * @param bool $white true = su fondo bianco; false = su fondo a scacchi (si vede dove è trasparente)
	 */
	public static function preview_img( string $png, bool $white, string $alt ): string {
		$bg = $white
			? 'background:#fff'
			: 'background-color:#fff;background-image:linear-gradient(45deg,#d0d0d0 25%,transparent 25%,transparent 75%,#d0d0d0 75%),linear-gradient(45deg,#d0d0d0 25%,transparent 25%,transparent 75%,#d0d0d0 75%);background-size:16px 16px;background-position:0 0,8px 8px';
		return '<img alt="' . esc_attr( $alt ) . '" style="display:block;box-sizing:border-box;max-width:100%;height:auto;max-height:160px;padding:8px;border:1px solid #c3c4c7;' . esc_attr( $bg ) . '" src="data:image/png;base64,' . esc_attr( base64_encode( $png ) ) . '">'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- immagine incorporata nella pagina, non codice
	}
}
