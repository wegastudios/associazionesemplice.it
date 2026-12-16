<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Regole degli attestati di partecipazione: impostazioni di un'attività, durata degli incontri, soglia, periodo e testo con i segnaposto.
 * Logica pura, senza WordPress e senza database (li usa {@see Attestati}).
 */
final class AttestatoRules {

	const SIGNERS_PRESIDENT = 'president';
	const SIGNERS_STAFF     = 'staff';
	const SIGNERS_BOTH      = 'both';

	/** Soglia di partenza: percentuale minima di presenze sugli incontri registrati. */
	const DEFAULT_MIN_PCT = 75;

	/** Lunghezza massima del testo di un'attività o del modello generale. */
	const MAX_TEXT = 1500;

	/** Lunghezza massima della riga in fondo all'attestato. */
	const MAX_FOOTER = 300;

	/** Modello generale di partenza (vuoto nelle impostazioni = questo). */
	const DEFAULT_TEXT = 'Si attesta che {nome} {cognome} ha partecipato a «{attivita}» dal {dal} al {al}, con {presenze} presenze su {totale} incontri, per un totale di {ore} ore.';

	/** Lo stesso testo quando gli incontri non hanno gli orari: le ore non si scrivono. */
	const DEFAULT_TEXT_NO_HOURS = 'Si attesta che {nome} {cognome} ha partecipato a «{attivita}» dal {dal} al {al}, con {presenze} presenze su {totale} incontri.';

	/** Riga in fondo all'attestato di partenza (accesa di partenza e modificabile). */
	const DEFAULT_FOOTER = 'Attestato di partecipazione rilasciato dall\'associazione. Non costituisce titolo formativo riconosciuto.';

	/** I segnaposto del testo, nell'ordine in cui si spiegano. */
	const PLACEHOLDERS = array( '{nome}', '{cognome}', '{attivita}', '{dal}', '{al}', '{presenze}', '{totale}', '{ore}', '{associazione}' );

	/** Impostazioni di un'attività senza riga salvata: attestato spento, firma del presidente, soglia 75%, testo del modello generale. */
	public static function defaults(): array {
		return array(
			'enabled'          => 0,
			'signers'          => self::SIGNERS_PRESIDENT,
			'signer_person_id' => 0,
			'min_pct'          => self::DEFAULT_MIN_PCT,
			'custom_text'      => '',
		);
	}

	/** @return string[] */
	public static function signer_choices(): array {
		return array( self::SIGNERS_PRESIDENT, self::SIGNERS_STAFF, self::SIGNERS_BOTH );
	}

	/** Ripulisce le impostazioni di un'attività (dal modulo o dal database): valori sempre validi. */
	public static function clean( array $in ): array {
		$d       = self::defaults();
		$signers = (string) ( $in['signers'] ?? $d['signers'] );
		$pct     = $in['min_pct'] ?? $d['min_pct'];
		return array(
			'enabled'          => empty( $in['enabled'] ) ? 0 : 1,
			'signers'          => in_array( $signers, self::signer_choices(), true ) ? $signers : $d['signers'],
			'signer_person_id' => max( 0, (int) ( $in['signer_person_id'] ?? 0 ) ),
			'min_pct'          => is_numeric( $pct ) ? max( 0, min( 100, (int) $pct ) ) : $d['min_pct'],
			'custom_text'      => self::clean_text( (string) ( $in['custom_text'] ?? '' ), self::MAX_TEXT ),
		);
	}

	/** Testo su una riga sola, senza marcatori HTML, accorciato. */
	public static function clean_text( string $t, int $max ): string {
		$t = preg_replace( '/<[^>]*>/', '', $t );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', (string) $t ) );
		return mb_substr( $t, 0, $max, 'UTF-8' );
	}

	/** Le firme richieste: presidente, responsabile o entrambi. @return string[] ruoli 'president' e/o 'staff' */
	public static function signer_roles( string $signers ): array {
		switch ( $signers ) {
			case self::SIGNERS_STAFF:
				return array( 'staff' );
			case self::SIGNERS_BOTH:
				return array( 'president', 'staff' );
		}
		return array( 'president' );
	}

