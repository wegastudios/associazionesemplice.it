<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Eliminazione completa di un evento (o di un'attività), con la sorte delle somme incassate:
 *
 *  - «refund»: gli incassi restano in prima nota e per ciascuno si registra l'uscita di restituzione (stesso conto e stessa modalità);
 *  - «void»: gli incassi vengono annullati, come se non fossero mai avvenuti (restano consultabili tra gli annullamenti e nel registro azioni).
 *
 * Con entrambe le scelte gli incassi delle date e dei mesi già svolti restano, e gli importi a favore (la quota versata per lezioni non tenute dei mesi
 * già cominciati, comprese le lezioni annullate) si restituiscono sempre con un'uscita «Restituzione quote»: senza l'attività nessuno li scalerebbe più.
 *
 * In entrambi i casi si cancellano date, prenotazioni, iscrizioni, lista d'attesa, staff, presenze, avvisi, fondo di rimborso e collegamenti.
 * I movimenti che restano in prima nota perdono il collegamento con l'evento e riportano nella descrizione «[Evento eliminato: nome]».
 * Tutto avviene in un'unica transazione: o si fa tutto o non si cambia nulla.
 */
final class ActivityReset {

	const REFUND = 'refund';
	const VOID   = 'void';

	const ONLINE_METHODS = array( 'stripe', 'paypal', 'sumup', 'woocommerce', 'online' );

	/** Metodi di incasso online (un'estensione con altri metodi, come Satispay, li aggiunge con il filtro). @return string[] */
	public static function online_methods(): array {
		return (array) apply_filters( 'asem_online_methods', self::ONLINE_METHODS );
	}

	private static function db(): \wpdb {
		return Db::db();
	}

	/** @return array<int,array> movimenti collegati all'attività (non annullati): incassi e spese */
	private static function movements( int $activity_id ): array {
		return self::db()->get_results(
			self::db()->prepare( 'SELECT * FROM ' . Db::t( 'transactions' ) . ' WHERE activity_id = %d AND voided_at IS NULL AND type IN ("income","expense") ORDER BY id', $activity_id ),
			ARRAY_A
		) ?: array();
	}

	/** Cosa verrebbe eliminato e cosa succederebbe ai soldi. @return array|null null se l'attività non esiste */
	public static function preview( int $activity_id ): ?array {
		$a = Plugin::activities()->get( $activity_id );
		if ( ! $a ) {
			return null;
		}
		$db = self::db();
		$t  = function ( string $name ) {
			return Db::t( $name );
		};
		$sessions = array_map( 'intval', $db->get_col( $db->prepare( 'SELECT id FROM ' . $t( 'sessions' ) . ' WHERE activity_id = %d', $activity_id ) ) );
		$in       = $sessions ? implode( ',', $sessions ) : '0';
		$out      = array(
			'activity'    => $a,
			'sessions'    => count( $sessions ),
			'bookings'    => (int) $db->get_var( 'SELECT COUNT(*) FROM ' . $t( 'bookings' ) . " WHERE session_id IN ($in) AND status = 'booked'" ),
			'enrollments' => (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . $t( 'enrollments' ) . ' WHERE activity_id = %d AND (end_month IS NULL OR end_month >= %s)', $activity_id, gmdate( 'Y-m' ) ) ),
			'staff'       => (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . $t( 'activity_staff' ) . ' WHERE activity_id = %d', $activity_id ) ),
			'notices'     => (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . $t( 'notices' ) . ' WHERE activity_id = %d', $activity_id ) ),
			'income'      => array( 'count' => 0, 'cents' => 0, 'online_cents' => 0, 'ids' => array(), 'receipts' => array() ),
			'income_open' => array( 'count' => 0, 'cents' => 0, 'online_cents' => 0 ),
			'income_void' => array( 'count' => 0, 'cents' => 0, 'online_cents' => 0, 'receipts' => array() ), // da annullare: tutti tranne quelli di date o mesi già svolti
			'income_fruited' => array( 'count' => 0, 'cents' => 0 ), // date o mesi già svolti: restano così come sono
			'income_partial' => array( 'count' => 0, 'cents' => 0, 'online_cents' => 0 ), // tra questi, mesi in parte svolti: gli importi a favore (la quota delle lezioni non tenute) si restituiscono con qualunque scelta (cents = somma da rendere)
			'expense'     => array( 'count' => 0, 'cents' => 0, 'ids' => array() ),
			'refund_exp'  => array( 'count' => 0, 'cents' => 0, 'ids' => array() ),
			'fund_cents'  => 0,
			'years'       => array(),
			'years_income' => array(),
			'years_income_open' => array(),
			'years_income_void' => array(),
			'years_expense' => array(),
			'years_refund_exp' => array(),
			'recipients'  => count( self::recipients( $activity_id, $sessions ) ),
		);
		$ctx   = self::fruit_context( $a );
		$moves = self::movements( $activity_id );
		$parts = self::favor_parts( $moves, $ctx );
		$cut_left = array();
		foreach ( $moves as $m ) {
			$is_inc  = 'income' === $m['type'];
			$k       = $is_inc ? 'income' : ( self::is_refund_expense( $m ) ? 'refund_exp' : 'expense' );
			$settled = $is_inc && self::is_settled( $m ); // incasso già restituito con la cancellazione di una singola iscrizione
			$y       = (int) substr( (string) $m['tx_date'], 0, 4 );
			$out[ $k ]['count']++;
			$out[ $k ]['cents'] += (int) $m['amount_cents'];
			$out[ $k ]['ids'][]  = (int) $m['id'];
			$out['years'][ $y ]  = true;
			$out[ 'years_' . $k ][ $y ] = true;
			if ( $is_inc ) {
				$online = in_array( (string) $m['method'], self::online_methods(), true ) ? (int) $m['amount_cents'] : 0;
				$out['income']['online_cents'] += $online;
				if ( ! empty( $m['receipt_id'] ) ) {
					$out['income']['receipts'][ (string) $m['receipt_id'] ] = true;
				}
				if ( ! $settled && self::is_fruited( $m, $ctx ) ) {
					$out['income_fruited']['count']++;
					$out['income_fruited']['cents'] += (int) $m['amount_cents'];
					$part = (int) ( $parts[ (int) $m['id'] ] ?? 0 );
					if ( $part > 0 ) { // mese in parte svolto: si rende la quota delle lezioni non tenute (importo a favore), con qualunque scelta
						$out['income_partial']['count']++;
						$out['income_partial']['cents']        += $part;
						$out['income_partial']['online_cents'] += (int) round( $online * $part / max( 1, (int) $m['amount_cents'] ) );
						$out['income_open']['count']++;
						$out['income_open']['cents']        += $part;
						$out['income_open']['online_cents'] += (int) round( $online * $part / max( 1, (int) $m['amount_cents'] ) );
						$out['years_income_open'][ $y ]      = true;
					}
					continue;
				}
				$out['income_void']['count']++;
				$out['income_void']['cents']        += (int) $m['amount_cents'];
				$out['income_void']['online_cents'] += $online;
				$out['years_income_void'][ $y ]      = true;
				if ( ! empty( $m['receipt_id'] ) ) {
					$out['income_void']['receipts'][ (string) $m['receipt_id'] ] = true;
				}
				if ( ! $settled ) {
					$out['income_open']['count']++;
					$out['income_open']['cents']        += (int) $m['amount_cents'] - self::unfruited_cut( $cut_left, $m, $ctx, $activity_id, (int) ( $m['person_id'] ?? 0 ) ); // al netto dell'importo a favore già uscito
					$out['income_open']['online_cents'] += $online;
					$out['years_income_open'][ $y ]      = true;
				}
			}
		}
		$out['income']['receipts']      = array_keys( $out['income']['receipts'] );
		$out['income_void']['receipts'] = array_keys( $out['income_void']['receipts'] );
		$fund = $db->get_var( $db->prepare( 'SELECT id FROM ' . $t( 'funds' ) . ' WHERE activity_id = %d', $activity_id ) );
		if ( $fund ) {
			$f                 = Plugin::funds()->get( (int) $fund );
			$out['fund_cents'] = $f && null === $f['closed_at'] ? max( 0, (int) $f['balance'] ) : 0; // quanto resta oggi nel fondo del referente: all'eliminazione si libera (meno le quote degli incassi che si annullano)
		}
		ksort( $out['years'] );
		foreach ( array( 'years', 'years_income', 'years_income_open', 'years_income_void', 'years_expense', 'years_refund_exp' ) as $yk ) {
			$out[ $yk ] = array_keys( $out[ $yk ] );
		}
		return $out;
	}

	/** Tolleranza: si è «svolta» una data di oggi solo se l'orario di inizio c'è ed è passato. */
	private static function occurred( string $date, string $start, string $today, string $now ): bool {
		return $date < $today || ( $date === $today && '' !== $start && $start <= $now );
	}

	/**
	 * Dati per capire cosa è già stato fruito: le date non annullate con orario (eventi) o le lezioni calcolate dal calendario (corsi), fino a oggi.
	 *
	 * @return array{today:string,now:string,sessions:array<int,array{date:string,start:string}>,held:string[]}
	 */
	public static function fruit_context( array $a ): array {
		$today = Db::today(); // come il resto dei corsi (nelle prove, la data finta)
		$ctx   = array( 'today' => $today, 'now' => current_time( 'H:i' ), 'sessions' => array(), 'held' => array() );
		$db    = self::db();
		$rows  = $db->get_results( $db->prepare( 'SELECT id, session_date, start_time FROM ' . Db::t( 'sessions' ) . ' WHERE activity_id = %d AND cancelled_at IS NULL', (int) $a['id'] ), ARRAY_A ) ?: array();
		foreach ( $rows as $r ) {
			$ctx['sessions'][ (int) $r['id'] ] = array( 'date' => (string) $r['session_date'], 'start' => (string) $r['start_time'] );
			$ctx['held'][]                     = (string) $r['session_date'];
		}
		if ( ! ActivityKind::uses_sessions( (string) $a['kind'] ) ) { // corso: lezioni dal calendario settimanale, meno quelle annullate o spostate
			$from = $today;
			foreach ( ActivityService::lessons( $a ) as $s ) {
				$from = min( $from, (string) ( 'single' === $s['type'] ? $s['date'] : ( $s['from'] ?: ( $a['starts_on'] ?: $today ) ) ) );
			}
			$from          = max( $from, gmdate( 'Y-m-d', strtotime( $today . ' -3 years' ) ) );
			$ctx['held']   = self::course_dates( $a, $from, $today );
			$ctx['course'] = $a;
		}
		sort( $ctx['held'] );
		return $ctx;
	}

	/** Date delle lezioni di un corso tra due giorni, dal calendario settimanale meno quelle annullate e con quelle spostate. @return string[] */
	public static function course_dates( array $a, string $from, string $to ): array {
		return CourseCalendar::dates( $a, $from, $to );
	}

	/**
	 * Quanto di un incasso si restituisce se l'organizzazione non può più tenere l'attività: tutto se non è fruito, niente se è tutto fruito.
	 * Per un mese di corso in parte già svolto si restituisce la quota delle lezioni non ancora tenute.
	 *
	 * @param array $m movimento (amount_cents, session_id, competence_month)
	 * @param array $ctx risultato di fruit_context()
	 */
	public static function refund_cents( array $m, array $ctx ): int {
		$amount = (int) $m['amount_cents'];
		if ( ! self::is_fruited( $m, $ctx ) ) {
			return $amount;
		}
		$month = (string) ( $m['competence_month'] ?? '' );
		if ( (int) ( $m['session_id'] ?? 0 ) || empty( $ctx['course'] ) || ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
			return 0;
		}
		$since = $month . '-01';
		if ( (int) ( $m['person_id'] ?? 0 ) ) { // chi ha fatto la prova ha pagato solo le lezioni da quel giorno: la parte non fruita si conta su quelle
			$from  = (string) self::db()->get_var( self::db()->prepare( 'SELECT trial_from FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d AND person_id = %d AND start_month <= %s', (int) $ctx['course']['id'], (int) $m['person_id'], $month ) );
			$since = '' !== $from && 0 === strpos( $from, $month ) ? $from : $since;
		}
		$total = count( array_filter( self::course_dates( $ctx['course'], $month . '-01', gmdate( 'Y-m-t', (int) strtotime( $month . '-01' ) ) ), function ( $d ) use ( $since ) {
			return $since === substr( $since, 0, 7 ) . '-01' || (string) $d >= $since;
		} ) );
		if ( CourseMonths::applies( $ctx['course'] ) ) { // a lezioni: si è pagato per le lezioni fissate del mese
			$total = CourseMonths::count_from( CourseMonths::fixed( (int) $ctx['course']['id'], $month ) ?? CourseMonths::live( $ctx['course'], $month ), $since );
		}
		$held  = 0;
		foreach ( (array) $ctx['held'] as $d ) {
			if ( 0 === strpos( (string) $d, $month ) && (string) $d >= $since && self::occurred( (string) $d, '', (string) $ctx['today'], (string) $ctx['now'] ) ) {
				$held++;
			}
		}
		return $total > $held ? (int) round( $amount * ( $total - $held ) / $total ) : 0;
	}

	/**
	 * Importi a favore che si restituiscono eliminando l'attività, con qualunque scelta sulle somme: per ogni incasso di un mese già cominciato, la quota
	 * delle lezioni non tenute ({@see refund_cents()}, comprese le lezioni annullate dall'associazione nei mesi già fissati). Senza l'attività nessuno li
	 * scalerebbe più. Non si restituisce due volte: si tolgono gli importi a favore di quel mese già restituiti, chiusi come scaduti, scalati da un mese
	 * poi frequentato o recuperati con una lezione già tenuta; niente per chi ha già avuto l'iscrizione cancellata (lì il già fruito resta e l'eventuale
	 * importo a favore si restituisce a mano) e niente per gli incassi già sistemati con la cancellazione di una singola iscrizione.
	 *
	 * @param array[] $movements movimenti dell'attività ({@see movements()})
	 * @param array   $ctx risultato di fruit_context()
	 * @return array<int,int> id dell'incasso => centesimi da restituire
	 */
	public static function favor_parts( array $movements, array $ctx ): array {
		$out   = array();
		$left  = array(); // persona|mese => quanto è già uscito in altro modo e va tolto
		$gone  = array(); // persona => iscrizione già cancellata
		$enrol = null;
		foreach ( $movements as $m ) {
			if ( 'income' !== $m['type'] || self::is_settled( $m ) || ! self::is_fruited( $m, $ctx ) ) {
				continue;
			}
			$part = self::refund_cents( $m, $ctx );
			$pid  = (int) ( $m['person_id'] ?? 0 );
			if ( $part <= 0 ) {
				continue;
			}
			if ( $pid && ! empty( $ctx['course'] ) ) {
				if ( null === $enrol ) {
					$enrol = array_flip( array_map( 'intval', self::db()->get_col( self::db()->prepare( 'SELECT person_id FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d', (int) $ctx['course']['id'] ) ) ?: array() ) );
				}
				if ( ! isset( $gone[ $pid ] ) ) {
					$gone[ $pid ] = ! isset( $enrol[ $pid ] ) && self::registration_was_deleted( (int) $ctx['course']['id'], $pid );
				}
				if ( $gone[ $pid ] ) {
					continue;
				}
				$key = $pid . '|' . (string) $m['competence_month'];
				if ( ! isset( $left[ $key ] ) ) {
					$left[ $key ] = self::favor_already_out( (int) $ctx['course']['id'], $pid, (string) $m['competence_month'], $ctx );
				}
				$cut          = min( $part, $left[ $key ] );
				$left[ $key ] -= $cut;
				$part         -= $cut;
			}
			if ( $part > 0 ) {
				$out[ (int) $m['id'] ] = $part;
			}
		}
		return $out;
	}

	/** L'iscrizione della persona al corso è stata cancellata (dal registro azioni): il suo già fruito è stato sistemato allora. */
	private static function registration_was_deleted( int $activity_id, int $person_id ): bool {
		$db = self::db();
		return (bool) $db->get_var( $db->prepare( 'SELECT id FROM ' . Db::t( 'audit_log' ) . " WHERE action = 'registration.deleted' AND object_type = 'activity' AND object_id = %d AND details LIKE %s LIMIT 1", $activity_id, '%' . $db->esc_like( '"person":' . $person_id . ',' ) . '%' ) );
	}

	/**
	 * Di un mese di una persona, quanto degli importi a favore delle lezioni annullate è già uscito in altro modo: restituito dalla segreteria, chiuso
	 * come scaduto (contributo per le attività), scalato da un mese poi frequentato (la parte non tenuta di quel mese si restituisce da lì) o recuperato
	 * con una lezione già tenuta.
	 */
	/**
	 * Mese non ancora cominciato (incasso da restituire per intero): quanto dell'importo a favore di quel mese è già uscito (restituito in denaro,
	 * scalato da un altro mese) si toglie, una volta sola per persona e mese. Senza, la lezione annullata si restituirebbe due volte.
	 *
	 * @param array<string,int> $left persona|mese => quanto resta da togliere (si aggiorna)
	 */
	private static function unfruited_cut( array &$left, array $m, array $ctx, int $activity_id, int $person_id ): int {
		$month = (string) ( $m['competence_month'] ?? '' );
		if ( empty( $ctx['course'] ) || '' === $month || $person_id <= 0 ) {
			return 0;
		}
		$key = $person_id . '|' . $month;
		if ( ! isset( $left[ $key ] ) ) {
			$left[ $key ] = self::favor_already_out( $activity_id, $person_id, $month, $ctx );
		}
		$cut          = min( (int) $m['amount_cents'], $left[ $key ] );
		$left[ $key ] -= $cut;
		return $cut;
	}

	private static function favor_already_out( int $activity_id, int $person_id, string $month, array $ctx ): int {
		$x = 0;
		foreach ( CourseCredits::rows( $activity_id, $person_id ) as $r ) {
			if ( (string) $r['month'] !== $month ) {
				continue;
			}
			if ( 'makeup' === (string) $r['status'] ) {
				$d  = (string) ( $r['makeup_date'] ?? '' );
				$x += '' !== $d && self::occurred( $d, '', (string) $ctx['today'], (string) $ctx['now'] ) ? (int) $r['cents'] : 0;
				continue;
			}
			$x += (int) $r['refunded_cents'] + (int) $r['expired_cents'];
			foreach ( (array) $r['uses'] as $u ) {
				$c  = (int) $u['cents'];
				$x += $c - self::refund_cents( array( 'amount_cents' => $c, 'competence_month' => (string) $u['month'], 'session_id' => 0, 'person_id' => $person_id ), $ctx );
			}
		}
		return max( 0, $x );
	}

	/**
	 * Un incasso è «fruito» se riguarda una data già svolta (collegato a quella data), un mese in cui si è svolta almeno una lezione o,
	 * senza data né mese, se l'attività è già cominciata. Si usa il criterio uguale per rimborsare e per annullare.
	 *
	 * @param array $m movimento (session_id, competence_month)
	 * @param array $ctx risultato di fruit_context()
	 */
	public static function is_fruited( array $m, array $ctx ): bool {
		$today = (string) $ctx['today'];
		$now   = (string) $ctx['now'];
		$sid   = (int) ( $m['session_id'] ?? 0 );
		if ( $sid ) {
			$s = $ctx['sessions'][ $sid ] ?? null;
			return $s ? self::occurred( $s['date'], $s['start'], $today, $now ) : false; // data annullata o sparita: non fruita
		}
		$month = (string) ( $m['competence_month'] ?? '' );
		foreach ( (array) $ctx['held'] as $d ) {
			if ( ( '' === $month || 0 === strpos( (string) $d, $month ) ) && self::occurred( (string) $d, '', $today, $now ) ) {
				return true; // basta una lezione già svolta nel mese (o, senza mese, nell'attività)
			}
		}
		if ( '' === $month || ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) { // senza mese: per gli eventi guarda anche l'orario delle date
			foreach ( (array) $ctx['sessions'] as $s ) {
				if ( self::occurred( $s['date'], $s['start'], $today, $now ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Incasso già restituito (o annullato) con la cancellazione di una singola iscrizione. */
	private static function is_settled( array $m ): bool {
		return 0 === strpos( (string) $m['description'], '[Iscrizione cancellata]' );
	}

	/** A chi si restituisce un incasso: a chi partecipava, oppure a chi ha pagato se aveva prenotato per lui o gli ha ceduto il posto (la ricevuta è sua). */
	private static function refund_person( array $m ): int {
		$pid   = (int) ( $m['person_id'] ?? 0 );
		$payer = (int) ( $m['payer_person_id'] ?? 0 );
		if ( $pid && $payer && ! empty( $m['session_id'] ) ) {
			$b = Plugin::activities()->booking( (int) $m['session_id'], $pid );
			if ( $b && ( $payer === ActivityService::debtor_id( $b ) || ! empty( $b['transferred_from'] ) ) ) {
				return $payer;
			}
		}
		return $pid;
	}

	/** Uscita di restituzione registrata dalla cancellazione di una singola iscrizione. */
	private static function is_refund_expense( array $m ): bool {
		return 'expense' === $m['type'] && false !== strpos( (string) $m['description'], 'Restituzione di un incasso' );
	}

	/** Motivi per cui non si può procedere (anni chiusi, pagamenti online in corso). @return string[] */
	public static function blockers( int $activity_id, string $mode, bool $void_costs = false ): array {
		$p = self::preview( $activity_id );
		if ( ! $p ) {
			return array( 'L\'attività non esiste.' );
		}
		$out   = array();
		if ( self::REFUND === $mode ) { // si restituiscono solo gli incassi non ancora restituiti; le restituzioni si registrano oggi
			$years = $p['years_income_open'];
			if ( $p['income_open']['count'] ) {
				$years[] = (int) current_time( 'Y' );
			}
		} else { // si annullano gli incassi e le restituzioni che li compensano; le altre spese solo se si sceglie di annullarle
			$years = array_merge( $p['years_income_void'], $p['years_refund_exp'] );
			if ( $void_costs ) {
				$years = array_merge( $years, $p['years_expense'] );
			}
			if ( $p['income_partial']['count'] ) { // gli importi a favore si restituiscono anche annullando: l'uscita si registra oggi
				$years[] = (int) current_time( 'Y' );
			}
		}
		if ( $years ) {
			foreach ( array_unique( $years ) as $y ) {
				try {
					FiscalYears::assert_open_for_date( (int) $y . '-06-15' );
				} catch ( \InvalidArgumentException $e ) {
					$out[] = $e->getMessage() . ' (Contiene movimenti di questo evento, o è l\'anno in cui si registrerebbe la restituzione.)';
				}
			}
		}
		// Eliminare l'evento riscrive la descrizione di TUTTI i suoi movimenti, anche di quelli già fruiti che restano: se uno è in un esercizio chiuso
		// (il cui rendiconto è fotografato) l'evento non si elimina, finché l'esercizio non si riapre. Le quote accantonate non si toccano più
		// (regola del 3/12/2026): il residuo del fondo si libera alla data di oggi.
		$db     = self::db();
		$closed = YearLock::closed_year_with( 'transactions', 'tx_date', $db->prepare( 'activity_id = %d AND voided_at IS NULL', $activity_id ) );
		if ( null !== $closed ) {
			$out[] = FiscalYears::closed_message( $closed ) . ' (L\'evento ha movimenti in quell\'anno: eliminarlo li modificherebbe.)';
		}
		return (array) apply_filters( 'asem_activity_delete_blockers', $out, $activity_id ); // chi incassa online segnala un pagamento in corso
	}

	/**
	 * Evento eliminato: libera quello che resta da rimborsare nel fondo del referente e chiude il fondo se va a zero (senza moneta interna).
	 * Se la data di oggi è in un anno fiscale chiuso la liberazione non si fa: il fondo resta aperto e si sistema dalla sua scheda. @return int centesimi liberati
	 */
	private static function release_fund_rest( int $fund_id, string $name ): int {
		$funds = Plugin::funds();
		$f     = $funds->get( $fund_id );
		if ( ! $f ) {
			return 0;
		}
		$cents = (int) $f['balance'];
		if ( $cents > 0 && null === $f['closed_at'] ) {
			try {
				$cents = $funds->release_rest_at_competence( $fund_id, mb_substr( 'Liberato: evento eliminato (' . $name . ')', 0, 255 ) ); // all'anno degli accantonamenti che restano (gestione per competenza, 4/12/2026)
			} catch ( \InvalidArgumentException $e ) {
				return 0;
			}
		} else {
			$cents = 0;
		}
		$f = $funds->get( $fund_id );
		if ( $f && null === $f['closed_at'] && 0 === (int) $f['balance'] && 0 === (int) ( $f['coins'] ?? 0 ) ) {
			self::db()->update( Db::t( 'funds' ), array( 'closed_at' => Db::now() ), array( 'id' => $fund_id ) );
		}
		return $cents;
	}

	/** Persone con l'email a cui avvisare dell'annullamento (prenotate o iscritte). @return array<int,array> */
	private static function recipients( int $activity_id, array $session_ids ): array {
		$db   = self::db();
		$in   = $session_ids ? implode( ',', array_map( 'intval', $session_ids ) ) : '0';
		$ids  = array_map( 'intval', $db->get_col( 'SELECT DISTINCT person_id FROM ' . Db::t( 'bookings' ) . " WHERE session_id IN ($in) AND status = 'booked'" ) );
		$ids  = array_merge( $ids, array_map( 'intval', $db->get_col( 'SELECT DISTINCT booked_by FROM ' . Db::t( 'bookings' ) . " WHERE session_id IN ($in) AND status = 'booked' AND booked_by IS NOT NULL" ) ) ); // anche chi ha prenotato per altri: il versamento è suo // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- id interi
		$ids  = array_merge( $ids, array_map( 'intval', $db->get_col( $db->prepare( 'SELECT DISTINCT person_id FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d AND (end_month IS NULL OR end_month >= %s)', $activity_id, gmdate( 'Y-m' ) ) ) ) );
		$out  = array();
		foreach ( array_unique( $ids ) as $pid ) {
			$p = Plugin::people()->get( $pid );
			if ( $p && is_email( (string) $p['email'] ) ) {
				$out[ $pid ] = $p;
			}
		}
		return $out;
	}

	/**
	 * Voce dello storno (decisione del titolare 1/12/2026, «storno dell'entrata, intera o parziale»): la stessa voce d'entrata dell'incasso
	 * restituito; se quella non è una voce d'entrata, «Contributo attività / corso».
	 */
	public static function reversal_category( int $income_category_id ): int {
		$cat = Plugin::ledger()->category( $income_category_id );
		if ( $cat && in_array( (string) $cat['kind'], Labels::reversal_kinds(), true ) ) {
			return (int) $cat['id'];
		}
		return (int) Plugin::ledger()->category_id_of_kind( 'activity_fee' );
	}

	/**
	 * Voce dello storno quando l'incasso restituito non è uno solo (lezioni annullate, importi a favore, mesi pagati in moneta): la voce
	 * dell'ultimo incasso di quella persona per quel corso (nel mese, se indicato); senza incassi in euro, «Contributo attività / corso».
	 */
	public static function reversal_category_for( int $activity_id, int $person_id, string $month = '' ): int {
		$db  = self::db();
		$sql = 'SELECT category_id FROM ' . Db::t( 'transactions' ) . " WHERE type = 'income' AND voided_at IS NULL AND activity_id = %d AND person_id = %d";
		$arg = array( $activity_id, $person_id );
		if ( '' !== $month ) {
			$sql  .= " AND COALESCE(competence_month, DATE_FORMAT(tx_date, '%%Y-%%m')) = %s";
			$arg[] = $month;
		}
		$id = (int) $db->get_var( $db->prepare( $sql . ' ORDER BY tx_date DESC, id DESC LIMIT 1', ...$arg ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella del plugin, valori preparati
		if ( ! $id && '' !== $month ) {
			return self::reversal_category_for( $activity_id, $person_id );
		}
		return self::reversal_category( $id );
	}

	/** Segnale: le restituzioni già registrate su «Restituzione quote» negli anni aperti sono diventate storni. */
	const REVERSAL_MIGRATED = 'asem_reversal_migrated';

	/**
	 * Aggiornamento una tantum (lavoro giornaliero, a lotti): le uscite su «Restituzione quote» degli anni fiscali aperti passano alla voce
	 * d'entrata dell'incasso d'origine, solo se c'è un incasso della stessa attività e persona; altrimenti «Contributo attività / corso».
	 * Importo, data, conto e IVA non cambiano: solo voce e «Storno: » davanti al testo. Il registro tiene, per ogni movimento, la voce di prima.
	 *
	 * @return int movimenti spostati in questo giro
	 */
	public static function migrate_refunds( int $limit = 200 ): int {
		if ( get_option( self::REVERSAL_MIGRATED ) ) {
			return 0;
		}
		$db  = self::db();
		$old = (int) $db->get_var( $db->prepare( 'SELECT id FROM ' . Db::t( 'categories' ) . " WHERE name = %s AND kind = 'activity_cost' LIMIT 1", 'Restituzione quote' ) );
		if ( ! $old ) {
			update_option( self::REVERSAL_MIGRATED, Db::now(), false );
			return 0;
		}
		$rows = $db->get_results( $db->prepare( 'SELECT id, tx_date, activity_id, person_id, description FROM ' . Db::t( 'transactions' ) . " WHERE category_id = %d AND type = 'expense' AND id > %d ORDER BY id LIMIT %d", $old, (int) get_option( self::REVERSAL_MIGRATED . '_cursor', 0 ), $limit ), ARRAY_A ) ?: array();
		$n    = 0;
		foreach ( $rows as $r ) {
			update_option( self::REVERSAL_MIGRATED . '_cursor', (int) $r['id'], false );
			if ( null !== YearLock::closed_year_of( (string) $r['tx_date'] ) ) {
				continue; // anno fiscale chiuso: resta com'è (fotografia)
			}
			$src = 0;
			if ( (int) $r['activity_id'] > 0 && (int) $r['person_id'] > 0 ) {
				$src = (int) $db->get_var( $db->prepare( 'SELECT category_id FROM ' . Db::t( 'transactions' ) . " WHERE type = 'income' AND activity_id = %d AND person_id = %d AND tx_date <= %s ORDER BY tx_date DESC, id DESC LIMIT 1", (int) $r['activity_id'], (int) $r['person_id'], (string) $r['tx_date'] ) );
			}
			$new  = self::reversal_category( $src ); // nel dubbio «Contributo attività / corso»: non si indovina
			$desc = 0 === strpos( (string) $r['description'], 'Storno: ' ) ? (string) $r['description'] : mb_substr( 'Storno: ' . $r['description'], 0, 255 );
			if ( $new <= 0 ) {
				continue;
			}
			$db->update( Db::t( 'transactions' ), array( 'category_id' => $new, 'description' => $desc ), array( 'id' => (int) $r['id'] ) );
			Audit::log( 'ledger.refund_to_reversal', 'transaction', (int) $r['id'], array( 'from_category' => $old, 'to_category' => $new ) ); // per annullarlo: la voce di prima
			++$n;
		}
		if ( count( $rows ) < $limit ) {
			update_option( self::REVERSAL_MIGRATED, Db::now(), false );
			delete_option( self::REVERSAL_MIGRATED . '_cursor' );
		}
		return $n;
	}

	/** Campi dell'uscita di storno per {@see LedgerService::record_expense()} (anche per il Pro): voce d'entrata e segno di storno. */
	public static function reversal_args( int $activity_id, int $person_id, string $month = '' ): array {
		return array( 'category_id' => self::reversal_category_for( $activity_id, $person_id, $month ), 'reversal' => true );
	}

	/** La voce «Restituzione quote» (creata se manca): solo per lo storico e per le versioni del Pro che non registrano ancora lo storno. */
	public static function refund_category_id(): int {
		return self::refund_category();
	}

	private static function refund_category(): int {
		$db  = self::db();
		$tbl = Db::t( 'categories' );
		$id  = (int) $db->get_var( $db->prepare( "SELECT id FROM $tbl WHERE name = %s AND kind = 'activity_cost' AND deleted_at IS NULL LIMIT 1", 'Restituzione quote' ) );
		if ( ! $id ) {
			$db->insert( $tbl, array( 'name' => 'Restituzione quote', 'kind' => 'activity_cost' ) );
			$id = (int) $db->insert_id;
		}
		return $id;
	}

	/**
	 * Elimina l'attività e tutto ciò che la riguarda.
	 *
	 * @param array $opts notify (avvisa chi è prenotato o iscritto), void_costs (solo con «void»: annulla anche le spese collegate)
	 * @return array riepilogo: sessions, bookings, income_count, income_cents, refunds, refund_cents (tutte le restituzioni registrate), favor_cents (di
	 *               cui importi a favore), voided, expenses_voided, notified
	 * @throws \InvalidArgumentException
	 */
	public static function delete( int $activity_id, string $mode, array $opts = array() ): array {
		if ( ! in_array( $mode, array( self::REFUND, self::VOID ), true ) ) {
			throw new \InvalidArgumentException( 'Scegli cosa fare delle somme incassate.' );
		}
		$blockers = self::blockers( $activity_id, $mode, ! empty( $opts['void_costs'] ) );
		if ( $blockers ) {
			throw new \InvalidArgumentException( $blockers[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$p    = self::preview( $activity_id );
		$a    = $p['activity'];
		$name = (string) $a['name'];
		$db   = self::db();
		$ledger = Plugin::ledger();
		$sessions = array_map( 'intval', $db->get_col( $db->prepare( 'SELECT id FROM ' . Db::t( 'sessions' ) . ' WHERE activity_id = %d', $activity_id ) ) );
		$mail_to  = ! empty( $opts['notify'] ) ? self::recipients( $activity_id, $sessions ) : array();
		$sum      = array( 'sessions' => count( $sessions ), 'bookings' => $p['bookings'], 'income_count' => self::REFUND === $mode ? $p['income_open']['count'] : $p['income_void']['count'], 'income_cents' => self::REFUND === $mode ? $p['income_open']['cents'] : $p['income_void']['cents'], 'kept_count' => $p['income_fruited']['count'], 'kept_cents' => $p['income_fruited']['cents'] - $p['income_partial']['cents'], 'refunds' => 0, 'refund_cents' => 0, 'favor_cents' => 0, 'voided' => 0, 'expenses_voided' => 0, 'notified' => 0, 'fund_released' => 0, 'name' => $name );
		$favor_to = array(); // persona => importi a favore restituiti (per l'avviso)

		$ledger->in_batch(
			function () use ( $activity_id, $mode, $opts, $name, $sessions, $ledger, $db, &$sum, &$favor_to, $p ) {
				$today = current_time( 'Y-m-d' );
				$ctx   = self::fruit_context( $p['activity'] );
				$moves = self::movements( $activity_id );
				$parts = self::favor_parts( $moves, $ctx );
				$cut_left = array();
				foreach ( $moves as $m ) {
					if ( 'income' === $m['type'] ) {
						if ( ! self::is_settled( $m ) && self::is_fruited( $m, $ctx ) ) {
							$part = (int) ( $parts[ (int) $m['id'] ] ?? 0 );
							if ( $part > 0 ) { // mese in parte svolto: si rende la quota delle lezioni non tenute (importo a favore), anche annullando
								$who = self::refund_person( $m );
								$d   = array(
									'date' => $today, 'account_id' => (int) $m['account_id'], 'method' => (string) $m['method'], 'category_id' => self::reversal_category( (int) $m['category_id'] ), 'reversal' => true, 'amount_cents' => $part,
									'person_id' => $who, 'description' => mb_substr( 'Storno: [Evento eliminato: ' . $name . '] Restituzione di un incasso del ' . $m['tx_date'] . ' (contributo non usato)', 0, 255 ),
								);
								if ( null !== $m['vat_rate'] && '' !== $m['vat_rate'] ) {
									$d['vat_rate'] = (int) $m['vat_rate'];
								}
								$ledger->record_expense( $d );
								$sum['refunds']++;
								$sum['refund_cents'] += $part;
								$sum['favor_cents']  += $part;
								$favor_to[ $who ]     = (int) ( $favor_to[ $who ] ?? 0 ) + $part;
							}
							continue; // data o mese già svolti: il contributo resta (a parte la quota non fruita), non si annulla
						}
						$cut = self::is_settled( $m ) ? 0 : self::unfruited_cut( $cut_left, $m, $ctx, $activity_id, (int) ( $m['person_id'] ?? 0 ) ); // importo a favore del mese già uscito
						if ( self::REFUND === $mode || $cut > 0 ) { // con una parte già uscita l'incasso non si annulla: si restituisce solo il resto
							if ( self::is_settled( $m ) ) {
								continue; // già restituito con la cancellazione della singola iscrizione: non si restituisce due volte
							}
							$rest = (int) $m['amount_cents'] - $cut;
							if ( $rest <= 0 ) {
								continue;
							}
							$sum['refund_cents'] += $rest;
							$d = array(
								'date' => $today, 'account_id' => (int) $m['account_id'], 'method' => (string) $m['method'], 'category_id' => self::reversal_category( (int) $m['category_id'] ), 'reversal' => true, 'amount_cents' => $rest,
								'person_id' => self::refund_person( $m ), 'description' => mb_substr( 'Storno: [Evento eliminato: ' . $name . '] Restituzione di un incasso del ' . $m['tx_date'], 0, 255 ),
							);
							if ( null !== $m['vat_rate'] && '' !== $m['vat_rate'] ) {
								$d['vat_rate'] = (int) $m['vat_rate']; // la restituzione storna anche l'IVA contenuta
							}
							$ledger->record_expense( $d );
							$sum['refunds']++;
						} else {
							$ledger->void( (int) $m['id'], 'Evento eliminato: ' . $name . ' (incasso annullato)' );
							$sum['voided']++;
						}
					} elseif ( self::VOID === $mode && self::is_refund_expense( $m ) ) {
						$ledger->void( (int) $m['id'], 'Evento eliminato: ' . $name . ' (restituzione annullata insieme all\'incasso)' ); // compensava un incasso che ora si annulla
					} elseif ( self::VOID === $mode && ! empty( $opts['void_costs'] ) ) {
						$ledger->void( (int) $m['id'], 'Evento eliminato: ' . $name . ' (spesa annullata)' );
						$sum['expenses_voided']++;
					}
				}
				// I movimenti che restano (o annullati) non puntano più a un evento che non c'è: lo si legge nella descrizione.
				$tx = Db::t( 'transactions' );
				$db->query( $db->prepare( "UPDATE $tx SET description = LEFT(CONCAT('[Evento eliminato: ', %s, '] ', description), 255), activity_id = NULL, session_id = NULL WHERE activity_id = %d AND description NOT LIKE '[Evento eliminato:%%'", $name, $activity_id ) );
				$db->query( $db->prepare( "UPDATE $tx SET activity_id = NULL, session_id = NULL WHERE activity_id = %d", $activity_id ) );

				// Fondo di rimborso del referente (regola del titolare, 3/12/2026): gli accantonamenti non si cancellano. Quelli degli incassi annullati qui
				// sopra smettono di contare da soli; quello che resta da rimborsare si libera («Liberato: evento eliminato») e il fondo si chiude se va a zero.
				// Un fondo senza alcun movimento si toglie. Liberazioni e rimborsi già fatti restano: il fondo non va più sotto zero per l'eliminazione.
				foreach ( array_map( 'intval', $db->get_col( $db->prepare( 'SELECT id FROM ' . Db::t( 'funds' ) . ' WHERE activity_id = %d', $activity_id ) ) ?: array() ) as $fund ) {
					if ( 0 === (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'fund_entries' ) . ' WHERE fund_id = %d', $fund ) ) ) {
						$db->delete( Db::t( 'funds' ), array( 'id' => $fund ) );
						continue;
					}
					$sum['fund_released'] = ( $sum['fund_released'] ?? 0 ) + self::release_fund_rest( $fund, $name );
					$db->update( Db::t( 'funds' ), array( 'activity_id' => null ), array( 'id' => $fund ) );
				}

				do_action( 'asem_activity_deleting', $activity_id, $mode ); // prima di cancellare: chi ha bisogno di lezioni fissate, dovuti e importi a favore li trova ancora (la moneta interna)
				if ( $sessions ) {
					$in = implode( ',', $sessions );
					$db->query( 'DELETE FROM ' . Db::t( 'bookings' ) . " WHERE session_id IN ($in)" );
					$db->query( 'DELETE FROM ' . Db::t( 'waitlist' ) . " WHERE session_id IN ($in)" );
				}
				foreach ( array( 'sessions', 'enrollments', 'trials', 'course_months', 'course_month_dues', 'course_credits', 'activity_staff', 'notices', 'event_requests' ) as $table ) {
					$db->delete( Db::t( $table ), array( 'activity_id' => $activity_id ) );
				}
				do_action( 'asem_activity_deleted', $activity_id, $mode ); // le estensioni tolgono i dati collegati (con la scelta sulle somme)
				$db->delete( Db::t( 'activities' ), array( 'id' => $activity_id ) );
				self::forget_in_pages( $activity_id );
				Audit::log( 'activity.deleted', 'activity', $activity_id, array( 'name' => $name, 'mode' => $mode, 'income_cents' => $sum['income_cents'], 'refunds' => $sum['refunds'], 'voided' => $sum['voided'], 'kept_cents' => $sum['kept_cents'], 'favor_cents' => $sum['favor_cents'], 'favor' => $favor_to ) );
			}
		);

		$course = ! ActivityKind::uses_sessions( (string) $a['kind'] ); // il corso si chiama corso anche nell'avviso
		foreach ( $mail_to as $pid => $person ) { // l'avviso parte a cose fatte, fuori dalla transazione
			$favor = self::VOID === $mode ? (int) ( $favor_to[ (int) $pid ] ?? 0 ) : 0;
			$text  = 'Ciao ' . $person['first_name'] . ",\n\n" . ( $course ? 'il corso «' : 'l\'evento «' ) . $name . '» è stato annullato.'
				. ( self::REFUND === $mode ? "\n\nSe avevi versato un contributo ti verrà restituito: la segreteria ti contatterà." : '' )
				. ( $favor > 0 ? "\n\nTi verranno restituiti " . Money::format( $favor ) . ' che avevi versato per lezioni non tenute: la segreteria ti contatterà.' : '' )
				. "\n\nCi dispiace per il disagio.";
			if ( Texts::mail( $person['email'], Texts::subject( ( $course ? 'Corso annullato: ' : 'Evento annullato: ' ) . $name ), $text ) ) {
				$sum['notified']++;
			}
		}
		return $sum;
	}

	// ---------- Cancellazione di una singola iscrizione (stesso criterio) ----------

	/** Incassi di una iscrizione: della persona per l'attività (per gli eventi, per la singola data). @return array[] */
	private static function registration_incomes( int $activity_id, int $person_id, int $session_id ): array {
		$sql  = 'SELECT * FROM ' . Db::t( 'transactions' ) . " WHERE activity_id = %d AND person_id = %d AND type = 'income' AND voided_at IS NULL";
		$args = array( $activity_id, $person_id );
		if ( $session_id ) {
			$sql   .= ' AND session_id = %d';
			$args[] = $session_id;
		}
		return self::db()->get_results( self::db()->prepare( $sql . ' ORDER BY id', $args ), ARRAY_A ) ?: array();
	}

	/** Cosa succederebbe cancellando l'iscrizione. @return array|null null se l'iscrizione non esiste */
	public static function registration_preview( int $activity_id, int $person_id, int $session_id = 0 ): ?array {
		$a      = Plugin::activities()->get( $activity_id );
		$person = Plugin::people()->get( $person_id );
		if ( ! $a || ! $person ) {
			return null;
		}
		$session = null;
		if ( ActivityKind::uses_sessions( $a['kind'] ) ) {
			$session = $session_id ? Plugin::activities()->session( $session_id ) : null;
			if ( ! $session || (int) $session['activity_id'] !== $activity_id || ! Plugin::activities()->booking( $session_id, $person_id ) ) {
				return null;
			}
		} else {
			$session_id = 0;
			if ( ! self::db()->get_var( self::db()->prepare( 'SELECT id FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d AND person_id = %d', $activity_id, $person_id ) ) ) {
				return null;
			}
		}
		$out = array(
			'activity' => $a, 'person' => $person, 'session' => $session, 'session_id' => $session_id,
			'income'   => array( 'count' => 0, 'cents' => 0, 'online_cents' => 0, 'ids' => array(), 'receipts' => array() ),
			'fruited'  => array( 'count' => 0, 'cents' => 0, 'debt_cents' => 0, 'credit_cents' => 0 ),
			'years'    => array(),
		);
		$ctx = self::fruit_context( $a );
		foreach ( self::registration_incomes( $activity_id, $person_id, $session_id ) as $m ) {
			if ( self::is_fruited( $m, $ctx ) ) { // il già fruito resta in prima nota così com'è
				$out['fruited']['count']++;
				$out['fruited']['cents'] += (int) $m['amount_cents'];
				continue;
			}
			$out['income']['count']++;
			$out['income']['cents'] += (int) $m['amount_cents'];
			$out['income']['ids'][]  = (int) $m['id'];
			if ( in_array( (string) $m['method'], self::online_methods(), true ) ) {
				$out['income']['online_cents'] += (int) $m['amount_cents'];
			}
			if ( ! empty( $m['receipt_id'] ) ) {
				$out['income']['receipts'][ (string) $m['receipt_id'] ] = true;
			}
			$out['years'][ (int) substr( (string) $m['tx_date'], 0, 4 ) ] = true;
		}
		$out['income']['receipts'] = array_keys( $out['income']['receipts'] );
		$out['years']              = array_keys( $out['years'] );
		if ( ! $session_id ) { // corso: i mesi già dovuti sono quelli fruiti; ciò che manca è un debito, ciò che avanza un credito
			foreach ( Plugin::activities()->status_for_activity( $activity_id ) as $row ) {
				if ( (int) $row['enrollment']['person_id'] !== $person_id ) {
					continue;
				}
				foreach ( (array) ( $row['summary']['months'] ?? array() ) as $mo ) {
					if ( (int) $mo['due'] > 0 ) {
						$out['fruited']['debt_cents']   += max( 0, (int) $mo['due'] - (int) $mo['paid'] );
						$out['fruited']['credit_cents'] += max( 0, (int) $mo['paid'] - (int) $mo['due'] );
					}
				}
			}
		}
		return $out;
	}

	/** Frase sul già fruito che resta in prima nota, con l'eventuale residuo (debito o credito). @param array $f count, cents, debt_cents, credit_cents */
	public static function kept_text( array $f ): string {
		$out = '';
		if ( (int) ( $f['count'] ?? $f['kept_count'] ?? 0 ) > 0 ) {
			$out = ' Gli incassi del periodo già frequentato (' . Money::format( (int) ( $f['cents'] ?? $f['kept_cents'] ?? 0 ) ) . ') restano in prima nota: non vengono restituiti né annullati.';
		}
		if ( (int) $f['debt_cents'] > 0 ) {
			$out .= ' Per il periodo già frequentato mancano ' . Money::format( (int) $f['debt_cents'] ) . ': restano da incassare a parte.';
		}
		if ( (int) $f['credit_cents'] > 0 ) {
			$out .= ' Per il periodo già frequentato sono stati versati ' . Money::format( (int) $f['credit_cents'] ) . ' in più: restituiscili a mano.';
		}
		return $out;
	}

	/** La cancellazione dell'iscrizione non tocca la prima nota (nessun incasso collegato): basta una sola conferma. */
	public static function registration_is_free( int $activity_id, int $person_id, int $session_id = 0 ): bool {
		$pre = self::registration_preview( $activity_id, $person_id, $session_id );
		return $pre && 0 === (int) $pre['income']['count'];
	}

	/**
	 * La risposta di {@see registration_is_free()} per più persone della stessa attività (e della stessa data, per gli eventi) con poche letture in tutto:
	 * serve agli elenchi che mostrano un comando «Cancella» per ogni iscritto. Stessa regola: l'iscrizione esiste, la persona è in anagrafica
	 * e nessun incasso ancora da restituire è collegato.
	 *
	 * @param int[] $person_ids
	 * @return array<int,bool> persona => true se la cancellazione non tocca la prima nota
	 */
	public static function free_registrations( int $activity_id, array $person_ids, int $session_id = 0 ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $person_ids ) ) ) );
		$out = array_fill_keys( $ids, false );
		$a   = $ids ? Plugin::activities()->get( $activity_id ) : null;
		if ( ! $a ) {
			return $out;
		}
		$db = self::db();
		$in = implode( ',', $ids );
		if ( ActivityKind::uses_sessions( $a['kind'] ) ) {
			$session = $session_id ? Plugin::activities()->session( $session_id ) : null;
			if ( ! $session || (int) $session['activity_id'] !== $activity_id ) {
				return $out;
			}
			$reg = $db->get_col( $db->prepare( 'SELECT person_id FROM ' . Db::t( 'bookings' ) . ' WHERE session_id = %d AND person_id IN (' . $in . ')', $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- id interi
		} else {
			$session_id = 0;
			$reg        = $db->get_col( $db->prepare( 'SELECT person_id FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d AND person_id IN (' . $in . ')', $activity_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- id interi
		}
		$reg    = array_flip( array_map( 'intval', $reg ?: array() ) );
		$people = Plugin::people()->get_many( $ids );
		$ctx    = self::fruit_context( $a );
		$sql    = 'SELECT person_id, session_id, competence_month FROM ' . Db::t( 'transactions' ) . " WHERE activity_id = %d AND person_id IN ($in) AND type = 'income' AND voided_at IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- id interi
		$args   = array( $activity_id );
		if ( $session_id ) {
			$sql   .= ' AND session_id = %d';
			$args[] = $session_id;
		}
		$open = array(); // incassi collegati e non ancora fruiti
		foreach ( $db->get_results( $db->prepare( $sql, $args ), ARRAY_A ) ?: array() as $m ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- id interi
			if ( ! self::is_fruited( $m, $ctx ) ) {
				$open[ (int) $m['person_id'] ] = true;
			}
		}
		foreach ( $ids as $id ) {
			$out[ $id ] = isset( $people[ $id ], $reg[ $id ] ) && empty( $open[ $id ] );
		}
		return $out;
	}

	/** L'eliminazione dell'evento non tocca la prima nota (nessun incasso, spesa o restituzione collegati): basta una sola conferma. */
	public static function activity_is_free( int $activity_id ): bool {
		$p = self::preview( $activity_id );
		return $p && 0 === (int) $p['income']['count'] + (int) $p['expense']['count'] + (int) $p['refund_exp']['count'] && ! self::other_payments( $activity_id, 0, 0, '' );
	}

	/**
	 * Pagamenti fuori dalla prima nota legati all'attività o all'iscrizione (le estensioni li descrivono): frasi da mostrare prima di eliminare.
	 * Se ce ne sono, l'eliminazione chiede la scelta sulle somme anche senza incassi. @return string[]
	 */
	public static function other_payments( int $activity_id, int $person_id, int $session_id, string $mode ): array {
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'asem_reset_other_payments', array(), $activity_id, $person_id, $session_id, $mode ) ) ) );
	}

	/**
	 * Eliminazione di più attività insieme: si eliminano solo quelle senza movimenti in prima nota e senza blocchi (le altre richiedono
	 * di scegliere cosa fare delle somme e si eliminano una per una).
	 *
	 * @param int[] $ids
	 * @return array{ok:array[],skipped:array[]} ok = anteprime delle attività eliminabili; skipped = nome e motivo delle altre
	 */
	public static function bulk_plan( array $ids ): array {
		$out = array( 'ok' => array(), 'skipped' => array() );
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			$p = self::preview( $id );
			if ( ! $p ) {
				continue; // id non valido: ignorato
			}
			if ( ! self::activity_is_free( $id ) ) {
				$out['skipped'][] = array( 'name' => (string) $p['activity']['name'], 'why' => 'ha incassi o spese in prima nota: eliminala singolarmente, scegliendo cosa fare delle somme' );
				continue;
			}
			$blockers = self::blockers( $id, self::REFUND );
			if ( $blockers ) {
				$out['skipped'][] = array( 'name' => (string) $p['activity']['name'], 'why' => rtrim( (string) reset( $blockers ), '.' ) );
				continue;
			}
			$out['ok'][] = $p;
		}
		return $out;
	}

	/** Iscritti a un corso la cui iscrizione è finita prima del mese in corso (ad esempio chi non ha confermato). @return int[] id delle persone */
	public static function ended_enrollments( int $activity_id ): array {
		return array_map( 'intval', self::db()->get_col( self::db()->prepare(
			'SELECT person_id FROM ' . Db::t( 'enrollments' ) . ' WHERE activity_id = %d AND end_month IS NOT NULL AND end_month < %s ORDER BY id',
			$activity_id,
			current_time( 'Y-m' )
		) ) );
	}

	/**
	 * Toglie dall'elenco gli iscritti con l'iscrizione già finita, ma solo se non hanno incassi registrati: la prima nota non si tocca.
	 * Chi ha incassi resta e va cancellato a mano con la scelta sulle somme.
	 *
	 * @return array{removed:int,kept:string[]} quanti tolti e i nomi di chi resta perché ha incassi
	 */
	public static function purge_ended_enrollments( int $activity_id ): array {
		$out = array( 'removed' => 0, 'kept' => array() );
		foreach ( self::ended_enrollments( $activity_id ) as $pid ) {
			$pre = self::registration_preview( $activity_id, $pid, 0 );
			if ( ! $pre ) {
				continue;
			}
			if ( $pre['income']['count'] + $pre['fruited']['count'] > 0 ) {
				$out['kept'][] = Plugin::people()->full_name( $pre['person'] );
				continue;
			}
			self::delete_registration( $activity_id, $pid, 0, self::REFUND );
			$out['removed']++;
		}
		return $out;
	}

	/** @return string[] */
	public static function registration_blockers( int $activity_id, int $person_id, int $session_id, string $mode ): array {
		$p = self::registration_preview( $activity_id, $person_id, $session_id );
		if ( ! $p ) {
			return array( 'L\'iscrizione non esiste più.' );
		}
		$years = $p['years'];
		if ( self::REFUND === $mode && $p['income']['count'] ) {
			$years[] = (int) current_time( 'Y' );
		}
		$out = array();
		foreach ( array_unique( $years ) as $y ) {
			try {
				FiscalYears::assert_open_for_date( (int) $y . '-06-15' );
			} catch ( \InvalidArgumentException $e ) {
				$out[] = $e->getMessage() . ' (Contiene incassi di questa iscrizione, o è l\'anno in cui si registrerebbe la restituzione.)';
			}
		}
		// La cancellazione riscrive la descrizione degli incassi dell'iscrizione e toglie le loro quote accantonate: non in un esercizio chiuso.
		$ids = array_map( 'intval', (array) $p['income']['ids'] );
		if ( $ids ) {
			$in     = implode( ',', $ids );
			$closed = YearLock::closed_year_with( 'transactions', 'tx_date', "id IN ($in)" );
			if ( null === $closed ) {
				$closed = YearLock::closed_year_with( 'fund_entries', 'entry_date', "kind = 'share' AND tx_id IN ($in)" );
			}
			if ( null !== $closed ) {
				$msg = FiscalYears::closed_message( $closed ) . ' (Contiene incassi di questa iscrizione: annullarla li modificherebbe.)';
				if ( ! in_array( $msg, $out, true ) ) {
					$out[] = $msg;
				}
			}
		}
		return $out;
	}

	/**
	 * Cancella un'iscrizione (prenotazione a una data, o iscrizione a un corso) e decide la sorte degli incassi collegati.
	 *
	 * @param array $opts notify (avvisa la persona se ha un'email)
	 * @return array riepilogo: income_count, income_cents, refunds, voided, notified, name
	 * @throws \InvalidArgumentException
	 */
	public static function delete_registration( int $activity_id, int $person_id, int $session_id, string $mode, array $opts = array() ): array {
		if ( ! in_array( $mode, array( self::REFUND, self::VOID ), true ) ) {
			throw new \InvalidArgumentException( 'Scegli cosa fare delle somme incassate.' );
		}
		$blockers = self::registration_blockers( $activity_id, $person_id, $session_id, $mode );
		if ( $blockers ) {
			throw new \InvalidArgumentException( $blockers[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$p      = self::registration_preview( $activity_id, $person_id, $session_id );
		$a      = $p['activity'];
		$who    = Plugin::people()->full_name( $p['person'] );
		$db     = self::db();
		$ledger = Plugin::ledger();
		$sid    = (int) $p['session_id'];
		$back   = array(); // a chi torna il versamento (chi partecipava o chi ha prenotato per lui)
		$sum    = array( 'income_count' => $p['income']['count'], 'income_cents' => $p['income']['cents'], 'kept_count' => $p['fruited']['count'], 'kept_cents' => $p['fruited']['cents'], 'debt_cents' => $p['fruited']['debt_cents'], 'credit_cents' => $p['fruited']['credit_cents'], 'refunds' => 0, 'voided' => 0, 'notified' => 0, 'name' => $who );
		$ledger->in_batch(
			function () use ( $activity_id, $person_id, $sid, $mode, $a, $who, $ledger, $db, &$sum, $p, &$back ) {
				$today = current_time( 'Y-m-d' );
				$ctx   = self::fruit_context( $a );
				$cut_left = array();
				foreach ( self::registration_incomes( $activity_id, $person_id, $sid ) as $m ) {
					$back[ self::refund_person( array( 'person_id' => $person_id, 'session_id' => $sid ) + $m ) ] = true;
					if ( self::is_fruited( $m, $ctx ) ) {
						continue; // già fruito: resta in prima nota
					}
					$cut = self::unfruited_cut( $cut_left, $m, $ctx, $activity_id, $person_id ); // importo a favore del mese già uscito: non si restituisce due volte
					if ( self::REFUND === $mode || $cut > 0 ) { // con una parte già uscita l'incasso non si annulla: si restituisce solo il resto
						if ( (int) $m['amount_cents'] - $cut <= 0 ) {
							continue;
						}
						$d = array(
							'date' => $today, 'account_id' => (int) $m['account_id'], 'method' => (string) $m['method'], 'category_id' => self::reversal_category( (int) $m['category_id'] ), 'reversal' => true, 'amount_cents' => (int) $m['amount_cents'] - $cut,
							'activity_id' => $activity_id, 'person_id' => self::refund_person( array( 'person_id' => $person_id, 'session_id' => $sid ) + $m ),
							'description' => mb_substr( 'Storno: [Iscrizione cancellata: ' . $who . '] Restituzione di un incasso del ' . $m['tx_date'], 0, 255 ),
						);
						if ( null !== $m['vat_rate'] && '' !== $m['vat_rate'] ) {
							$d['vat_rate'] = (int) $m['vat_rate'];
						}
						$ledger->record_expense( $d );
						$sum['refunds']++;
					} else {
						$ledger->void( (int) $m['id'], 'Iscrizione cancellata: ' . $who . ' (incasso annullato)' );
						$sum['voided']++;
					}
				}
				$ids = array_map( 'intval', $p['income']['ids'] );
				if ( $ids ) {
					$in = implode( ',', $ids );
					$db->query( 'UPDATE ' . Db::t( 'transactions' ) . " SET description = LEFT(CONCAT('[Iscrizione cancellata] ', description), 255) WHERE id IN ($in)" );
					$db->query( 'DELETE FROM ' . Db::t( 'fund_entries' ) . " WHERE kind = 'share' AND tx_id IN ($in)" ); // la quota accantonata per il referente cade con l'incasso
				}
				if ( $sid ) {
					$db->delete( Db::t( 'bookings' ), array( 'session_id' => $sid, 'person_id' => $person_id ) );
					$db->delete( Db::t( 'waitlist' ), array( 'session_id' => $sid, 'person_id' => $person_id ) );
				} else {
					$db->delete( Db::t( 'enrollments' ), array( 'activity_id' => $activity_id, 'person_id' => $person_id ) );
					do_action( 'asem_registration_deleted', $activity_id, $person_id, $mode );
				}
				Audit::log( 'registration.deleted', 'activity', $activity_id, array( 'person' => $person_id, 'session' => $sid, 'mode' => $mode, 'income_cents' => $sum['income_cents'], 'kept_cents' => $sum['kept_cents'], 'debt_cents' => $sum['debt_cents'], 'credit_cents' => $sum['credit_cents'], 'refunds' => $sum['refunds'], 'voided' => $sum['voided'] ) );
			}
		);
		if ( ! empty( $opts['notify'] ) && is_email( (string) $p['person']['email'] ) ) {
			$text = 'Ciao ' . $p['person']['first_name'] . ",\n\n" . 'la tua ' . ( $p['session'] ? 'prenotazione' : 'iscrizione' ) . ' a «' . $a['name'] . '»' . ( $p['session'] ? ' del ' . ( new \DateTimeImmutable( (string) $p['session']['session_date'] ) )->format( 'd/m/Y' ) : '' ) . ' è stata annullata.'
				. ( self::REFUND === $mode && $p['income']['count'] && ( ! $back || isset( $back[ $person_id ] ) ) ? "\n\nIl contributo che avevi versato ti verrà restituito: la segreteria ti contatterà." : '' );
			if ( Texts::mail( $p['person']['email'], Texts::subject( ( $p['session'] ? 'Prenotazione annullata: ' : 'Iscrizione annullata: ' ) . $a['name'] ), $text ) ) {
				$sum['notified'] = 1;
			}
		}
		return $sum;
	}

	/** Toglie l'attività dalle pagine riservate agli iscritti di quell'attività. */
	private static function forget_in_pages( int $activity_id ): void {
		$db = self::db();
		foreach ( $db->get_results( $db->prepare( "SELECT post_id FROM {$db->postmeta} WHERE meta_key = %s", '_asem_access_activities' ), ARRAY_A ) ?: array() as $r ) {
			$ids = array_values( array_filter( array_map( 'intval', (array) get_post_meta( (int) $r['post_id'], '_asem_access_activities', true ) ) ) );
			if ( in_array( $activity_id, $ids, true ) ) {
				update_post_meta( (int) $r['post_id'], '_asem_access_activities', array_values( array_diff( $ids, array( $activity_id ) ) ) );
			}
		}
	}
}
