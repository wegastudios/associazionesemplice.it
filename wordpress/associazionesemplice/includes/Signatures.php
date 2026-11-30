<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Firme per gli attestati di partecipazione: una per persona (il presidente, l'istruttore o il responsabile di un'attività).
 *
 * La firma è un dato personale: il PNG sistemato ({@see SignatureImage}) sta nella cartella riservata, sempre cifrato (senza cifratura non si salva, come i
 * certificati medici), con l'impronta del contenuto per il controllo. Non ha mai un indirizzo con il percorso del file: si legge solo da qui, e la mandano
 * al browser i gestori che controllano chi chiede. Entra nelle copie di sicurezza (fonte dei file riservati), nell'esportazione dei dati della persona e
 * si cancella con l'anonimizzazione.
 */
final class Signatures {

	const TABLE = 'signatures';

	private static function db(): \wpdb {
		return Db::db();
	}

	/** Voce per l'elenco dei file riservati ({@see PrivateFiles::sources()}): cifratura, verifica e copie di sicurezza. */
	public static function file_source( array $sources ): array {
		$sources[] = array( 'key' => 'signatures', 'table' => self::TABLE, 'stored' => 'file_stored', 'sha' => 'file_sha256', 'enc' => 'enc_ver', 'prio' => 15, 'fields' => array() );
		return $sources;
	}

