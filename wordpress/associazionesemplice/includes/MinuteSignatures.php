<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Verbale firmato: l'ente stampa il PDF del verbale, lo firma con lo strumento che ha (firma digitale, firma con la CIE, oppure a penna e poi
 * scansione) e lo ricarica qui. Il file si conserva con la sua impronta (SHA-256) tra i file riservati; se il PDF contiene una firma digitale se ne
 * mostrano nome e data come scritti nel file. Negli anni fiscali chiusi il file si può caricare la prima volta, poi non si cambia né si toglie.
 */
final class MinuteSignatures {

	const ACTION = 'asem_minute_signed';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_download' ) );
	}

	private static function db(): \wpdb {
		return Db::db();
	}

	/**
	 * Il file scelto nel modulo (campo «signed»), controllato: PDF, JPG o PNG, dimensione e tipo reale.
	 *
	 * @return array{name:string,tmp_name:string,size:int,mime:string}
	 * @throws \InvalidArgumentException
	 */
	public static function prepare_upload(): array {
		$n = Attachments::request_files( 'signed' );
		if ( $n['errors'] ) {
			throw new \InvalidArgumentException( $n['errors'][0] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! $n['files'] ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli il file del verbale firmato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		return self::check_file( $n['files'][0] );
	}

	/**
	 * @param array $f name, tmp_name, size
	 * @return array{name:string,tmp_name:string,size:int,mime:string}
	 * @throws \InvalidArgumentException
	 */
	public static function check_file( array $f ): array {
		$path = (string) ( $f['tmp_name'] ?? '' );
		$name = (string) ( $f['name'] ?? '' );
		if ( '' === $path || ! is_readable( $path ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Caricamento non riuscito: riprova.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$size = (int) filesize( $path );
		$mime = Attachments::mime_of( $path );
		$head = (string) file_get_contents( $path, false, null, 0, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file temporaneo locale
		$ext  = AttachmentRules::extension( $name );
		if ( ! MinuteSignRules::extension_ok( $ext ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Il verbale firmato va caricato in PDF, oppure come foto JPG o PNG.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$err = DocumentRules::check( $name, $size, $mime, Limits::get( 'attach_max_mb' ) * 1048576, $head );
		if ( $err ) {
			throw new \InvalidArgumentException( $err ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		return array( 'name' => AttachmentRules::display_name( $name ), 'tmp_name' => $path, 'size' => $size, 'mime' => $mime );
	}

	/**
	 * Salva il verbale firmato (sostituisce quello di prima, se l'anno è aperto).
	 *
	 * @param array $file da {@see prepare_upload()} o {@see check_file()}
	 * @return string stato salvato (digitale o a mano)
	 * @throws \InvalidArgumentException
	 */
	public static function attach( int $id, array $file, ?int $user_id = null ): string {
		$m = Minutes::get( $id );
		if ( ! $m ) {
			throw new \InvalidArgumentException( 'Verbale non trovato.' );
		}
		self::assert_changeable( $m );
		$ext   = AttachmentRules::extension( (string) $file['name'] );
		$pades = 'pdf' === $ext ? MinuteSignRules::pades( (string) file_get_contents( (string) $file['tmp_name'] ) ) : array( 'signed' => false, 'names' => array(), 'dates' => array() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file temporaneo locale
		$kind  = MinuteSignRules::kind_for( $ext, $pades['signed'] );
		$saved = Attachments::save_file( $file );
		self::db()->update(
			Db::t( 'minutes' ),
			array(
				'signed_kind'   => $kind,
				'signed_name'   => mb_substr( (string) $file['name'], 0, 190 ),
				'signed_stored' => $saved['stored'],
				'signed_sha256' => $saved['sha256'],
				'signed_enc'    => $saved['enc_ver'],
				'signed_size'   => (int) $file['size'],
				'signed_info'   => mb_substr( implode( ', ', $pades['names'] ) . ( $pades['dates'] ? ' · ' . implode( ', ', $pades['dates'] ) : '' ), 0, 255 ),
				'signed_at'     => Db::now(),
				'signed_by'     => $user_id,
			),
			array( 'id' => $id )
		);
		if ( ! empty( $m['signed_stored'] ) ) {
			Attachments::delete_stored( (string) $m['signed_stored'] ); // il file sostituito non resta sul disco
		}
		Audit::log( 'minutes.signed_uploaded', 'minutes', $id, array( 'kind' => $kind, 'replaced' => ! empty( $m['signed_stored'] ) ) );
		return $kind;
	}

	/** Toglie il verbale firmato (solo negli anni aperti): il verbale torna «da firmare». @throws \InvalidArgumentException */
	public static function remove( int $id ): void {
		$m = Minutes::get( $id );
		if ( ! $m || empty( $m['signed_stored'] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Il verbale non ha un file firmato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		self::assert_changeable( $m );
		self::db()->update( Db::t( 'minutes' ), array_fill_keys( array( 'signed_kind', 'signed_name', 'signed_stored', 'signed_sha256', 'signed_enc', 'signed_size', 'signed_info', 'signed_at', 'signed_by' ), null ), array( 'id' => $id ) );
		Attachments::delete_stored( (string) $m['signed_stored'] );
		Audit::log( 'minutes.signed_removed', 'minutes', $id, array() );
	}

	/** In un anno fiscale chiuso il file firmato si carica una volta sola: poi non si cambia (il chiuso è chiuso). @throws \InvalidArgumentException */
	private static function assert_changeable( array $m ): void {
		if ( ! empty( $m['signed_stored'] ) && YearLock::is_closed_date( (string) $m['meeting_date'] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Il verbale è di un anno fiscale chiuso: il file firmato già caricato non si cambia e non si toglie.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
	}

	public static function url( int $id ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => self::ACTION, 'id' => $id ), admin_url( 'admin-post.php' ) ), self::ACTION . '_' . $id );
	}

	/** Apre il verbale firmato (chi lavora sui verbali). */
	public static function handle_download(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- il nonce si controlla subito sotto
		check_admin_referer( self::ACTION . '_' . $id );
		if ( ! current_user_can( Plugin::CAP_OPS ) ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		$m = Minutes::get( $id );
		if ( ! $m || empty( $m['signed_stored'] ) ) {
			wp_die( 'File non trovato.', 404 );
		}
		$path = Attachments::dir() . '/' . AttachmentRules::stored_name( (string) $m['signed_stored'] );
		if ( '' === basename( $path ) || ! is_readable( $path ) || ! is_file( $path ) ) {
			wp_die( 'File non trovato.', 404 );
		}
		$ext = AttachmentRules::extension( (string) $m['signed_name'] );
		Attachments::stream( $path, $ext, 'verbale-' . str_replace( '/', '-', (string) $m['number'] ) . '-firmato' . ( '' !== $ext ? '.' . $ext : '' ), true, array( 'enc_ver' => $m['signed_enc'] ?? null, 'sha256' => (string) ( $m['signed_sha256'] ?? '' ), 'kind' => 'doc' ) );
	}

}
