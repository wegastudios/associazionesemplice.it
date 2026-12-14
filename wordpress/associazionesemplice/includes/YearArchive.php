<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Copia completa leggibile di un anno fiscale, in un solo ZIP da consegnare (al commercialista, al revisore, all'ente stesso se lascia il programma):
 * prima nota in CSV, allegati della prima nota, documenti e verbali dell'anno (con il verbale firmato, se c'è), tutto in chiaro. Le estensioni
 * aggiungono le loro parti con il filtro `asem_year_archive_files` (il Pro: rendiconto in PDF e ricevute). Come la copia leggibile del gestionale.
 */
final class YearArchive {

	const ACTION = 'asem_year_archive';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function url( int $year ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => self::ACTION, 'year' => $year ), admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	private static function db(): \wpdb {
		return Db::db();
	}

	/**
	 * Le voci dell'archivio: name (percorso nello ZIP) e path (file sul disco) oppure body (contenuto). Un file cifrato si decifra in un file
	 * temporaneo della cartella riservata, segnato con temp per cancellarlo dopo.
	 *
	 * @return array{files:array<int,array{name:string,path?:string,body?:string,temp?:bool}>,missing:string[]}
	 */
	public static function parts( int $year ): array {
		list( $from, $to ) = FiscalYears::range( $year );
		$files   = array();
		$missing = array();
		$ledger  = Admin\Exports::ledger( $from, $to );
		$files[] = array( 'name' => 'prima-nota-' . $year . '.csv', 'body' => (string) $ledger[1] );

		$db = self::db();
		foreach ( $db->get_results( $db->prepare( 'SELECT a.id, a.transaction_id, a.original_name, a.stored_name, a.sha256, a.enc_ver, t.tx_date FROM ' . Db::t( 'attachments' ) . ' a JOIN ' . Db::t( 'transactions' ) . ' t ON t.id = a.transaction_id WHERE a.removed_at IS NULL AND t.tx_date BETWEEN %s AND %s ORDER BY t.tx_date, a.id', $from, $to ), ARRAY_A ) ?: array() as $a ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
			self::add_stored( $files, $missing, 'allegati-prima-nota/' . $a['tx_date'] . '-movimento-' . (int) $a['transaction_id'] . '-' . self::safe( (string) $a['original_name'] ), (string) $a['stored_name'], (string) $a['sha256'], $a['enc_ver'] );
		}
		foreach ( $db->get_results( $db->prepare( 'SELECT id, title, doc_date, file_name, file_stored, file_sha256, enc_ver FROM ' . Db::t( 'documents' ) . ' WHERE deleted_at IS NULL AND doc_date BETWEEN %s AND %s ORDER BY doc_date, id', $from, $to ), ARRAY_A ) ?: array() as $d ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
			self::add_stored( $files, $missing, 'documenti/' . $d['doc_date'] . '-' . self::safe( DocumentRules::download_name( (string) $d['title'], (string) $d['file_name'] ) ), (string) $d['file_stored'], (string) $d['file_sha256'], $d['enc_ver'] );
		}
		foreach ( $db->get_results( $db->prepare( 'SELECT id, meeting_date, signed_name, signed_stored, signed_sha256, signed_enc FROM ' . Db::t( 'minutes' ) . ' WHERE deleted_at IS NULL AND meeting_date BETWEEN %s AND %s ORDER BY meeting_date, id', $from, $to ), ARRAY_A ) ?: array() as $m ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
			$num  = (string) ( Minutes::get( (int) $m['id'] )['number'] ?? $m['id'] ); // il numero «n/anno» lo compone Minutes::get
			$base = 'verbali/verbale-' . self::safe( str_replace( '/', '-', $num ) );
			try {
				$files[] = array( 'name' => $base . '.pdf', 'body' => (string) Docs::minute( (int) $m['id'] )['body'] );
			} catch ( \Throwable $e ) {
				$missing[] = $base . '.pdf';
			}
			if ( ! empty( $m['signed_stored'] ) ) {
				self::add_stored( $files, $missing, $base . '-firmato.' . AttachmentRules::extension( (string) $m['signed_name'] ), (string) $m['signed_stored'], (string) $m['signed_sha256'], $m['signed_enc'] );
			}
		}
		$more = apply_filters( 'asem_year_archive_files', array( 'files' => array(), 'missing' => array() ), $year );
		if ( is_array( $more ) ) {
			$files   = array_merge( $files, (array) ( $more['files'] ?? array() ) );
			$missing = array_merge( $missing, (array) ( $more['missing'] ?? array() ) );
		}
		return array( 'files' => $files, 'missing' => $missing );
	}

	/** Un file riservato nella cartella degli allegati: in chiaro com'è, cifrato decifrato in un file temporaneo e controllato con l'impronta. */
	private static function add_stored( array &$files, array &$missing, string $name, string $stored, string $sha, $enc ): void {
		$path = Attachments::dir() . '/' . AttachmentRules::stored_name( $stored );
		$src  = self::readable( $path, basename( $path ), $sha, $enc );
		if ( '' === $src ) {
			$missing[] = $name;
			return;
		}
		$files[] = array( 'name' => $name, 'path' => $src, 'temp' => $src !== $path );
	}

