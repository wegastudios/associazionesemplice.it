<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Sospensione automatica dei soci, ogni notte, se l'ente la accende (Limiti → Soci, spenta di partenza come nel gestionale): sospende i soci con la
 * tessera scaduta da più dei mesi impostati, la stessa regola del pulsante «Sospendi» della Rubrica. I fondatori non si toccano; chi viene sospeso
 * resta inattivo finché non lo si riattiva a mano dalla sua scheda.
 */
final class AutoSuspend {

	const LIMIT = 'suspend_auto';

	public static function on(): bool {
		return 1 === (int) Limits::get( self::LIMIT );
	}

	/** Lavoro giornaliero. @return int soci sospesi */
	public static function run(): int {
		if ( ! self::on() ) {
			return 0;
		}
		$months = (int) Limits::get( 'suspend_after_months' );
		$n      = Plugin::people()->suspend_expired( $months );
		if ( $n > 0 ) {
			Audit::log( 'person.suspended_auto', 'person', null, array( 'count' => $n, 'months' => $months ) );
		}
		return $n;
	}
}
