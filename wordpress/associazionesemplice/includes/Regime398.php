<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Prospetto del regime della L. 398/1991 (Pro, funzione «vat»), come nel gestionale. Spento di partenza.
 *
 * DA FAR CONTROLLARE AI CONSULENTI prima di accenderlo. Fonti (come nel gestionale):
 * - L. 398/1991 art. 1: proventi commerciali dell'anno prima non oltre 400.000 €; superato il limite il regime cessa dal mese dopo;
 * - versamento trimestrale entro il 16 del secondo mese dopo il trimestre (DPR 544/1999, DA VERIFICARE); il quarto entro il 16 febbraio.
 * Decisioni del titolare (3/12/2026): ogni ente con la partita IVA decide se applicarlo; il programma passa solo i proventi per tipo e
 * ricorda le scadenze. Detrazione forfettaria, IVA dovuta, reddito e dichiarazione li calcola il commercialista: qui non si calcolano.
 * Limite e soglie degli avvisi sono regole fiscali dell'ente ({@see FiscalRules}). Solo avvisi, mai blocchi. Importi in centesimi.
 */
final class Regime398 {

	const GENERAL     = 'general';
	const SPONSORSHIP = 'sponsorship';
	const BROADCAST   = 'broadcast';

	const OK    = 'ok';
	const NEAR  = 'near';  // dalla soglia del primo avviso: si può chiudere per l'anno
	const CLOSE = 'close'; // dalla soglia dell'avviso fisso
	const OVER  = 'over';

	/** Giorni prima della scadenza del versamento in cui compare il promemoria (come i periodi IVA del gestionale). */
	const WARN_DAYS = 15;

	/** @return array<string,string> */
	public static function kind_labels(): array {
		return array( self::GENERAL => Texts::t( 'Provento commerciale' ), self::SPONSORSHIP => Texts::t( 'Sponsorizzazione' ), self::BROADCAST => Texts::t( 'Diritti radio-TV' ) );
	}

	// ---------- Regole pure ----------

	/** La scadenza effettiva: proroga di agosto al 20, poi sabato, domenica e festivi nazionali al primo giorno lavorativo. */
	public static function due_date( string $date ): string {
		$d = new \DateTimeImmutable( $date );
		if ( '08' === $d->format( 'm' ) && (int) $d->format( 'd' ) <= 20 ) {
			$d = $d->setDate( (int) $d->format( 'Y' ), 8, 20 );
		}
		while ( (int) $d->format( 'N' ) >= 6 || in_array( $d->format( 'm-d' ), array_keys( RedDays::FIXED ), true ) || $d->format( 'Y-m-d' ) === ( new \DateTimeImmutable( RedDays::easter( (int) $d->format( 'Y' ) ) ) )->modify( '+1 day' )->format( 'Y-m-d' ) ) {
			$d = $d->modify( '+1 day' );
		}
		return $d->format( 'Y-m-d' );
	}

