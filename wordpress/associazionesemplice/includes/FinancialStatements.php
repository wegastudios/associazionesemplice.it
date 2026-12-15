<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Stato patrimoniale (Mod. A) e rendiconto gestionale (Mod. B) del D.M. 5/3/2020 dalla partita doppia, con l'anno prima accanto, come nel gestionale.
 * Bozza DA FAR CONTROLLARE AI CONSULENTI: le voci sono i conti di base del piano, i sottoconti si sommano nel loro conto. Alla chiusura dell'anno
 * fiscale si salvano nella fotografia ({@see DoubleEntry::journal()}) e da lì si leggono: l'anno chiuso non cambia più.
 */
final class FinancialStatements {

	const ASSETS      = array( 'SP.A', 'SP.B', 'SP.C', 'SP.D' );
	const LIABILITIES = array( 'SP.PN', 'SP.FR', 'SP.TFR', 'SP.DB', 'SP.E' );
	const AREAS       = array( 'RG.A', 'RG.B', 'RG.C', 'RG.D', 'RG.E' );

	/** I due prospetti dell'anno: dalla fotografia se l'anno è chiuso, altrimenti calcolati adesso. @return array{sheet:array,operating:array} */
	public static function year( int $year ): array {
		$snap = DoubleEntry::snapshot( $year );
		return isset( $snap['statements'] ) ? $snap['statements'] : self::compute( $year );
	}

	/** @return array{sheet:array,operating:array} */
	public static function compute( int $year ): array {
		$has = $year > DoubleEntry::start_year();
		return array(
			'sheet'     => self::sheet( self::by_base( DoubleEntry::closing( $year ) ), $has ? self::by_base( DoubleEntry::closing( $year - 1 ) ) : null ),
			'operating' => self::operating( self::by_base( self::economic( $year ) ), $has ? self::by_base( self::economic( $year - 1 ) ) : null ),
		);
	}

	/** Mod. A. @param array<string,int> $cur dare meno avere per conto di base @param array<string,int>|null $prev l'anno prima */
	public static function sheet( array $cur, ?array $prev ): array {
		$out = array( 'assets' => array(), 'liabilities' => array(), 'total_assets' => array( 0, 0 ), 'total_liabilities' => array( 0, 0 ), 'previous' => null !== $prev );
		foreach ( array( 'assets' => array( self::ASSETS, 1 ), 'liabilities' => array( self::LIABILITIES, -1 ) ) as $side => $def ) {
			foreach ( $def[0] as $key ) {
				$rows                       = self::rows( $key, null, $cur, $prev, $def[1] );
				$sum                        = self::sum( $rows );
				$out[ $side ][]             = array( 'key' => $key, 'rows' => $rows, 'total' => $sum );
				$out[ 'total_' . $side ][0] += $sum[0];
				$out[ 'total_' . $side ][1] += $sum[1];
			}
		}
		return $out;
	}

	/** Mod. B: per area oneri, proventi e avanzo; poi imposte e risultato. @param array<string,int> $cur @param array<string,int>|null $prev */
	public static function operating( array $cur, ?array $prev ): array {
		$areas  = array();
		$before = array( 0, 0 );
		foreach ( self::AREAS as $key ) {
			$costs    = self::rows( $key, ChartOfAccounts::COST, $cur, $prev, 1 );
			$revenues = self::rows( $key, ChartOfAccounts::REVENUE, $cur, $prev, -1 );
			$c        = self::sum( $costs );
			$r        = self::sum( $revenues );
			$res      = array( $r[0] - $c[0], $r[1] - $c[1] );
			$areas[]  = array( 'key' => $key, 'costs' => $costs, 'revenues' => $revenues, 'costs_total' => $c, 'revenues_total' => $r, 'result' => $res );
			$before   = array( $before[0] + $res[0], $before[1] + $res[1] );
		}
		$taxes = array( $cur['RG.I'] ?? 0, $prev['RG.I'] ?? 0 );
		return array( 'areas' => $areas, 'before_taxes' => $before, 'taxes' => $taxes, 'result' => array( $before[0] - $taxes[0], $before[1] - $taxes[1] ), 'previous' => null !== $prev );
	}

