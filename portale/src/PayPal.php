<?php
namespace Portale;

/** PayPal Subscriptions: creazione dell'abbonamento, disdetta e verifica dei webhook. */
final class PayPal {

	private static function api(): string {
		return Config::get( 'paypal.live' ) ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
	}

	private static function token(): string {
		$auth = base64_encode( Config::get( 'paypal.client_id' ) . ':' . Config::get( 'paypal.secret' ) );
		list( $status, $raw ) = Http::send( 'POST', self::api() . '/v1/oauth2/token', array( 'Authorization: Basic ' . $auth, 'Content-Type: application/x-www-form-urlencoded' ), 'grant_type=client_credentials' );
		$d = json_decode( $raw, true );
		if ( 200 !== $status || empty( $d['access_token'] ) ) {
			throw new \RuntimeException( 'PayPal: accesso non riuscito.' );
		}
		return (string) $d['access_token'];
	}

	/** Errore dell'ultima richiesta non riuscita (`name`, `issue`), vuoto se è andata bene. */
	public static $lastError = array();

	private static function call( string $method, string $path, ?array $body = null ): array {
		self::$lastError = array();
		$headers = array( 'Authorization: Bearer ' . self::token(), 'Content-Type: application/json' );
		list( $status, $raw ) = Http::send( $method, self::api() . $path, $headers, null === $body ? null : (string) json_encode( $body ?: new \stdClass() ) );
		$d = json_decode( $raw, true );
		if ( $status < 200 || $status >= 300 ) {
			self::$lastError = array( 'name' => (string) ( $d['name'] ?? '' ), 'issue' => (string) ( $d['details'][0]['issue'] ?? '' ) );
			error_log( '[portale] PayPal ' . $method . ' ' . $path . ' HTTP ' . $status . ' ' . self::$lastError['name'] . ' ' . self::$lastError['issue'] );
			throw new \RuntimeException( 'PayPal: richiesta non riuscita (' . $status . ').' );
		}
		return is_array( $d ) ? $d : array();
	}

	/** Crea il prodotto di abbonamento (una volta sola, poi si riusa) e restituisce il suo id. */
	public static function createProduct( string $name ): string {
		$r = self::call( 'POST', '/v1/catalogs/products', array( 'name' => mb_substr( $name, 0, 120 ), 'type' => 'SERVICE', 'category' => 'SOFTWARE' ) );
		if ( empty( $r['id'] ) ) {
			throw new \RuntimeException( 'PayPal: prodotto non creato.' );
		}
		return (string) $r['id'];
	}

	/**
	 * Crea un piano di fatturazione ricorrente (mensile o annuale, senza fine) e restituisce il suo id.
	 *
	 * @param int $firstCents se maggiore di zero, il primo periodo costa questo importo (codice promo) e dal secondo si paga `$cents`
	 */
	public static function createPlan( string $productId, int $cents, string $interval, string $name, int $firstCents = 0 ): string {
		$freq   = array( 'interval_unit' => 'year' === $interval ? 'YEAR' : 'MONTH', 'interval_count' => 1 );
		$price  = function ( int $c ): array {
			return array( 'fixed_price' => array( 'value' => number_format( $c / 100, 2, '.', '' ), 'currency_code' => 'EUR' ) );
		};
		$cycles = array();
		if ( $firstCents > 0 ) {
			$cycles[] = array( 'frequency' => $freq, 'tenure_type' => 'TRIAL', 'sequence' => 1, 'total_cycles' => 1, 'pricing_scheme' => $price( $firstCents ) );
		}
		$cycles[] = array( 'frequency' => $freq, 'tenure_type' => 'REGULAR', 'sequence' => count( $cycles ) + 1, 'total_cycles' => 0, 'pricing_scheme' => $price( $cents ) );
		$r = self::call( 'POST', '/v1/billing/plans', array(
			'product_id'          => $productId,
			'name'                => mb_substr( $name, 0, 120 ),
			'status'              => 'ACTIVE',
			'billing_cycles'      => $cycles,
			'payment_preferences' => array( 'auto_bill_outstanding' => true, 'setup_fee_failure_action' => 'CANCEL', 'payment_failure_threshold' => 3 ),
		) );
		if ( empty( $r['id'] ) ) {
			throw new \RuntimeException( 'PayPal: piano non creato.' );
		}
		return (string) $r['id'];
	}

	/** @return string indirizzo dove il cliente approva l'abbonamento */
	public static function approvalUrl( string $subscriptionId, string $email, string $planId ): string {
		$r = self::call( 'POST', '/v1/billing/subscriptions', array(
			'plan_id'             => $planId,
			'custom_id'           => $subscriptionId,
			'subscriber'          => array( 'email_address' => $email ),
			'application_context' => array(
				'brand_name'          => 'Associazione Semplice',
				'user_action'         => 'SUBSCRIBE_NOW',
				'return_url'          => Config::get( 'base_url' ) . '/grazie',
				'cancel_url'          => Config::get( 'base_url' ) . '/',
			),
		) );
		foreach ( (array) ( $r['links'] ?? array() ) as $l ) {
			if ( 'approve' === ( $l['rel'] ?? '' ) && ! empty( $l['href'] ) ) {
				return (string) $l['href'];
			}
		}
		throw new \RuntimeException( 'PayPal non ha restituito l\'indirizzo di approvazione.' );
	}

