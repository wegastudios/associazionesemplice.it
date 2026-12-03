<?php
namespace Portale;

/**
 * Registrazione prima del checkout (decisione di Luca, 3/12/2026): chi vuole comprare crea l'account con email, password e
 * dati di fatturazione, entra subito e poi va a pagare. L'email si conferma dopo, con il link che riceve (finché non lo
 * apre `email_unconfirmed` resta a 1: può pagare, ma la chiave si vede solo a email confermata).
 */
final class Registration {

	const KINDS = array(
		'private'      => 'Privato',
		'ente'         => 'Associazione o altro ente',
		'professional' => 'Professionista o impresa',
	);

	const FIELDS = array( 'kind', 'name', 'tax_code', 'vat_id', 'address', 'zip', 'city', 'province', 'sdi_code', 'pec' );

	/**
	 * Controlla e ripulisce i dati di fatturazione.
	 *
	 * @return array kind, name, tax_code, vat_id, address, zip, city, province, sdi_code, pec
	 * @throws UserError con il motivo, in italiano
	 */
	public static function cleanBilling( array $in ): array {
		$s = function ( string $k, int $max ) use ( $in ): string {
			return mb_substr( trim( preg_replace( '/\s+/', ' ', (string) ( $in[ $k ] ?? '' ) ) ), 0, $max );
		};
		$kind = $s( 'kind', 12 );
		if ( ! isset( self::KINDS[ $kind ] ) ) {
			throw new UserError( 'Scegli se sei un privato, un ente o un professionista.' );
		}
		$name = $s( 'name', 150 );
		if ( mb_strlen( $name ) < 2 ) {
			throw new UserError( 'private' === $kind ? 'Scrivi nome e cognome.' : 'Scrivi la ragione sociale o il nome dell\'ente.' );
		}
		$tax = strtoupper( str_replace( ' ', '', $s( 'tax_code', 20 ) ) );
		$vat = strtoupper( str_replace( ' ', '', $s( 'vat_id', 20 ) ) );
		if ( 0 === strpos( $vat, 'IT' ) ) {
			$vat = substr( $vat, 2 );
		}
		$cfPerson = (bool) preg_match( '/^[A-Z]{6}\d{2}[A-Z]\d{2}[A-Z]\d{3}[A-Z]$/', $tax );
		$cfEntity = (bool) preg_match( '/^\d{11}$/', $tax );
		if ( 'private' === $kind ) {
			if ( ! $cfPerson ) {
				throw new UserError( 'Il codice fiscale non è valido: sono 16 caratteri, per esempio RSSMRA80A01H501U.' );
			}
			$vat = '';
		} else {
			if ( ! $cfPerson && ! $cfEntity ) {
				throw new UserError( 'Il codice fiscale non è valido: 16 caratteri per una persona, 11 cifre per un ente.' );
			}
			if ( '' !== $vat && ! preg_match( '/^\d{11}$/', $vat ) ) {
				throw new UserError( 'La partita IVA non è valida: sono 11 cifre.' );
			}
			if ( 'professional' === $kind && '' === $vat ) {
				throw new UserError( 'Per un professionista o un\'impresa serve la partita IVA.' );
			}
		}
		$address = $s( 'address', 190 );
		$zip     = $s( 'zip', 10 );
		$city    = $s( 'city', 80 );
		$prov    = strtoupper( $s( 'province', 4 ) );
		if ( mb_strlen( $address ) < 4 || ! preg_match( '/^\d{5}$/', $zip ) || mb_strlen( $city ) < 2 || ! preg_match( '/^[A-Z]{2}$/', $prov ) ) {
			throw new UserError( 'Completa l\'indirizzo: via e numero, CAP di 5 cifre, città e sigla della provincia (per esempio NA).' );
		}
		$sdi = strtoupper( str_replace( ' ', '', $s( 'sdi_code', 10 ) ) );
		if ( '' !== $sdi && ! preg_match( '/^[A-Z0-9]{7}$/', $sdi ) ) {
			throw new UserError( 'Il codice destinatario ha 7 caratteri (lettere e cifre). Se non ce l\'hai lascia vuoto.' );
		}
		$pec = strtolower( $s( 'pec', 190 ) );
		if ( '' !== $pec && ! Billing::validEmail( $pec ) ) {
			throw new UserError( 'L\'indirizzo PEC non è valido. Se non ce l\'hai lascia vuoto.' );
		}
		return array(
			'kind' => $kind, 'name' => $name, 'tax_code' => $tax, 'vat_id' => $vat, 'address' => $address,
			'zip' => $zip, 'city' => $city, 'province' => $prov, 'sdi_code' => $sdi, 'pec' => $pec,
		);
	}

