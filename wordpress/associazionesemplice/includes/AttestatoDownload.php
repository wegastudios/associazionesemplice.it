<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Scarico del PDF di un attestato di partecipazione (Associazione Semplice Pro), come le ricevute: indirizzo con il codice di sicurezza
 * ({@see Csrf::url()}), solo per la persona stessa o per chi è responsabile del minore (o per la segreteria), con il freno sugli scarichi del socio.
 * Lo scarico rilascia l'attestato ({@see Attestati::issue()}): la seconda volta ritrova lo stesso numero.
 */
final class AttestatoDownload {

	const ACTION = 'asem_attestato';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, Csrf::nopriv( array( __CLASS__, 'handle' ), array( Csrf::class, 'to_login' ) ) );
	}

	/** L'indirizzo da cui si scarica l'attestato di quella persona per quell'attività (nel periodo di partenza). Valido per chi è collegato. */
	public static function url( int $activity_id, int $person_id ): string {
		return Csrf::url( add_query_arg( array( 'action' => self::ACTION, 'activity_id' => $activity_id, 'person_id' => $person_id ), admin_url( 'admin-post.php' ) ), self::nonce( $activity_id, $person_id ) );
	}

	private static function nonce( int $activity_id, int $person_id ): string {
		return self::ACTION . '_' . $activity_id . '_' . $person_id;
	}

	/** Chi è collegato è la persona stessa o ne è responsabile (minore)? */
	public static function is_own( int $person_id ): bool {
		$me = Access::current_person();
		if ( ! $me || $person_id <= 0 ) {
			return false;
		}
		return (int) $me['id'] === $person_id || Guardians::is_guardian_of( (int) $me['id'], $person_id );
	}

	/** Chi è collegato può scaricare questo attestato? La persona, chi ne è responsabile, oppure la segreteria. */
	public static function can( int $person_id ): bool {
		return $person_id > 0 && ( self::is_own( $person_id ) || current_user_can( Plugin::CAP_OPS ) );
	}

	/**
	 * Controlla chi chiede, rilascia (o ritrova) l'attestato e prepara il PDF. Senza uscire: lo usa {@see handle()} e lo provano le prove.
	 *
	 * @return array{pdf:string,filename:string,record:array}
	 * @throws \InvalidArgumentException con il motivo da mostrare
	 */
	public static function serve( int $activity_id, int $person_id ): array {
		if ( ! self::can( $person_id ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Non hai il permesso di scaricare questo attestato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$own = self::is_own( $person_id );
		if ( $own && ! current_user_can( Plugin::CAP_OPS ) ) {
			$me = Access::current_person();
			MemberThrottle::hit( 'pdf', (int) $me['id'], 'member_receipt_per_10min' ); // lo stesso freno delle ricevute
		}
		$row = Attestati::issue( $activity_id, $person_id, '', '', $own ? Attestati::BY_MEMBER : '' );
		$out = AttestatoPdf::for_record( (int) $row['id'] );
		return $out + array( 'record' => $row );
	}

	public static function handle(): void {
		$aid = isset( $_GET['activity_id'] ) ? absint( $_GET['activity_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- il codice si controlla subito sotto
		$pid = isset( $_GET['person_id'] ) ? absint( $_GET['person_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- il codice si controlla subito sotto
		Csrf::check( self::nonce( $aid, $pid ) );
		if ( ! self::can( $pid ) ) {
			wp_die( esc_html( Texts::t( 'Non hai il permesso di scaricare questo attestato.' ) ), '', array( 'response' => 403 ) );
		}
		try {
			$r = self::serve( $aid, $pid );
		} catch ( \InvalidArgumentException $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 404 ) );
		}
		self::send_pdf( $r['pdf'], $r['filename'] );
	}

	/** Manda il PDF al browser e chiude la richiesta (lo usa anche lo scarico della segreteria dal pannello degli attestati). */
	public static function send_pdf( string $bytes, string $filename ): void {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="' . preg_replace( '/[^A-Za-z0-9._-]+/', '_', $filename ) . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput -- file binario
		exit;
	}
}
