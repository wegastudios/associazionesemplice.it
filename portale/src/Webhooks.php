<?php
namespace Portale;

/** Webhook di Stripe e PayPal: verifica la firma, ignora le consegne ripetute, aggiorna abbonamento e licenza. */
final class Webhooks {

	/** @var Db */
	private $db;
	/** @var Billing */
	private $billing;

	public function __construct( Db $db, Billing $billing ) {
		$this->db      = $db;
		$this->billing = $billing;
	}

	/** @return int codice HTTP da restituire (un errore fa riprovare il provider) */
	public function stripe( string $payload, string $signature ): int {
		if ( ! Stripe::verify( $payload, $signature, (string) Config::get( 'stripe.webhook_secret', '' ) ) ) {
			return 400;
		}
		$ev = json_decode( $payload, true );
		if ( ! is_array( $ev ) || empty( $ev['id'] ) || empty( $ev['type'] ) ) {
			return 400;
		}
		return $this->once( 'stripe', (string) $ev['id'], function () use ( $ev ) {
			$o = $ev['data']['object'] ?? array();
			switch ( $ev['type'] ) {
				case 'checkout.session.completed':
				case 'checkout.session.async_payment_succeeded':
					if ( empty( $o['client_reference_id'] ) ) {
						break;
					}
					// Con i pagamenti non immediati (addebito SEPA e simili) la sessione si completa prima dell'incasso: la licenza si emette
					// solo a pagamento ricevuto («paid») o senza importo da pagare («no_payment_required»); altrimenti si aspetta l'esito asincrono.
					if ( 'subscription' === ( $o['mode'] ?? '' ) && in_array( $o['payment_status'] ?? '', array( 'paid', 'no_payment_required' ), true ) ) {
						$ref = (string) $o['client_reference_id'];
						if ( ! SaasCheckout::paid( $this->db, $ref, (string) ( $o['subscription'] ?? '' ) ?: null, (string) ( $o['customer'] ?? '' ) ?: null ) ) {
							$this->billing->completePayment( $ref, (string) ( $o['subscription'] ?? '' ), (string) ( $o['customer'] ?? '' ) ?: null, true );
						}
					} elseif ( 'payment' === ( $o['mode'] ?? '' ) && 'paid' === ( $o['payment_status'] ?? '' ) ) {
						$this->billing->completePayment( (string) $o['client_reference_id'], (string) ( $o['payment_intent'] ?? '' ) ?: null, null, true );
					}
					break;
				case 'invoice.paid':
					// Il primo pagamento è già coperto dall'attivazione; i successivi sono rinnovi.
					if ( 'subscription_cycle' === ( $o['billing_reason'] ?? '' ) ) {
						if ( SaasCheckout::event( $this->db, 'stripe', (string) ( $o['subscription'] ?? '' ), 'renewed' ) ) {
							break;
						}
						$sub =$this->billing->byProviderRef( 'stripe', (string) ( $o['subscription'] ?? '' ) );
						if ( $sub ) {
							$this->billing->renew( $sub['id'] );
						}
					}
					break;
				case 'invoice.payment_failed':
					if ( SaasCheckout::event( $this->db, 'stripe', (string) ( $o['subscription'] ?? '' ), 'failed' ) ) {
						break;
					}
					$sub =$this->billing->byProviderRef( 'stripe', (string) ( $o['subscription'] ?? '' ) );
					if ( $sub && 'canceled' !== $sub['status'] ) {
						$this->billing->setStatus( $sub['id'], 'past_due' );
						$this->billing->notify( 'payment_failed', $sub );
					}
					break;
				case 'customer.subscription.updated':
					$sub = $this->billing->byProviderRef( 'stripe', (string) ( $o['id'] ?? '' ) );
					if ( $sub ) {
						$this->billing->setStatus( $sub['id'], $sub['status'], ! empty( $o['cancel_at_period_end'] ) );
					}
					break;
				case 'charge.refunded':
					$this->externalRefund( 'stripe', $o );
					break;
				case 'customer.subscription.deleted':
					if ( SaasCheckout::event( $this->db, 'stripe', (string) ( $o['id'] ?? '' ), 'cancelled' ) ) {
						break;
					}
					$sub =$this->billing->byProviderRef( 'stripe', (string) ( $o['id'] ?? '' ) );
					if ( $sub ) {
						$this->billing->setStatus( $sub['id'], 'canceled' );
						// Se il cliente aveva già disdetto ha già ricevuto l'email: avviso solo le chiusure decise dal provider.
						if ( ! $sub['cancel_at_period_end'] ) {
							$this->billing->notify( 'canceled', $sub );
						}
					}
					break;
			}
		} );
	}

