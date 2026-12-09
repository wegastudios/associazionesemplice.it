<?php
namespace Portale;

/**
 * Righe dell'abbonamento del contratto v3 (SaaS §3.7): una per il piano e una per ogni add-on, con il prezzo congelato nel preventivo
 * dell'ordine. Si salvano in `order_lines` (la foto dell'ordine) e viaggiano nella `subscription_v3`. Il periodo è uno solo per ordine:
 * `ends_on` è uguale per tutte le righe dello stesso ordine (lo garantisce questa classe), `starts_on` può essere diverso.
 */
final class OrderLines {

	/**
	 * Righe dell'ordine dal preventivo: la prima è il piano (o il bundle), le altre gli add-on.
	 * @param array $quote preventivo dell'ordine (`orders.quote`)
	 * @return list<array<string,mixed>>
	 */
	public static function fromQuote( array $quote, string $period, string $startsOn, string $endsOn ): array {
		$period = 'year' === $period ? 'year' : 'month';
		$out    = array();
		foreach ( array_values( (array) ( $quote['lines'] ?? array() ) ) as $i => $l ) {
			$code  = (string) ( $l['code'] ?? '' );
			$plan  = 0 === $i;
			$out[] = array(
				'id'        => $plan ? 'plan' : 'addon:' . $code,
				'kind'      => $plan ? 'plan' : 'addon',
				'code'      => $plan ? (string) ( $quote['plan'] ?? $code ) : $code,
				'version'   => $plan ? (int) ( $quote['plan_version'] ?? 1 ) : (int) ( $l['version'] ?? 1 ),
				'qty'       => max( 1, (int) ( $l['qty'] ?? 1 ) ),
				'period'    => $period,
				'net_cents' => (int) ( $l['net'] ?? 0 ),
				'starts_on' => $startsOn,
				'ends_on'   => $endsOn,
				'retired_on' => null,
			);
		}
		return $out;
	}

	/** Sostituisce le righe salvate dell'ordine con quelle nuove (una sola operazione per ordine). */
	public static function save( Db $db, string $orderId, array $lines ): void {
		$db->run( 'DELETE FROM order_lines WHERE order_id = ?', array( $orderId ) );
		foreach ( $lines as $l ) {
			$db->run( 'INSERT INTO order_lines (order_id, line_id, kind, code, version, qty, period, net_cents, starts_on, ends_on, retired_on, for_code, stripe_item) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NULL)', array(
				$orderId, (string) $l['id'], (string) $l['kind'], (string) $l['code'], (int) $l['version'], (int) $l['qty'], $l['period'] ?? null, (int) $l['net_cents'],
				(string) $l['starts_on'], (string) $l['ends_on'], $l['retired_on'] ?? null, $l['for'] ?? null,
			) );
		}
	}

	/** @return list<array<string,mixed>> righe salvate, nel formato del contratto */
	public static function load( Db $db, string $orderId ): array {
		$out = array();
		foreach ( $db->all( 'SELECT * FROM order_lines WHERE order_id = ? ORDER BY CASE WHEN kind = ? THEN 0 ELSE 1 END, line_id', array( $orderId, 'plan' ) ) as $r ) {
			$line = array(
				'id' => (string) $r['line_id'], 'kind' => (string) $r['kind'], 'code' => (string) $r['code'], 'version' => (int) $r['version'], 'qty' => (int) $r['qty'],
				'period' => null === $r['period'] ? null : (string) $r['period'], 'net_cents' => (int) $r['net_cents'], 'starts_on' => (string) $r['starts_on'],
				'ends_on' => (string) $r['ends_on'], 'retired_on' => null === $r['retired_on'] ? null : (string) $r['retired_on'],
			);
			if ( 'recharge' === $r['kind'] ) {
				$line['for'] = (string) $r['for_code'];
			}
			$out[] = $line;
		}
		return $out;
	}

	/** Le righe di uno stesso ordine hanno lo stesso periodo e la stessa fine (ricariche escluse): vero se la regola è rispettata. */
	public static function samePeriod( array $lines ): bool {
		$ends = array();
		$per  = array();
		foreach ( $lines as $l ) {
			if ( 'recharge' === ( $l['kind'] ?? '' ) ) {
				continue;
			}
			$ends[ (string) $l['ends_on'] ] = true;
			$per[ (string) $l['period'] ]   = true;
		}
		return count( $ends ) <= 1 && count( $per ) <= 1;
	}

	/** Dopo un pagamento riuscito: `ends_on` di ogni riga non ritirata (ricariche escluse) diventa la nuova fine del periodo pagato; mai indietro. */
	public static function renew( array $lines, string $until ): array {
		foreach ( $lines as $i => $l ) {
			if ( null === ( $l['retired_on'] ?? null ) && 'recharge' !== ( $l['kind'] ?? '' ) && $until > (string) $l['ends_on'] ) {
				$lines[ $i ]['ends_on'] = $until;
			}
		}
		return $lines;
	}

	/** `package_ends`: codice pacchetto → ultimo giorno pagato (riga non ritirata, ricariche escluse; se un codice ha più righe vale la fine più lontana). */
	public static function packageEnds( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			if ( null !== ( $l['retired_on'] ?? null ) || 'recharge' === ( $l['kind'] ?? '' ) ) {
				continue;
			}
			$c = (string) $l['code'];
			if ( ! isset( $out[ $c ] ) || (string) $l['ends_on'] > $out[ $c ] ) {
				$out[ $c ] = (string) $l['ends_on'];
			}
		}
		return $out;
	}

	/** Pretese della `subscription_v3` (oltre a `ref`, `rev`, `status`, `until`, `members`…). */
	public static function claims( array $lines, ?array $bundle ): array {
		$until = '';
		foreach ( $lines as $l ) {
			if ( null === ( $l['retired_on'] ?? null ) && (string) $l['ends_on'] > $until ) {
				$until = (string) $l['ends_on'];
			}
		}
		return array( 'bundle' => $bundle, 'lines' => array_values( $lines ), 'until' => $until );
	}
}
