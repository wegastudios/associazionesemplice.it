<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Access;
use AssociazioneSemplice\BoardRole;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\SignatureImage;
use AssociazioneSemplice\Signatures;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/**
 * Gestori della firma per gli attestati (Associazione Semplice Pro), in due passi: il file caricato si sistema e si mostra in anteprima (nulla si salva),
 * poi «Conferma» rimanda l'immagine sistemata, che il server ricontrolla prima di cifrarla e salvarla. Né il percorso né la firma stanno mai in un indirizzo.
 * Il permesso è quello dell'area Anagrafica (vedi {@see \AssociazioneSemplice\EmployeeRules::action_need()}).
 */
final class SignatureActions {

	/** Il suggerimento accanto al caricamento. */
	const GUIDANCE = 'Firma in nero su foglio bianco, ben illuminata; la foto può essere anche dal telefono: il programma taglia i margini e toglie lo sfondo.';

	/** Azione => metodo (gestori che rispondono con un indirizzo e un messaggio). */
	const MAP = array(
		'asem_signature_save'   => 'save',
		'asem_signature_delete' => 'delete',
	);

	public static function register(): void {
		foreach ( self::MAP as $action => $method ) {
			Actions::add_handler( $action, self::guarded( $method ), false );
		}
		add_action( 'admin_post_asem_signature_preview', array( __CLASS__, 'preview' ) );
	}

