<?php
namespace Portale;

/**
 * Ponte SDI SIMULATO per il modulo Fattura elettronica del gestionale. Stessa interfaccia che avrà il ponte vero, ma nessun fornitore e nessun contatto con lo SDI:
 * gli stati avanzano col tempo e le fatture passive sono finte. Spento di default: si accende con `sdi.mode` = `simulated` in config.php.
 *
 * Chiamate firmate dal SaaS come le altre (EdDSA, `typ` = `sdi`, vita massima 600 s, `jti` usa-e-getta). Il token va in `Authorization: Bearer` oppure in
 * `X-Sdi-Token` (alcuni hosting tolgono `Authorization`). Claim: `org` (id dell'associazione, sotto-conto), `op` (`send`, `status` o `passive`, uguale alla chiamata)
 * e, per l'invio, `sha256` del corpo.
 *
 *  - POST /api/saas/v1/sdi/invia   {file_name, xml, client_ref} → {bridge_id}   (stesso `client_ref` = stesso `bridge_id`, nessun doppio invio)
 *  - GET  /api/saas/v1/sdi/stato?bridge_id=… → {bridge_id, state, notice, updated_at}
 *  - GET  /api/saas/v1/sdi/passive?after=<id>&limit=<n> → {items:[{id, file_name, received_at, xml}]} in ordine crescente
 *
 * Stati: queued, sent, delivered, undelivered, accepted, declined, rejected, impossible (RC, MC, NE, NS, AT). Per provare i casi non felici basta scrivere nel file
 * XML (anche in un commento) SIM_SCARTO, SIM_MANCATA, SIM_RIFIUTO o SIM_IMPOSSIBILE.
 * Errori: HTTP 4xx/5xx con {message, code}; si riprovano solo 429 e 5xx.
 *
 * Nel database: solo righe della tabella `events` (provider `sdisim:<caso>`, id = ora dell'invio nel campo `processed_at`), nessuna tabella nuova e nessun permesso in più.
 * Non c'è nessun fornitore: il contenuto delle fatture non si conserva (solo l'impronta nel nome della riga).
 */
final class SdiBridge {

	public const PREFIX    = '/api/saas/v1/sdi/';
	public const MAX_XML   = 5242880;
	public const MAX_BODY  = 7340032; // l'XML in una stringa JSON può crescere con le sequenze di escape
	public const PER_HOUR  = 600;
	public const PASSIVE_H = 6;       // fatture passive finte: una all'ora, al massimo le ultime sei

	/** caso → provider nella tabella events. */
	private const CASES = array( 'ok' => 'sdisim:ok', 'sc' => 'sdisim:sc', 'mc' => 'sdisim:mc', 'ri' => 'sdisim:ri', 'at' => 'sdisim:at' );

	public static function handles( string $path ): bool {
		return 0 === strpos( $path, self::PREFIX );
	}

	public static function mode(): string {
		return 'simulated' === (string) Config::get( 'sdi.mode', 'off' ) ? 'simulated' : 'off';
	}

