<?php
namespace Portale;

/**
 * Abbonamenti e licenze: dalla scelta del piano alla licenza sul server Wega.
 * Tre modi di avere una licenza: gratuita (con conferma email), a pagamento (ricorrente o singolo, Stripe o PayPal),
 * prova Pro (una volta per licenza gratuita) ed emissione manuale dal pannello.
 */
final class Billing {

	/** @var Db */
	private $db;
	/** @var WegaClient */
	private $wega;
	/** @var string Avviso dell'ultima eliminazione di un cliente (operazione non ancora offerta da Wega). */
	public $warning = '';

	public function wega(): WegaClient {
		return $this->wega;
	}

	public function __construct( Db $db, WegaClient $wega ) {
		$this->db   = $db;
		$this->wega = $wega;
	}

	// --- Lettura ------------------------------------------------------------------------------------------------

	/** Cambio di piano (upgrade subito, downgrade al rinnovo). */
	public function planChange(): PlanChange {
		return new PlanChange( $this->db, $this );
	}

	/**
	 * Solo indirizzi «semplici»: filter_var accetta anche la parte prima della chiocciola tra virgolette (con virgole, apici, parentesi, @),
	 * che certi server di posta leggono in modo diverso e che finirebbe in pagine e messaggi del pannello.
	 */
	public static function validEmail( string $email ): bool {
		return strlen( $email ) <= 190 && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) && ! preg_match( '/["\s,;<>()\[\]\\\\]/', $email );
	}
	public function customer( string $email ): array {
		$email = strtolower( trim( $email ) );
		if ( ! self::validEmail( $email ) ) {
			throw new UserError( 'Indirizzo email non valido.' );
		}
		$c = $this->db->one( 'SELECT * FROM customers WHERE email = ?', array( $email ) );
		if ( $c ) {
			return $c;
		}
		$c = array( 'id' => Db::id(), 'email' => $email, 'created_at' => Db::now() );
		$this->db->run( 'INSERT INTO customers (id, email, created_at) VALUES (?,?,?)', array_values( $c ) );
		return $c;
	}

	public function subscription( string $id ): ?array {
		return $this->db->one( 'SELECT * FROM subscriptions WHERE id = ?', array( $id ) );
	}

	public function byProviderRef( string $provider, string $ref ): ?array {
		return '' === $ref ? null : $this->db->one( 'SELECT * FROM subscriptions WHERE provider = ? AND provider_ref = ?', array( $provider, $ref ) );
	}

	/** Licenze visibili al cliente: niente richieste mai pagate né pagamenti confluiti in un rinnovo. */
	public function forCustomer( string $customerId ): array {
		return $this->db->all( "SELECT * FROM subscriptions WHERE customer_id = ? AND status NOT IN ('pending','merged') ORDER BY created_at DESC", array( $customerId ) );
	}

	/** Rinnovo automatico da parte del provider (Stripe/PayPal in modalità ricorrente)? */
	public function isRecurring( array $sub ): bool {
		return in_array( $sub['provider'], array( 'stripe', 'paypal' ), true ) && 'once' !== ( $sub['mode'] ?? 'recurring' );
	}

	/** Ci sono pagamenti online attivi (Stripe o PayPal configurati)? Se no, le pagine di vendita non mostrano «Scegli» ma «Avvisami». */
	public static function paymentsOn(): bool {
		return '' !== (string) Config::get( 'stripe.secret_key', '' ) || ( '' !== (string) Config::get( 'paypal.client_id', '' ) && '' !== (string) Config::get( 'paypal.secret', '' ) );
	}

	/** Come si può pagare questo prezzo: elenco di [provider, modo]. Il ricorrente richiede l'id su Stripe/PayPal, il singolo no. */
	/** @param bool $withOnce false per i nuovi acquisti: dal 3/12/2026 si compra solo con rinnovo automatico (decisione di Luca); il pagamento singolo resta solo per rinnovare le licenze di prima */
	public function methods( ?array $price, bool $withOnce = true ): array {
		$out = array();
		if ( ! $price ) {
			return $out;
		}
		$stripe = '' !== (string) Config::get( 'stripe.secret_key', '' );
		$paypal = '' !== (string) Config::get( 'paypal.client_id', '' ) && '' !== (string) Config::get( 'paypal.secret', '' );
		$once   = $withOnce && false !== ( $price['once'] ?? true );
		if ( $stripe && ( ! empty( $price['stripe_price'] ) || ! empty( $price['cents'] ) ) ) {
			$out[] = array( 'stripe', 'recurring' );
		}
		if ( $paypal && ( ! empty( $price['paypal_plan'] ) || ! empty( $price['cents'] ) ) ) {
			$out[] = array( 'paypal', 'recurring' );
		}
		if ( $stripe && $once ) {
			$out[] = array( 'stripe', 'once' );
		}
		if ( $paypal && $once ) {
			$out[] = array( 'paypal', 'once' );
		}
		return $out;
	}

	/** Nome del cliente (per precompilare il supporto): spazi ripuliti, niente caratteri di controllo, al massimo 150 caratteri. */
	public static function cleanName( string $name ): string {
		$name = (string) preg_replace( '/[\x00-\x1f\x7f]+/u', ' ', $name );
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $name ) ), 0, 150 );
	}

	public function setName( string $customerId, string $name ): void {
		$this->db->run( 'UPDATE customers SET name = ? WHERE id = ?', array( '' === self::cleanName( $name ) ? null : self::cleanName( $name ), $customerId ) );
	}

	// --- Creazione ----------------------------------------------------------------------------------------------

	/** Un dominio può avere un solo abbonamento attivo o in attesa, e di un solo cliente (la chiave della licenza è riservata). */
	public function assertDomainFree( string $domain, string $customerId, ?string $exceptId = null, bool $paid = false ): void {
		// Una richiesta mai completata (in attesa) tiene il dominio solo per «pending_hold_hours»: altrimenti chiunque potrebbe prenotare
		// per sempre il dominio di un altro. Chi paga non è bloccato da una licenza gratuita o di prova altrui (non prova la proprietà del dominio).
		$hold = gmdate( 'Y-m-d H:i:s', time() - Settings::limit( 'pending_hold_hours' ) * 3600 );
		$row  = $this->db->one(
			"SELECT id FROM subscriptions WHERE domain = ? AND customer_id <> ? AND id <> ? AND ( status IN ('active','past_due') OR ( status = 'pending' AND created_at >= ? ) )"
			. ( $paid ? " AND provider NOT IN ('free','trial')" : '' ),
			array( $domain, $customerId, (string) $exceptId, $hold )
		);
		if ( $row ) {
			throw new UserError( 'Questo dominio risulta già registrato da un altro indirizzo email.' );
		}
	}

	private function insertSub( string $customerId, string $plan, string $period, string $provider, string $domain, string $mode, ?string $renews = null ): array {
		$sub = array(
			'id' => Db::id(), 'customer_id' => $customerId, 'plan_code' => $plan, 'period' => $period, 'provider' => $provider,
			'status' => 'pending', 'domain' => $domain, 'mode' => $mode, 'renews' => $renews, 'created_at' => Db::now(), 'updated_at' => Db::now(),
		);
		$this->db->run(
			'INSERT INTO subscriptions (id, customer_id, plan_code, period, provider, status, domain, mode, renews, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
			array_values( $sub )
		);
		return $sub;
	}

	private function create( string $email, string $domainInput, string $plan, string $period, string $provider, string $mode, ?string $name = null ): array {
		$domain = Domain::forLicense( $domainInput );
		if ( '' === $domain ) {
			throw new UserError( 'Dominio non valido: scrivi per esempio «miaassociazione.it», senza http:// e senza indirizzi IP.' );
		}
		$cust = $this->customer( $email );
		// Il nome dai moduli pubblici vale solo per un cliente nuovo (senza licenze né nome): su un indirizzo già usato lo cambia soltanto chi è entrato in /account.
		if ( null !== $name && '' !== trim( $name ) && empty( $cust['name'] ) && ! $this->db->one( 'SELECT 1 AS x FROM subscriptions WHERE customer_id = ?', array( $cust['id'] ) ) ) {
			$this->setName( $cust['id'], $name );
		}
		$this->assertDomainFree( $domain, $cust['id'], null, ! in_array( $provider, array( 'free', 'trial' ), true ) );
		return array( 'customer' => $cust, 'sub' => $this->insertSub( $cust['id'], $plan, $period, $provider, $domain, $mode ) );
	}

	/** Licenza gratuita: si attiva solo dopo la conferma dell'email (link). @return array [customer, sub] */
	public function startFree( string $email, string $domain, ?string $name = null ): array {
		$r = $this->create( $email, $domain, 'free', 'free', 'free', 'once', $name );
		return array( $r['customer'], $r['sub'] );
	}

	/**
	 * Acquisto a pagamento.
	 *
	 * @param string $mode `recurring` (rinnovo automatico) oppure `once` (pagamento singolo, nessun rinnovo)
	 * @return string indirizzo a cui mandare il cliente per pagare
	 */
	public function startPaid( string $email, string $domain, string $plan, string $period, string $provider, string $mode = 'recurring', ?string $name = null, string $promo = '' ): string {
		$price = Config::price( $plan, $period );
		if ( 'free' === $plan || ! $price || ! in_array( array( $provider, $mode ), $this->methods( $price ), true ) ) {
			throw new UserError( 'Questo metodo di pagamento non è disponibile per il piano scelto.' );
		}
		$promo = strtoupper( trim( $promo ) );
		$disc  = 0;
		if ( '' !== $promo ) {
			$ck = \Portale\Plugin\Promos::check( $this->db, new \Portale\Plugin\ConfigCatalog(), $promo, Site::slug( $plan ), $period );
			if ( ! $ck['valid'] ) {
				throw new UserError( 'promo_better' === $ck['reason'] ? 'La promozione in corso è già più conveniente di questo codice: il codice vale quando la promozione finisce.' : 'Il codice promo non è valido per questo piano o è scaduto.' );
			}
			if ( $ck['final_cents'] < 50 ) {
				throw new UserError( 'Con questo codice l\'importo da pagare è troppo basso per il pagamento online: scrivici per attivare la licenza.' );
			}
			$disc = (int) $ck['discount_cents'];
			// Pagamento singolo: si paga l'importo scontato. Rinnovo automatico: lo sconto vale solo sul primo addebito, il prezzo del piano resta quello pieno.
			if ( 'once' === $mode ) {
				$price['cents'] = (int) $ck['final_cents'];
			}
		}
		$r = $this->create( $email, $domain, $plan, $period, $provider, $mode, $name );
		if ( $disc > 0 ) {
			$this->db->run( 'INSERT INTO plugin_promo_orders (sub_id, code, discount_cents, created_at) VALUES (?,?,?,?)', array( $r['sub']['id'], $promo, $disc, Db::now() ) );
		}
		return $this->checkoutUrl( $r['sub'], $r['customer']['email'], $price, $provider, $mode, 'recurring' === $mode ? $disc : 0, $promo );
	}

	/** A pagamento riuscito conferma l'uso del codice promo dell'ordine (una volta sola). Se nel frattempo è esaurito il cliente ha già pagato: non si blocca nulla. */
	private function redeemPromo( string $subId ): void {
		$o = $this->db->one( 'SELECT code FROM plugin_promo_orders WHERE sub_id = ?', array( $subId ) );
		if ( $o ) {
			try {
				\Portale\Plugin\Promos::redeem( $this->db, (string) $o['code'], $subId );
			} catch ( UserError $e ) {
				// esaurito tra l'ordine e il pagamento: l'uso non si registra
			}
		}
	}

	/** Rinnovo di una licenza con pagamento singolo: stesso piano e stesso periodo, la chiave non cambia. */
	public function startRenewal( string $subId, string $customerId, string $provider ): string {
		$old = $this->subscription( $subId );
		if ( ! $old || $old['customer_id'] !== $customerId || empty( $old['license_key_enc'] ) || $this->isRecurring( $old ) || ! in_array( $old['provider'], array( 'stripe', 'paypal' ), true ) ) {
			throw new UserError( 'Questa licenza non si può rinnovare da qui.' );
		}
		// Con un downgrade programmato il rinnovo è già al prezzo del piano nuovo.
		$plan  = ! empty( $old['next_plan'] ) ? (string) $old['next_plan'] : (string) $old['plan_code'];
		$price = Config::price( $plan, $old['period'] );
		if ( ! $price || ! in_array( array( $provider, 'once' ), $this->methods( $price ), true ) ) {
			throw new UserError( 'Questo metodo di pagamento non è disponibile.' );
		}
		$cust = $this->db->one( 'SELECT email FROM customers WHERE id = ?', array( $customerId ) );
		$sub  = $this->insertSub( $customerId, $plan, $old['period'], $provider, $old['domain'], 'once', $old['id'] );
		return $this->checkoutUrl( $sub, (string) $cust['email'], $price, $provider, 'once' );
	}

	/** Piano PayPal da usare: quello scritto nel pannello, altrimenti uno creato da solo (e ricordato) con l'importo del piano. */
	public function paypalPlan( array $price, string $period, string $label, int $discountCents = 0 ): string {
		// Con un codice promo il primo periodo costa meno: serve un piano a parte (primo periodo scontato, poi prezzo pieno), creato da solo e ricordato.
		$first = $discountCents > 0 ? max( 1, (int) $price['cents'] - $discountCents ) : 0;
		if ( ! $first && ! empty( $price['paypal_plan'] ) ) {
			return (string) $price['paypal_plan'];
		}
		$key  = ( $first ? 'p' . $first . '-' : '' ) . (int) $price['cents'] . '-' . $period;
		$have = Settings::paypalAuto( $this->db, $key );
		if ( $have ) {
			return $have;
		}
		$product = Settings::paypalAuto( $this->db, 'product' );
		if ( ! $product ) {
			$product = PayPal::createProduct( 'Associazione Semplice' );
			Settings::savePaypalAuto( $this->db, 'product', $product );
		}
		$plan = PayPal::createPlan( $product, (int) $price['cents'], $period, 'Associazione Semplice · ' . $label . ( $first ? ' · primo periodo ' . number_format( $first / 100, 2, ',', '' ) . ' €' : '' ), $first );
		Settings::savePaypalAuto( $this->db, $key, $plan );
		return $plan;
	}

	private function checkoutUrl( array $sub, string $email, array $price, string $provider, string $mode, int $discountCents = 0, string $promo = '' ): string {
		$label = (string) Config::get( 'plans.' . $sub['plan_code'] . '.label', $sub['plan_code'] ) . ( 'year' === $sub['period'] ? ' · 1 anno' : ' · 1 mese' );
		if ( 'recurring' === $mode ) {
			return 'stripe' === $provider
				? Stripe::checkoutUrl( $sub['id'], $email, (string) ( $price['stripe_price'] ?? '' ), (int) $price['cents'], $sub['period'], $label, $discountCents, $promo )
				: PayPal::approvalUrl( $sub['id'], $email, $this->paypalPlan( $price, $sub['period'], $label, $discountCents ) );
		}
		if ( 'stripe' === $provider ) {
			return Stripe::oneTimeUrl( $sub['id'], $email, (int) $price['cents'], $label );
		}
		list( $orderId, $url ) = PayPal::createOrder( $sub['id'], (int) $price['cents'], $label );
		$this->db->run( 'UPDATE subscriptions SET provider_ref = ? WHERE id = ?', array( $orderId, $sub['id'] ) );
		return $url;
	}

	// --- Attivazione e rinnovi -------------------------------------------------------------------------------------

	private function days( string $period ): int {
		$key = array( 'month' => 'duration_month', 'year' => 'duration_year', 'free' => 'duration_free' )[ $period ] ?? 'duration_month';
		return Settings::limit( $key );
	}

	/**
	 * Emette la licenza (tipo 3, legata al dominio). Ripetibile senza effetti: `external_ref` rende idempotente anche il server.
	 *
	 * @param int|null    $days   durata se diversa da quella del periodo (prova, emissione manuale)
	 * @param string|null $extRef riferimento univoco per il server licenze
	 */
	/** Segnaposto in license_id mentre un processo sta emettendo la licenza (dopo 10 minuti si considera abbandonato). */
	const CLAIM = 'in-emissione';

	/** Vero se l'ultima activate() ha emesso davvero una licenza: serve a mandare una sola email di benvenuto. */
	private $issued = false;

	public function activate( string $subId, ?string $providerRef = null, ?string $providerCustomer = null, ?int $days = null, ?string $extRef = null ): array {
		$sub = $this->subscription( $subId );
		if ( ! $sub ) {
			throw new UserError( 'Abbonamento sconosciuto.' );
		}
		if ( $providerRef ) {
			$this->db->run( 'UPDATE subscriptions SET provider_ref = ?, provider_customer = COALESCE(?, provider_customer) WHERE id = ?', array( $providerRef, $providerCustomer, $subId ) );
		}
		if ( ! empty( $sub['license_id'] ) && self::CLAIM !== $sub['license_id'] ) {
			$this->db->run( "UPDATE subscriptions SET status = 'active', updated_at = ? WHERE id = ? AND status <> 'canceled'", array( Db::now(), $subId ) );
			return $this->subscription( $subId );
		}
		// Un solo processo emette la licenza: chi vince il segnaposto chiama il server, gli altri non fanno nulla.
		$claim = $this->db->run(
			"UPDATE subscriptions SET license_id = ?, updated_at = ? WHERE id = ? AND (license_id IS NULL OR license_id = '' OR (license_id = ? AND updated_at < ?))",
			array( self::CLAIM, Db::now(), $subId, self::CLAIM, gmdate( 'Y-m-d H:i:s', time() - 600 ) )
		);
		if ( 1 !== $claim->rowCount() ) {
			return $this->subscription( $subId );
		}
		try {
			$cust = $this->db->one( 'SELECT email FROM customers WHERE id = ?', array( $sub['customer_id'] ) );
			$lic  = $this->wega->createLicense( array(
				'type'          => 3,
				'plan_name'     => (string) Config::get( 'plans.' . $sub['plan_code'] . '.plan_name', $sub['plan_code'] ),
				'customer_id'   => $cust['email'],
				'duration_days' => max( 1, min( 3650, $days ?? $this->days( $sub['period'] ) ) ),
				'domain'        => $sub['domain'],
				'external_ref'  => $extRef ?? 'sub-' . $sub['id'],
			) );
		} catch ( \Throwable $e ) {
			$this->db->run( 'UPDATE subscriptions SET license_id = NULL WHERE id = ? AND license_id = ?', array( $subId, self::CLAIM ) );
			throw $e;
		}
		$this->db->run(
			"UPDATE subscriptions SET status = 'active', license_id = ?, license_key_enc = ?, expires_at = ?, updated_at = ? WHERE id = ?",
			array( (string) $lic['license_id'], Secrets::seal( (string) $lic['license_key'] ), $this->date( $lic['expires_at'] ?? null ), Db::now(), $subId )
		);
		$this->issued = true;
		return $this->subscription( $subId );
	}

	/**
	 * Un pagamento è andato a buon fine (webhook o ritorno dal provider): emette la licenza e avvisa il cliente.
	 * Se era il rinnovo di una licenza esistente, la rinnova e lascia la chiave com'è. Ripetibile senza effetti.
	 */
	public function completePayment( string $subId, ?string $providerRef = null, ?string $providerCustomer = null, bool $retryIfBusy = false ): void {
		$sub = $this->subscription( $subId );
		if ( ! $sub ) {
			throw new UserError( 'Abbonamento sconosciuto.' );
		}
		if ( ! empty( $sub['renews'] ) ) {
			// L'aggiornamento condizionato garantisce un solo rinnovo anche se webhook e ritorno arrivano insieme.
			$st = $this->db->run( "UPDATE subscriptions SET status = 'merged', provider_ref = COALESCE(?, provider_ref), updated_at = ? WHERE id = ? AND status = 'pending'", array( $providerRef, Db::now(), $subId ) );
			if ( 1 === $st->rowCount() ) {
				try {
					if ( ! empty( $sub['change_to'] ) ) {
						$this->planChange()->applyUpgrade( $sub );
					} else {
						$this->renew( (string) $sub['renews'] );
					}
				} catch ( \Throwable $e ) {
					$this->db->run( "UPDATE subscriptions SET status = 'pending' WHERE id = ?", array( $subId ) );
					throw $e;
				}
			}
			return;
		}
		$this->issued = false;
		$sub          = $this->activate( $subId, $providerRef, $providerCustomer );
		$this->redeemPromo( $subId );
		if ( $retryIfBusy && ! $this->issued && self::CLAIM === ( $sub['license_id'] ?? '' ) ) {
			// Un altro processo sta ancora emettendo la licenza: il webhook risponde con errore e il provider riprova (poi è un no-op).
			throw new \RuntimeException( 'Emissione della licenza già in corso: da riprovare.' );
		}
		if ( $this->issued && ! empty( $sub['license_id'] ) ) {
			$this->welcome( $sub );
		}
	}

	/** Email di benvenuto con il link per vedere la chiave nell'area riservata. */
	public function welcome( array $sub ): void {
		$cust = $this->db->one( 'SELECT * FROM customers WHERE id = ?', array( $sub['customer_id'] ) );
		if ( $cust ) {
			$token = ( new Auth( $this->db ) )->issue( $cust['id'] );
			$this->notify( 'welcome', $sub, array( 'link' => rtrim( (string) Config::get( 'base_url' ), '/' ) . '/entra/' . $token ) );
		}
	}

	/**
	 * Registra un rinnovo (aggiunge alla licenza la sua durata).
	 *
	 * @param int|null $windowDays se indicato vale solo negli ultimi N giorni di validità (PayPal manda lo stesso evento anche
	 *                             per il primo pagamento, già coperto dall'attivazione)
	 */
	public function renew( string $subId, ?int $windowDays = null, ?int $now = null, bool $notify = true ): bool {
		$sub = $this->subscription( $subId );
		if ( ! $sub || empty( $sub['license_key_enc'] ) || 'canceled' === $sub['status'] ) {
			return false;
		}
		$now = $now ?? time();
		if ( null !== $windowDays && ! empty( $sub['expires_at'] ) && strtotime( $sub['expires_at'] . ' UTC' ) - $now > $windowDays * 86400 ) {
			return false;
		}
		$lic = $this->wega->renew( Secrets::open( $sub['license_key_enc'] ) );
		$this->db->run( "UPDATE subscriptions SET status = 'active', expires_at = ?, updated_at = ? WHERE id = ?", array( $this->date( $lic['expires_at'] ?? null ), Db::now(), $subId ) );
		$this->planChange()->applyScheduled( $sub );
		if ( $notify ) {
			$this->notify( 'renewed', $this->subscription( $subId ) );
		}
		return true;
	}

	public function setStatus( string $subId, string $status, ?bool $cancelAtEnd = null ): void {
		$this->db->run( 'UPDATE subscriptions SET status = ?, updated_at = ? WHERE id = ?', array( $status, Db::now(), $subId ) );
		if ( null !== $cancelAtEnd ) {
			$this->db->run( 'UPDATE subscriptions SET cancel_at_period_end = ? WHERE id = ?', array( $cancelAtEnd ? 1 : 0, $subId ) );
		}
	}

	// --- Prova Pro ------------------------------------------------------------------------------------------------------

	/** La prova si può attivare una volta sola per licenza gratuita (e una sola volta per dominio). */
	public function trialAvailable( array $free ): bool {
		if ( ! Config::get( 'trial_enabled', true ) || 'free' !== $free['provider'] || 'active' !== $free['status'] || empty( $free['license_id'] ) || ! empty( $free['trial_used_at'] ) ) {
			return false;
		}
		$plan = (string) Config::get( 'trial_plan', 'full' );
		if ( 'free' === $plan || null === Config::get( 'plans.' . $plan ) ) {
			return false;
		}
		return null === $this->db->one( "SELECT id FROM subscriptions WHERE domain = ? AND provider = 'trial'", array( $free['domain'] ) );
	}

	/** Attiva la prova Pro: una licenza Pro a tempo sullo stesso dominio, con una chiave sua. @return array la licenza di prova */
	public function startTrial( string $customerId, string $freeSubId ): array {
		$free = $this->subscription( $freeSubId );
		if ( ! $free || $free['customer_id'] !== $customerId || ! $this->trialAvailable( $free ) ) {
			throw new UserError( 'La prova gratuita non è disponibile per questa licenza.' );
		}
		// Il segno «prova usata» si mette prima e in modo atomico: un doppio clic non emette due prove.
		$st = $this->db->run( 'UPDATE subscriptions SET trial_used_at = ? WHERE id = ? AND trial_used_at IS NULL', array( Db::now(), $freeSubId ) );
		if ( 1 !== $st->rowCount() ) {
			throw new UserError( 'La prova gratuita è già stata usata.' );
		}
		$sub = null;
		try {
			$sub = $this->insertSub( $customerId, (string) Config::get( 'trial_plan', 'full' ), 'trial', 'trial', $free['domain'], 'once' );
			$sub = $this->activate( $sub['id'], null, null, Settings::limit( 'trial_days' ), 'trial-' . $freeSubId );
		} catch ( \Throwable $e ) {
			$this->db->run( 'UPDATE subscriptions SET trial_used_at = NULL WHERE id = ?', array( $freeSubId ) );
			if ( $sub ) {
				$this->db->run( "DELETE FROM subscriptions WHERE id = ? AND license_id IS NULL", array( $sub['id'] ) );
			}
			throw $e;
		}
		$this->notify( 'trial_started', $sub );
		return $sub;
	}

	// --- Emissione manuale (pannello) -----------------------------------------------------------------------------------

	/** Licenza regalata o concordata fuori dal portale. */
	public function issueManual( string $email, string $domain, string $plan, int $days, string $note, bool $notify ): array {
		if ( null === Config::get( 'plans.' . $plan ) ) {
			throw new UserError( 'Piano sconosciuto.' );
		}
		$r   = $this->create( $email, $domain, $plan, 'manual', 'manual', 'once' );
		$this->db->run( 'UPDATE subscriptions SET note = ? WHERE id = ?', array( mb_substr( $note, 0, 255 ), $r['sub']['id'] ) );
		$sub = $this->activate( $r['sub']['id'], null, null, max( 1, min( 3650, $days ) ) );
		if ( $notify ) {
			$this->welcome( $sub );
		}
		return $sub;
	}

	// --- Dominio, disdetta -------------------------------------------------------------------------------------------------

	/** Quando il cliente potrà cambiare di nuovo il dominio da solo (null = subito): il cambio è libero, poi la chiave resta legata al dominio per `domain_lock_days`. */
	public static function domainUnlockAt( array $sub ): ?string {
		$days = Settings::limit( 'domain_lock_days' );
		if ( $days <= 0 || empty( $sub['domain_changed_at'] ) ) {
			return null;
		}
		$until = strtotime( $sub['domain_changed_at'] . ' UTC' ) + $days * 86400;
		return $until > time() ? gmdate( 'Y-m-d H:i:s', $until ) : null;
	}

	/**
	 * Cambio di dominio. Il cliente lo fa da solo una volta e poi resta bloccato per `domain_lock_days` (una chiave non deve girare tra molti domini);
	 * il personale lo cambia sempre dal pannello. Il server Wega aggiunge il proprio limite di sicurezza (3 cambi ogni 30 giorni).
	 */
	public function changeDomain( string $subId, string $customerId, string $domainInput, bool $byStaff = false ): void {
		$sub = $this->subscription( $subId );
		if ( ! $sub || $sub['customer_id'] !== $customerId || empty( $sub['license_key_enc'] ) ) {
			throw new UserError( 'Abbonamento non trovato.' );
		}
		$domain = Domain::forLicense( $domainInput );
		if ( '' === $domain ) {
			throw new UserError( 'Dominio non valido.' );
		}
		if ( $domain === $sub['domain'] ) {
			return;
		}
		$unlock = $byStaff ? null : self::domainUnlockAt( $sub );
		if ( $unlock ) {
			throw new UserError( 'Hai già cambiato dominio il ' . date_it( $sub['domain_changed_at'] ) . ': potrai farlo di nuovo dal ' . date_it( $unlock ) . '. Prima di allora, per un cambio sito vero, scrivi all\'assistenza.' );
		}
		$this->assertDomainFree( $domain, $customerId, $subId, ! in_array( $sub['provider'], array( 'free', 'trial' ), true ) );
		try {
			$this->wega->changeDomain( (string) $sub['license_id'], Secrets::open( $sub['license_key_enc'] ), $domain );
		} catch ( WegaException $e ) {
			$map = array(
				'BINDING_LOCKED'       => 'Il cambio dominio è bloccato per questa licenza.',
				'BINDING_CHANGE_LIMIT' => 'Hai già cambiato dominio 3 volte negli ultimi 30 giorni: riprova più avanti.',
				'INVALID_DOMAIN'       => 'Dominio non accettato dal server delle licenze.',
				'REVOKED'              => 'La licenza è stata revocata.',
			);
			throw new UserError( $map[ $e->errorCode ] ?? 'Non riesco a cambiare il dominio adesso: riprova tra poco.' );
		}
		$this->db->run( 'UPDATE subscriptions SET domain = ?, domain_changed_at = ?, updated_at = ? WHERE id = ?', array( $domain, Db::now(), Db::now(), $subId ) );
		$this->notify( 'domain_changed', $this->subscription( $subId ), array( 'vecchio_dominio' => $sub['domain'] ) );
	}

	/** Disdetta a fine periodo: la licenza resta valida fino alla scadenza già pagata, poi non viene rinnovata. */
	public function cancel( string $subId, string $customerId ): void {
		$sub = $this->subscription( $subId );
		if ( ! $sub || $sub['customer_id'] !== $customerId ) {
			throw new UserError( 'Abbonamento non trovato.' );
		}
		if ( ! $this->isRecurring( $sub ) ) {
			throw new UserError( 'Questa licenza non ha un rinnovo automatico da disdire.' );
		}
		if ( ! empty( $sub['provider_ref'] ) ) {
			'stripe' === $sub['provider'] ? Stripe::cancelAtPeriodEnd( $sub['provider_ref'] ) : PayPal::cancel( $sub['provider_ref'] );
		}
		$this->setStatus( $subId, $sub['status'], true );
		$this->notify( 'canceled', $this->subscription( $subId ) );
	}

	/**
	 * Rimborso deciso dallo staff (solo Stripe). Rimborsa l'ultimo pagamento riuscito, tutto o in parte, e interrompe subito
	 * l'abbonamento (così non si riaddebita): la chiave risulta scaduta alla fine del giorno prima del rimborso (sul portale e su Wega)
	 * e l'account non scarica più i pacchetti (la licenza non è più «Attiva»). Al cliente non parte nessuna email: lo avvisa lo staff.
	 *
	 * @param int|null $cents importo da rimborsare, null = tutto
	 * @param int|null $now   solo per i test
	 * @return array `refund` (id, cents) e `notes` (avvisi sui passi che non sono andati a buon fine dopo il rimborso)
	 * @throws UserError
	 */
	public function refund( string $subId, ?int $cents, ?int $now = null ): array {
		$sub = $this->subscription( $subId );
		if ( ! $sub ) {
			throw new UserError( 'Licenza non trovata.' );
		}
		if ( ! in_array( $sub['provider'], array( 'stripe', 'paypal' ), true ) || empty( $sub['provider_ref'] ) ) {
			throw new UserError( 'Dal portale si rimborsano i pagamenti Stripe e PayPal. Questa licenza non ha un pagamento online: se serve, rimborsa dal provider.' );
		}
		if ( null !== $cents && $cents < 50 ) {
			throw new UserError( 'L\'importo da rimborsare è troppo basso: indica almeno 0,50 €, oppure lascia vuoto per rimborsare tutto.' );
		}
		$ref    = (string) $sub['provider_ref'];
		$refund = 'paypal' === $sub['provider'] ? PayPal::refundLatest( $ref, $cents ) : Stripe::refundLatest( $ref, $cents, $subId );
		$notes = $this->interruptAfterRefund( $subId, $now );
		$this->notifyRefund( $sub, (int) $refund['cents'] );
		return array( 'refund' => $refund, 'notes' => $notes );
	}

	/** La licenza è già stata chiusa da un rimborso (annullata, scadenza a fine giorno prima o prima). */
	public function refundDone( array $sub, ?int $now = null ): bool {
		return 'canceled' === $sub['status'] && ! empty( $sub['expires_at'] ) && $sub['expires_at'] <= gmdate( 'Y-m-d', ( $now ?? time() ) - 86400 ) . ' 23:59:59';
	}

	/** Email di conferma del rimborso al cliente (il modello si può spegnere dal pannello). */
	public function notifyRefund( array $sub, int $cents ): void {
		if ( $cents < 1 ) {
			return;
		}
		try {
			$this->notify( 'refund_issued', $sub, array( 'importo' => number_format( $cents / 100, 2, ',', '.' ) . ' €' ) );
		} catch ( Throwable $e ) {
			error_log( '[portale] email di rimborso non inviata: ' . get_class( $e ) );
		}
	}

	/**
	 * Dopo un rimborso (fatto dal portale o direttamente sul provider): la licenza si chiude subito, la chiave scade a fine giorno prima
	 * (sul portale e sul server licenze), l'abbonamento si annulla sul provider. Idempotente. Nessuna email al cliente.
	 *
	 * @return string[] avvisi per lo staff
	 */
	public function interruptAfterRefund( string $subId, ?int $now = null ): array {
		$sub = $this->subscription( $subId );
		if ( ! $sub ) {
			return array();
		}
		$notes   = array();
		$expires = gmdate( 'Y-m-d', ( $now ?? time() ) - 86400 ) . ' 23:59:59';
		// Già chiusa con una scadenza uguale o precedente: niente da rifare (webhook dopo il rimborso dal portale, rimborsi ripetuti).
		if ( $this->refundDone( $sub, $now ) ) {
			return array();
		}
		$ref = (string) ( $sub['provider_ref'] ?? '' );
		// «Disdetta» già segnata e licenza chiusa in locale, così il webhook di chiusura non manda al cliente l'email di disdetta.
		$this->setStatus( $subId, 'canceled', true );
		$this->db->run( 'UPDATE subscriptions SET expires_at = ?, updated_at = ? WHERE id = ?', array( $expires, Db::now(), $subId ) );
		if ( $this->isRecurring( $sub ) && '' !== $ref ) {
			try {
				if ( 'paypal' === $sub['provider'] ) {
					PayPal::cancel( $ref );
				} elseif ( 0 === strpos( $ref, 'sub_' ) ) {
					Stripe::cancelNow( $ref );
				}
			} catch ( \Throwable $e ) {
				$notes[] = 'Il rimborso è stato fatto, ma ' . ( 'paypal' === $sub['provider'] ? 'PayPal' : 'Stripe' ) . ' non ha chiuso l\'abbonamento (forse era già chiuso): controllalo sul provider, che non si riaddebiti.';
			}
		}
		if ( ! empty( $sub['license_id'] ) ) {
			try {
				$this->wega->patch( (string) $sub['license_id'], array( 'expires_at' => str_replace( ' ', 'T', $expires ) . 'Z' ) );
			} catch ( WegaException $e ) {
				error_log( '[portale] rimborso ' . $subId . ': scadenza su Wega non aggiornata ' . $e->errorCode . ' HTTP ' . $e->httpStatus );
				$notes[] = 'La scadenza non è stata aggiornata sul server licenze: la chiave lì risulta ancora valida, riprova a sospenderla da «Segna come annullata».';
			}
		}
		return $notes;
	}

	// --- Email --------------------------------------------------------------------------------------------------------------

	/** Manda l'email di un evento al cliente della licenza (rispetta i modelli e l'interruttore del pannello). */
	public function notify( string $event, array $sub, array $extra = array() ): bool {
		$cust = $this->db->one( 'SELECT email FROM customers WHERE id = ?', array( $sub['customer_id'] ) );
		if ( ! $cust ) {
			return false;
		}
		return Emails::send( $this->db, $event, (string) $cust['email'], $extra + array(
			'dominio'  => $sub['domain'],
			'piano'    => (string) Config::get( 'plans.' . $sub['plan_code'] . '.label', $sub['plan_code'] ),
			'scadenza' => ! empty( $sub['expires_at'] ) ? date( 'd/m/Y', strtotime( $sub['expires_at'] . ' UTC' ) ) : '—',
		) );
	}

	/**
	 * Avvisi di scadenza per le licenze che non si rinnovano da sole (pagamento singolo, prova, emissione manuale, disdette).
	 * Da lanciare una volta al giorno (bin/cron.php). @return int email inviate
	 */
	public function sendReminders( ?int $now = null ): int {
		$days = Settings::limit( 'reminder_days' );
		if ( $days < 1 ) {
			return 0;
		}
		$now  = $now ?? time();
		$rows = $this->db->all(
			"SELECT * FROM subscriptions WHERE license_key_enc IS NOT NULL AND provider <> 'free' AND status IN ('active','past_due')
			 AND expires_at IS NOT NULL AND expires_at > ? AND expires_at <= ? AND (reminded_for IS NULL OR reminded_for <> expires_at)",
			array( gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + $days * 86400 ) )
		);
		$sent = 0;
		foreach ( $rows as $sub ) {
			if ( $this->isRecurring( $sub ) && ! $sub['cancel_at_period_end'] ) {
				continue;
			}
			$this->notify( 'trial' === $sub['provider'] ? 'trial_ending' : 'expiring', $sub );
			$this->db->run( 'UPDATE subscriptions SET reminded_for = ? WHERE id = ?', array( $sub['expires_at'], $sub['id'] ) );
			++$sent;
		}
		return $sent;
	}

	/** La data del server (ISO 8601 UTC) in "Y-m-d H:i:s". */
	private function date( $iso ): ?string {
		$t = is_string( $iso ) ? strtotime( $iso ) : false;
		return false === $t ? null : gmdate( 'Y-m-d H:i:s', $t );
	}

	// --- Rinnovo automatico delle licenze gratuite ----------------------------------------------------------------

	/** Registra un accesso (verifica dal plugin o ingresso del cliente) sulla licenza con questo id Wega. */
	public function touch( string $licenseId, ?int $now = null ): void {
		$this->db->run( 'UPDATE subscriptions SET last_seen_at = ? WHERE license_id = ?', array( gmdate( 'Y-m-d H:i:s', $now ?? time() ), $licenseId ) );
	}

	public function touchCustomer( string $customerId, ?int $now = null ): void {
		$this->db->run( 'UPDATE subscriptions SET last_seen_at = ? WHERE customer_id = ?', array( gmdate( 'Y-m-d H:i:s', $now ?? time() ), $customerId ) );
	}

	/**
	 * Rinnova le licenze gratuite in scadenza (entro «free_renew_ahead» giorni), salvo quelle senza accessi da più di «free_inactive_days»:
	 * per accesso si intende una verifica dal plugin o l'ingresso del cliente (se mai avvenuto, vale la data di emissione). Le inattive scadono.
	 * Un errore di Wega su una licenza non ferma le altre. @return array [rinnovate, lasciate scadere]
	 */
	public function autoRenewFree( ?int $now = null ): array {
		$now   = $now ?? time();
		$rows  = $this->db->all(
			"SELECT * FROM subscriptions WHERE provider = 'free' AND status = 'active' AND license_key_enc IS NOT NULL AND expires_at IS NOT NULL AND expires_at <= ?",
			array( gmdate( 'Y-m-d H:i:s', $now + Settings::limit( 'free_renew_ahead' ) * 86400 ) )
		);
		$limit = $now - Settings::limit( 'free_inactive_days' ) * 86400;
		$done  = 0;
		$lapse = 0;
		foreach ( $rows as $s ) {
			$seen = strtotime( ( $s['last_seen_at'] ?: $s['created_at'] ) . ' UTC' );
			if ( $seen < $limit ) {
				++$lapse;
				continue;
			}
			try {
				if ( $this->renew( $s['id'], null, $now, false ) ) {
					++$done;
				}
			} catch ( WegaException $e ) {
				error_log( '[portale] rinnovo gratuito ' . $s['id'] . ': ' . $e->errorCode . ' ' . $e->httpStatus );
			}
		}
		return array( $done, $lapse );
	}

	/** Rilegge da Wega la chiave di una licenza del portale che non la conserva (importata o persa) e la salva cifrata. */
	public function recoverKey( string $subId ): bool {
		$sub = $this->subscription( $subId );
		if ( ! $sub || empty( $sub['license_id'] ) || ! empty( $sub['license_key_enc'] ) ) {
			return false;
		}
		$key = $this->wega->licenseKey( (string) $sub['license_id'] );
		if ( '' === $key ) {
			return false;
		}
		$this->db->run( 'UPDATE subscriptions SET license_key_enc = ?, updated_at = ? WHERE id = ?', array( Secrets::seal( $key ), Db::now(), $subId ) );
		return true;
	}

	// --- Specchio su Wega ----------------------------------------------------------------------------------------------

	/**
	 * Riflette su Wega un cambiamento fatto nel portale, perché i due sistemi restino identici (Wega è la copia di sicurezza delle licenze).
	 * Se Wega non offre ancora l'operazione (404/405) il cambiamento locale prosegue e si restituisce un avviso; un errore vero blocca tutto
	 * (nulla cambia nel portale) per non creare differenze.
	 *
	 * @param string $action suspend | restore | revoke
	 * @return string avviso da mostrare, vuoto se tutto è andato a buon fine o non c'era nulla da riflettere
	 * @throws UserError
	 */
	public function mirror( array $sub, string $action ): string {
		if ( empty( $sub['license_id'] ) ) {
			return '';
		}
		try {
			$this->wega->{$action}( (string) $sub['license_id'] );
			return '';
		} catch ( WegaException $e ) {
			if ( 'LICENSE_NOT_FOUND' === $e->errorCode ) {
				return 'La licenza non risulta più su Wega.';
			}
			if ( in_array( $e->httpStatus, array( 404, 405, 501 ), true ) ) {
				return 'Wega non offre ancora questa operazione: la modifica non è stata riflessa sul server licenze.';
			}
			error_log( '[portale] modifica licenza rifiutata: ' . $e->errorCode . ' HTTP ' . $e->httpStatus );
			throw new UserError( 'Non è stato possibile completare la modifica: non è cambiato nulla. Riprova tra qualche minuto.' );
		}
	}

	// --- Eliminazione (gestione) ---------------------------------------------------------------------------------------

	/** Motivo per cui una licenza non si può eliminare, o null. Non tocca il server Wega né i provider. */
	public function undeletableReason( array $sub ): ?string {
		if ( in_array( $sub['provider'], array( 'stripe', 'paypal' ), true ) && in_array( $sub['status'], array( 'active', 'past_due' ), true ) && $this->isRecurring( $sub ) && ! $sub['cancel_at_period_end'] ) {
			return 'Ha un rinnovo automatico attivo presso ' . ( 'stripe' === $sub['provider'] ? 'Stripe' : 'PayPal' ) . ': disdicilo prima (altrimenti il cliente continuerebbe a pagare).';
		}
		return null;
	}

	/** Elimina la licenza dal portale: il dominio torna libero. La licenza sul server Wega resta com'è. */
	public function deleteSubscription( string $subId ): array {
		$sub = $this->subscription( $subId );
		if ( ! $sub ) {
			throw new UserError( 'Licenza non trovata.' );
		}
		if ( $reason = $this->undeletableReason( $sub ) ) {
			throw new UserError( $reason );
		}
		$sub['_warning'] = $this->mirror( $sub, 'revoke' );
		$this->db->run( 'DELETE FROM subscriptions WHERE id = ?', array( $subId ) );
		return $sub;
	}

	/**
	 * Perché un cliente non può eliminare da solo il proprio account, o null se può. Con un rinnovo automatico ancora attivo si disdice prima
	 * (altrimenti continuerebbe a pagare); chi ha un gestionale, ordini già registrati o l'accesso alla gestione passa dallo staff.
	 */
	public function accountBlocker( string $customerId ): ?string {
		$c = $this->db->one( 'SELECT email FROM customers WHERE id = ?', array( $customerId ) );
		if ( ! $c ) {
			return 'Account non trovato.';
		}
		if ( null !== Staff::role( $this->db, (string) $c['email'] ) || '' !== Staff::saas( $this->db, (string) $c['email'] ) ) {
			return 'Questo account ha accesso alla gestione: non si elimina da qui.';
		}
		if ( $this->db->one( 'SELECT id FROM orders WHERE customer_id = ?', array( $customerId ) ) ) {
			return 'Hai un ordine del gestionale registrato: per eliminare l\'account scrivici dalla pagina Contatti, così sistemiamo insieme anche i documenti contabili.';
		}
		foreach ( $this->db->all( 'SELECT * FROM subscriptions WHERE customer_id = ?', array( $customerId ) ) as $s ) {
			if ( $reason = $this->undeletableReason( $s ) ) {
				return $s['domain'] . ': ' . $reason;
			}
		}
		return null;
	}

	/**
	 * Eliminazione dell'account decisa dal cliente: cancella licenze (revocate su Wega), link di accesso, registro degli scarichi e i suoi dati.
	 * Chiede di riscrivere l'email dell'account. @return int licenze eliminate
	 * @throws UserError
	 */
	public function deleteOwnAccount( string $customerId, string $typedEmail ): int {
		$c = $this->db->one( 'SELECT email FROM customers WHERE id = ?', array( $customerId ) );
		if ( ! $c ) {
			throw new UserError( 'Account non trovato.' );
		}
		if ( $reason = $this->accountBlocker( $customerId ) ) {
			throw new UserError( $reason );
		}
		if ( 0 !== strcasecmp( trim( $typedEmail ), (string) $c['email'] ) ) {
			throw new UserError( 'Per confermare scrivi l\'email del tuo account, uguale a come la vedi sopra.' );
		}
		return $this->deleteCustomer( $customerId );
	}

	/** Elimina il cliente con licenze, link di accesso e registro degli scarichi. @return int licenze eliminate */
	public function deleteCustomer( string $customerId ): int {
		$subs = $this->db->all( 'SELECT * FROM subscriptions WHERE customer_id = ?', array( $customerId ) );
		foreach ( $subs as $s ) {
			if ( $reason = $this->undeletableReason( $s ) ) {
				throw new UserError( $s['domain'] . ': ' . $reason );
			}
		}
		// Prima Wega (tutte o nessuna per errore vero), poi il database locale.
		$this->warning = '';
		foreach ( $subs as $s ) {
			$this->warning = $this->mirror( $s, 'revoke' ) ?: $this->warning;
		}
		foreach ( array( 'subscriptions', 'login_tokens', 'downloads' ) as $t ) {
			$this->db->run( 'DELETE FROM ' . $t . ' WHERE customer_id = ?', array( $customerId ) );
		}
		$this->db->run( 'DELETE FROM customers WHERE id = ?', array( $customerId ) );
		return count( $subs );
	}
}