	/**
	 * Pagamento singolo: crea l'ordine e restituisce [id ordine, indirizzo di approvazione].
	 *
	 * @return array [string $orderId, string $approvalUrl]
	 */
	public static function createOrder( string $subscriptionId, int $cents, string $description ): array {
		$r = self::call( 'POST', '/v2/checkout/orders', array(
			'intent'              => 'CAPTURE',
			'purchase_units'      => array( array(
				'reference_id' => $subscriptionId,
				'custom_id'    => $subscriptionId,
				'description'  => mb_substr( $description, 0, 120 ),
				'amount'       => array( 'currency_code' => 'EUR', 'value' => number_format( $cents / 100, 2, '.', '' ) ),
			) ),
			'application_context' => array(
				'brand_name'  => 'Associazione Semplice',
				'user_action' => 'PAY_NOW',
				'return_url'  => Config::get( 'base_url' ) . '/paypal/ritorno',
				'cancel_url'  => Config::get( 'base_url' ) . '/',
			),
		) );
		foreach ( (array) ( $r['links'] ?? array() ) as $l ) {
			if ( in_array( $l['rel'] ?? '', array( 'approve', 'payer-action' ), true ) && ! empty( $l['href'] ) && ! empty( $r['id'] ) ) {
				return array( (string) $r['id'], (string) $l['href'] );
			}
		}
		throw new \RuntimeException( 'PayPal non ha restituito l\'indirizzo di approvazione.' );
	}

	/** Incassa un ordine approvato dal cliente. @return bool true se il pagamento è completato */
	public static function captureOrder( string $orderId ): bool {
		$r = self::call( 'POST', '/v2/checkout/orders/' . rawurlencode( $orderId ) . '/capture', array() );
		return 'COMPLETED' === ( $r['status'] ?? '' );
	}

	public static function cancel( string $paypalSubscription ): void {
		self::call( 'POST', '/v1/billing/subscriptions/' . rawurlencode( $paypalSubscription ) . '/cancel', array( 'reason' => 'Disdetta richiesta dal cliente' ) );
	}

	/**
	 * Rimborsa l'ultimo pagamento riuscito di un abbonamento (tutto, o `$cents`).
	 *
	 * @return array `id` del rimborso e `cents` rimborsati
	 * @throws UserError se non c'è nulla da rimborsare o PayPal rifiuta
	 */
	public static function refundLatest( string $paypalSubscription, ?int $cents ): array {
		try {
			$list = self::call( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $paypalSubscription ) . '/transactions?start_time=' . rawurlencode( gmdate( 'Y-m-d\T00:00:00\Z', time() - 800 * 86400 ) ) . '&end_time=' . rawurlencode( gmdate( 'Y-m-d\T00:00:00\Z', time() + 86400 ) ) );
		} catch ( \RuntimeException $e ) {
			throw new UserError( 'Non riesco a leggere i pagamenti su PayPal: fai il rimborso dalla dashboard di PayPal.' );
		}
		$best = null;
		foreach ( (array) ( $list['transactions'] ?? array() ) as $t ) {
			if ( 'COMPLETED' === ( $t['status'] ?? '' ) && ! empty( $t['id'] ) && ( null === $best || (string) ( $t['time'] ?? '' ) > (string) ( $best['time'] ?? '' ) ) ) {
				$best = $t;
			}
		}
		if ( ! $best ) {
			throw new UserError( 'Su PayPal non risulta nessun pagamento completato di questo abbonamento: non c\'è nulla da rimborsare.' );
		}
		$body = array();
		if ( null !== $cents ) {
			$body = array( 'amount' => array( 'value' => number_format( $cents / 100, 2, '.', '' ), 'currency_code' => (string) ( $best['amount_with_breakdown']['gross_amount']['currency_code'] ?? 'EUR' ) ) );
		}
		try {
			$r = self::call( 'POST', '/v2/payments/captures/' . rawurlencode( (string) $best['id'] ) . '/refund', $body );
		} catch ( \RuntimeException $e ) {
			$why = (string) ( self::$lastError['issue'] ?? '' );
			throw new UserError( 'PayPal non ha eseguito il rimborso' . ( '' !== $why ? ' (' . $why . ')' : '' ) . ': controlla l\'importo, o se il pagamento è già stato rimborsato.' );
		}
		$value = (string) ( $r['amount']['value'] ?? ( null !== $cents ? number_format( $cents / 100, 2, '.', '' ) : ( $best['amount_with_breakdown']['gross_amount']['value'] ?? '0' ) ) );
		return array( 'id' => (string) ( $r['id'] ?? '' ), 'cents' => (int) round( (float) $value * 100 ) );
	}

	/** Un pagamento da abbonamento (sale): `billing_agreement_id` e stato (completed, refunded, partially_refunded…). */
	public static function sale( string $saleId ): array {
		return self::call( 'GET', '/v1/payments/sale/' . rawurlencode( $saleId ) );
	}

	/** Verifica la firma con l'API di PayPal (verify-webhook-signature). @param array $headers intestazioni in minuscolo */
	public static function verify( string $payload, array $headers ): bool {
		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) || '' === (string) Config::get( 'paypal.webhook_id', '' ) ) {
			return false;
		}
		try {
			$r = self::call( 'POST', '/v1/notifications/verify-webhook-signature', array(
				'auth_algo'         => $headers['paypal-auth-algo'] ?? '',
				'cert_url'          => $headers['paypal-cert-url'] ?? '',
				'transmission_id'   => $headers['paypal-transmission-id'] ?? '',
				'transmission_sig'  => $headers['paypal-transmission-sig'] ?? '',
				'transmission_time' => $headers['paypal-transmission-time'] ?? '',
				'webhook_id'        => Config::get( 'paypal.webhook_id' ),
				'webhook_event'     => $event,
			) );
		} catch ( \RuntimeException $e ) {
			return false;
		}
		return 'SUCCESS' === ( $r['verification_status'] ?? '' );
	}
}