	/**
	 * @param array<string,string> $query parametri della richiesta
	 * @return array{0:int,1:array} codice HTTP e corpo
	 */
	public static function handle( Db $db, string $method, string $path, string $token, array $query, string $body, ?int $now = null ): array {
		$now = $now ?? time();
		if ( 'simulated' !== self::mode() ) {
			return self::err( 404, 'ponte_spento', 'Il ponte della fattura elettronica non è attivo.' );
		}
		$op = array( 'invia' => 'send', 'stato' => 'status', 'passive' => 'passive' )[ substr( $path, strlen( self::PREFIX ) ) ] ?? null;
		if ( null === $op ) {
			return self::err( 404, 'percorso_sconosciuto', 'Percorso non riconosciuto.' );
		}
		if ( ( 'send' === $op ) !== ( 'POST' === $method ) || ( 'send' !== $op && 'GET' !== $method ) ) {
			return self::err( 405, 'metodo_non_ammesso', 'Metodo non ammesso per questo percorso.' );
		}
		$c = '' !== $token ? Catalog::verifyToken( $token, 'sdi', $now ) : null;
		if ( ! $c || ! is_string( $c['org'] ?? null ) || '' === $c['org'] || strlen( $c['org'] ) > 64 || ( $c['op'] ?? '' ) !== $op ) {
			return self::err( 401, 'firma_non_valida', 'Firma non valida o scaduta.' );
		}
		if ( 'send' === $op && strlen( $body ) > self::MAX_BODY ) {
			return self::err( 413, 'xml_troppo_grande', 'Il file supera i 5 MB.' );
		}
		if ( 'send' === $op && ( ! is_string( $c['sha256'] ?? null ) || ! hash_equals( hash( 'sha256', $body ), strtolower( $c['sha256'] ) ) ) ) {
			return self::err( 401, 'firma_non_valida', 'La firma non corrisponde al contenuto inviato.' );
		}
		$db->run( 'DELETE FROM seen_jti WHERE exp < ?', array( $now - 3600 ) );
		try {
			$db->run( 'INSERT INTO seen_jti (jti, exp) VALUES (?,?)', array( 'sdi:' . substr( $c['jti'], 0, 59 ), (int) $c['exp'] ) );
		} catch ( \PDOException $e ) {
			if ( ! Db::isDuplicate( $e ) ) {
				throw $e;
			}
			return self::err( 401, 'firma_gia_usata', 'Firma già usata: ne serve una nuova per ogni chiamata.' );
		}
		if ( ! RateLimit::hit( $db, 'sdi', $c['org'], self::PER_HOUR, $now ) ) {
			$out = self::err( 429, 'troppe_richieste', 'Troppe richieste per questa associazione: riprova tra poco.' );
			$out[1]['retry_after'] = 3600 - ( $now % 3600 );
			return $out;
		}
		if ( 'send' === $op ) {
			return self::send( $db, $c['org'], $body, $now );
		}
		return 'status' === $op ? self::status( $db, (string) ( $query['bridge_id'] ?? '' ), $now ) : self::passive( $c['org'], (string) ( $query['after'] ?? '' ), (string) ( $query['limit'] ?? '' ), $now );
	}

	/** @return array{0:int,1:array} */
	private static function send( Db $db, string $org, string $body, int $now ): array {
		$b = strlen( $body ) <= self::MAX_BODY ? json_decode( $body, true ) : null;
		if ( ! is_array( $b ) || ! is_string( $b['file_name'] ?? null ) || ! is_string( $b['xml'] ?? null ) || ! is_string( $b['client_ref'] ?? null ) ) {
			return self::err( 400, 'richiesta_non_valida', 'Servono file_name, xml e client_ref.' );
		}
		if ( '' === $b['client_ref'] || strlen( $b['client_ref'] ) > 64 ) {
			return self::err( 400, 'richiesta_non_valida', 'client_ref vuoto o più lungo di 64 caratteri.' );
		}
		if ( strlen( $b['xml'] ) > self::MAX_XML ) {
			return self::err( 413, 'xml_troppo_grande', 'Il file supera i 5 MB.' );
		}
		if ( 1 !== preg_match( '/^[A-Z]{2}[A-Za-z0-9]{2,28}_[A-Za-z0-9]{1,5}\.xml$/', $b['file_name'] ) ) {
			return self::err( 422, 'nome_file_non_valido', 'Il nome del file non è nel formato SDI (per esempio IT01234567890_00001.xml).' );
		}
		$why = self::xmlProblem( $b['xml'] );
		if ( null !== $why ) {
			return self::err( 422, 'xml_non_valido', $why );
		}
		$id = 'sim-' . substr( hash( 'sha256', $org . '|' . $b['client_ref'] ), 0, 32 );
		if ( null === self::find( $db, $id ) ) {
			if ( 0 === $now % 10 ) { // pulizia delle righe vecchie: non serve a ogni invio
				$db->run( "DELETE FROM events WHERE provider LIKE 'sdisim:%' AND processed_at < ?", array( gmdate( 'Y-m-d H:i:s', $now - 30 * 86400 ) ) );
			}
			try {
				$db->run( 'INSERT INTO events (provider, event_id, processed_at) VALUES (?,?,?)', array( self::CASES[ self::scenario( $b['xml'] ) ], $id, gmdate( 'Y-m-d H:i:s', $now ) ) );
			} catch ( \PDOException $e ) {
				if ( ! Db::isDuplicate( $e ) ) { // un altro invio uguale l'ha scritta un attimo prima: stesso bridge_id
					throw $e;
				}
			}
		}
		return array( 200, array( 'bridge_id' => $id ) );
	}