	/** I dati di fatturazione ci sono tutti? (serve per passare al checkout) */
	public static function billingComplete( array $cust ): bool {
		try {
			self::cleanBilling( $cust );
			return ! empty( $cust['billing_at'] );
		} catch ( UserError $e ) {
			return false;
		}
	}

	/** Salva i dati di fatturazione di un cliente già registrato. @throws UserError */
	public static function saveBilling( Db $db, string $customerId, array $in ): void {
		$d = self::cleanBilling( $in );
		$db->run(
			'UPDATE customers SET kind = ?, name = ?, tax_code = ?, vat_id = ?, address = ?, zip = ?, city = ?, province = ?, sdi_code = ?, pec = ?, billing_at = ? WHERE id = ?',
			array( $d['kind'], $d['name'], $d['tax_code'], '' === $d['vat_id'] ? null : $d['vat_id'], $d['address'], $d['zip'], $d['city'], $d['province'], '' === $d['sdi_code'] ? null : $d['sdi_code'], '' === $d['pec'] ? null : $d['pec'], Db::now(), $customerId )
		);
	}

	/**
	 * Crea l'account: cliente nuovo con password e dati di fatturazione, email da confermare.
	 *
	 * @param array $in email, password, accept, più i campi di {@see cleanBilling}
	 * @return array riga del cliente
	 * @throws UserError
	 */
	public static function create( Db $db, Auth $auth, array $in ): array {
		$email = strtolower( trim( (string) ( $in['email'] ?? '' ) ) );
		if ( ! Billing::validEmail( $email ) ) {
			throw new UserError( 'Indirizzo email non valido.' );
		}
		if ( empty( $in['accept'] ) ) {
			throw new UserError( 'Per registrarti serve accettare l\'informativa sulla privacy e i termini di utilizzo.' );
		}
		$billing = self::cleanBilling( $in );
		$existing = $db->one( 'SELECT id FROM customers WHERE email = ?', array( $email ) );
		if ( $existing ) {
			throw new UserError( 'Questa email è già registrata: entra con la tua password dalla pagina «Accedi» (se l\'hai dimenticata, trovi lì il link per sceglierne una nuova).' );
		}
		$password = (string) ( $in['password'] ?? '' );
		// La password si controlla prima di creare qualsiasi cosa: se non va bene non resta un cliente a metà.
		$min = Settings::limit( 'password_min' );
		if ( mb_strlen( $password ) < $min || mb_strlen( $password ) > 200 ) {
			throw new UserError( 'La password deve avere da ' . $min . ' a 200 caratteri.' );
		}
		if ( 0 === strcasecmp( $password, $email ) ) {
			throw new UserError( 'La password non può essere uguale all\'email.' );
		}
		$id = Db::id();
		$db->run( 'INSERT INTO customers (id, email, created_at, email_unconfirmed) VALUES (?,?,?,1)', array( $id, $email, Db::now() ) );
		$auth->setPassword( $id, $password, $email );
		self::saveBilling( $db, $id, $billing );
		return $db->one( 'SELECT * FROM customers WHERE id = ?', array( $id ) );
	}

	/** Il link ricevuto per email prova che l'indirizzo è del cliente. */
	public static function confirmEmail( Db $db, string $customerId ): void {
		$db->run( 'UPDATE customers SET email_unconfirmed = 0 WHERE id = ? AND email_unconfirmed <> 0', array( $customerId ) );
	}

	public static function emailConfirmed( array $cust ): bool {
		return empty( $cust['email_unconfirmed'] );
	}
}