	/** Dare meno avere dei conti economici. @return array<string,int> */
	private static function economic( int $year ): array {
		$out = array();
		foreach ( DoubleEntry::trial_balance( $year )['rows'] as $r ) {
			if ( ChartOfAccounts::is_economic( $r['code'] ) ) {
				$out[ $r['code'] ] = $r['debit'] - $r['credit'];
			}
		}
		return $out;
	}

	/** @param array<string,int> $nets @return array<string,int> i saldi sommati sul conto di base */
	public static function by_base( array $nets ): array {
		$out = array();
		foreach ( $nets as $code => $net ) {
			$base         = ChartOfAccounts::base_of( (string) $code ) ?? (string) $code;
			$out[ $base ] = ( $out[ $base ] ?? 0 ) + $net;
		}
		return $out;
	}

	/** Le voci di una sezione con un importo quest'anno o l'anno prima. @return array<int,array{code:string,name:string,amount:array{0:int,1:int}}> */
	private static function rows( string $section, ?string $nature, array $cur, ?array $prev, int $sign ): array {
		$out = array();
		foreach ( ChartOfAccounts::base() as $a ) {
			if ( $a['section'] !== $section || ( null !== $nature && $a['nature'] !== $nature ) ) {
				continue;
			}
			$amount = array( $sign * ( $cur[ $a['code'] ] ?? 0 ), $sign * ( $prev[ $a['code'] ] ?? 0 ) );
			if ( $amount[0] || $amount[1] ) {
				$out[] = array( 'code' => $a['code'], 'name' => $a['name'], 'amount' => $amount );
			}
		}
		return $out;
	}

	/** @return array{0:int,1:int} quest'anno e l'anno prima */
	private static function sum( array $rows ): array {
		$amounts = array_column( $rows, 'amount' );
		return array( array_sum( array_column( $amounts, 0 ) ), array_sum( array_column( $amounts, 1 ) ) );
	}

	/** I due prospetti per il CSV. */
	public static function csv( int $year ): string {
		$s    = self::year( $year );
		$rows = array();
		$add  = function ( string $part, array $list ) use ( &$rows ) {
			foreach ( $list as $r ) {
				$rows[] = array( $part, $r['code'], $r['name'], Money::plain( $r['amount'][0] ), Money::plain( $r['amount'][1] ) );
			}
		};
		$tot = function ( string $part, string $name, array $v ) use ( &$rows ) {
			$rows[] = array( $part, '', $name, Money::plain( $v[0] ), Money::plain( $v[1] ) );
		};
		foreach ( array( 'assets' => Texts::t( 'Stato patrimoniale: attivo' ), 'liabilities' => Texts::t( 'Stato patrimoniale: passivo' ) ) as $side => $part ) {
			foreach ( $s['sheet'][ $side ] as $sec ) {
				$add( $part, $sec['rows'] );
			}
			$tot( $part, Texts::t( 'Totale' ), $s['sheet'][ 'total_' . $side ] );
		}
		foreach ( $s['operating']['areas'] as $a ) {
			$part = Texts::t( ChartOfAccounts::SECTIONS[ $a['key'] ] );
			$add( $part, $a['costs'] );
			$add( $part, $a['revenues'] );
			$tot( $part, Texts::t( 'Avanzo o disavanzo' ), $a['result'] );
		}
		$tot( Texts::t( 'Rendiconto gestionale' ), Texts::t( 'Imposte' ), $s['operating']['taxes'] );
		$tot( Texts::t( 'Rendiconto gestionale' ), Texts::t( 'Avanzo o disavanzo d\'esercizio' ), $s['operating']['result'] );
		return Docs::csv( array( array( 'label' => 'Prospetto' ), array( 'label' => 'Conto' ), array( 'label' => 'Voce' ), array( 'label' => 'Anno' ), array( 'label' => 'Anno prima' ) ), $rows );
	}
}