	/** @param array $headers intestazioni in minuscolo */
	public function paypal( string $payload, array $headers ): int {
		if ( ! PayPal::verify( $payload, $headers ) ) {
			return 400;
		}
		$ev = json_decode( $payload, true );
		if ( ! is_array( $ev ) || empty( $ev['id'] ) || empty( $ev['event_type'] ) ) {
			return 400;
		}
		return $this->once( 'paypal', (string) $ev['id'], function () use ( $ev ) {
			$r = $ev['resource'] ?? array();
			switch ( $ev['event_type'] ) {
				case 'BILLING.SUBSCRIPTION.ACTIVATED':
					if ( ! empty( $r['custom_id'] ) && ! SaasCheckout::paid( $this->db, (string) $r['custom_id'], (string) ( $r['id'] ?? '' ) ?: null ) ) {
						$this->billing->completePayment( (string) $r['custom_id'], (string) ( $r['id'] ?? '' ), null, true );
					}
					break;
				case 'PAYMENT.CAPTURE.COMPLETED':
					// Pagamento singolo: normalmente già registrato al ritorno del cliente; qui è la rete di sicurezza.
					if ( ! empty( $r['custom_id'] ) ) {
						$this->billing->completePayment( (string) $r['custom_id'], null, null, true );
					}
					break;
				case 'PAYMENT.SALE.COMPLETED':
					if ( SaasCheckout::event( $this->db, 'paypal', (string) ( $r['billing_agreement_id'] ?? '' ), 'renewed' ) ) {
						break;
					}
					$sub =$this->billing->byProviderRef( 'paypal', (string) ( $r['billing_agreement_id'] ?? '' ) );
					if ( $sub ) {
						$this->billing->renew( $sub['id'], Settings::limit( 'renew_window' ) );
					}
					break;
				case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
					if ( SaasCheckout::event( $this->db, 'paypal', (string) ( $r['id'] ?? '' ), 'failed' ) ) {
						break;
					}
					$sub =$this->billing->byProviderRef( 'paypal', (string) ( $r['id'] ?? '' ), null, true );
					if ( $sub && 'canceled' !== $sub['status'] ) {
						$this->billing->setStatus( $sub['id'], 'past_due' );
						$this->billing->notify( 'payment_failed', $sub );
					}
					break;
				case 'PAYMENT.SALE.REFUNDED':
					$this->externalRefund( 'paypal', $r );
					break;
				case 'BILLING.SUBSCRIPTION.CANCELLED':
				case 'BILLING.SUBSCRIPTION.EXPIRED':
				case 'BILLING.SUBSCRIPTION.SUSPENDED':
					if ( SaasCheckout::event( $this->db, 'paypal', (string) ( $r['id'] ?? '' ), 'cancelled' ) ) {
						break;
					}
					$sub =$this->billing->byProviderRef( 'paypal', (string) ( $r['id'] ?? '' ), null, true );
					if ( $sub ) {
						$this->billing->setStatus( $sub['id'], 'canceled' );
						if ( ! $sub['cancel_at_period_end'] ) {
							$this->billing->notify( 'canceled', $sub );
						}
					}
					break;
			}
		} );
	}

	/**
	 * Rimborso fatto direttamente sul provider (non dal portale). Se è totale la licenza si chiude come per il rimborso del portale;
	 * un rimborso parziale lascia la licenza com'è e resta solo nel registro. Nessuna email al cliente.
	 *
	 * @param array $o oggetto charge (Stripe) o rimborso (PayPal) dell'evento
	 */
	private function externalRefund( string $provider, array $o ): void {
		$sub  = null;
		$full = false;
		if ( 'stripe' === $provider ) {
			$full = ! empty( $o['refunded'] );
			$ref  = Stripe::subscriptionOfCharge( $o );
			$sub  = $this->billing->byProviderRef( 'stripe', '' !== $ref ? $ref : (string) ( $o['payment_intent'] ?? '' ) );
		} else {
			$sale = PayPal::sale( (string) ( $o['sale_id'] ?? '' ) );
			$full = 'refunded' === strtolower( (string) ( $sale['state'] ?? '' ) );
			$sub  = $this->billing->byProviderRef( 'paypal', (string) ( $sale['billing_agreement_id'] ?? '' ) );
		}
		if ( ! $sub ) {
			return;
		}
		if ( $full && $this->billing->refundDone( $sub ) ) {
			return; // già gestito (rimborso fatto dal portale: questo è il suo webhook)
		}
		$notes = $full ? $this->billing->interruptAfterRefund( $sub['id'] ) : array();
		if ( $full ) {
			$cents = 'stripe' === $provider ? (int) ( $o['amount_refunded'] ?? 0 ) : (int) round( (float) ( $o['amount']['total'] ?? 0 ) * 100 );
			$this->billing->notifyRefund( $sub, $cents );
		}
		Audit::log( $this->db, 'provider', 'refund_external', ( $full ? 'Rimborso totale' : 'Rimborso parziale' ) . ' fatto su ' . ( 'paypal' === $provider ? 'PayPal' : 'Stripe' ) . ' · ' . $sub['domain'] . ( $full ? ' · licenza chiusa, chiave scaduta a fine giorno prima' : ' · licenza lasciata com\'è' ) . ( $notes ? ' · ' . implode( ' ', $notes ) : '' ) );
	}

	private function once( string $provider, string $eventId, callable $work ): int {
		try {
			$claimed = $this->db->claimEvent( $provider, $eventId );
		} catch ( \Throwable $e ) {
			// Non si sa se l'evento sia già stato elaborato: si risponde con un errore e il provider lo riconsegna.
			error_log( '[portale] webhook ' . $provider . ' ' . $eventId . ': evento non registrato (' . get_class( $e ) . ')' );
			return 500;
		}
		if ( ! $claimed ) {
			// Ancora in corso (un'altra consegna sta lavorando, o il lavoro è fallito e il rilascio no): errore, così il provider riprova; scaduto il tempo l'evento si riprende.
			return $this->db->busyClaim() ? 500 : 200;
		}
		try {
			$work();
			$this->db->completeEvent( $provider, $eventId );
		} catch ( \Throwable $e ) {
			error_log( '[portale] webhook ' . $provider . ' ' . $eventId . ': ' . $e->getMessage() );
			try {
				$this->db->releaseEvent( $provider, $eventId );
			} catch ( \Throwable $r ) {
				// L'errore originale resta quello sopra; qui si dice solo che l'evento è rimasto segnato: la riconsegna verrebbe scartata, serve sbloccarlo a mano.
				error_log( '[portale] webhook ' . $provider . ' ' . $eventId . ': evento rimasto segnato come elaborato, rilascio non riuscito (' . get_class( $r ) . ')' );
			}
			return 500;
		}
		return 200;
	}
}