	/** I quattro trimestri dell'anno con la scadenza del versamento. @return array<int,array{quarter:int,from:string,to:string,due:string}> */
	public static function quarters( int $year ): array {
		$out = array();
		for ( $q = 1; $q <= 4; $q++ ) {
			$from  = sprintf( '%04d-%02d-01', $year, $q * 3 - 2 );
			$to    = ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $q * 3 ) ) )->modify( 'last day of this month' )->format( 'Y-m-d' );
			$out[] = array( 'quarter' => $q, 'from' => $from, 'to' => $to, 'due' => self::due_date( ( new \DateTimeImmutable( $from ) )->modify( '+4 months' )->format( 'Y-m-16' ) ) );
		}
		return $out;
	}

	/** I proventi rispetto al limite: sotto, vicini, molto vicini o oltre. @param array{cap:int,warn:int,fixed:int} $l */
	public static function counter( int $proceeds, array $l ): string {
		if ( $proceeds > $l['cap'] ) {
			return self::OVER;
		}
		if ( $proceeds >= $l['fixed'] ) {
			return self::CLOSE;
		}
		return $proceeds >= $l['warn'] ? self::NEAR : self::OK;
	}

	/** Il mese («AAAA-MM») in cui il regime cessa se il limite si supera in $month: il mese dopo. */
	public static function ends_from( string $month ): string {
		return ( new \DateTimeImmutable( $month . '-01' ) )->modify( '+1 month' )->format( 'Y-m' );
	}

	// ---------- Impostazioni ----------

	public static function enabled(): bool {
		return Edition::has( 'vat' ) && ! empty( Settings::get( 'l398_on' ) );
	}

	/** Con la partita IVA: se applicare il regime lo decide l'ente con il commercialista. */
	public static function eligible(): bool {
		return ! empty( Settings::get( 'has_vat' ) );
	}

	/** La data dell'opzione, o null se l'ente non è in 398. */
	public static function since(): ?string {
		$v = (string) Settings::get( 'l398_since' );
		return LoanRules::is_date( $v ) ? $v : null;
	}

	/** Opzione per il regime (data) o uscita (vuoto). @throws \InvalidArgumentException */
	public static function save_option( string $since ): void {
		$since = trim( $since );
		if ( '' !== $since ) {
			if ( ! self::eligible() ) {
				throw new \InvalidArgumentException( Texts::t( 'Per la L. 398 serve la partita IVA: inseriscila nei dati dell\'ente.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			if ( ! LoanRules::is_date( $since ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Indica la data dell\'opzione.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
		}
		Settings::update( array( 'l398_since' => $since ) );
		Audit::log( '' === $since ? 'fiscal_regime.option_removed' : 'fiscal_regime.option_saved', 'settings', null, array( 'since' => $since ) );
	}

	/** Voci d'entrata attive con il tipo di provento 398, se ce l'hanno. @return array<int,array{id:int,name:string,kind:?string}> */
	public static function categories(): array {
		$map = (array) Settings::get( 'l398_categories' );
		$out = array();
		foreach ( Plugin::ledger()->categories() as $c ) {
			if ( ! in_array( (string) $c['kind'], Labels::reversal_kinds(), true ) ) {
				continue;
			}
			$k     = (string) ( $map[ (int) $c['id'] ] ?? '' );
			$out[] = array( 'id' => (int) $c['id'], 'name' => (string) $c['name'], 'kind' => isset( self::kind_labels()[ $k ] ) ? $k : null );
		}
		return $out;
	}

	/** @param array<int,string> $kinds voce => tipo (vuoto = non 398). @throws \InvalidArgumentException */
	public static function save_categories( array $kinds ): void {
		$known = array_column( self::categories(), 'id' );
		$map   = array();
		foreach ( $kinds as $id => $kind ) {
			$id   = (int) $id;
			$kind = (string) $kind;
			if ( ! in_array( $id, $known, true ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce d\'entrata non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			if ( '' === $kind ) {
				continue;
			}
			if ( ! isset( self::kind_labels()[ $kind ] ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Tipo di provento non valido.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			$map[ $id ] = $kind;
		}
		Settings::update( array( 'l398_categories' => $map ) );
		Audit::log( 'fiscal_regime.categories_saved', 'settings', null, array( 'count' => count( $map ) ) );
	}

	/** Limite e soglie scelti dall'ente per l'anno solare (vale la scelta al 31 dicembre). @return array{cap:int,warn:int,fixed:int} */
	public static function limits( int $year ): array {
		$day = $year . '-12-31';
		return array( 'cap' => FiscalRules::int( FiscalRules::L398_CAP, $day ), 'warn' => FiscalRules::int( FiscalRules::L398_WARN, $day ), 'fixed' => FiscalRules::int( FiscalRules::L398_FIXED, $day ) );
	}

	// ---------- Prospetto ----------

	/** Proventi per mese e tipo, al netto dell'IVA (le uscite nelle stesse voci sono restituzioni e si tolgono). @return array<string,array<string,array{taxable:int,vat:int}>> */
	public static function proceeds( string $from, string $to ): array {
		$map = array_filter( (array) Settings::get( 'l398_categories' ) );
		$out = array();
		if ( ! $map ) {
			return $out;
		}
		$ids = array_map( 'intval', array_keys( $map ) );
		$db  = Db::db();
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		foreach ( $db->get_results( $db->prepare( 'SELECT tx_date, type, category_id, amount_cents, vat_cents FROM ' . Db::t( 'transactions' ) . " WHERE voided_at IS NULL AND type IN ('income','expense') AND category_id IN ($in) AND tx_date BETWEEN %s AND %s", array_merge( $ids, array( $from, $to ) ) ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- segnaposto %d generati e nome di tabella interno
			$m    = substr( (string) $r['tx_date'], 0, 7 );
			$k    = (string) $map[ (int) $r['category_id'] ];
			$sign = 'expense' === $r['type'] ? -1 : 1;
			$vat  = (int) $r['vat_cents'];
			$out[ $m ][ $k ] = $out[ $m ][ $k ] ?? array( 'taxable' => 0, 'vat' => 0 );
			$out[ $m ][ $k ]['taxable'] += $sign * ( (int) $r['amount_cents'] - $vat );
			$out[ $m ][ $k ]['vat']     += $sign * $vat;
		}
		return $out;
	}

	/** Il prospetto dell'anno solare: mesi con proventi e IVA per tipo, trimestri con la scadenza, contatore del limite. */
	public static function year( int $year, ?string $today = null ): array {
		$today      = $today ?: Db::today();
		$since      = self::since();
		$start      = null === $since ? null : substr( $since, 0, 7 );
		$limits     = self::limits( $year );
		$by_month   = self::proceeds( $year . '-01-01', $year . '-12-31' );
		$months     = array();
		$cumulative = 0;
		$crossed    = null;
		for ( $m = 1; $m <= 12; $m++ ) {
			$key = sprintf( '%04d-%02d', $year, $m );
			$row = array( 'taxable' => 0, 'vat' => 0 );
			foreach ( $by_month[ $key ] ?? array() as $s ) {
				$row['taxable'] += $s['taxable'];
				$row['vat']     += $s['vat'];
			}
			$cumulative += $row['taxable'];
			if ( null === $crossed && $cumulative > $limits['cap'] ) {
				$crossed = $key;
			}
			$months[] = array( 'month' => $key, 'in_regime' => null !== $start && $key >= $start, 'kinds' => $by_month[ $key ] ?? array(), 'cumulative' => $cumulative ) + $row;
		}
		$paid     = (array) Settings::get( 'l398_paid' );
		$quarters = array();
		foreach ( self::quarters( $year ) as $q ) {
			$p          = (string) ( $paid[ $year ][ $q['quarter'] ] ?? '' );
			$quarters[] = $q + array( 'in_regime' => null !== $start && substr( $q['to'], 0, 7 ) >= $start, 'paid_on' => LoanRules::is_date( $p ) ? $p : null, 'ended' => $q['to'] < $today );
		}
		$previous = 0;
		foreach ( self::proceeds( ( $year - 1 ) . '-01-01', ( $year - 1 ) . '-12-31' ) as $kinds ) {
			foreach ( $kinds as $s ) {
				$previous += $s['taxable'];
			}
		}
		$before = self::limits( $year - 1 );
		return array(
			'year'             => $year,
			'months'           => $months,
			'quarters'         => $quarters,
			'proceeds'         => $cumulative,
			'counter'          => self::counter( $cumulative, $limits ),
			'crossed'          => $crossed,
			'ends_from'        => null === $crossed ? null : self::ends_from( $crossed ),
			'previous'         => $previous,
			'previous_counter' => self::counter( $previous, $before ),
			'dismissed'        => in_array( $year, array_map( 'intval', (array) Settings::get( 'l398_dismissed' ) ), true ),
			'limits'           => $limits,
			'previous_limits'  => $before,
		);
	}

	/** Segna (data) o toglie (vuoto) il versamento di un trimestre. @throws \InvalidArgumentException */
	public static function paid( int $year, int $quarter, string $date ): void {
		if ( $quarter < 1 || $quarter > 4 || $year < 2000 || $year > (int) substr( Db::today(), 0, 4 ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Trimestre non valido.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$date = trim( $date );
		if ( '' !== $date && ( ! LoanRules::is_date( $date ) || $date > Db::today() ) ) {
			throw new \InvalidArgumentException( Texts::t( 'La data del versamento non può essere futura.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$all = (array) Settings::get( 'l398_paid' );
		if ( '' === $date ) {
			unset( $all[ $year ][ $quarter ] );
		} else {
			$all[ $year ][ $quarter ] = $date;
		}
		Settings::update( array( 'l398_paid' => $all ) );
		Audit::log( '' === $date ? 'fiscal_regime.unpaid' : 'fiscal_regime.paid', 'settings', null, array( 'year' => $year, 'quarter' => $quarter ) );
	}

	/** Chiude l'avviso del primo livello per l'anno: solo mentre i proventi sono tra le due soglie. @throws \InvalidArgumentException */
	public static function dismiss_warning( int $year ): void {
		if ( self::NEAR !== self::year( $year )['counter'] ) {
			throw new \InvalidArgumentException( Texts::t( 'Si chiude solo il primo avviso: dalla soglia dell\'avviso fisso l\'avviso resta.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$years = array_map( 'intval', (array) Settings::get( 'l398_dismissed' ) );
		$years = array_values( array_unique( array_merge( $years, array( $year ) ) ) );
		sort( $years );
		Settings::update( array( 'l398_dismissed' => $years ) );
		Audit::log( 'fiscal_regime.warning_closed', 'settings', null, array( 'year' => $year ) );
	}

	/** Avvisi: limite superato l'anno prima, contatore dell'anno, versamenti scaduti o vicini. @return array<int,array{text:string,danger:bool}> */
	public static function alerts( ?string $today = null ): array {
		$today = $today ?: Db::today();
		if ( ! self::enabled() || ! self::eligible() || null === self::since() ) {
			return array();
		}
		$out  = array();
		$year = (int) substr( $today, 0, 4 );
		$now  = self::year( $year, $today );
		$cap  = Money::format( $now['limits']['cap'] );
		if ( self::OVER === $now['previous_counter'] ) {
			$out[] = array( 'danger' => true, 'text' => Texts::t( 'L. 398: nel {anno} i proventi commerciali hanno superato i {limite}: chiedi al commercialista se il regime vale ancora.', array( 'anno' => $year - 1, 'limite' => Money::format( $now['previous_limits']['cap'] ) ) ) );
		}
		if ( self::OVER === $now['counter'] ) {
			$out[] = array( 'danger' => true, 'text' => Texts::t( 'L. 398: i proventi commerciali del {anno} hanno superato i {limite}. Il regime cessa dal mese dopo: parlane subito con il commercialista.', array( 'anno' => $year, 'limite' => $cap ) ) );
		} elseif ( self::CLOSE === $now['counter'] ) {
			$out[] = array( 'danger' => true, 'text' => Texts::t( 'L. 398: i proventi commerciali del {anno} hanno passato i {soglia}, il limite è {limite}: parlane con il commercialista.', array( 'anno' => $year, 'soglia' => Money::format( $now['limits']['fixed'] ), 'limite' => $cap ) ) );
		} elseif ( self::NEAR === $now['counter'] && ! $now['dismissed'] ) {
			$out[] = array( 'danger' => false, 'text' => Texts::t( 'L. 398: i proventi commerciali del {anno} hanno passato i {soglia}, il limite è {limite}. L\'avviso si può chiudere dalla pagina della L. 398.', array( 'anno' => $year, 'soglia' => Money::format( $now['limits']['warn'] ), 'limite' => $cap ) ) );
		}
		$warn = ( new \DateTimeImmutable( $today ) )->modify( '+' . self::WARN_DAYS . ' days' )->format( 'Y-m-d' );
		foreach ( array( self::year( $year - 1, $today ), $now ) as $y ) {
			foreach ( $y['quarters'] as $q ) {
				if ( $q['ended'] && $q['in_regime'] && null === $q['paid_on'] && $q['due'] <= $warn ) {
					$late  = $q['due'] < $today;
					$out[] = array(
						'danger' => $late,
						'text'   => Texts::t(
							$late ? 'L. 398: scadenza del versamento IVA del {n}º trimestre {anno} passata il {data}: l\'importo lo calcola il commercialista; segna il versamento quando è fatto.' : 'L. 398: scadenza del versamento IVA del {n}º trimestre {anno} il {data}: l\'importo lo calcola il commercialista; segna il versamento quando è fatto.',
							array( 'n' => $q['quarter'], 'anno' => $y['year'], 'data' => mysql2date( 'd/m/Y', $q['due'] ) )
						),
					);
				}
			}
		}
		return $out;
	}
}
