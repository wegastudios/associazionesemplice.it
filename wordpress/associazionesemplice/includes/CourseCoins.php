<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Mensilità di un corso pagata nella moneta interna (AssoCredito o il nome scelto): per un corso con un costo nella moneta il socio, o un genitore
 * per il figlio minore, sceglie euro oppure moneta, per intero; con la moneta il mese risulta pagato. Niente pagamento misto. In prima nota non si
 * scrive nulla (l'entrata è la vendita dei pacchetti). La quota dell'istruttore si accantona nella moneta (dalla schema 86; prima in euro, e quegli
 * accantonamenti restano in euro): la segreteria la converte in euro o la accredita al volontario socio.
 * Una lezione annullata, un'iscrizione cancellata o un corso eliminato restituiscono moneta, mai euro, con la regola degli euro: i mesi con lezioni
 * già tenute restano pagati; eliminando il corso con «Restituisci» torna anche la parte delle lezioni non tenute dei mesi in corso.
 * Tre scelte dell'associazione (Impostazioni della moneta, accese di partenza; spegnerle vale da lì in poi): pagare il mese in moneta, restituire in
 * moneta (spenta: la lezione annullata resta a favore in euro e l'iscrizione cancellata lascia la somma da restituire in euro dalla segreteria), pagare
 * per il figlio minorenne.
 */
final class CourseCoins {

	/** Minuti in cui un pagamento online aperto sullo stesso mese blocca il pagamento in moneta. */
	const CHECKOUT_MINUTES = 30;

	/** Le tre scelte dell'associazione: impostazione => accesa di partenza. */
	const SWITCHES = array( 'coin_course_months' => 1, 'coin_refund_in_coins' => 1, 'coin_for_minors' => 1 );

	private static function db(): \wpdb {
		return Db::db();
	}

	public static function register(): void {
		add_action( 'asem_course_coin_lesson', array( __CLASS__, 'lesson_cancelled' ), 10, 5 );
		add_filter( 'asem_course_coin_lesson_back_in_coins', array( __CLASS__, 'refund_in_coins' ), 10, 0 );
		add_action( 'asem_registration_deleted', array( __CLASS__, 'registration_deleted' ), 4, 3 );
		add_action( 'asem_activity_deleting', array( __CLASS__, 'activity_deleted' ), 4, 2 ); // con dovuti e importi a favore ancora da leggere
		add_action( 'asem_activity_deleted', array( __CLASS__, 'activity_deleted' ), 4, 2 ); // un gratuito di prima non ha l'azione sopra: a quel punto non resta nulla da fare due volte
		add_filter( 'asem_reset_other_payments', array( __CLASS__, 'reset_lines' ), 10, 5 );
		add_action( 'asem_payment_item_already_paid', array( __CLASS__, 'online_after_coins' ), 10, 2 );
		add_filter( 'asem_pay_section_extra', array( __CLASS__, 'pay_section' ), 10, 2 );
		add_filter( 'asem_course_enrolled_extra', array( __CLASS__, 'enrolled_extra' ), 10, 4 );
		add_filter( 'asem_settings_defaults', array( __CLASS__, 'settings_defaults' ) );
		add_filter( 'asem_settings_clean', array( __CLASS__, 'settings_clean' ) );
	}

	public static function settings_defaults( array $d ): array {
		return $d + self::SWITCHES + array( CoinExpiry::SETTING => 0 ); // la moneta resta valida a fine anno sociale, di partenza
	}

	public static function settings_clean( array $clean ): array {
		foreach ( array_keys( self::SWITCHES ) as $k ) {
			$clean[ $k ] = empty( $clean[ $k ] ) ? 0 : 1;
		}
		$clean[ CoinExpiry::SETTING ] = empty( $clean[ CoinExpiry::SETTING ] ) ? 0 : 1;
		return $clean;
	}

	/** Una delle tre scelte (accesa se non è mai stata salvata). */
	private static function on( string $key ): bool {
		$v = Settings::get( $key );
		return null === $v ? true : ! empty( $v );
	}

	/** (a) Il mese di un corso si può pagare nella moneta? */
	public static function months_on(): bool {
		return self::on( 'coin_course_months' );
	}

	/** (b) Lezioni annullate e iscrizioni cancellate restituiscono la moneta? Spenta: si restituisce in euro dalla segreteria. */
	public static function refund_in_coins(): bool {
		return self::on( 'coin_refund_in_coins' );
	}

	/** (c) Il genitore può pagare in moneta per il figlio minorenne? */
	public static function minors_on(): bool {
		return self::on( 'coin_for_minors' );
	}

	/** Il gratuito sa tenere la moneta nei fondi (schema 86)? */
	private static function coin_funds(): bool {
		return method_exists( FundService::class, 'attribute_coins' ) && Plugin::schema_ready();
	}

	/** La quota del fondo in moneta per un mese: la stessa parte degli euro, in proporzione al costo in moneta. */
	public static function fund_coins_for( array $activity, int $cost, int $due_cents ): int {
		if ( $cost <= 0 || $due_cents <= 0 ) {
			return 0;
		}
		$share = FundShare::cents( (string) ( $activity['fund_mode'] ?? '' ), (int) ( $activity['fund_value'] ?? 0 ), $due_cents );
		return $share > 0 ? min( $cost, (int) round( $cost * $share / $due_cents ) ) : 0;
	}

	/** La riga di un mese pagato (null se non c'è). */
	public static function row( int $activity_id, int $person_id, string $month ): ?array {
		$r = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'course_credit_payments' ) . " WHERE activity_id = %d AND person_id = %d AND month = %s AND status = 'paid'", $activity_id, $person_id, $month ), ARRAY_A );
		return $r ?: null;
	}

	/** Quanta moneta costa quel mese a quella persona (0 = non si paga in moneta): lo stesso conto degli euro, in proporzione, intero al più vicino. */
	public static function price( array $activity, array $person, string $month ): int {
		$cp = (int) ( $activity['credit_price'] ?? 0 );
		if ( $cp <= 0 || ActivityKind::COURSE !== (string) $activity['kind'] ) {
			return 0;
		}
		$acts = Plugin::activities();
		$enr  = $acts->enrollment_row( (int) $activity['id'], (int) $person['id'] );
		$due  = $acts->course_month_fee( $activity, $person, $month );
		$base = $enr ? $acts->price_of( $activity, $enr, (string) $person['type'] ) : $acts->fee_for( $activity, (string) $person['type'] );
		if ( $due <= 0 || $base <= 0 ) {
			return 0;
		}
		return max( 1, (int) round( $cp * $due / $base ) ); // a lezioni il contributo è di una lezione: costo per lezione × lezioni; a mese in proporzione
	}

	/**
	 * Paga in moneta un mese di corso, per intero, dal saldo di chi paga. Saldo e mensilità nella stessa operazione: mai saldo negativo, mai due volte.
	 *
	 * @return int moneta spesa
	 * @throws \InvalidArgumentException
	 */
	public static function pay( int $activity_id, int $person_id, string $month, int $payer_id ): int {
		$a     = Plugin::activities()->get( $activity_id );
		$p     = Plugin::people()->get( $person_id );
		$payer = Plugin::people()->get( $payer_id );
		if ( ! $a || ! $p || ! $payer || ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			throw new \InvalidArgumentException( 'Mese del corso non trovato.' );
		}
		if ( ! self::months_on() ) {
			throw new \InvalidArgumentException( 'L\'associazione non accetta più il pagamento dei mesi dei corsi in ' . CoinName::plural() . ': si paga in euro.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! self::may_pay( $payer_id, $p, $activity_id, $month ) ) {
			throw new \InvalidArgumentException( 'Si paga in ' . CoinName::plural() . ' per sé, per un figlio minorenne (con la data di nascita in anagrafica) di cui si risulta genitore, per un proprio ospite o per il mese di un altro socio che si è iscritto e che si paga.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! MemberType::is_member( (string) $payer['type'] ) || ! Plugin::people()->is_active_member( $payer_id ) ) {
			throw new \InvalidArgumentException( CoinName::plural() . ': solo per i soci con la tessera valida.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		YearLock::assert_date_open( $month . '-01' );
		if ( self::checkout_open( $activity_id, $person_id, $month ) ) {
			throw new \InvalidArgumentException( 'Per questo mese c\'è un pagamento online appena aperto: finiscilo o aspetta ' . self::CHECKOUT_MINUTES . ' minuti prima di pagare in ' . CoinName::plural() . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$spent = 0;
		Plugin::ledger()->in_batch(
			function () use ( $a, $p, $payer_id, $month, &$spent ) {
				$db  = self::db();
				$aid = (int) $a['id'];
				$pid = (int) $p['id'];
				$db->get_var( $db->prepare( 'SELECT id FROM ' . Db::t( 'activities' ) . ' WHERE id = %d FOR UPDATE', $aid ) ); // come gli incassi: prima il corso, poi la persona
				$acts = Plugin::activities();
				if ( CourseMonths::applies( $a ) ) { // corso a lezioni: come il primo incasso in euro, il pagamento fissa le lezioni del mese (una lezione annullata dopo si restituisce)
					CourseMonths::fix( $a, $month, 'payment' );
				}
				$due  = $acts->course_month_fee( $a, $p, $month );
				$left = $acts->enrollment_left( $aid, $pid, $month );
				if ( null === $left || $due <= 0 ) {
					throw new \InvalidArgumentException( 'Per questo mese non c\'è nulla da pagare.' );
				}
				if ( $left < $due ) {
					throw new \InvalidArgumentException( 'Questo mese è già pagato in parte in euro: si completa in euro, non in ' . CoinName::plural() . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				$cost = self::price( $a, $p, $month );
				if ( $cost <= 0 ) {
					throw new \InvalidArgumentException( 'Questo corso non si paga in ' . CoinName::plural() . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				$old = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'course_credit_payments' ) . ' WHERE activity_id = %d AND person_id = %d AND month = %s FOR UPDATE', $aid, $pid, $month ), ARRAY_A );
				if ( $old && 'paid' === $old['status'] ) {
					throw new \InvalidArgumentException( 'Questo mese è già pagato in ' . CoinName::plural() . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
				if ( $old && self::eur_pending( $old ) > 0 ) {
					throw new \InvalidArgumentException( 'Per questo mese la segreteria deve ancora restituire in euro un pagamento precedente: prima si registra la restituzione.' );
				}
				$entry = Credits::spend( $payer_id, $cost, $a['name'] . ' — ' . $month, 'course_month', $aid ); // saldo controllato sotto blocco: mai sotto zero
				$row   = array( 'activity_id' => $aid, 'person_id' => $pid, 'payer_id' => $payer_id, 'month' => $month, 'credits' => $cost, 'cents' => $due, 'status' => 'paid', 'entry_id' => $entry, 'fund_entry' => 0, 'fund_cents' => 0, 'created_at' => Db::now(), 'created_by' => get_current_user_id() ?: null );
				if ( self::coin_funds() ) {
					$row += array( 'fund_coins' => 0, 'eur_due' => 0, 'eur_tx' => 0 );
				}
				if ( $old ) {
					$db->update( Db::t( 'course_credit_payments' ), $row, array( 'id' => (int) $old['id'] ) );
					$rid = (int) $old['id'];
				} else {
					$db->insert( Db::t( 'course_credit_payments' ), $row );
					$rid = (int) $db->insert_id;
				}
				$fe   = 0;
				$note = 'Mensilità di «' . $a['name'] . '» pagata in ' . CoinName::plural();
				if ( self::coin_funds() ) { // la quota dell'istruttore si accantona nella moneta, non in euro
					$fk = Plugin::funds()->attribute_coins( $a, self::fund_coins_for( $a, $cost, $due ), Db::today(), $note, $fe );
					$db->update( Db::t( 'course_credit_payments' ), array( 'fund_entry' => $fe, 'fund_cents' => 0, 'fund_coins' => $fk ), array( 'id' => $rid ) );
				} else {
					$fc = Plugin::funds()->attribute_credits( $a, $due, Db::today(), $note, $fe );
					$db->update( Db::t( 'course_credit_payments' ), array( 'fund_entry' => $fe, 'fund_cents' => $fc ), array( 'id' => $rid ) );
				}
				RequestMemo::forget();
				$spent = $cost;
				Audit::log( 'course.paid_in_coins', 'activity', $aid, array( 'person_id' => $pid, 'payer_id' => $payer_id, 'month' => $month, 'coins' => $cost, 'cents' => $due ) );
			}
		);
		if ( $spent > 0 ) {
			$who = $payer_id !== $person_id ? ' per ' . ActivityService::participant_name( $p, $payer_id ) : ''; // un altro socio adulto solo con la tessera
			self::tell( $payer_id, 'p:' . $activity_id . ':' . $person_id . ':' . $month . ':' . time(), 'Mese pagato in ' . CoinName::plural() . ': ' . $a['name'], 'il mese ' . self::month_text( $month ) . ' di «' . $a['name'] . '»' . $who . ' è pagato con ' . CoinName::n( $spent ) . '. Ti restano ' . CoinName::n( Credits::balance( $payer_id ) ) . '.' );
		}
		return $spent;
	}

	/** Figlio minorenne oggi (data di nascita obbligatoria, qualunque sia l'impostazione del tutore) e collegato al genitore in anagrafica. */
	/**
	 * Chi può pagare in moneta quel mese per quella persona: sé stessi, il genitore di un figlio minorenne, chi ospita un proprio ospite e il socio che paga il mese
	 * di un altro socio iscritto da lui (decisione del titolare 26/11/2026: solo i mesi di cui è il pagante, cioè il primo).
	 */
	private static function may_pay( int $payer_id, array $p, int $activity_id, string $month ): bool {
		if ( $payer_id === (int) $p['id'] || self::minor_child_of( $payer_id, $p ) ) {
			return true;
		}
		if ( MemberType::GUEST === (string) $p['type'] && (int) ( $p['host_person_id'] ?? 0 ) === $payer_id ) {
			return true;
		}
		$e = Plugin::activities()->enrollment_row( $activity_id, (int) $p['id'] );
		return $e && self::payer_of( $e, $month ) === $payer_id;
	}

	/** Il gratuito sa chi paga i mesi di un altro socio iscritto da un socio (schema 84) e le voci online portano il pagante? */
	private static function knows_payers(): bool {
		return method_exists( ActivityService::class, 'month_payer' ) && ActivityService::others_allowed();
	}

	/** Chi paga quel mese al posto della persona (0 = lei stessa, o un gratuito che non lo sa). */
	private static function payer_of( array $enrollment, string $month ): int {
		return self::knows_payers() ? ActivityService::month_payer( $enrollment, $month ) : 0;
	}

	private static function minor_child_of( int $payer_id, array $child ): bool {
		if ( ! self::minors_on() ) {
			return false; // l'associazione ha spento il pagamento in moneta per i figli: il genitore paga in euro
		}
		return Age::is_minor( (string) ( $child['birth_date'] ?? '' ), Db::today() ) && Guardians::is_guardian_of( $payer_id, (int) $child['id'] );
	}

	/** Avviso a chi ha speso la moneta (il genitore, se ha pagato per il figlio). */
	private static function tell( int $payer_id, string $ref, string $subject, string $body ): void {
		$who = Plugin::people()->get( $payer_id );
		if ( $who ) {
			Reminders::notify( $who, 'course_coin', substr( $ref, 0, 60 ), $subject, $body );
		}
	}

	private static function month_text( string $month ): string {
		return substr( $month, 5, 2 ) . '/' . substr( $month, 0, 4 );
	}

	/** C'è un pagamento online aperto da poco con questo mese? */
	public static function checkout_open( int $activity_id, int $person_id, string $month ): bool {
		$key = 'm:' . $activity_id . ':' . $person_id . ':' . $month;
		return (int) self::db()->get_var( self::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'payments' ) . " WHERE status IN ('created','pending') AND created_at >= %s AND items LIKE %s", gmdate( 'Y-m-d H:i:s', strtotime( Db::now() ) - self::CHECKOUT_MINUTES * MINUTE_IN_SECONDS ), '%' . self::db()->esc_like( '"' . $key . '"' ) . '%' ) ) > 0;
	}

	/**
	 * Lezione annullata in un mese pagato in moneta: torna la moneta di quella lezione, e la quota dell'istruttore (euro o moneta) esce dal fondo in
	 * proporzione. Con la restituzione in moneta spenta il mese resta pagato per intero: la lezione esce dal dovuto e la differenza resta a favore in
	 * euro, come per chi ha pagato in euro (la segreteria la restituisce o si scala dal rinnovo).
	 */
	public static function lesson_cancelled( $activity_id, $person_id, $month, $price, $date = '' ): void {
		$r = self::row( (int) $activity_id, (int) $person_id, (string) $month );
		if ( ! $r || (int) $r['cents'] <= 0 ) {
			return;
		}
		$coins = self::refund_in_coins();
		$price = min( (int) $price, (int) $r['cents'] );
		$back  = $coins ? min( (int) $r['credits'], (int) round( (int) $r['credits'] * $price / (int) $r['cents'] ) ) : 0;
		$fund  = (int) floor( (int) $r['fund_cents'] * $price / (int) $r['cents'] );
		$fk    = (int) floor( (int) ( $r['fund_coins'] ?? 0 ) * $price / (int) $r['cents'] );
		$upd   = array( 'fund_cents' => (int) $r['fund_cents'] - $fund );
		if ( isset( $r['fund_coins'] ) ) {
			$upd['fund_coins'] = (int) $r['fund_coins'] - $fk;
		}
		if ( $coins ) {
			$upd['credits'] = (int) $r['credits'] - $back;
			$upd['cents']   = (int) $r['cents'] - $price;
		}
		self::db()->update( Db::t( 'course_credit_payments' ), $upd, array( 'id' => (int) $r['id'] ) );
		if ( $back > 0 ) {
			Credits::refund( (int) $r['payer_id'], $back, 'Lezione annullata del corso (' . $r['month'] . ')', 'course_month', (int) $r['activity_id'] );
			$a = Plugin::activities()->get( (int) $r['activity_id'] );
			if ( $a ) {
				$day = '' !== (string) $date ? ' del ' . ( new \DateTimeImmutable( (string) $date ) )->format( 'd/m/Y' ) : '';
				self::tell( (int) $r['payer_id'], 'l:' . (int) $r['activity_id'] . ':' . (int) $r['person_id'] . ':' . ( '' !== (string) $date ? (string) $date : $r['month'] . ':' . time() ), 'Lezione annullata: ' . $a['name'], 'la lezione di «' . $a['name'] . '»' . $day . ' è annullata. Il mese era pagato in ' . CoinName::plural() . ': ti tornano ' . CoinName::n( $back ) . '.' );
			}
		}
		$note = 'Annullo dell\'accantonamento: lezione annullata (mese pagato in ' . CoinName::plural() . ')';
		if ( $fund > 0 && (int) $r['fund_entry'] ) {
			Plugin::funds()->take_back( self::fund_of( $r ), $fund, Db::today(), $note );
		}
		if ( $fk > 0 && (int) $r['fund_entry'] && self::coin_funds() ) {
			Plugin::funds()->take_back_coins( self::fund_of( $r ), $fk, Db::today(), $note );
		}
		RequestMemo::forget();
	}

	/** Il fondo in cui è accantonata la quota di un mese pagato in moneta. */
	private static function fund_of( array $r ): int {
		return (int) self::db()->get_var( self::db()->prepare( 'SELECT fund_id FROM ' . Db::t( 'fund_entries' ) . ' WHERE id = %d', (int) $r['fund_entry'] ) );
	}

	/**
	 * Di un mese pagato in moneta, quanto in euro è già uscito come importo a favore delle sue lezioni annullate (restituito, scalato dal rinnovo o
	 * chiuso come contributo): non si restituisce una seconda volta.
	 */
	private static function eur_already( array $r ): int {
		$db = self::db();
		$c  = Db::t( 'course_credits' );
		$u  = Db::t( 'course_credit_uses' );
		$a  = (int) $db->get_var( $db->prepare( "SELECT COALESCE(SUM(refunded_cents + expired_cents),0) FROM $c WHERE activity_id = %d AND person_id = %d AND month = %s", (int) $r['activity_id'], (int) $r['person_id'], (string) $r['month'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle interne
		$b  = (int) $db->get_var( $db->prepare( "SELECT COALESCE(SUM(u.cents),0) FROM $u u JOIN $c c ON c.id = u.credit_id WHERE c.activity_id = %d AND c.person_id = %d AND c.month = %s", (int) $r['activity_id'], (int) $r['person_id'], (string) $r['month'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelle interne
		return $a + $b;
	}

	/** Euro ancora da restituire dalla segreteria per un mese pagato in moneta (restituzione in moneta spenta). */
	public static function eur_pending( array $r ): int {
		return isset( $r['eur_due'] ) && 0 === (int) ( $r['eur_tx'] ?? 0 ) ? max( 0, (int) $r['eur_due'] ) : 0;
	}

	/**
	 * Iscrizione cancellata: come per gli euro, i mesi con almeno una lezione già tenuta restano pagati; la moneta degli altri torna a chi l'ha spesa
	 * e la quota dell'istruttore di quei mesi esce dal fondo. La scelta sulle somme (restituire o annullare) non cambia l'esito per la moneta.
	 * Con la restituzione in moneta spenta la moneta non torna: il valore in euro di quei mesi resta da restituire dalla segreteria.
	 */
	public static function registration_deleted( $activity_id, $person_id, $mode = ActivityReset::REFUND ): void {
		self::settle( self::paid_rows( (int) $activity_id, (int) $person_id ), false, (string) $mode, 'Iscrizione cancellata' );
	}

	/**
	 * Corso eliminato: mesi non cominciati, tutta la moneta; mesi in corso, la parte delle lezioni non tenute (importo a favore), con qualunque scelta,
	 * senza ridare la lezione annullata già tornata in moneta o già restituita in euro ({@see unused_cents()}). Gira prima che il corso cancelli
	 * lezioni fissate, dovuti e importi a favore («asem_activity_deleting»); con un gratuito di prima, all'eliminazione.
	 * Qui torna sempre la moneta, anche con la restituzione in moneta spenta: senza il corso non resta una riga da restituire in euro. Per lo stesso
	 * motivo i mesi rimasti da restituire in euro e non ancora restituiti tornano in moneta.
	 */
	public static function activity_deleted( $activity_id, $mode = ActivityReset::REFUND ): void {
		self::settle( self::paid_rows( (int) $activity_id, 0 ), true, (string) $mode, 'Corso eliminato' );
		foreach ( self::pending_eur( (int) $activity_id ) as $r ) {
			if ( (int) $r['credits'] > 0 ) {
				Credits::refund( (int) $r['payer_id'], (int) $r['credits'], 'Corso eliminato (' . $r['month'] . ')', 'course_month', (int) $r['activity_id'] );
				self::tell( (int) $r['payer_id'], 'r:' . (int) $r['id'] . ':' . time(), 'Corso eliminato: ' . (string) $r['activity_name'], 'per «' . $r['activity_name'] . '», mese ' . self::month_text( (string) $r['month'] ) . ', ti tornano ' . CoinName::n( (int) $r['credits'] ) . ' (corso eliminato) al posto della restituzione in euro.' );
			}
		}
		self::db()->delete( Db::t( 'course_credit_payments' ), array( 'activity_id' => (int) $activity_id ) ); // il corso non c'è più: le righe non restano appese
	}

	/** Mesi pagati in moneta che la segreteria deve restituire in euro (di un corso, o di tutti con 0). @return array[] riga + activity_name, nomi della persona e di chi ha pagato */
	public static function pending_eur( int $activity_id = 0 ): array {
		if ( ! self::coin_funds() ) {
			return array();
		}
		$db  = self::db();
		$sql = 'SELECT c.*, a.name AS activity_name, p.first_name, p.last_name, y.first_name AS payer_first, y.last_name AS payer_last FROM ' . Db::t( 'course_credit_payments' ) . ' c JOIN ' . Db::t( 'activities' ) . ' a ON a.id = c.activity_id LEFT JOIN ' . Db::t( 'people' ) . ' p ON p.id = c.person_id LEFT JOIN ' . Db::t( 'people' ) . ' y ON y.id = c.payer_id WHERE c.eur_due > 0 AND c.eur_tx = 0';
		return ( $activity_id ? $db->get_results( $db->prepare( $sql . ' AND c.activity_id = %d ORDER BY c.month, c.id', $activity_id ), ARRAY_A ) : $db->get_results( $sql . ' ORDER BY c.month, c.id LIMIT 200', ARRAY_A ) ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tabelle interne
	}

	/**
	 * La segreteria restituisce in euro un mese pagato in moneta: l'uscita entra in prima nota («Restituzione quote») sul conto e alla data scelti.
	 *
	 * @return int centesimi restituiti
	 * @throws \InvalidArgumentException
	 */
	public static function refund_eur( int $id, int $account_id, string $method, string $date ): int {
		$x = 0;
		Plugin::ledger()->in_batch(
			function () use ( $id, $account_id, $method, $date, &$x ) {
				$db = self::db();
				$r  = $db->get_row( $db->prepare( 'SELECT * FROM ' . Db::t( 'course_credit_payments' ) . ' WHERE id = %d FOR UPDATE', $id ), ARRAY_A );
				$x  = $r ? self::eur_pending( $r ) : 0;
				if ( $x <= 0 ) {
					throw new \InvalidArgumentException( 'Per questo mese non resta niente da restituire in euro.' );
				}
				$a  = Plugin::activities()->get( (int) $r['activity_id'] );
				$p  = Plugin::people()->get( (int) $r['person_id'] );
				$rv = method_exists( ActivityReset::class, 'reversal_args' ) // storno dell'entrata (gratuito dalla 1.3.44); con un gratuito più vecchio la voce «Restituzione quote» di prima
					? ActivityReset::reversal_args( (int) $r['activity_id'], (int) $r['payer_id'], (string) $r['month'] )
					: array( 'category_id' => ActivityReset::refund_category_id() );
				$tx = Plugin::ledger()->record_expense(
					$rv + array(
						'date' => $date, 'account_id' => $account_id, 'method' => $method, 'amount_cents' => $x, 'activity_id' => (int) $r['activity_id'], 'person_id' => (int) $r['payer_id'],
						'description' => mb_substr( ( isset( $rv['reversal'] ) ? 'Storno: mese ' : 'Restituzione: mese ' ) . self::month_text( (string) $r['month'] ) . ' di ' . ( $a ? $a['name'] : 'corso' ) . ' pagato in ' . CoinName::plural() . ( $p ? ' (' . trim( $p['first_name'] . ' ' . $p['last_name'] ) . ')' : '' ), 0, 255 ),
					)
				);
				$db->update( Db::t( 'course_credit_payments' ), array( 'eur_tx' => (int) $tx ), array( 'id' => $id ) );
				Audit::log( 'course.coins_refunded_eur', 'activity', (int) $r['activity_id'], array( 'person_id' => (int) $r['person_id'], 'payer_id' => (int) $r['payer_id'], 'month' => $r['month'], 'cents' => $x, 'tx' => (int) $tx ) );
			}
		);
		return $x;
	}

	/** Mesi pagati in moneta di un corso (di una persona, se $person_id). @return array[] */
	private static function paid_rows( int $activity_id, int $person_id ): array {
		$sql  = 'SELECT * FROM ' . Db::t( 'course_credit_payments' ) . " WHERE activity_id = %d AND status = 'paid'";
		$args = array( $activity_id );
		if ( $person_id ) {
			$sql   .= ' AND person_id = %d';
			$args[] = $person_id;
		}
		return self::db()->get_results( self::db()->prepare( $sql . ' ORDER BY month', $args ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- segnaposto generati qui
	}

	/**
	 * Quanto torna di ogni mese, con la regola degli incassi in euro ({@see ActivityReset::is_fruited()} e {@see ActivityReset::refund_cents()}).
	 *
	 * @return array[] row, back_cents (valore in euro che torna), back (moneta che torna), fund (quota del fondo in euro da togliere), fund_coins (quota
	 *                 del fondo in moneta da togliere), full
	 */
	/**
	 * Corso eliminato, mese pagato in moneta e già cominciato: il valore in euro delle lezioni non tenute, contando una volta sola la lezione annullata.
	 * Corso a lezioni: la quota non goduta si calcola sul dovuto del mese com'era al pagamento (tutte le lezioni fissate), poi si tolgono la moneta già
	 * tornata per le lezioni annullate (con la restituzione in moneta accesa «cents» del mese è già sceso) e gli importi a favore in euro di quel mese già
	 * restituiti, scalati o chiusi (restituzione in moneta spenta), come per la cancellazione della singola iscrizione.
	 */
	private static function unused_cents( array $a, array $r, array $m, array $ctx ): int {
		$cents = (int) $r['cents'];
		if ( ! CourseMonths::applies( $a ) ) {
			return min( $cents, ActivityReset::refund_cents( $m, $ctx ) );
		}
		$due  = self::db()->get_var( self::db()->prepare( 'SELECT due_cents FROM ' . Db::t( 'course_month_dues' ) . ' WHERE activity_id = %d AND person_id = %d AND month = %s', (int) $r['activity_id'], (int) $r['person_id'], (string) $r['month'] ) );
		$orig = null === $due ? $cents : max( $cents, (int) $due ); // il mese pagato per intero, prima delle lezioni annullate tornate in moneta
		$back = $orig - $cents; // lezioni annullate già tornate in moneta
		$part = ActivityReset::refund_cents( array( 'amount_cents' => $orig ) + $m, $ctx ) - $back - self::eur_already( $r );
		return max( 0, min( $cents, $part ) );
	}

	private static function plan( array $rows, bool $whole, string $mode ): array {
		if ( ! $rows ) {
			return array();
		}
		$a   = Plugin::activities()->get( (int) $rows[0]['activity_id'] );
		$ctx = $a ? ActivityReset::fruit_context( $a ) : null;
		$out = array();
		foreach ( $rows as $r ) {
			$cents = (int) $r['cents'];
			$m     = array( 'amount_cents' => $cents, 'competence_month' => (string) $r['month'], 'session_id' => 0, 'person_id' => (int) $r['person_id'], 'description' => '' );
			if ( null === $ctx || $cents <= 0 ) {
				$bc = $cents;
			} elseif ( ! ActivityReset::is_fruited( $m, $ctx ) ) {
				$bc = $cents; // mese non ancora cominciato: torna tutto
			} else {
				$bc = $whole ? self::unused_cents( $a, $r, $m, $ctx ) : 0; // corso eliminato: la parte non goduta (importo a favore) torna con qualunque scelta
			}
			$full  = $cents <= 0 || $bc >= $cents;
			$out[] = array(
				'row'        => $r,
				'back_cents' => $bc,
				'back'       => $full ? (int) $r['credits'] : (int) round( (int) $r['credits'] * $bc / $cents ),
				'fund'       => $full ? (int) $r['fund_cents'] : (int) floor( (int) $r['fund_cents'] * $bc / max( 1, $cents ) ),
				'fund_coins' => $full ? (int) ( $r['fund_coins'] ?? 0 ) : (int) floor( (int) ( $r['fund_coins'] ?? 0 ) * $bc / max( 1, $cents ) ),
				'full'       => $full,
			);
		}
		return $out;
	}

	/** @throws \InvalidArgumentException se una quota del fondo da togliere è in un anno fiscale chiuso */
	private static function settle( array $rows, bool $whole, string $mode, string $why ): void {
		$plan = array_filter(
			self::plan( $rows, $whole, $mode ),
			function ( $x ) {
				return $x['back_cents'] > 0 || $x['back'] > 0;
			}
		);
		foreach ( $plan as $x ) {
			if ( ! $whole && ( $x['fund'] > 0 || $x['fund_coins'] > 0 ) && (int) $x['row']['fund_entry'] ) {
				$d = (string) self::db()->get_var( self::db()->prepare( 'SELECT entry_date FROM ' . Db::t( 'fund_entries' ) . ' WHERE id = %d', (int) $x['row']['fund_entry'] ) );
				if ( '' !== $d ) {
					YearLock::assert_date_open( $d );
				}
			}
		}
		$coins = $whole || ! self::coin_funds() || self::refund_in_coins(); // eliminando il corso torna sempre la moneta (vedi activity_deleted)
		foreach ( $plan as $x ) {
			$r = $x['row'];
			$a = Plugin::activities()->get( (int) $r['activity_id'] );
			$w = $a ? 'per «' . $a['name'] . '», mese ' . self::month_text( (string) $r['month'] ) . ', ' : 'per il mese ' . self::month_text( (string) $r['month'] ) . ' ';
			if ( $coins && $x['back'] > 0 ) {
				Credits::refund( (int) $r['payer_id'], $x['back'], $why . ' (' . $r['month'] . ')', 'course_month', (int) $r['activity_id'] );
				self::tell( (int) $r['payer_id'], 'r:' . (int) $r['id'] . ':' . time(), $why . ': ' . ( $a ? $a['name'] : CoinName::plural() ), $w . 'ti tornano ' . CoinName::n( $x['back'] ) . ' (' . mb_strtolower( $why ) . ').' );
			} elseif ( ! $coins ) { // la moneta non torna: la segreteria restituisce il valore in euro, meno quanto di quel mese è già stato restituito o scalato
				$x['back_cents'] = max( 0, $x['back_cents'] - self::eur_already( $r ) );
				if ( $x['back_cents'] > 0 ) {
					self::tell( (int) $r['payer_id'], 'r:' . (int) $r['id'] . ':' . time(), $why . ': ' . ( $a ? $a['name'] : CoinName::plural() ), $w . 'pagato in ' . CoinName::plural() . ': la moneta non torna sul saldo, ti verranno restituiti ' . Money::format( $x['back_cents'] ) . ' (' . mb_strtolower( $why ) . '). La segreteria ti contatterà.' );
				}
			}
			if ( ! $whole && (int) $r['fund_entry'] && ( $x['fund'] > 0 || $x['fund_coins'] > 0 ) ) { // corso eliminato: le quote del fondo del corso cadono tutte con l'eliminazione
				$note = 'Annullo dell\'accantonamento: ' . mb_strtolower( $why ) . ' (mese pagato in ' . CoinName::plural() . ')';
				if ( $x['full'] ) {
					self::db()->delete( Db::t( 'fund_entries' ), array( 'id' => (int) $r['fund_entry'] ) );
				} else {
					if ( $x['fund'] > 0 ) {
						Plugin::funds()->take_back( self::fund_of( $r ), $x['fund'], Db::today(), $note );
					}
					if ( $x['fund_coins'] > 0 && self::coin_funds() ) {
						Plugin::funds()->take_back_coins( self::fund_of( $r ), $x['fund_coins'], Db::today(), $note );
					}
				}
			}
			if ( $x['full'] ) {
				$upd = array( 'status' => 'refunded', 'refunded_at' => Db::now() );
				if ( ! $coins ) {
					$upd['eur_due'] = $x['back_cents']; // la moneta spesa resta scritta in «credits»
				}
			} else {
				$upd = array( 'credits' => (int) $r['credits'] - $x['back'], 'cents' => (int) $r['cents'] - $x['back_cents'], 'fund_cents' => (int) $r['fund_cents'] - $x['fund'] );
				if ( isset( $r['fund_coins'] ) ) {
					$upd['fund_coins'] = (int) $r['fund_coins'] - $x['fund_coins'];
				}
			}
			self::db()->update( Db::t( 'course_credit_payments' ), $upd, array( 'id' => (int) $r['id'] ) );
		}
		RequestMemo::forget();
	}

	/** Le frasi per le pagine di eliminazione (iscrizione o corso): cosa succede ai mesi pagati in moneta. @return string[] */
	public static function reset_lines( $lines, $activity_id, $person_id, $session_id, $mode ): array {
		$lines = (array) $lines;
		if ( (int) $session_id ) {
			return $lines;
		}
		$rows = self::paid_rows( (int) $activity_id, (int) $person_id );
		if ( ! $rows ) {
			return $lines;
		}
		$n    = count( $rows );
		$tot  = (int) array_sum( array_column( $rows, 'credits' ) );
		$head = ( 1 === $n ? '1 mese pagato' : $n . ' mesi pagati' ) . ' in ' . CoinName::plural() . ' (' . CoinName::n( $tot ) . ').';
		$back = function ( string $m, bool $whole ) use ( $rows ): int {
			return (int) array_sum( array_column( self::plan( $rows, $whole, $m ), 'back' ) );
		};
		if ( (int) $person_id && self::coin_funds() && ! self::refund_in_coins() ) {
			$e       = (int) array_sum( array_column( self::plan( $rows, false, ActivityReset::REFUND ), 'back_cents' ) );
			$lines[] = $head . ' I mesi con lezioni già tenute restano pagati; ' . ( $e > 0 ? 'per gli altri la moneta non torna: la segreteria restituisce in euro ' . Money::format( $e ) . ', dalla pagina ' . CoinName::plural() . ', con qualunque scelta sulle somme.' : 'non torna niente.' );
			return $lines;
		}
		if ( (int) $person_id ) {
			$b       = $back( ActivityReset::REFUND, false );
			$lines[] = $head . ' I mesi con lezioni già tenute restano pagati; ' . ( $b > 0 ? 'per gli altri tornano ' . CoinName::n( $b ) . ' a chi li ha spesi, con qualunque scelta sulle somme.' : 'non torna niente.' );
			return $lines;
		}
		$r = $back( ActivityReset::REFUND, true );
		$v = $back( ActivityReset::VOID, true );
		if ( ActivityReset::REFUND === $mode ) {
			$lines[] = $head . ' Con «Restituisci» tornano ' . CoinName::n( $r ) . ' a chi li ha spesi: i mesi non cominciati e le lezioni non tenute dei mesi in corso.';
		} elseif ( ActivityReset::VOID === $mode ) {
			$lines[] = $head . ' Con «Annulla» tornano ' . CoinName::n( $v ) . ' a chi li ha spesi: i mesi non cominciati e le lezioni non tenute dei mesi in corso (gli importi a favore si restituiscono comunque).';
		} else {
			$lines[] = $head . ' Con «Restituisci» o con «Annulla» tornano ' . CoinName::n( $r ) . ' a chi li ha spesi: i mesi non cominciati e le lezioni non tenute dei mesi in corso.';
		}
		return $lines;
	}

	/** Pagamento online arrivato per un mese già pagato in moneta: la segreteria lo trova «da controllare»; qui si avvisa chi ha pagato online. */
	public static function online_after_coins( $payment, $items ): void {
		try {
			foreach ( (array) $items as $i ) {
				if ( PaymentItems::COURSE_MONTH !== (string) ( $i['type'] ?? '' ) ) {
					continue;
				}
				$r = self::row( (int) $i['activity_id'], (int) $i['person_id'], (string) $i['month'] );
				$a = $r ? Plugin::activities()->get( (int) $r['activity_id'] ) : null;
				if ( ! $r || ! $a ) {
					continue;
				}
				$to = (int) ( $payment['payer_person_id'] ?? 0 );
				self::tell( $to ? $to : (int) $r['payer_id'], 'o:' . (int) ( $payment['id'] ?? 0 ) . ':' . (int) $r['id'], 'Mese già pagato: ' . $a['name'], 'il mese ' . self::month_text( (string) $r['month'] ) . ' di «' . $a['name'] . '» era già pagato in ' . CoinName::plural() . ', ma è arrivato anche il pagamento online di ' . Money::format( (int) ( $i['amount_cents'] ?? 0 ) ) . '. Il mese resta pagato una volta sola: la segreteria controlla il pagamento e ti contatta per restituire gli euro.' );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // l'avviso non deve mai fermare la registrazione dell'incasso: il pagamento è già «da controllare»
		}
	}

	// ---------- Area soci e pannello ----------

	/** I mesi pagabili in moneta per il socio e i suoi figli minori. @return array[] activity, person, month, cost, due */
	public static function payable( array $actor ): array {
		$out = array();
		if ( ! MemberType::is_member( (string) $actor['type'] ) || ! self::months_on() ) {
			return $out;
		}
		$aid    = (int) $actor['id'];
		$people = array( $aid => $actor );
		foreach ( Guardians::dependents_of( $aid ) as $kid ) {
			if ( self::minor_child_of( $aid, $kid ) ) {
				$people[ (int) $kid['id'] ] = $kid; // solo i figli minorenni: da maggiorenni pagano da sé
			}
		}
		foreach ( Plugin::people()->guests_of( $aid ) as $g ) { // i propri ospiti
			$people[ (int) $g['id'] ] = $g;
		}
		$others = self::knows_payers() ? Plugin::activities()->enrollments_paid_by( $aid ) : array();
		foreach ( $others as $e ) { // altri soci iscritti da lui: solo i mesi che paga lui
			$o = Plugin::people()->get( (int) $e['person_id'] );
			if ( $o ) {
				$people[ (int) $o['id'] ] = $o;
			}
		}
		foreach ( $people as $p ) {
			foreach ( Plugin::activities()->status_for_person( (int) $p['id'] ) as $s ) {
				$a = Plugin::activities()->get( (int) $s['enrollment']['activity_id'] );
				if ( ! $a || (int) ( $a['credit_price'] ?? 0 ) <= 0 ) {
					continue;
				}
				foreach ( $s['summary']['unpaid_months'] as $m ) {
					if ( ! self::may_pay( $aid, $p, (int) $a['id'], (string) $m['month'] ) ) {
						continue; // mese di un altro socio che non paga lui, o suo mese pagato da chi l'ha iscritto
					}
					$by = self::payer_of( $s['enrollment'], (string) $m['month'] );
					if ( $by && $by !== $aid ) {
						continue;
					}
					$due = Plugin::activities()->course_month_fee( $a, $p, (string) $m['month'] );
					if ( (int) $m['paid'] > 0 || (int) $m['missing'] < $due ) {
						continue; // già pagato in parte: si completa in euro
					}
					$out[] = array( 'activity' => $a, 'person' => $p, 'month' => (string) $m['month'], 'cost' => self::price( $a, $p, (string) $m['month'] ), 'due' => $due );
				}
			}
		}
		return $out;
	}

	/** Nella sezione Pagamenti dell'area soci: un pulsante per ogni mese pagabile in moneta. */
	public static function pay_section( $html, $p ): string {
		if ( ! Edition::has( 'credits' ) || ! is_array( $p ) ) {
			return (string) $html;
		}
		$rows = array_filter( self::payable( $p ), function ( $x ) {
			return $x['cost'] > 0;
		} );
		if ( ! $rows ) {
			return (string) $html;
		}
		$bal = Credits::balance( (int) $p['id'] );
		$out = '<div class="asemf-coins"><h4>' . esc_html( 'Oppure paga in ' . CoinName::plural() ) . '</h4><p class="asemf-small asemf-muted">' . esc_html( 'Saldo: ' . CoinName::n( $bal ) . '. Si paga il mese per intero, o in euro o in ' . CoinName::plural() . '.' ) . '</p><ul class="asemf-list">';
		foreach ( $rows as $x ) {
			$ok   = $bal >= $x['cost'];
			$out .= '<li><div><strong>' . esc_html( $x['activity']['name'] . ' — ' . Admin\Ui::month( (string) $x['month'] ) ) . '</strong><div class="asemf-small">' . esc_html( ActivityService::participant_name( $x['person'], (int) $p['id'] ) . ' · ' . Money::format( (int) $x['due'] ) ) . '</div></div>'
				. ( $ok ? Frontend\Views::form( 'asem_front_course_coins', Frontend\Views::hidden( 'activity_id', (int) $x['activity']['id'] ) . Frontend\Views::hidden( 'person_id', (int) $x['person']['id'] ) . Frontend\Views::hidden( 'month', $x['month'] ), 'Paga ' . CoinName::n( (int) $x['cost'] ), false, 'asemf-inline' ) : '<span class="asemf-small asemf-muted">' . esc_html( 'Servono ' . CoinName::n( (int) $x['cost'] ) . ', saldo ' . $bal ) . '</span>' ) . '</li>';
		}
		return (string) $html . $out . '</ul></div>';
	}


	/** Nella scheda del corso, per chi ha il permesso Incassi: pagare il mese in moneta dal saldo del socio. */
	public static function enrolled_extra( $html, $activity, $enrollment, $summary ): string {
		if ( ! Edition::has( 'credits' ) || ! self::months_on() || (int) ( $activity['credit_price'] ?? 0 ) <= 0 || ! Employees::can( EmployeeRules::COLLECT ) || empty( $summary['unpaid_months'] ) ) {
			return (string) $html;
		}
		$p = Plugin::people()->get( (int) $enrollment['person_id'] );
		if ( ! $p || ! MemberType::is_member( (string) $p['type'] ) ) {
			return (string) $html;
		}
		$m    = (string) $summary['unpaid_months'][0]['month'];
		$cost = self::price( $activity, $p, $m );
		if ( $cost <= 0 || (int) $summary['unpaid_months'][0]['paid'] > 0 ) {
			return (string) $html;
		}
		$bal = Credits::balance( (int) $p['id'] );
		if ( $bal < $cost ) { // come nel gestionale: il pulsante c'è ma è spento, e dice perché
			return (string) $html . ' <button type="button" class="button button-small" disabled>' . esc_html( 'Paga ' . Admin\Ui::month( $m ) . ' con ' . CoinName::n( $cost ) . ' — Saldo insufficiente (' . CoinName::n( $bal ) . ')' ) . '</button>';
		}
		return (string) $html . ' <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="asem-inline">' . wp_nonce_field( 'asem_course_coins', '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="asem_course_coins"><input type="hidden" name="activity_id" value="' . (int) $activity['id'] . '"><input type="hidden" name="person_id" value="' . (int) $p['id'] . '"><input type="hidden" name="month" value="' . esc_attr( $m ) . '">'
			. '<button class="button button-small">' . esc_html( 'Paga ' . Admin\Ui::month( $m ) . ' con ' . CoinName::n( $cost ) . ' (saldo ' . CoinName::n( Credits::balance( (int) $p['id'] ) ) . ')' ) . '</button></form>';
	}

	/**
	 * Regolamento della moneta (bozza): un testo da copiare e adattare, con il nome scelto dall'associazione e le sue tre scelte. Non si pubblica da solo.
	 *
	 * @param array<string,bool>|null $choices months, refund, minors (null = le impostazioni di adesso)
	 */
	public static function rules_draft( ?array $choices = null ): string {
		$c = null === $choices ? array( 'months' => self::months_on(), 'refund' => self::refund_in_coins(), 'minors' => self::minors_on() ) : $choices + array( 'months' => true, 'refund' => true, 'minors' => true );
		$m = CoinName::plural();
		$t = array(
			'Regolamento ' . $m . ' (bozza da adattare)',
			'',
			'1. Che cosa sono. ' . $m . ' è la moneta interna dell\'associazione. Si acquistano a pacchetti dall\'area soci o in segreteria; quanto si versa è un contributo per le attività dell\'associazione. ' . $m . ' non sono denaro: i soci non possono convertirli in euro né cederli ad altri.',
			'2. Chi li usa. Solo i soci con la tessera valida.',
			'3. Dove si spendono. Nelle attività e nelle risorse che li accettano, al costo indicato.',
		);
		if ( ! empty( $c['months'] ) ) {
			$t[] = '4. Corsi. Il mese di un corso che indica un costo in ' . $m . ' si può pagare in ' . $m . ', per intero: un mese non si paga in parte in euro e in parte in ' . $m . '.';
			$t[] = '5. Figli minorenni. ' . ( ! empty( $c['minors'] ) ? 'Il genitore o tutore socio può pagare in ' . $m . ' i mesi del figlio minorenne.' : 'Ognuno paga in ' . $m . ' solo per sé: i mesi dei figli minorenni si pagano in euro.' );
			$t[] = '6. Lezioni annullate e iscrizioni cancellate. ' . ( ! empty( $c['refund'] )
				? 'Se l\'associazione annulla una lezione di un mese pagato in ' . $m . ', o se l\'iscrizione viene cancellata prima che il mese cominci, ' . $m . ' di quella parte tornano sul saldo di chi li ha spesi.'
				: 'Se l\'associazione annulla una lezione di un mese pagato in ' . $m . ', il valore in euro di quella lezione resta a favore e si scala dal rinnovo dello stesso corso, oppure si chiede alla segreteria la restituzione in euro entro la scadenza. Se l\'iscrizione viene cancellata prima che il mese cominci, la segreteria restituisce in euro il valore di quel mese. ' . $m . ' spesi non tornano sul saldo.' );
			$t[] = '7. Quota dell\'istruttore. Per i mesi pagati in ' . $m . ' la parte destinata all\'istruttore volontario si accantona in ' . $m . '. L\'associazione la converte in euro, per il rimborso al volontario, oppure la accredita in ' . $m . ' al volontario, se è socio.';
		} else {
			$t[] = '4. Corsi. I mesi dei corsi si pagano in euro: ' . $m . ' non si usano per i corsi.';
		}
		$exp = array_key_exists( 'expiry', $c ) ? ! empty( $c['expiry'] ) : CoinExpiry::on();
		$t[] = ( ! empty( $c['months'] ) ? '8' : '5' ) . '. Saldo e scadenza. Il saldo si vede nell\'area soci. ' . ( $exp
			? $m . ' non usati scadono alla fine dell\'anno sociale. Un mese prima l\'associazione avvisa chi ha un saldo. La segreteria può riattivare ' . $m . ' scaduti, con un motivo: tornano disponibili come nuovi, senza un nuovo pagamento.'
			: $m . ' non scadono: restano disponibili anche negli anni sociali successivi.' ) . ' [Da completare: cosa succede al saldo di chi lascia l\'associazione.]';
		$t[] = ( ! empty( $c['months'] ) ? '9' : '6' ) . '. Modifiche. Il consiglio direttivo può cambiare queste regole; le modifiche valgono da quando sono comunicate ai soci e non toccano quanto già pagato.';
		return implode( "\n", $t );
	}
}
