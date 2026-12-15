<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Regole pure della partita doppia, le stesse del gestionale. DA FAR CONTROLLARE AI CONSULENTI.
 *
 * Modelli di assestamento: codice civile art. 2424-bis c. 6 (ratei e risconti) e art. 2423-bis c. 1 n. 3 (competenza); OIC 18, 15 e 19; OIC 35 per
 * gli enti del Terzo settore. Ogni modello ha un conto fisso dello stato patrimoniale e un conto economico scelto dall'ente; le scritture si
 * stornano da sole il primo giorno dell'anno dopo, così il costo o il ricavo non si conta due volte.
 *
 * Ammortamenti: codice civile art. 2426 c. 1 n. 2, OIC 16 e OIC 24; aliquote proposte dai coefficienti del D.M. 31/12/1988 (gruppi XX e XXIII);
 * primo anno a metà e beni fino a 516,46 € da TUIR art. 102 c. 2 e c. 5 (dal 2027 nuovo TUIR, D.Lgs. 117/2026: articoli da verificare).
 */
final class DoubleEntryRules {

	const FREE = 'free';

	const MEMBER_RECEIVABLE = 'SP.C.II.2';
	const CONTINGENT_LOSS   = 'RG.A.C7';
	const CONTINGENT_GAIN   = 'RG.A.R10';
	const REFUND_DEBT       = 'SP.DB.12';
	const DEPRECIATION      = 'RG.A.C5';
	const DISPOSAL_LOSS     = 'RG.D.C6';
	const DONATION_REVENUE  = 'RG.A.R4';

	const TANGIBLE   = 'SP.B.II';
	const INTANGIBLE = 'SP.B.I';

	const STRAIGHT  = 'straight';
	const DECLINING = 'declining';

	const SMALL_VALUE = 51646;

	/** Scelta nelle regole fiscali => conto dei fondi per i rimborsi. */
	const FUND_ACCOUNTS = array( 'fondo' => ChartOfAccounts::FUNDS, 'debito' => 'SP.DB.12', 'risconto' => 'SP.E' );

	/** Chiave => etichetta, spiegazione, conto fisso, il conto fisso sta in dare?, natura del conto economico. */
	const TEMPLATES = array(
		'invoice_to_receive' => array( 'Fattura da ricevere', 'Un costo dell\'anno la cui fattura arriva l\'anno dopo.', 'SP.DB.7', false, ChartOfAccounts::COST ),
		'invoice_to_issue'   => array( 'Fattura da emettere', 'Un ricavo dell\'anno che si fattura o si incassa l\'anno dopo.', 'SP.C.II.1', true, ChartOfAccounts::REVENUE ),
		'accrued_income'     => array( 'Rateo attivo', 'Un ricavo maturato nell\'anno che si incassa l\'anno dopo (per esempio interessi).', 'SP.D', true, ChartOfAccounts::REVENUE ),
		'accrued_expense'    => array( 'Rateo passivo', 'Un costo maturato nell\'anno che si paga l\'anno dopo (per esempio un affitto pagato a fine periodo).', 'SP.E', false, ChartOfAccounts::COST ),
		'prepaid_expense'    => array( 'Risconto attivo', 'La parte di una spesa pagata nell\'anno che riguarda l\'anno dopo (per esempio un\'assicurazione).', 'SP.D', true, ChartOfAccounts::COST ),
		'deferred_income'    => array( 'Risconto passivo', 'La parte di un incasso dell\'anno che riguarda l\'anno dopo (per esempio quote o corsi della stagione dopo).', 'SP.E', false, ChartOfAccounts::REVENUE ),
	);