	private static function guarded( string $method ): callable {
		return function ( array $p ) use ( $method ) {
			if ( ! Edition::has( 'attestati' ) ) {
				throw new \InvalidArgumentException( Edition::missing_message( 'attestati' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			return self::$method( $p );
		};
	}

	private static function back( array $p, int $person_id ): string {
		return ! empty( $p['_back'] ) ? esc_url_raw( (string) $p['_back'] ) : Ui::url( 'asem-person', array( 'id' => $person_id ) );
	}

	/** Perché la firma del presidente e del vicepresidente non la cambia chiunque abbia l'area Anagrafica. */
	const OFFICERS_NOTE = 'La firma del presidente e del vicepresidente la cambiano solo gli amministratori, il presidente e il vicepresidente.';

	/**
	 * Chi agisce può caricare o togliere la firma di questa persona? Quella del presidente e del vicepresidente: solo un amministratore (di WordPress o
	 * del plugin) o un presidente o vicepresidente in carica (come li riconosce {@see \AssociazioneSemplice\Access::is_board_operator()}).
	 * Le altre firme (volontari, istruttori): chiunque abbia l'area Anagrafica (lo decide il controllo delle azioni).
	 */
	public static function can_change( int $person_id ): bool {
		$p = Plugin::people()->get( $person_id );
		if ( ! $p ) {
			return false;
		}
		if ( ! in_array( (string) ( $p['board_role'] ?? '' ), array( BoardRole::PRESIDENT, BoardRole::VICE_PRESIDENT ), true ) ) {
			return true;
		}
		return current_user_can( Plugin::CAP ) || current_user_can( 'manage_options' ) || Access::is_board_operator( get_current_user_id() );
	}

	/** La persona della richiesta (deve esistere). */
	private static function person_id( array $p ): int {
		$id = (int) ( $p['person_id'] ?? 0 );
		if ( $id <= 0 || ! Plugin::people()->get( $id ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Persona non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! self::can_change( $id ) ) { // il controllo vale qui, sul server: nascondere i pulsanti non basta
			throw new \InvalidArgumentException( Texts::t( self::OFFICERS_NOTE ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return $id;
	}

	// ---------- Passo 1: anteprima ----------

	/** Riceve il file, lo sistema e mostra com'è venuto (su fondo bianco e a scacchi) con «Conferma». Nulla si salva. */
	public static function preview(): void {
		if ( ! Edition::has( 'attestati' ) ) {
			wp_die( esc_html( Edition::missing_message( 'attestati' ) ), '', array( 'response' => 403, 'back_link' => true ) );
		}
		if ( ! current_user_can( Plugin::CAP_OPS ) ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		check_admin_referer( 'asem_signature_preview' );
		$p    = Plugin::post_data(); // phpcs:ignore WordPress.Security.NonceVerification -- controllato sopra
		$back = ! empty( $p['_back'] ) ? esc_url_raw( (string) $p['_back'] ) : Ui::url( 'asem' );
		try {
			$id  = self::person_id( $p );
			$res = Signatures::process_upload( isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : array() ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce controllato sopra; il file lo controlla e lo sistema Signatures
		} catch ( \InvalidArgumentException $e ) {
			Ui::redirect( $back, '', $e->getMessage() );
			return;
		}
		wp_die( self::preview_html( $id, $res['png'], $back ), esc_html( Texts::t( 'Anteprima della firma' ) ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ogni parte è già protetta in preview_html()
	}

	/** La pagina dell'anteprima: l'immagine sistemata su fondo bianco e a scacchi, «Conferma» (rimanda l'immagine) e «Annulla». */
	public static function preview_html( int $person_id, string $png, string $back ): string {
		$h  = '<h1>' . esc_html( Texts::t( 'Anteprima della firma' ) ) . '</h1>';
		$h .= '<p>' . esc_html( Texts::t( 'Ecco come comparirà sull\'attestato. Se va bene, conferma; altrimenti annulla e carica un\'altra foto.' ) ) . '</p>';
		$h .= '<p><strong>' . esc_html( Texts::t( 'Su fondo bianco' ) ) . '</strong></p>' . AttestatiPanels::preview_img( $png, true, Texts::t( 'Anteprima su fondo bianco' ) );
		$h .= '<p><strong>' . esc_html( Texts::t( 'Su fondo a scacchi (si vede dove è trasparente)' ) ) . '</strong></p>' . AttestatiPanels::preview_img( $png, false, Texts::t( 'Anteprima su fondo a scacchi' ) );
		$h .= '<p>' . esc_html( Texts::t( self::GUIDANCE ) ) . '</p>';
		$h .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="asem_signature_save"><input type="hidden" name="_back" value="' . esc_url( $back ) . '">'
			. '<input type="hidden" name="person_id" value="' . (int) $person_id . '">'
			. '<input type="hidden" name="png" value="' . esc_attr( base64_encode( $png ) ) . '">' // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- immagine rimandata dal modulo, non codice
			. wp_nonce_field( 'asem_signature_save', '_wpnonce', true, false )
			. '<p><button class="button button-primary" style="padding:6px 16px;cursor:pointer">' . esc_html( Texts::t( 'Conferma' ) ) . '</button> '
			. '<a href="' . esc_url( $back ) . '" style="margin-left:12px">' . esc_html( Texts::t( 'Annulla' ) ) . '</a></p></form>';
		return $h;
	}

	// ---------- Passo 2: conferma ----------

	/** Il server ricontrolla l'immagine rimandata (stessa sistemazione del caricamento) e solo allora la cifra e la salva. */
	public static function save( array $p ): array {
		$id  = self::person_id( $p );
		$b64 = (string) preg_replace( '/\s+/', '', (string) ( $p['png'] ?? '' ) );
		if ( '' === $b64 || strlen( $b64 ) > (int) ceil( SignatureImage::MAX_BYTES * 4 / 3 ) + 8 ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli l\'immagine della firma (JPG o PNG).' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$bytes = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- immagine rimandata dal modulo, non codice
		if ( false === $bytes || '' === $bytes ) {
			throw new \InvalidArgumentException( Texts::t( SignatureImage::MSG_UNREADABLE ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$res = Signatures::process( $bytes );
		Signatures::save_png( $id, $res['png'] );
		return array( self::back( $p, $id ), Texts::t( 'Firma salvata.' ) );
	}

	public static function delete( array $p ): array {
		$id = self::person_id( $p );
		Signatures::delete( $id );
		return array( self::back( $p, $id ), Texts::t( 'Firma eliminata.' ) );
	}
}
