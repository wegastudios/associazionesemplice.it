<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Archivio documenti: statuto, regolamenti, verbali firmati, moduli. I file stanno nella cartella privata di `uploads`
 * (nome casuale, senza estensione) e si aprono solo da {@see Documents::handle_download()}, dopo il controllo dei permessi in {@see Access}.
 * Un documento eliminato esce dagli elenchi e il suo file si cancella dal disco.
 */
final class Documents {

	const ACTION = 'asem_document';

	private static function db(): \wpdb {
		return Db::db();
	}

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_download' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'handle_download' ) ); // i documenti pubblici si aprono anche senza accesso
	}

	// ---------- Caricamento ----------

	/**
	 * Controlla il file del campo `$field` di un modulo prima di registrare qualsiasi cosa.
	 *
	 * @return array|null name, tmp_name, size, mime (null se non è stato scelto nessun file)
	 * @throws \InvalidArgumentException
	 */
	public static function prepare_upload( string $field = 'file' ): ?array {
		if ( empty( $_FILES[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return null;
		}
		if ( ! (bool) apply_filters( 'asem_documents_uploads_enabled', true ) ) { // chi lo spegne (per esempio una demo pubblica) non accetta alcun file
			throw new \InvalidArgumentException( 'Il caricamento di file è disattivato su questo sito.' );
		}
		$n = Attachments::request_files( $field );
		if ( $n['errors'] ) {
			throw new \InvalidArgumentException( $n['errors'][0] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! $n['files'] ) {
			return null;
		}
		$f    = $n['files'][0];
		$path = $f['tmp_name'];
		if ( '' === $path || ! is_readable( $path ) ) {
			throw new \InvalidArgumentException( 'Caricamento non riuscito: riprova.' );
		}
		$size = (int) filesize( $path );
		$mime = Attachments::mime_of( $path );
		$head = (string) file_get_contents( $path, false, null, 0, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file temporaneo locale
		$err  = DocumentRules::check( $f['name'], $size, $mime, Limits::get( 'attach_max_mb' ) * 1048576, $head );
		if ( $err ) {
			throw new \InvalidArgumentException( $err ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return array( 'name' => AttachmentRules::display_name( $f['name'] ), 'tmp_name' => $path, 'size' => $size, 'mime' => $mime );
	}

	// ---------- Registro ----------

	/** @throws \InvalidArgumentException */
	public static function save( int $id, array $in, ?array $file, ?int $user_id = null ): int {
		$title = mb_substr( trim( sanitize_text_field( (string) ( $in['title'] ?? '' ) ) ), 0, 190 );
		if ( '' === $title ) {
			throw new \InvalidArgumentException( 'Scrivi il titolo del documento.' );
		}
		$vis = (string) ( $in['visibility'] ?? '' );
		if ( ! DocumentRules::is_visibility( $vis ) ) {
			throw new \InvalidArgumentException( 'Scegli chi può vedere il documento.' );
		}
		$date = trim( (string) ( $in['doc_date'] ?? '' ) );
		if ( '' !== $date && ! LoanRules::is_date( $date ) ) {
			throw new \InvalidArgumentException( 'Data del documento non valida.' );
		}
		$d = array(
			'title'       => $title,
			'category'    => mb_substr( trim( sanitize_text_field( (string) ( $in['category'] ?? '' ) ) ), 0, 80 ),
			'doc_date'    => '' === $date ? null : $date,
			'visibility'  => $vis,
			'description' => mb_substr( trim( sanitize_text_field( (string) ( $in['description'] ?? '' ) ) ), 0, 255 ),
		);
		$db = self::db();
		if ( $id ) {
			$old = self::get( $id );
			if ( ! $old ) {
				throw new \InvalidArgumentException( 'Documento non trovato.' );
			}
			if ( $file ) {
				$saved            = Attachments::save_file( $file );
				$d['file_name']   = $file['name'];
				$d['file_stored'] = $saved['stored'];
				$d['file_sha256'] = $saved['sha256'];
				$d['enc_ver']     = $saved['enc_ver'];
				$d['file_size']   = $file['size'];
			}
			$db->update( Db::t( 'documents' ), $d + array( 'updated_at' => Db::now() ), array( 'id' => $id ) );
			if ( $file ) {
				Attachments::delete_stored( $old['file_stored'] ); // il file sostituito non resta sul disco (né nelle copie di sicurezza)
			}
			Audit::log( 'document.updated', 'document', $id, array( 'visibility' => $vis, 'file_replaced' => (bool) $file ) );
			return $id;
		}
		if ( ! $file ) {
			throw new \InvalidArgumentException( 'Scegli il file da caricare.' );
		}
		$saved            = Attachments::save_file( $file );
		$d['file_name']   = $file['name'];
		$d['file_stored'] = $saved['stored'];
		$d['file_sha256'] = $saved['sha256'];
		$d['enc_ver']     = $saved['enc_ver'];
		$d['file_size']   = $file['size'];
		if ( ! $db->insert( Db::t( 'documents' ), $d + array( 'uploaded_by' => $user_id, 'created_at' => Db::now(), 'updated_at' => Db::now() ) ) ) {
			throw new \InvalidArgumentException( 'Documento non salvato: riprova.' );
		}
		$id = (int) $db->insert_id;
		Audit::log( 'document.created', 'document', $id, array( 'visibility' => $vis ) );
		return $id;
	}

	public static function delete( int $id ): void {
		$doc = self::get( $id );
		if ( ! $doc ) {
			throw new \InvalidArgumentException( 'Documento non trovato.' );
		}
		self::db()->update( Db::t( 'documents' ), array( 'deleted_at' => Db::now() ), array( 'id' => $id ) );
		Attachments::delete_stored( (string) $doc['file_stored'] ); // il file non resta sul disco (né nelle copie di sicurezza)
		Audit::log( 'document.deleted', 'document', $id );
	}

	/**
	 * Pulizia manuale: cancella per sempre i documenti scelti (riga e file). Quelli protetti ({@see DocumentRules::is_protected()}) e quelli che
	 * non esistono più si saltano. Nel registro azioni resta solo il numero.
	 *
	 * @param int[] $ids
	 * @return int documenti cancellati
	 */
	public static function delete_many( array $ids ): int {
		$n = 0;
		foreach ( self::cleanable( $ids ) as $doc ) {
			if ( self::db()->delete( Db::t( 'documents' ), array( 'id' => (int) $doc['id'] ) ) ) {
				Attachments::delete_stored( (string) $doc['file_stored'] );
				$n++;
			}
		}
		if ( $n > 0 ) {
			Audit::log( 'document.cleaned', 'document', null, array( 'count' => $n ) );
		}
		return $n;
	}

	/** Dei documenti scelti, quelli che la pulizia in blocco può cancellare. @param int[] $ids @return array[] */
	public static function cleanable( array $ids ): array {
		$want = array_flip( array_map( 'intval', $ids ) );
		return array_values(
			array_filter(
				$want ? self::all() : array(),
				function ( $d ) use ( $want ) {
					return isset( $want[ (int) $d['id'] ] ) && ! DocumentRules::is_protected( (string) $d['category'], (string) $d['title'] );
				}
			)
		);
	}

	/** Anni dei documenti in archivio (data del documento o, se manca, del caricamento), dal più recente. @return int[] */
	public static function years(): array {
		return array_map( 'intval', self::db()->get_col( 'SELECT DISTINCT YEAR(COALESCE(doc_date, DATE(created_at))) AS y FROM ' . Db::t( 'documents' ) . ' WHERE deleted_at IS NULL ORDER BY y DESC' ) ?: array() );
	}

	public static function get( int $id ): ?array {
		$r = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'documents' ) . ' WHERE id = %d AND deleted_at IS NULL', $id ), ARRAY_A );
		return $r ?: null;
	}

	/** @return array[] documenti, per categoria e dal più recente */
	public static function all( string $category = '', string $visibility = '', int $year = 0 ): array {
		$where = array( 'deleted_at IS NULL' );
		$args  = array();
		if ( '' !== $category ) {
			$where[] = 'category = %s';
			$args[]  = $category;
		}
		if ( '' !== $visibility && DocumentRules::is_visibility( $visibility ) ) {
			$where[] = 'visibility = %s';
			$args[]  = $visibility;
		}
		if ( $year > 0 ) {
			$where[] = 'YEAR(COALESCE(doc_date, DATE(created_at))) = %d';
			$args[]  = $year;
		}
		$sql = 'SELECT * FROM ' . Db::t( 'documents' ) . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY category, COALESCE(doc_date, DATE(created_at)) DESC, id DESC';
		return self::db()->get_results( $args ? self::db()->prepare( $sql, $args ) : $sql, ARRAY_A ) ?: array();
	}

	/** Le categorie in uso più quelle proposte. @return string[] */
	public static function categories(): array {
		$used = self::db()->get_col( 'SELECT DISTINCT category FROM ' . Db::t( 'documents' ) . " WHERE deleted_at IS NULL AND category <> ''" ) ?: array();
		return array_values( array_unique( array_merge( DocumentRules::default_categories(), array_map( 'strval', $used ) ) ) );
	}

	/**
	 * I documenti che l'utente può leggere, raggruppati per categoria.
	 *
	 * @param string $only_visibility se indicata, solo quelli con quella visibilità (per l'elenco pubblico: «public»)
	 * @return array<string,array[]>
	 */
	public static function readable_grouped( string $only_visibility = '' ): array {
		$out = array();
		foreach ( self::all( '', $only_visibility ) as $d ) {
			if ( Access::can_read_document( $d ) ) {
				$out[ '' !== (string) $d['category'] ? (string) $d['category'] : 'Altro' ][] = $d;
			}
		}
		return $out;
	}

	// ---------- Apertura (solo con permesso) ----------

	/** Link per aprire un documento: per quelli non pubblici porta un nonce, controllato da handle_download(). */
	public static function url( int $id ): string {
		$args = array( 'action' => self::ACTION, 'id' => $id );
		$doc  = self::get( $id );
		if ( ! $doc || DocumentRules::PUBLIC !== (string) $doc['visibility'] ) {
			$args[ Csrf::FIELD ] = Csrf::create( self::ACTION . '_' . $id ); // nonce di WordPress o token della sessione del socio
		}
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	public static function handle_download(): void {
		$id  = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- il nonce si controlla qui sotto per i documenti non pubblici (quelli pubblici si aprono da chiunque)
		$doc = self::get( $id );
		if ( ! $doc ) {
			wp_die( 'Documento non trovato.', 404 );
		}
		if ( DocumentRules::PUBLIC !== (string) $doc['visibility'] ) {
			$nonce = isset( $_GET[ Csrf::FIELD ] ) ? sanitize_text_field( wp_unslash( $_GET[ Csrf::FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- è il nonce stesso, controllato subito sotto
			if ( ! Csrf::verify( $nonce, self::ACTION . '_' . $id ) ) {
				wp_die( 'Il link è scaduto: torna alla pagina e apri di nuovo il documento.', 'Link scaduto', array( 'response' => 403, 'back_link' => true ) );
			}
		}
		if ( ! Access::can_read_document( $doc ) ) {
			if ( ! MemberSession::logged_in() ) { // dopo l'accesso si torna all'area soci (il link aveva il nonce di chi non era entrato)
				$page = (int) Settings::get( 'member_area_page_id' );
				wp_safe_redirect( wp_login_url( $page ? (string) get_permalink( $page ) : home_url( '/' ) ) );
				exit;
			}
			wp_die( 'Non hai il permesso di aprire questo documento.', 403 );
		}
		$path = Attachments::dir() . '/' . AttachmentRules::stored_name( (string) $doc['file_stored'] );
		if ( '' === basename( $path ) || ! is_readable( $path ) || ! is_file( $path ) ) {
			wp_die( 'File non trovato.', 404 );
		}
		$ext  = AttachmentRules::extension( (string) $doc['file_name'] );
		$type = DocumentRules::SERVE_AS[ $ext ] ?? 'application/octet-stream';
		$name = DocumentRules::download_name( (string) $doc['title'], (string) $doc['file_name'] );
		Attachments::open_file(
			$path,
			array(
				'Content-Type: ' . $type,
				'X-Content-Type-Options: nosniff',
				"Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
				'Content-Disposition: ' . ( DocumentRules::is_inline( $ext ) ? 'inline' : 'attachment' ) . '; filename="' . preg_replace( '/[^A-Za-z0-9._-]+/', '_', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ),
			),
			array( 'enc_ver' => $doc['enc_ver'] ?? null, 'sha256' => (string) ( $doc['file_sha256'] ?? '' ), 'kind' => 'doc' )
		);
	}
}
