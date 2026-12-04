<?php
namespace Portale;

/**
 * Eventi per Google Analytics (via Tag Manager): si accodano nel `dataLayer` della pagina.
 * Gli script veri e propri partono solo con il consenso ai cookie statistici (vedi Tracking): qui si scrive soltanto un elenco in pagina,
 * senza dati personali (mai email, nome, dominio o codici dei clienti).
 *
 * Eventi: sign_up, generate_lead (contatto, licenza gratuita), start_trial, begin_checkout, purchase.
 */
final class Analytics {

	/** Eventi da stampare nella pagina in corso. */
	private static $now = array();

	/** Evento per la pagina in corso. */
	public static function push( string $event, array $params = array() ): void {
		self::$now[] = array( 'event' => $event ) + $params;
	}

	/** Evento per la prossima pagina (dopo un redirect). */
	public static function later( string $event, array $params = array() ): void {
		$_SESSION['ga_events'] = array_slice( array_merge( (array) ( $_SESSION['ga_events'] ?? array() ), array( array( 'event' => $event ) + $params ) ), -5 );
	}

	/** Elemento «acquisto» di un piano del plugin: nome, periodo e importo in euro. */
	public static function item( string $plan, string $period, ?int $cents ): array {
		return array(
			'currency' => 'EUR',
			'value'    => null === $cents ? 0 : round( $cents / 100, 2 ),
			'items'    => array( array( 'item_id' => $plan . '-' . $period, 'item_name' => 'Plugin ' . $plan, 'item_variant' => $period, 'price' => null === $cents ? 0 : round( $cents / 100, 2 ), 'quantity' => 1 ) ),
		);
	}

	/** Acquisto in attesa: si trasforma in «purchase» quando il fornitore di pagamento riporta il cliente su /grazie. */
	public static function pendingPurchase( array $params ): void {
		$_SESSION['ga_purchase'] = $params;
	}

	/** Formato standard e-commerce di GA4: importo, valuta, articoli e transazione vanno sotto «ecommerce». */
	private static function shape( array $e ): array {
		$ec = array();
		foreach ( array( 'currency', 'value', 'items', 'transaction_id' ) as $k ) {
			if ( array_key_exists( $k, $e ) ) {
				$ec[ $k ] = $e[ $k ];
				unset( $e[ $k ] );
			}
		}
		return $ec ? $e + array( 'ecommerce' => $ec ) : $e;
	}

	/** Script da stampare nell'head (vuoto se non ci sono eventi). Svuota anche la coda della sessione. */
	public static function script( string $path ): string {
		$events = self::$now;
		if ( ! empty( $_SESSION['ga_events'] ) && is_array( $_SESSION['ga_events'] ) ) {
			$events = array_merge( (array) $_SESSION['ga_events'], $events );
			unset( $_SESSION['ga_events'] );
		}
		if ( '/grazie' === $path && ! empty( $_SESSION['ga_purchase'] ) && is_array( $_SESSION['ga_purchase'] ) ) {
			$events[] = array( 'event' => 'purchase', 'transaction_id' => bin2hex( random_bytes( 8 ) ) ) + $_SESSION['ga_purchase'];
			unset( $_SESSION['ga_purchase'] );
		}
		$events    = array_map( array( __CLASS__, 'shape' ), $events );
		self::$now = array();
		if ( ! $events ) {
			return '';
		}
		$json = json_encode( $events, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		return false === $json ? '' : '<script>window.dataLayer=window.dataLayer||[];(' . $json . ').forEach(function(e){window.dataLayer.push(e);});</script>' . "\n";
	}
}
