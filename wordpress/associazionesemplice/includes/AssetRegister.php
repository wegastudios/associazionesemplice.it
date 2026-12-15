<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Il registro dei beni (cespiti) e le sue scritture in partita doppia, come nel gestionale. DA FAR CONTROLLARE AI CONSULENTI ({@see DoubleEntryRules}).
 * Si salva solo il registro; ogni anno si ricavano:
 * - l'acquisto: la spesa collegata va sul conto del bene invece che a costo (lo fa {@see DoubleEntry});
 * - il bene ricevuto in dono: al valore normale, con il provento tra le erogazioni liberali;
 * - le quote dell'anno, all'ultimo giorno, e la dismissione alla sua data (il residuo è una minusvalenza);
 * - l'apertura del primo anno: costo e fondo dei beni di prima.
 * Un bene la cui spesa è stata annullata non conta più.
 */
final class AssetRegister {

	/** Fino a questo costo (compreso) il bene va a costo dell'anno e non nel registro. */
	public static function small_threshold(): int {
		return DoubleEntryBook::data()['small'] ?? DoubleEntryRules::SMALL_VALUE;
	}

	/** @throws \InvalidArgumentException */
	public static function save_settings( int $small, bool $quota ): void {
		if ( $small < 0 || $small > 100000000 ) {
			DoubleEntryRules::fail( 'Soglia dei beni di piccolo valore non valida.' );
		}
		$before = DoubleEntryBook::data();
		if ( $before['quota'] !== $quota ) {
			foreach ( self::assets() as $a ) {
				if ( null !== $a['disposed_year'] ) {
					DoubleEntryBook::assert_open_from( $a['disposed_year'] ); // la quota dell'anno della dismissione cambierebbe in un anno chiuso
				}
			}
		}
		DoubleEntryBook::change(
			function ( array &$d ) use ( $small, $quota ) {
				$d['small'] = DoubleEntryRules::SMALL_VALUE === $small ? null : $small;
				$d['quota'] = $quota;
			}
		);
		Audit::log( 'double_entry.assets_settings', 'setting', null, array( 'cents' => $small, 'quota' => $quota ) );
	}