	/** @return string il file da archiviare, vuoto se manca, non si apre o non coincide con l'impronta */
	public static function readable( string $path, string $rel, string $sha, $enc ): string {
		if ( '' === basename( $path ) || ! is_file( $path ) ) {
			return '';
		}
		if ( ! PrivateFiles::is_enc( $path, $rel, $enc ) ) {
			return '' === $sha || hash_equals( strtolower( $sha ), (string) hash_file( 'sha256', $path ) ) ? $path : '';
		}
		$tmp = PrivateFolder::temp_file( 'anno' );
		if ( '' === $tmp ) {
			return '';
		}
		try {
			$d = FileCrypt::decrypt_file( $path, $tmp, PrivateFiles::key_for(), PrivateFiles::ad( $rel ) );
		} catch ( FileCryptError $e ) {
			wp_delete_file( $tmp );
			return '';
		}
		if ( '' !== $sha && ! hash_equals( strtolower( $sha ), $d['sha256'] ) ) {
			wp_delete_file( $tmp );
			return '';
		}
		return $tmp;
	}

	/** Un nome di file sicuro dentro lo ZIP. */
	public static function safe( string $name ): string {
		$s = trim( (string) preg_replace( '/[^\p{L}\p{N}._ -]+/u', '_', $name ), ' ._' );
		return '' === $s ? 'file' : mb_substr( $s, 0, 120 );
	}

	/**
	 * Lo ZIP dell'anno, in un file temporaneo della cartella riservata (da cancellare dopo l'uso).
	 *
	 * @return array{path:string,count:int,missing:string[]}
	 * @throws \RuntimeException
	 */
	public static function build( int $year ): array {
		if ( ! FiscalYears::get( $year ) ) {
			throw new \RuntimeException( Texts::t( 'Anno fiscale non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! class_exists( '\ZipArchive' ) ) {
			throw new \RuntimeException( Texts::t( 'Questo server non può creare file ZIP: chiedi a chi gestisce il sito di attivare l\'estensione «zip» di PHP.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- con molti file da decifrare il tempo di serie non basta
		}
		$path = PrivateFolder::temp_file( 'anno-' . $year );
		if ( '' === $path ) {
			throw new \RuntimeException( Texts::t( 'Il file ZIP non è stato creato: controlla i permessi della cartella dei file riservati.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$parts = self::parts( $year );
		$temp  = array();
		foreach ( $parts['files'] as $f ) {
			if ( ! empty( $f['temp'] ) && ! empty( $f['path'] ) ) {
				$temp[] = (string) $f['path'];
			}
		}
		register_shutdown_function(
			function () use ( $temp ) {
				foreach ( $temp as $t ) {
					if ( is_file( $t ) ) {
						wp_delete_file( $t );
					}
				}
			}
		);
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			wp_delete_file( $path );
			throw new \RuntimeException( Texts::t( 'Il file ZIP non è stato creato: riprova.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$used = array();
		$n    = 0;
		foreach ( $parts['files'] as $f ) {
			$name = (string) $f['name'];
			$k    = 1;
			while ( isset( $used[ $name ] ) ) { // due file con lo stesso nome: il secondo prende un numero
				$name = preg_replace( '/(\.[A-Za-z0-9]+)?$/', '-' . ( ++$k ) . '$1', (string) $f['name'], 1 );
			}
			$used[ $name ] = true;
			if ( isset( $f['body'] ) ) {
				$zip->addFromString( $name, (string) $f['body'] );
			} else {
				$zip->addFile( (string) $f['path'], $name );
			}
			$n++;
		}
		$zip->addFromString( 'LEGGIMI.txt', self::readme( $year, $parts['missing'] ) );
		$ok = $zip->close();
		foreach ( $temp as $t ) {
			wp_delete_file( $t );
		}
		if ( ! $ok || ! is_file( $path ) ) {
			wp_delete_file( $path );
			throw new \RuntimeException( Texts::t( 'Il file ZIP non è stato creato: riprova.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		Audit::log( 'export.year_archive', 'fiscal_year', $year, array( 'files' => $n, 'missing' => count( $parts['missing'] ) ) );
		return array( 'path' => $path, 'count' => $n, 'missing' => $parts['missing'] );
	}

	private static function readme( int $year, array $missing ): string {
		$t  = Texts::t( 'Copia completa dell\'anno fiscale {year}, creata il {date}.', array( 'year' => $year, 'date' => wp_date( 'd/m/Y H:i' ) ) ) . "\n\n";
		$t .= Texts::t( 'Contiene: la prima nota (CSV, si apre con un foglio di calcolo), gli allegati dei movimenti, i documenti e i verbali dell\'anno con le copie firmate e, se installate, il rendiconto in PDF e le ricevute.' ) . "\n";
		$t .= Texts::t( 'I file non sono cifrati e contengono dati personali: conserva l\'archivio con cura ed eliminalo quando non ti serve più.' ) . "\n";
		if ( $missing ) {
			$t .= "\n" . Texts::t( 'File che non è stato possibile leggere (mancano dal disco, non si aprono o non coincidono con la loro impronta):' ) . "\n- " . implode( "\n- ", $missing ) . "\n";
		}
		return $t;
	}

	/** Scarico dello ZIP (solo amministratori: contiene tutti i dati dell'anno). */
	public static function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		if ( ! Edition::allows( 'export' ) ) {
			wp_die( 'L\'esportazione dei dati è sospesa: la licenza di Associazione Semplice non è in regola. Sistemala da Impostazioni, riquadro «Licenza».', 'Licenza non in regola', array( 'response' => 402, 'back_link' => true ) );
		}
		$year = isset( $_GET['year'] ) ? absint( $_GET['year'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- nonce controllato sopra
		try {
			$z = self::build( $year );
		} catch ( \RuntimeException $e ) {
			wp_die( esc_html( $e->getMessage() ), esc_html( Texts::t( 'Copia dell\'anno non creata' ) ), array( 'response' => 500, 'back_link' => true ) );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="anno-fiscale-' . (int) $year . '.zip"' );
		header( 'Content-Length: ' . (int) filesize( $z['path'] ) );
		readfile( $z['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- file temporaneo nella cartella riservata
		wp_delete_file( $z['path'] );
		exit;
	}
}