	/** Tipo di bene => etichetta, conto, aliquota in centesimi di punto (1.000 = 10%). */
	const ASSET_KINDS = array(
		'buildings'      => array( 'Fabbricati', self::TANGIBLE, 300 ),
		'plant'          => array( 'Impianti', self::TANGIBLE, 1000 ),
		'equipment'      => array( 'Attrezzature (anche sportive)', self::TANGIBLE, 1550 ),
		'furniture'      => array( 'Mobili e macchine ordinarie d\'ufficio', self::TANGIBLE, 1200 ),
		'electronics'    => array( 'Computer e macchine d\'ufficio elettroniche', self::TANGIBLE, 2000 ),
		'vehicles'       => array( 'Automezzi e furgoni', self::TANGIBLE, 2000 ),
		'cars'           => array( 'Autovetture', self::TANGIBLE, 2500 ),
		'other_tangible' => array( 'Altri beni materiali', self::TANGIBLE, 1000 ),
		'software'       => array( 'Software e licenze', self::INTANGIBLE, 2000 ),
		'leasehold'      => array( 'Migliorie su beni di terzi', self::INTANGIBLE, 2000 ),
	);

	/** Le due righe di un modello: il conto economico sta dall'altra parte del conto fisso. @return array<int,array{code:string,debit:int,credit:int,detail:string}> */
	public static function template_lines( string $key, string $code, int $cents ): array {
		$t = self::TEMPLATES[ $key ];
		return array(
			array( 'code' => $t[3] ? $t[2] : $code, 'debit' => $cents, 'credit' => 0, 'detail' => '' ),
			array( 'code' => $t[3] ? $code : $t[2], 'debit' => 0, 'credit' => $cents, 'detail' => '' ),
		);
	}

	/** Il fondo ammortamento del conto di un bene. */
	public static function fund_for( string $account ): string {
		return self::INTANGIBLE === $account ? 'SP.B.I.F' : 'SP.B.II.F';
	}

	/**
	 * Le quote di ammortamento anno per anno, da $from a $to compresi. Prima di $from il bene ha già $prior di ammortamento; nell'anno d'acquisto la
	 * quota è a metà se $half; nell'anno della dismissione conta solo la parte $part_bp dell'anno (0 = nessuna quota); mai oltre il costo. Con
	 * {@see self::DECLINING} l'aliquota si applica al valore residuo dell'inizio dell'anno.
	 *
	 * @return array<int,int> anno => quota in centesimi
	 */
	public static function schedule( int $cost, int $prior, int $rate_bp, bool $half, int $acquired, ?int $disposed, int $from, int $to, string $method = self::STRAIGHT, int $part_bp = 0 ): array {
		$out  = array();
		$done = max( 0, $prior );
		$rate = max( 0, min( 10000, $rate_bp ) );
		$part = max( 0, min( 10000, $part_bp ) );
		for ( $y = max( $from, $acquired ); $y <= $to; $y++ ) {
			if ( null !== $disposed && ( $y > $disposed || ( $y === $disposed && 0 === $part ) ) ) {
				break;
			}
			$base  = self::DECLINING === $method ? $cost - $done : $cost;
			$full  = intdiv( $base * $rate + 5000, 10000 );
			$quota = $half && $y === $acquired ? intdiv( $full + 1, 2 ) : $full;
			if ( $y === $disposed ) {
				$quota = intdiv( $quota * $part + 5000, 10000 );
			}
			$quota     = max( 0, min( $quota, $cost - $done ) );
			$out[ $y ] = $quota;
			$done     += $quota;
		}
		return $out;
	}