	/** I beni validi, con gli anni fiscali di acquisto e dismissione. @return array<int,array> */
	public static function assets(): array {
		$d   = DoubleEntryBook::data();
		$ids = array_filter( array_map( 'intval', array_column( $d['assets'], 'tx_id' ) ) );
		$ok  = array();
		if ( $ids ) {
			$ok = array_flip( array_map( 'intval', Db::db()->get_col( 'SELECT id FROM ' . Db::t( 'transactions' ) . ' WHERE voided_at IS NULL AND id IN (' . implode( ',', $ids ) . ')' ) ?: array() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- solo numeri interi
		}
		$out = array();
		foreach ( $d['assets'] as $id => $a ) {
			if ( ! empty( $a['tx_id'] ) && ! isset( $ok[ (int) $a['tx_id'] ] ) ) {
				continue;
			}
			$a['acquired_year'] = FiscalYears::year_of( $a['acquired_on'] );
			$a['disposed_year'] = '' === $a['disposed_on'] ? null : FiscalYears::year_of( $a['disposed_on'] );
			$a['part']          = 0;
			if ( null !== $a['disposed_year'] && $d['quota'] ) {
				$span      = FiscalYears::range( $a['disposed_year'] );
				$a['part'] = DoubleEntryRules::part_of_year( $span[0], $span[1], $a['disposed_on'] );
			}
			$out[ (int) $id ] = $a;
		}
		uasort(
			$out,
			function ( $x, $y ) {
				return array( $x['acquired_on'], $x['name'], $x['id'] ) <=> array( $y['acquired_on'], $y['name'], $y['id'] );
			}
		);
		return $out;
	}

	/** Le spese collegate a un bene. @return array<int,string> movimento => conto del bene */
	public static function tx_accounts(): array {
		$out = array();
		foreach ( self::assets() as $a ) {
			if ( ! empty( $a['tx_id'] ) ) {
				$out[ (int) $a['tx_id'] ] = $a['account'];
			}
		}
		return $out;
	}

	/** Quota dell'anno, fondo a fine anno e residuo. @return array{quota:int,fund:int,residual:int} */
	public static function position( array $a, int $year ): array {
		$s    = DoubleEntryRules::schedule( (int) $a['cost'], (int) $a['prior'], (int) $a['rate_bp'], (bool) $a['half'], $a['acquired_year'], $a['disposed_year'], DoubleEntry::start_year(), $year, $a['method'], $a['part'] );
		$fund = (int) $a['prior'] + array_sum( $s );
		return array( 'quota' => $s[ $year ] ?? 0, 'fund' => $fund, 'residual' => (int) $a['cost'] - $fund );
	}

	/** I beni presenti in un anno, con quota, fondo e residuo. @return array[] */
	public static function register( int $year ): array {
		$out = array();
		foreach ( self::assets() as $a ) {
			if ( $a['acquired_year'] <= $year ) {
				$out[] = $a + self::position( $a, $year );
			}
		}
		return $out;
	}

	/** Il registro dei beni per il CSV. */
	public static function csv( int $year ): string {
		$rows = array();
		foreach ( self::register( $year ) as $a ) {
			$rows[] = array( $a['name'], Texts::t( DoubleEntryRules::ASSET_KINDS[ $a['kind'] ][0] ?? $a['kind'] ), $a['account'], mysql2date( 'd/m/Y', $a['acquired_on'] ), '' !== $a['disposed_on'] ? mysql2date( 'd/m/Y', $a['disposed_on'] ) : '', Money::plain( (int) $a['cost'] ), Money::plain( (int) $a['rate_bp'] ), Money::plain( $a['quota'] ), Money::plain( $a['fund'] ), Money::plain( $a['residual'] ) );
		}
		return Docs::csv( array( array( 'label' => 'Bene' ), array( 'label' => 'Tipo' ), array( 'label' => 'Conto' ), array( 'label' => 'Acquisto' ), array( 'label' => 'Dismissione' ), array( 'label' => 'Costo' ), array( 'label' => 'Aliquota %' ), array( 'label' => 'Quota dell\'anno' ), array( 'label' => 'Fondo' ), array( 'label' => 'Residuo' ) ), $rows );
	}

	/** Le scritture dei beni nell'anno. @return array[] */
	public static function for_year( int $year, string $to ): array {
		$lines   = array();
		$entries = array();
		foreach ( self::assets() as $id => $a ) {
			$p    = self::position( $a, $year );
			$fund = DoubleEntryRules::fund_for( $a['account'] );
			if ( ! empty( $a['donated'] ) && $a['acquired_year'] === $year ) {
				$entries[] = array(
					'id'          => 'dono-' . $id,
					'date'        => $a['acquired_on'],
					'ref'         => '',
					'description' => Texts::t( 'Bene ricevuto in dono: {nome}', array( 'nome' => $a['name'] ) ),
					'source'      => 'dono',
					'lines'       => array(
						array( 'code' => $a['account'], 'debit' => (int) $a['cost'], 'credit' => 0, 'detail' => $a['name'] ),
						array( 'code' => DoubleEntryRules::DONATION_REVENUE, 'debit' => 0, 'credit' => (int) $a['cost'], 'detail' => Texts::t( 'Valore normale del bene' ) ),
					),
				);
			}
			if ( $a['disposed_year'] !== $year ) {
				if ( $p['quota'] > 0 ) {
					$lines[] = array( 'code' => $a['cost_code'], 'debit' => $p['quota'], 'credit' => 0, 'detail' => $a['name'] );
					$lines[] = array( 'code' => $fund, 'debit' => 0, 'credit' => $p['quota'], 'detail' => $a['name'] );
				}
				continue;
			}
			$out = array();
			if ( $p['quota'] > 0 ) {
				$out[] = array( 'code' => $a['cost_code'], 'debit' => $p['quota'], 'credit' => 0, 'detail' => Texts::t( 'Quota fino alla dismissione' ) );
				$out[] = array( 'code' => $fund, 'debit' => 0, 'credit' => $p['quota'], 'detail' => Texts::t( 'Quota fino alla dismissione' ) );
			}
			if ( $p['fund'] > 0 ) {
				$out[] = array( 'code' => $fund, 'debit' => $p['fund'], 'credit' => 0, 'detail' => '' );
			}
			if ( $p['residual'] > 0 ) {
				$out[] = array( 'code' => DoubleEntryRules::DISPOSAL_LOSS, 'debit' => $p['residual'], 'credit' => 0, 'detail' => Texts::t( 'Valore residuo eliminato' ) );
			}
			$out[]     = array( 'code' => $a['account'], 'debit' => 0, 'credit' => (int) $a['cost'], 'detail' => '' );
			$entries[] = array( 'id' => 'dismissione-' . $id, 'date' => $a['disposed_on'], 'ref' => '', 'description' => Texts::t( 'Dismissione del bene: {nome}', array( 'nome' => $a['name'] ) ), 'source' => 'dismissione', 'lines' => $out );
		}
		if ( $lines ) {
			$entries[] = array( 'id' => 'ammortamenti-' . $year, 'date' => $to, 'ref' => '', 'description' => Texts::t( 'Quote di ammortamento dell\'anno' ), 'source' => 'ammortamenti', 'lines' => $lines );
		}
		return $entries;
	}

	/** L'apertura del primo anno: costo in dare e fondo in avere dei beni di prima. @return array[] */
	public static function opening_lines( string $from ): array {
		$out = array();
		foreach ( self::assets() as $a ) {
			if ( $a['acquired_on'] >= $from ) {
				continue;
			}
			$out[] = array( 'code' => $a['account'], 'debit' => (int) $a['cost'], 'credit' => 0, 'detail' => $a['name'] );
			if ( (int) $a['prior'] > 0 ) {
				$out[] = array( 'code' => DoubleEntryRules::fund_for( $a['account'] ), 'debit' => 0, 'credit' => (int) $a['prior'], 'detail' => $a['name'] );
			}
		}
		return $out;
	}

	/** Le spese dell'anno che si possono collegare a un bene: valide, non storni, non pagate da un fondo, non già collegate, sopra la soglia. @return array<int,array{id:int,date:string,description:string,net:int}> */
	public static function linkable( int $year ): array {
		list( $from, $to ) = FiscalYears::range( $year );
		$out               = array();
		$payouts           = Plugin::funds()->payout_transactions();
		foreach ( Db::db()->get_results( Db::db()->prepare( 'SELECT id FROM ' . Db::t( 'transactions' ) . " WHERE type = 'expense' AND voided_at IS NULL AND amount_cents > %d AND tx_date BETWEEN %s AND %s ORDER BY tx_date DESC, id DESC LIMIT 300", self::small_threshold(), $from, $to ), ARRAY_A ) ?: array() as $r ) {
			$t = self::expense( (int) $r['id'], $payouts );
			if ( $t && $t['net'] > self::small_threshold() ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/** Una spesa che può diventare un bene, con il costo (l'IVA che non si detrae è costo), o null. @return array{id:int,date:string,description:string,net:int}|null */
	private static function expense( int $tx_id, array $payouts ): ?array {
		$t = Db::db()->get_row( Db::db()->prepare( 'SELECT t.id, t.tx_date, t.type, t.description, t.amount_cents, t.vat_rate, t.vat_cents, t.voided_at, c.kind FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id WHERE t.id = %d', $tx_id ), ARRAY_A );
		if ( ! $t || 'expense' !== $t['type'] || null !== $t['voided_at'] || isset( $payouts[ $tx_id ] ) || in_array( $t['kind'], Labels::reversal_kinds(), true ) || in_array( $tx_id, array_map( 'intval', array_column( DoubleEntryBook::data()['assets'], 'tx_id' ) ), true ) ) {
			return null;
		}
		$vat = null !== $t['vat_rate'] ? (int) $t['vat_cents'] : 0;
		return array( 'id' => $tx_id, 'date' => (string) $t['tx_date'], 'description' => (string) $t['description'], 'net' => (int) $t['amount_cents'] - DoubleEntry::deductible( $vat, (string) $t['tx_date'], $tx_id ) );
	}

	/**
	 * Un bene nuovo: da una spesa della prima nota (tx_id), ricevuto in dono (donated) o di prima del primo anno in partita doppia, con l'ammortamento
	 * già fatto (prior).
	 *
	 * @param array{name?:string,kind?:string,rate_bp?:int,half?:bool,method?:string,cost_code?:string,tx_id?:int,donated?:bool,cost?:int,acquired_on?:string,prior?:int} $in
	 * @throws \InvalidArgumentException
	 */
	public static function add( array $in ): int {
		$name = trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) );
		$kind = DoubleEntryRules::ASSET_KINDS[ (string) ( $in['kind'] ?? '' ) ] ?? null;
		$rate = (int) ( $in['rate_bp'] ?? 0 );
		$how  = (string) ( $in['method'] ?? DoubleEntryRules::STRAIGHT );
		$code = (string) ( $in['cost_code'] ?? DoubleEntryRules::DEPRECIATION );
		$tx   = (int) ( $in['tx_id'] ?? 0 );
		$gift = ! $tx && ! empty( $in['donated'] );
		$cost = (int) ( $in['cost'] ?? 0 );
		$date = (string) ( $in['acquired_on'] ?? '' );
		$prev = $tx || $gift ? 0 : (int) ( $in['prior'] ?? 0 );
		if ( null === $kind ) {
			DoubleEntryRules::fail( 'Scegli il tipo di bene.' );
		}
		if ( '' === $name || mb_strlen( $name ) > 120 ) {
			DoubleEntryRules::fail( 'Scrivi il nome del bene (al massimo 120 caratteri).' );
		}
		if ( ! in_array( $how, array( DoubleEntryRules::STRAIGHT, DoubleEntryRules::DECLINING ), true ) ) {
			DoubleEntryRules::fail( 'Scegli il piano di ammortamento: quote costanti o decrescenti.' );
		}
		if ( $rate < 1 || $rate > 10000 ) {
			DoubleEntryRules::fail( 'L\'aliquota deve stare tra 0,01% e 100%.' );
		}
		if ( ! isset( DoubleEntry::names()[ $code ] ) || ChartOfAccounts::COST !== ChartOfAccounts::nature( $code ) ) {
			DoubleEntryRules::fail( 'Scegli un conto di costo per gli ammortamenti.' );
		}
		$start = FiscalYears::range( DoubleEntry::start_year() )[0];
		if ( $tx ) {
			$t = self::expense( $tx, Plugin::funds()->payout_transactions() );
			if ( null === $t || $t['date'] < $start ) {
				DoubleEntryRules::fail( 'Scegli una spesa valida della prima nota, non già collegata a un bene.' );
			}
			$date = $t['date'];
			$cost = $t['net'];
			if ( $cost <= self::small_threshold() ) {
				DoubleEntryRules::fail( 'Bene di piccolo valore (fino a {soglia}): il costo va tutto nell\'anno e non nel registro.', array( 'soglia' => Money::format( self::small_threshold() ) ) );
			}
		} else {
			if ( ! DoubleEntryRules::is_date( $date ) || $date > Db::today() ) {
				DoubleEntryRules::fail( 'Scrivi la data in cui avete comprato o ricevuto il bene.' );
			}
			if ( $cost <= 0 ) {
				DoubleEntryRules::fail( 'Scrivi il costo o il valore del bene.' );
			}
			if ( $gift && $date < $start ) {
				DoubleEntryRules::fail( 'Un bene ricevuto prima del primo anno in partita doppia si scrive come bene di prima, con l\'ammortamento già fatto.' );
			}
			if ( ! $gift && $date >= $start ) {
				DoubleEntryRules::fail( 'Per un bene comprato dal primo anno in partita doppia in poi scegli la spesa della prima nota; se l\'avete ricevuto, scegli «ricevuto in dono».' );
			}
			if ( $prev < 0 || $prev > $cost ) {
				DoubleEntryRules::fail( 'L\'ammortamento già fatto non può superare il costo.' );
			}
		}
		DoubleEntryBook::assert_open_from( max( FiscalYears::year_of( $date ), DoubleEntry::start_year() ) );
		$row = array( 'name' => $name, 'kind' => (string) $in['kind'], 'account' => $kind[1], 'cost_code' => $code, 'cost' => $cost, 'prior' => $prev, 'acquired_on' => $date, 'rate_bp' => $rate, 'half' => ! empty( $in['half'] ), 'method' => $how, 'donated' => $gift, 'tx_id' => $tx, 'disposed_on' => '' );
		$id  = (int) DoubleEntryBook::change(
			function ( array &$d ) use ( $row ) {
				if ( $row['tx_id'] && in_array( $row['tx_id'], array_map( 'intval', array_column( $d['assets'], 'tx_id' ) ), true ) ) {
					DoubleEntryRules::fail( 'Questa spesa è già collegata a un bene.' );
				}
				++$d['seq'];
				$d['assets'][ $d['seq'] ] = array( 'id' => $d['seq'] ) + $row;
				return $d['seq'];
			}
		);
		Audit::log( 'double_entry.asset_added', 'setting', null, array( 'id' => $id ) );
		return $id;
	}

	/** Dismette il bene a una data, o toglie la dismissione con una data vuota. @throws \InvalidArgumentException */
	public static function dispose( int $id, string $date ): void {
		$a = self::assets()[ $id ] ?? null;
		if ( null === $a ) {
			DoubleEntryRules::fail( 'Bene non trovato.' );
		}
		if ( null !== $a['disposed_year'] ) {
			DoubleEntryBook::assert_open_from( $a['disposed_year'] );
		}
		if ( '' !== $date ) {
			if ( ! DoubleEntryRules::is_date( $date ) || $date > Db::today() ) {
				DoubleEntryRules::fail( 'La data della dismissione non può essere futura.' );
			}
			if ( $date < $a['acquired_on'] || FiscalYears::year_of( $date ) < DoubleEntry::start_year() ) {
				DoubleEntryRules::fail( 'La dismissione non può venire prima dell\'acquisto o del primo anno in partita doppia.' );
			}
			DoubleEntryBook::assert_open_from( FiscalYears::year_of( $date ) );
		}
		DoubleEntryBook::change(
			function ( array &$d ) use ( $id, $date ) {
				$d['assets'][ $id ]['disposed_on'] = $date;
			}
		);
		Audit::log( '' === $date ? 'double_entry.asset_restored' : 'double_entry.asset_disposed', 'setting', null, array( 'id' => $id ) );
	}

	/** Toglie un bene scritto per sbaglio, se nessun anno toccato è chiuso. @throws \InvalidArgumentException */
	public static function remove( int $id ): void {
		$a = DoubleEntryBook::data()['assets'][ $id ] ?? null;
		if ( null === $a ) {
			DoubleEntryRules::fail( 'Bene non trovato.' );
		}
		DoubleEntryBook::assert_open_from( max( FiscalYears::year_of( $a['acquired_on'] ), DoubleEntry::start_year() ) );
		DoubleEntryBook::change(
			function ( array &$d ) use ( $id ) {
				unset( $d['assets'][ $id ] );
			}
		);
		Audit::log( 'double_entry.asset_removed', 'setting', null, array( 'id' => $id ) );
	}
}