	/** La riga della firma di una persona (senza il contenuto). */
	public static function get( int $person_id ): ?array {
		if ( $person_id <= 0 ) {
			return null;
		}
		$r = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( self::TABLE ) . ' WHERE person_id = %d', $person_id ), ARRAY_A );
		return $r ?: null;
	}

	public static function has( int $person_id ): bool {
		$r = self::get( $person_id );
		return $r && '' !== (string) $r['file_stored'];
	}

	/** Chi ha una firma, tra le persone indicate. @param int[] $person_ids @return array<int,bool> */
	public static function have( array $person_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $person_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$db  = self::db();
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out = array();
		foreach ( $db->get_col( $db->prepare( 'SELECT person_id FROM ' . Db::t( self::TABLE ) . " WHERE file_stored <> '' AND person_id IN ($in)", $ids ) ) ?: array() as $pid ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- i segnaposto sono %d, uno per id
			$out[ (int) $pid ] = true;
		}
		return $out;
	}

	// ---------- Caricamento ----------

	/**
	 * Controlla e sistema un file caricato (una voce di $_FILES): serve all'anteprima, prima di salvare.
	 *
	 * @return array{png:string,w:int,h:int}
	 * @throws \InvalidArgumentException
	 */
	public static function process_upload( array $f ): array {
		$err = (int) ( $f['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err || (int) ( $f['size'] ?? 0 ) > SignatureImage::MAX_BYTES ) {
			throw new \InvalidArgumentException( Texts::t( SignatureImage::MSG_TOO_BIG ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$tmp = (string) ( $f['tmp_name'] ?? '' );
		if ( UPLOAD_ERR_OK !== $err || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli l\'immagine della firma (JPG o PNG).' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$bytes = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file appena caricato, sul disco del server
		return self::process( $bytes );
	}

	/**
	 * Sistema l'immagine (vedi {@see SignatureImage::clean()}). La memoria si alza come per le immagini di WordPress: una foto del telefono è grande.
	 *
	 * @return array{png:string,w:int,h:int}
	 * @throws \InvalidArgumentException
	 */
	public static function process( string $bytes ): array {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		try {
			return SignatureImage::clean( $bytes );
		} catch ( \InvalidArgumentException $e ) {
			throw new \InvalidArgumentException( Texts::t( $e->getMessage() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
	}

	/**
	 * Salva (o sostituisce) la firma di una persona: il PNG già sistemato, cifrato nella cartella riservata.
	 *
	 * @param string $by chi l'ha caricata: 'socio' dall'area soci, altrimenti '' (l'utente collegato)
	 * @throws \InvalidArgumentException
	 */
	public static function save_png( int $person_id, string $png, string $by = '' ): void {
		if ( ! Plugin::people()->get( $person_id ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Persona non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$img = SignatureImage::is_png( $png ) ? Pdf::load_image( $png ) : null;
		if ( ! $img || empty( $img['smask'] ) ) { // solo il PNG trasparente che esce dalla sistemazione
			throw new \InvalidArgumentException( Texts::t( SignatureImage::MSG_UNREADABLE ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$mode = FileKey::mode();
		if ( 'blocked' !== $mode && 'encrypt' !== $mode ) { // la firma non si salva mai in chiaro (con la chiave bloccata lo dice il salvataggio)
			throw new \InvalidArgumentException( Texts::t( 'La firma non è stata salvata: questo server non ha la libreria di cifratura (sodium) e la firma non si salva in chiaro. Chiedi a chi gestisce il server di attivare l\'estensione sodium di PHP.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$tmp = PrivateFolder::temp_file( 'firma' ); // il PNG in chiaro resta solo il tempo di cifrarlo, dentro la cartella riservata
		if ( '' === $tmp || false === file_put_contents( $tmp, $png ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- file temporaneo nella cartella riservata, tolto subito dopo
			if ( '' !== $tmp ) {
				wp_delete_file( $tmp );
			}
			throw new \InvalidArgumentException( Texts::t( 'La firma non si è potuta salvare: controlla i permessi della cartella dei file riservati.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		try {
			$saved = Attachments::save_file( array( 'tmp_name' => $tmp, 'name' => 'firma.png', 'size' => strlen( $png ), 'mime' => 'image/png' ), true );
		} finally {
			wp_delete_file( $tmp );
		}
		$old = self::get( $person_id );
		$row = array(
			'file_stored' => $saved['stored'],
			'file_sha256' => $saved['sha256'],
			'enc_ver'     => $saved['enc_ver'],
			'uploaded_by' => 'socio' === $by ? 'socio' : (string) get_current_user_id(),
			'uploaded_at' => Db::now(),
		);
		$ok = $old
			? false !== self::db()->update( Db::t( self::TABLE ), $row, array( 'person_id' => $person_id ) )
			: (bool) self::db()->insert( Db::t( self::TABLE ), $row + array( 'person_id' => $person_id ) );
		if ( ! $ok ) {
			Attachments::delete_stored( (string) $saved['stored'] ); // niente file orfano nella cartella riservata
			throw new \InvalidArgumentException( Texts::t( 'La firma non è stata salvata: riprova.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( $old && '' !== (string) $old['file_stored'] ) {
			Attachments::delete_stored( (string) $old['file_stored'] ); // la firma di prima non resta sul disco
		}
		Audit::log( $old ? 'signature.replaced' : 'signature.saved', 'person', $person_id, 'socio' === $by ? array( 'via' => 'area soci' ) : array() ); // solo l'azione, mai l'immagine
	}

	// ---------- Lettura ----------

	/**
	 * Il PNG della firma, decifrato e controllato con la sua impronta. Vuoto se la persona non ha una firma o se il file non si apre (chiave mancante,
	 * file diverso da quello salvato): l'attestato esce allora con la riga vuota.
	 */
	public static function bytes( int $person_id ): string {
		$r = self::get( $person_id );
		if ( ! $r ) {
			return '';
		}
		$rel = AttachmentRules::stored_name( (string) $r['file_stored'] );
		$abs = '' !== $rel ? Attachments::dir() . '/' . $rel : '';
		if ( '' === $abs || ! is_readable( $abs ) ) {
			return '';
		}
		$buf = '';
		if ( PrivateFiles::is_enc( $abs, $rel, $r['enc_ver'] ) ) {
			$in = fopen( $abs, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- file riservato, letto a flusso per decifrarlo
			if ( false === $in ) {
				return '';
			}
			try {
				FileCrypt::decrypt_stream(
					$in,
					function ( string $d ) use ( &$buf ): void {
						if ( strlen( $buf ) + strlen( $d ) > SignatureImage::MAX_BYTES ) {
							throw new FileCryptError( FileCryptError::FORMAT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- codice di errore interno, non testo da mostrare
						}
						$buf .= $d;
					},
					PrivateFiles::key_for(),
					PrivateFiles::ad( $rel )
				);
			} catch ( FileCryptError $e ) {
				$buf = '';
			}
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- file riservato, letto a flusso per decifrarlo
		} else {
			$buf = (string) file_get_contents( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file riservato sul disco del server (salvato prima della cifratura)
		}
		if ( '' === $buf || ( '' !== (string) $r['file_sha256'] && ! hash_equals( strtolower( (string) $r['file_sha256'] ), hash( 'sha256', $buf ) ) ) ) {
			return '';
		}
		return $buf;
	}

	// ---------- Cancellazione ----------

	/** Toglie la firma di una persona (riga e file). @return bool true se c'era */
	public static function delete( int $person_id, string $by = '' ): bool {
		if ( ! self::remove( $person_id ) ) {
			return false;
		}
		Audit::log( 'signature.deleted', 'person', $person_id, 'socio' === $by ? array( 'via' => 'area soci' ) : array() );
		return true;
	}

	private static function remove( int $person_id ): bool {
		$r = self::get( $person_id );
		if ( ! $r ) {
			return false;
		}
		self::db()->delete( Db::t( self::TABLE ), array( 'person_id' => $person_id ) ); // si cancella davvero: non resta nulla nel database
		Attachments::delete_stored( (string) $r['file_stored'] ); // né sul disco (né nelle copie di sicurezza successive)
		return true;
	}

	// ---------- Privacy ----------

	/** Anonimizzazione della persona (azione `asem_person_anonymized`): la firma si cancella del tutto. @param int|string $person_id */
	public static function anonymize( $person_id ): void {
		self::remove( (int) $person_id );
	}

	/**
	 * Esportazione dei dati della persona: la firma come immagine leggibile (PNG in un indirizzo «data:»), apribile senza il programma.
	 *
	 * @param array      $data
	 * @param int|string $person_id
	 */
	public static function privacy_export( $data, $person_id ): array {
		$data = (array) $data;
		$png  = self::has( (int) $person_id ) ? self::bytes( (int) $person_id ) : '';
		if ( '' !== $png ) {
			$data['firma_attestati'] = 'data:image/png;base64,' . base64_encode( $png ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- immagine dentro il file dei dati, non codice
		}
		return $data;
	}

	/**
	 * Le firme come file leggibili, per lo scarico di chi lascia il programma: un PNG per persona, con un nome che dice di chi è.
	 * Il contenuto si legge una firma alla volta con {@see bytes()}.
	 *
	 * @return array[] name (percorso dentro lo scarico), person_id
	 */
	public static function readable_files(): array {
		$out  = array();
		$rows = self::db()->get_results( 'SELECT s.person_id, p.first_name, p.last_name FROM ' . Db::t( self::TABLE ) . ' s JOIN ' . Db::t( 'people' ) . " p ON p.id = s.person_id WHERE s.file_stored <> '' ORDER BY p.last_name, p.first_name", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nessun valore esterno, solo nomi di tabella del plugin
		foreach ( $rows as $r ) {
			$slug  = strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', Text::normalize( $r['last_name'] . ' ' . $r['first_name'] ) ) );
			$out[] = array( 'name' => 'firme-attestati/' . trim( $slug, '-' ) . '-' . (int) $r['person_id'] . '.png', 'person_id' => (int) $r['person_id'] );
		}
		return $out;
	}
}
