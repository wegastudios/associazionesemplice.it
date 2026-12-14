<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Trasparenza dei contributi pubblici, L. 124/2017 art. 1 c. 125 (Pro, funzione «fiscal»), come nel gestionale. Spenta di partenza.
 * DA FAR CONTROLLARE AI CONSULENTI: conteggio per cassa nell'anno solare e soglia sul totale dell'anno (non per ente erogante) vanno verificati.
 *
 * L'ente sceglie le voci d'entrata dei contributi pubblici. Per ogni anno solare si sommano gli incassi di quelle voci (meno le restituzioni,
 * registrate come uscite nella stessa voce), si confrontano con la soglia e si ricorda la pubblicazione entro la scadenza dell'anno dopo,
 * finché l'ente non la segna fatta. Soltanto un promemoria: cosa pubblicare lo decide l'ente con il commercialista.
 * Soglia, mese e giorno della scadenza sono regole fiscali dell'ente ({@see FiscalRules}).
 */
final class Transparency {

	/** Il promemoria compare tanti giorni prima della scadenza (come nel gestionale). */
	const WARN_DAYS = 60;

	public static function enabled(): bool {
		return Edition::has( 'fiscal' ) && ! empty( Settings::get( 'transparency_on' ) );
	}

	/** La scadenza della pubblicazione dei contributi di $year: nell'anno dopo; un giorno oltre la fine del mese diventa l'ultimo. */
	public static function due( int $year, int $month, int $day ): string {
		$first = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year + 1, max( 1, min( 12, $month ) ) ) );
		return $first->format( 'Y-m-' ) . sprintf( '%02d', max( 1, min( $day, (int) $first->format( 't' ) ) ) );
	}

	/** Il totale dell'anno obbliga a pubblicare? Con soglia zero, ogni contributo. */
	public static function must_publish( int $total, int $threshold ): bool {
		return $total > 0 && $total >= $threshold;
	}

	/** Voci d'entrata attive, con il segno se sono di contributi pubblici. @return array<int,array{id:int,name:string,public:bool}> */
	public static function categories(): array {
		$chosen = array_map( 'intval', (array) Settings::get( 'transparency_categories' ) );
		$out    = array();
		foreach ( Plugin::ledger()->categories() as $c ) {
			if ( ! in_array( (string) $c['kind'], Labels::reversal_kinds(), true ) ) {
				continue;
			}
			$out[] = array( 'id' => (int) $c['id'], 'name' => (string) $c['name'], 'public' => in_array( (int) $c['id'], $chosen, true ) );
		}
		return $out;
	}

	/** @param int[] $ids voci d'entrata dei contributi pubblici: quelle indicate, le altre tolte. @throws \InvalidArgumentException */
	public static function save_categories( array $ids ): void {
		$known = array_column( self::categories(), 'id' );
		$ids   = array_values( array_unique( array_map( 'intval', $ids ) ) );
		foreach ( $ids as $id ) {
			if ( ! in_array( $id, $known, true ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Voce d\'entrata non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
		}
		Settings::update( array( 'transparency_categories' => $ids ) );
		Audit::log( 'transparency.categories_saved', 'settings', null, array( 'count' => count( $ids ) ) );
	}

	/**
	 * I contributi pubblici incassati nell'anno solare, la soglia e la scadenza.
	 *
	 * @return array{year:int,rows:array<int,array{date:string,description:string,amount:int}>,total:int,threshold:int,must_publish:bool,due:string,published_on:?string}
	 */
	public static function year( int $year ): array {
		$ids   = array_map( 'intval', (array) Settings::get( 'transparency_categories' ) );
		$rows  = array();
		$total = 0;
		if ( $ids ) {
			$db = Db::db();
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			foreach ( $db->get_results( $db->prepare( 'SELECT tx_date, description, amount_cents, type FROM ' . Db::t( 'transactions' ) . " WHERE voided_at IS NULL AND type IN ('income','expense') AND category_id IN ($in) AND tx_date BETWEEN %s AND %s ORDER BY tx_date, id", array_merge( $ids, array( $year . '-01-01', $year . '-12-31' ) ) ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- segnaposto %d generati e nome di tabella interno
				$amount = ( 'expense' === $r['type'] ? -1 : 1 ) * (int) $r['amount_cents'];
				$total += $amount;
				$rows[] = array( 'date' => (string) $r['tx_date'], 'description' => (string) $r['description'], 'amount' => $amount );
			}
		}
		$after     = ( $year + 1 ) . '-01-01';
		$threshold = FiscalRules::int( FiscalRules::TRANSP_THRESHOLD, $year . '-12-31' );
		$published = (array) Settings::get( 'transparency_published' );
		return array(
			'year'         => $year,
			'rows'         => $rows,
			'total'        => $total,
			'threshold'    => $threshold,
			'must_publish' => self::must_publish( $total, $threshold ),
			'due'          => self::due( $year, FiscalRules::int( FiscalRules::TRANSP_MONTH, $after ), FiscalRules::int( FiscalRules::TRANSP_DAY, $after ) ),
			'published_on' => isset( $published[ $year ] ) && LoanRules::is_date( (string) $published[ $year ] ) ? (string) $published[ $year ] : null,
		);
	}

	/** Segna (data) o toglie (vuoto) la pubblicazione dei contributi dell'anno. @throws \InvalidArgumentException */
	public static function published( int $year, string $date ): void {
		$date = trim( $date );
		if ( '' !== $date && ( ! LoanRules::is_date( $date ) || $date > Db::today() ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Indica una data della pubblicazione che non sia futura.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $year < 2000 || $year > (int) substr( Db::today(), 0, 4 ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Anno non valido.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$all = (array) Settings::get( 'transparency_published' );
		if ( '' === $date ) {
			unset( $all[ $year ] );
		} else {
			$all[ $year ] = $date;
		}
		Settings::update( array( 'transparency_published' => $all ) );
		Audit::log( '' === $date ? 'transparency.unpublished' : 'transparency.published', 'settings', null, array( 'year' => $year ) );
	}

	/** Il promemoria dell'anno prima: da WARN_DAYS giorni prima della scadenza finché l'ente non segna la pubblicazione. @return array{text:string,late:bool}|null */
	public static function alert( ?string $today = null ): ?array {
		$today = $today ?: Db::today();
		if ( ! self::enabled() ) {
			return null;
		}
		$y    = self::year( (int) substr( $today, 0, 4 ) - 1 );
		$from = ( new \DateTimeImmutable( $y['due'] ) )->modify( '-' . self::WARN_DAYS . ' days' )->format( 'Y-m-d' );
		if ( ! $y['must_publish'] || null !== $y['published_on'] || $today < $from ) {
			return null;
		}
		$late = $y['due'] < $today;
		return array(
			'late' => $late,
			'text' => Texts::t(
				'Trasparenza: nel {anno} l\'associazione ha incassato contributi pubblici per {totale}. Vanno pubblicati sul sito entro il {data}{tardi}: chiedi al commercialista cosa pubblicare e segna la pubblicazione quando è fatta.',
				array( 'anno' => $y['year'], 'totale' => Money::format( $y['total'] ), 'data' => mysql2date( 'd/m/Y', $y['due'] ), 'tardi' => $late ? Texts::t( ', scadenza passata' ) : '' )
			),
		);
	}
}