	/**
	 * Le voci del rendiconto gestionale che fanno da contropartita ai fondi per i rimborsi, come nel gestionale. Di partenza tutto in A.6: accantonato
	 * meno liberato. La somma è sempre la stessa, quindi il risultato non cambia. I rimborsi pagati oltre l'accantonato ($late) restano in A.6.
	 *
	 * @param array<int,array{fund:int,release:bool,code:string,ever:int,year:int}> $rows per fondo: accantonato (col conto del provento, vuoto se
	 *                                                                                    senza incasso) e liberato, di sempre e dell'anno
	 * @param bool $from_revenue l'accantonato va in meno dai proventi da cui viene
	 * @param bool $gain         il liberato va tra gli altri ricavi (A.10)
	 * @return array<string,int> conto => dare meno avere, senza gli zeri
	 */
	public static function fund_counterpart( array $rows, bool $from_revenue, bool $gain, int $late ): array {
		$out  = array( ChartOfAccounts::ACCRUALS => $late );
		$ever = array();
		$rest = array();
		$add  = function ( string $code, int $cents ) use ( &$out ) {
			$out[ $code ] = ( $out[ $code ] ?? 0 ) + $cents;
		};
		foreach ( $rows as $r ) {
			$fund          = $r['fund'];
			$rest[ $fund ] = $rest[ $fund ] ?? 0;
			if ( $r['release'] ) {
				if ( $gain ) {
					$add( self::CONTINGENT_GAIN, -$r['year'] );
				} else {
					$rest[ $fund ] -= $r['year'];
				}
			} elseif ( $from_revenue && '' !== $r['code'] ) {
				$add( $r['code'], $r['year'] );
				$ever[ $fund ][ $r['code'] ] = ( $ever[ $fund ][ $r['code'] ] ?? 0 ) + $r['ever'];
			} else {
				$rest[ $fund ] += $r['year'];
			}
		}
		foreach ( $rest as $fund => $cents ) {
			$weights = array_filter(
				$ever[ $fund ] ?? array(),
				function ( $w ) {
					return $w > 0;
				}
			);
			if ( $cents >= 0 || ! $weights ) {
				$add( ChartOfAccounts::ACCRUALS, $cents );
				continue;
			}
			$left  = -$cents; // liberato: torna ai proventi da cui il fondo è nato, in proporzione; l'ultimo prende l'arrotondamento
			$total = array_sum( $weights );
			foreach ( $weights as $code => $w ) {
				$part = intdiv( $left * $w, $total );
				$add( (string) $code, -$part );
				$left  -= $part;
				$total -= $w;
			}
		}
		ksort( $out );
		return array_filter( $out );
	}

	/** Parte dell'anno fiscale fino a una data compresa, in centesimi di punto. */
	public static function part_of_year( string $from, string $to, string $date ): int {
		$days = function ( string $a, string $b ): int {
			return (int) ( new \DateTimeImmutable( $a ) )->diff( new \DateTimeImmutable( $b ) )->days + 1;
		};
		return intdiv( $days( $from, $date ) * 10000, $days( $from, $to ) );
	}

	/**
	 * Le righe scritte a mano: vuote via, ognuna o in dare o in avere, su un conto ammesso.
	 *
	 * @param array[]              $lines
	 * @param array<string,string> $names conti ammessi
	 * @return array<int,array{code:string,debit:int,credit:int,detail:string}>
	 * @throws \InvalidArgumentException
	 */
	public static function clean_lines( array $lines, array $names, int $max ): array {
		$out = array();
		$n   = 0;
		foreach ( $lines as $l ) {
			++$n;
			$d = (int) ( $l['debit'] ?? 0 );
			$c = (int) ( $l['credit'] ?? 0 );
			if ( 0 === $d && 0 === $c ) {
				continue;
			}
			$code = (string) ( $l['code'] ?? '' );
			if ( ! isset( $names[ $code ] ) ) {
				self::fail( 'Riga {n}: scegli un conto tra quelli proposti.', array( 'n' => $n ) );
			}
			if ( $d < 0 || $c < 0 || ( $d > 0 && $c > 0 ) ) {
				self::fail( 'Riga {n}: scrivi l\'importo o in dare o in avere.', array( 'n' => $n ) );
			}
			$out[] = array( 'code' => $code, 'debit' => $d, 'credit' => $c, 'detail' => mb_substr( trim( (string) ( $l['detail'] ?? '' ) ), 0, 120 ) );
		}
		if ( count( $out ) > $max ) {
			self::fail( 'Al massimo {n} righe.', array( 'n' => $max ) );
		}
		return $out;
	}

	public static function is_date( string $d ): bool {
		return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** @throws \InvalidArgumentException sempre */
	public static function fail( string $message, array $args = array() ): void {
		throw new \InvalidArgumentException( Texts::t( $message, $args ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
	}
}