	/** @return array{0:int,1:array} */
	private static function status( Db $db, string $id, int $now ): array {
		$row = 1 === preg_match( '/^sim-[0-9a-f]{32}$/', $id ) ? self::find( $db, $id ) : null;
		if ( null === $row ) {
			return self::err( 404, 'bridge_id_sconosciuto', 'Invio non trovato.' );
		}
		list( $state, $notice, $at ) = self::timeline( $row['case'], $row['at'], $now );
		return array( 200, array( 'bridge_id' => $id, 'state' => $state, 'notice' => $notice, 'updated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $at ) ) );
	}

	/** @return array{0:int,1:array} */
	private static function passive( string $org, string $after, string $limit, int $now ): array {
		if ( '' !== $after && 1 !== preg_match( '/^\d{1,12}$/', $after ) || '' !== $limit && 1 !== preg_match( '/^\d{1,3}$/', $limit ) ) {
			return self::err( 400, 'richiesta_non_valida', 'after e limit devono essere numeri.' );
		}
		$max   = max( 1, min( 50, '' === $limit ? 20 : (int) $limit ) );
		$cur   = intdiv( $now, 3600 );
		$first = max( (int) ( '' === $after ? 0 : $after ) + 1, $cur - self::PASSIVE_H + 1 );
		$items = array();
		for ( $h = $first; $h <= $cur && count( $items ) < $max; $h++ ) {
			$items[] = array(
				'id'          => (string) $h,
				'file_name'   => 'IT00000000000_' . strtoupper( substr( str_pad( base_convert( (string) $h, 10, 36 ), 5, '0', STR_PAD_LEFT ), -5 ) ) . '.xml',
				'received_at' => gmdate( 'Y-m-d\TH:i:s\Z', $h * 3600 ),
				'xml'         => self::fakeInvoice( $org, $h ),
			);
		}
		return array( 200, array( 'items' => $items ) );
	}

	/** Stato, avviso e istante dell'ultimo cambio, secondo il caso e i secondi trascorsi dall'invio. @return array{0:string,1:?string,2:int} */
	public static function timeline( string $case, int $sentAt, int $now ): array {
		$t = max( 0, $now - $sentAt );
		if ( $t < 5 ) {
			return array( 'queued', null, $sentAt );
		}
		if ( 'sc' === $case ) {
			return array( 'rejected', 'Scartata dal Sistema di Interscambio (simulato): file non conforme.', $sentAt + 5 );
		}
		if ( $t < 20 ) {
			return array( 'sent', null, $sentAt + 5 );
		}
		if ( 'mc' === $case ) {
			return array( 'undelivered', 'Il destinatario non è raggiungibile (simulato): la fattura è disponibile nella sua area dell\'Agenzia delle Entrate.', $sentAt + 20 );
		}
		if ( 'at' === $case ) {
			return $t < 120 ? array( 'undelivered', 'Consegna non riuscita (simulato).', $sentAt + 20 ) : array( 'impossible', 'Impossibilità di recapito (simulato): serve avvisare il cliente.', $sentAt + 120 );
		}
		if ( $t < 60 ) {
			return array( 'delivered', null, $sentAt + 20 );
		}
		return 'ri' === $case ? array( 'declined', 'Rifiutata dal destinatario (simulato).', $sentAt + 60 ) : array( 'accepted', 'Accettata dal destinatario (simulato).', $sentAt + 60 );
	}

	/** Il caso scelto dal file di prova. */
	public static function scenario( string $xml ): string {
		foreach ( array( 'SIM_SCARTO' => 'sc', 'SIM_MANCATA' => 'mc', 'SIM_RIFIUTO' => 'ri', 'SIM_IMPOSSIBILE' => 'at' ) as $needle => $case ) {
			if ( false !== strpos( $xml, $needle ) ) {
				return $case;
			}
		}
		return 'ok';
	}

	/** Perché l'XML non va bene (testo per l'utente), o null se è ben formato con radice FatturaElettronica e senza DOCTYPE. */
	public static function xmlProblem( string $xml ): ?string {
		if ( '' === trim( $xml ) || false !== stripos( $xml, '<!DOCTYPE' ) || false !== stripos( $xml, '<!ENTITY' ) ) {
			return 'Il file è vuoto o contiene una definizione di tipo non ammessa.';
		}
		if ( ! class_exists( '\DOMDocument' ) ) {
			return null; // senza l'estensione non si può controllare: in prova si lascia passare
		}
		$prev = libxml_use_internal_errors( true );
		$dom  = new \DOMDocument();
		$ok   = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok || ! $dom->documentElement ) {
			return 'L\'XML non è ben formato.';
		}
		if ( 'FatturaElettronica' !== $dom->documentElement->localName ) {
			return 'L\'elemento radice deve essere FatturaElettronica.';
		}
		return null;
	}

	/** @return array{case:string,at:int}|null */
	private static function find( Db $db, string $id ): ?array {
		$r = $db->one( "SELECT provider, processed_at FROM events WHERE event_id = ? AND provider LIKE 'sdisim:%'", array( $id ) );
		if ( ! $r ) {
			return null;
		}
		$case = substr( (string) $r['provider'], 7 );
		$t    = strtotime( (string) $r['processed_at'] . ' UTC' );
		return isset( self::CASES[ $case ] ) && false !== $t ? array( 'case' => $case, 'at' => (int) $t ) : null;
	}

	private static function fakeInvoice( string $org, int $h ): string {
		$n = (string) $h;
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<!-- Fattura passiva SIMULATA: dati inventati, nessun valore fiscale. -->' . "\n"
			. '<p:FatturaElettronica versione="FPR12" xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2">'
			. '<FatturaElettronicaHeader><DatiTrasmissione><IdTrasmittente><IdPaese>IT</IdPaese><IdCodice>00000000000</IdCodice></IdTrasmittente>'
			. '<ProgressivoInvio>' . htmlspecialchars( substr( $n, -5 ), ENT_XML1 ) . '</ProgressivoInvio><FormatoTrasmissione>FPR12</FormatoTrasmissione><CodiceDestinatario>0000000</CodiceDestinatario></DatiTrasmissione>'
			. '<CedentePrestatore><DatiAnagrafici><IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>00000000000</IdCodice></IdFiscaleIVA><Anagrafica><Denominazione>Fornitore Simulato Srl</Denominazione></Anagrafica></DatiAnagrafici></CedentePrestatore>'
			. '<CessionarioCommittente><DatiAnagrafici><Anagrafica><Denominazione>' . htmlspecialchars( substr( $org, 0, 40 ), ENT_XML1 ) . '</Denominazione></Anagrafica></DatiAnagrafici></CessionarioCommittente></FatturaElettronicaHeader>'
			. '<FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento><TipoDocumento>TD01</TipoDocumento><Divisa>EUR</Divisa><Data>' . gmdate( 'Y-m-d', $h * 3600 ) . '</Data><Numero>SIM-' . $n . '</Numero><ImportoTotaleDocumento>12.20</ImportoTotaleDocumento></DatiGeneraliDocumento></DatiGenerali>'
			. '<DatiBeniServizi><DettaglioLinee><NumeroLinea>1</NumeroLinea><Descrizione>Servizio di prova (simulato)</Descrizione><PrezzoUnitario>10.00</PrezzoUnitario><PrezzoTotale>10.00</PrezzoTotale><AliquotaIVA>22.00</AliquotaIVA></DettaglioLinee></DatiBeniServizi></FatturaElettronicaBody></p:FatturaElettronica>';
	}

	/** @return array{0:int,1:array} */
	private static function err( int $code, string $key, string $message ): array {
		return array( $code, array( 'message' => $message, 'code' => $key ) );
	}
}