	// ---------- Durata degli incontri ----------

	/** Minuti tra due orari «HH:MM» dello stesso giorno; null se manca uno dei due o la fine non viene dopo l'inizio. */
	public static function minutes_between( ?string $start, ?string $end ): ?int {
		$s = self::minute_of_day( (string) $start );
		$e = self::minute_of_day( (string) $end );
		if ( null === $s || null === $e || $e <= $s ) {
			return null;
		}
		return $e - $s;
	}

	private static function minute_of_day( string $t ): ?int {
		if ( 1 !== preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)(?::\d\d)?$/', trim( $t ), $m ) ) {
			return null;
		}
		return (int) $m[1] * 60 + (int) $m[2];
	}

	/**
	 * Minuti di una lezione di un corso in una data: l'orario della lezione spostata (se ha il suo orario), altrimenti la somma delle lezioni di quel giorno
	 * (settimanali del giorno della settimana, o date uniche). Null se l'orario non si conosce.
	 *
	 * @param array[] $lessons    righe di ActivityService::lessons() (type weekly: day, start, end, from, until; type single: date, start, end)
	 * @param array[] $exceptions righe di lesson_exceptions del corso (action, lesson_date, new_date, new_start, new_end)
	 */
	public static function course_minutes( array $lessons, array $exceptions, string $date ): ?int {
		foreach ( $exceptions as $e ) {
			if ( 'move' === ( $e['action'] ?? '' ) && (string) ( $e['new_date'] ?? '' ) === $date ) {
				$moved = self::minutes_between( $e['new_start'] ?? null, $e['new_end'] ?? null );
				if ( null !== $moved ) {
					return $moved;
				}
				return self::scheduled_minutes( $lessons, (string) $e['lesson_date'] ); // spostata senza orario nuovo: vale quello della lezione di partenza
			}
		}
		return self::scheduled_minutes( $lessons, $date );
	}

	/** Minuti delle lezioni in calendario per quella data (prima delle eccezioni). */
	private static function scheduled_minutes( array $lessons, string $date ): ?int {
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $dt ) {
			return null;
		}
		$dow   = (int) $dt->format( 'N' );
		$total = null;
		foreach ( $lessons as $s ) {
			if ( 'single' === ( $s['type'] ?? '' ) ) {
				$on = (string) ( $s['date'] ?? '' ) === $date;
			} else {
				$on = (int) ( $s['day'] ?? 0 ) === $dow && ( empty( $s['from'] ) || $s['from'] <= $date ) && ( empty( $s['until'] ) || $s['until'] >= $date );
			}
			if ( ! $on ) {
				continue;
			}
			$m = self::minutes_between( $s['start'] ?? null, $s['end'] ?? null );
			if ( null !== $m ) {
				$total = (int) $total + $m;
			}
		}
		return $total;
	}

	/**
	 * Minuti in cui la persona era presente: la somma delle durate delle date in cui c'era. Null se anche una sola di quelle date non ha l'orario
	 * (le ore sarebbero meno di quelle vere: meglio non scriverle).
	 *
	 * @param array<string,int|bool> $by_date      data => presente (1/0)
	 * @param array<string,int|null> $date_minutes data => minuti dell'incontro (null = orario sconosciuto)
	 */
	public static function sum_minutes( array $by_date, array $date_minutes ): ?int {
		$sum = 0;
		$any = false;
		foreach ( $by_date as $d => $present ) {
			if ( ! $present ) {
				continue;
			}
			$m = $date_minutes[ (string) $d ] ?? null;
			if ( null === $m ) {
				return null;
			}
			$sum += (int) $m;
			$any  = true;
		}
		return $any ? $sum : null;
	}

	/** Le ore scritte all'italiana: 90 minuti = «1,5», 600 = «10», 100 = «1,67». */
	public static function hours_label( int $minutes ): string {
		$h = round( $minutes / 60, 2 );
		$s = number_format( $h, 2, ',', '.' );
		return rtrim( rtrim( $s, '0' ), ',' );
	}

	// ---------- Soglia ----------

	/** Percentuale delle presenze sugli incontri registrati, arrotondata per difetto. */
	public static function pct( int $presenze, int $totale ): int {
		return $totale > 0 ? (int) floor( $presenze * 100 / $totale ) : 0;
	}

	/** Presenze che servono per raggiungere la soglia su quel numero di incontri. */
	public static function needed( int $totale, int $min_pct ): int {
		return $totale > 0 ? max( 1, (int) ceil( $totale * max( 0, min( 100, $min_pct ) ) / 100 ) ) : 0; // almeno una presenza, anche con la soglia a 0%
	}

	/** Raggiunge la soglia? (confronto esatto, senza arrotondamenti: 3 su 4 è il 75%). */
	public static function reaches( int $presenze, int $totale, int $min_pct ): bool {
		return $totale > 0 && $presenze > 0 && $presenze * 100 >= max( 0, min( 100, $min_pct ) ) * $totale;
	}

	/**
	 * Esito per una persona.
	 *
	 * @param string $last  ultima data del periodo (dopo quella l'attestato si può rilasciare)
	 * @param string $today oggi (Y-m-d)
	 * @return array{presenze:int,totale:int,pct:int,needed:int,reaches:bool,available_from:string,eligible:bool}
	 */
	public static function outcome( int $presenze, int $totale, int $min_pct, string $last, string $today ): array {
		$from    = '' !== $last ? self::day_after( $last ) : '';
		$reaches = self::reaches( $presenze, $totale, $min_pct );
		return array(
			'presenze'       => $presenze,
			'totale'         => $totale,
			'pct'            => self::pct( $presenze, $totale ),
			'needed'         => self::needed( $totale, $min_pct ),
			'reaches'        => $reaches,
			'available_from' => $from,
			'eligible'       => $reaches && '' !== $from && $today >= $from,
		);
	}

	public static function day_after( string $ymd ): string {
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		return $dt ? $dt->modify( '+1 day' )->format( 'Y-m-d' ) : '';
	}

	public static function is_date( string $ymd ): bool {
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		return $dt && $dt->format( 'Y-m-d' ) === $ymd;
	}

	// ---------- Periodo ----------

	/**
	 * Periodo di un corso: l'anno delle attività, stretto alle date di inizio e fine del corso se ci sono.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function course_period( string $year_from, string $year_to, string $starts_on = '', string $ends_on = '' ): array {
		$from = self::is_date( $starts_on ) && $starts_on > $year_from ? $starts_on : $year_from;
		$to   = self::is_date( $ends_on ) && $ends_on < $year_to ? $ends_on : $year_to;
		return array( $from, $to < $from ? $from : $to );
	}

	/**
	 * Periodo scelto dalla segreteria: due date valide, la prima non dopo la seconda. @return array{0:string,1:string}
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function custom_period( string $from, string $to ): array {
		if ( ! self::is_date( $from ) || ! self::is_date( $to ) ) {
			throw new \InvalidArgumentException( 'Indica le due date del periodo.' );
		}
		if ( $to < $from ) {
			throw new \InvalidArgumentException( 'Il periodo finisce prima di iniziare: controlla le date.' );
		}
		return array( $from, $to );
	}

	// ---------- Numero ----------

	/** Il prossimo numero dell'anno, dato il più alto già assegnato. */
	public static function next_number( ?int $max ): int {
		return max( 0, (int) $max ) + 1;
	}

	/** Chiave che identifica un attestato: stessa attività, persona e periodo = stesso attestato (e stesso numero). */
	public static function key( int $activity_id, int $person_id, string $from, string $to ): string {
		return $activity_id . '|' . $person_id . '|' . $from . '|' . $to;
	}

	/**
	 * Il numero da usare: quello di un attestato già rilasciato con la stessa chiave, altrimenti il prossimo dell'anno.
	 *
	 * @param array[] $issued righe già rilasciate (activity_id, person_id, period_from, period_to, year, numero)
	 * @return array{year:int,numero:int,reused:bool}
	 */
	public static function pick_number( array $issued, int $activity_id, int $person_id, string $from, string $to, int $year ): array {
		$key = self::key( $activity_id, $person_id, $from, $to );
		$max = 0;
		foreach ( $issued as $r ) {
			if ( self::key( (int) $r['activity_id'], (int) $r['person_id'], (string) $r['period_from'], (string) $r['period_to'] ) === $key ) {
				return array( 'year' => (int) $r['year'], 'numero' => (int) $r['numero'], 'reused' => true );
			}
			if ( (int) $r['year'] === $year ) {
				$max = max( $max, (int) $r['numero'] );
			}
		}
		return array( 'year' => $year, 'numero' => self::next_number( $max ), 'reused' => false );
	}

	// ---------- Testo ----------

	/** Data all'italiana (gg/mm/aaaa). */
	public static function it_date( string $ymd ): string {
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		return $dt ? $dt->format( 'd/m/Y' ) : $ymd;
	}

	/**
	 * Toglie dal testo la parte con le ore (dalla virgola o dal punto e virgola prima di {ore} alla fine di quella parte): serve quando gli incontri non
	 * hanno gli orari. Il modello di partenza diventa così {@see DEFAULT_TEXT_NO_HOURS}.
	 */
	public static function without_hours( string $template ): string {
		if ( false === strpos( $template, '{ore}' ) ) {
			return $template;
		}
		$out = preg_replace( '/\s*[,;]?[^,;.:!?«»]*\{ore\}[^,;.:!?«»]*/u', '', $template );
		return trim( (string) $out );
	}

	/**
	 * Il testo dell'attestato: i segnaposto si sostituiscono in un solo passaggio (un nome che contiene «{ore}» resta com'è).
	 *
	 * @param array $v nome, cognome, attivita, dal, al (Y-m-d), presenze, totale, minuti (null = senza orari), associazione
	 */
	public static function render( string $template, array $v ): string {
		$template = '' !== trim( $template ) ? $template : self::DEFAULT_TEXT;
		$minutes  = $v['minuti'] ?? null;
		if ( null === $minutes ) {
			$template = self::without_hours( $template );
		}
		// Singolare con il numero 1 («1 presenza», «1 incontro», «1 ora»): vale per le frasi del modello di partenza
		$singular = array(
			'{presenze} presenze' => 1 === (int) ( $v['presenze'] ?? 0 ) ? '{presenze} presenza' : '{presenze} presenze',
			'{totale} incontri'   => 1 === (int) ( $v['totale'] ?? 0 ) ? '{totale} incontro' : '{totale} incontri',
			'{ore} ore'           => null !== $minutes && 60 === (int) $minutes ? '{ore} ora' : '{ore} ore',
		);
		$template = str_replace( array_keys( $singular ), array_values( $singular ), $template );
		return strtr(
			$template,
			array(
				'{nome}'         => (string) ( $v['nome'] ?? '' ),
				'{cognome}'      => (string) ( $v['cognome'] ?? '' ),
				'{attivita}'     => (string) ( $v['attivita'] ?? '' ),
				'{dal}'          => self::it_date( (string) ( $v['dal'] ?? '' ) ),
				'{al}'           => self::it_date( (string) ( $v['al'] ?? '' ) ),
				'{presenze}'     => (string) (int) ( $v['presenze'] ?? 0 ),
				'{totale}'       => (string) (int) ( $v['totale'] ?? 0 ),
				'{ore}'          => null === $minutes ? '' : self::hours_label( (int) $minutes ),
				'{associazione}' => (string) ( $v['associazione'] ?? '' ),
			)
		);
	}
}
