<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Comunicazioni a gruppi: un messaggio email a un gruppo di persone (soci in regola, in scadenza, iscritti a un corso, prenotati a un evento…).
 * Ogni persona riceve la propria email (nessun indirizzo visibile agli altri). L'invio avviene a gruppi di 25 e continua da solo in
 * background (WP-Cron) se i destinatari sono molti; lo storico mostra chi l'ha ricevuta e chi no. Chi non ha email (un ospite) riceve il messaggio
 * tramite il socio che lo ospita.
 */
final class Broadcasts {

	const HOOK       = 'asem_broadcast_batch';
	const BATCH      = 25;
	const MAX_SUBJ   = 120;
	const MAX_BODY   = 5000;
	const MAX_PER_DAY = 20;
	const QUEUE_CHUNK = 500; // destinatari scritti con una sola query
	const STUCK_MIN   = 10;  // minuti dopo i quali una email «in invio» si considera rimasta a metà
	const MAX_TRIES   = 3;   // tentativi per ogni email: se il server la rifiuta resta in coda e si riprova all'ora dopo; al terzo rifiuto risulta non partita
	const RETRY_MIN   = 50;  // minuti di attesa prima di un nuovo tentativo
	const RETRY_MARK  = 'riprovo:'; // nel campo «error» di una email in attesa di un nuovo tentativo: quanti ne sono già andati male
	const KEEP_RECIPIENTS_MONTHS = 24; // valore di partenza: l'elenco di chi ha ricevuto una comunicazione si conserva 24 mesi dalla fine dell'invio, poi si cancella (i totali restano nella comunicazione); l'ente lo cambia con l'impostazione «broadcast_keep_months» (tra 1 e 120, vedi keep_months())
	const PURGE_CHUNK            = 2000; // destinatari cancellati con una sola query
	const PURGE_MAX_CHUNKS       = 25;   // al più 50.000 destinatari per passaggio giornaliero: il resto al giorno dopo

	private static function db(): \wpdb {
		return Db::db();
	}

	// ---------- Gruppi di destinatari ----------

	/** Gruppi fissi: chiave => etichetta. */
	public static function audiences(): array {
		return array(
			'members_active'   => 'Soci con la tessera in regola',
			'members_all'      => 'Tutti i soci',
			'members_expiring' => 'Soci con la tessera in scadenza (entro 30 giorni) o scaduta da poco',
			'members_expired'  => 'Soci con la tessera scaduta',
			'volunteers'       => 'Soci e volontari',
			'board'            => 'Consiglio direttivo',
			'athletes'         => 'Tesserati sportivi con la tessera in regola',
			'guests'           => 'Ospiti',
			'norules'          => 'Soci che non hanno accettato il regolamento',
		);
	}

	/** Persone di un gruppo. $ref: id attività (audience "activity") o id data (audience "session"). @return array[] persone */
	public static function people_of( string $audience, int $ref = 0 ): array {
		$people = Plugin::people();
		$today  = current_time( 'Y-m-d' );
		$soon   = gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) );
		$ago    = gmdate( 'Y-m-d', strtotime( $today . ' -60 days' ) );
		$all    = $people->search();
		$out    = array();
		switch ( $audience ) {
			case 'members_all':
				foreach ( $all as $p ) {
					if ( MemberType::is_member( $p['type'] ) ) {
						$out[] = $p;
					}
				}
				break;
			case 'members_active':
				foreach ( $all as $p ) {
					if ( MemberType::is_member( $p['type'] ) && empty( $p['suspended_at'] ) && ( MemberType::is_auto_renewed( $p['type'] ) || ( ! empty( $p['active_until'] ) && $p['active_until'] >= $today ) ) ) {
						$out[] = $p;
					}
				}
				break;
			case 'members_expiring':
				foreach ( $all as $p ) {
					if ( MemberType::is_member( $p['type'] ) && ! MemberType::is_auto_renewed( $p['type'] ) && empty( $p['suspended_at'] ) && ! empty( $p['active_until'] ) && $p['active_until'] <= $soon && $p['active_until'] >= $ago ) {
						$out[] = $p;
					}
				}
				break;
			case 'members_expired':
				foreach ( $all as $p ) {
					if ( MemberType::is_member( $p['type'] ) && ! MemberType::is_auto_renewed( $p['type'] ) && empty( $p['suspended_at'] ) && ( empty( $p['active_until'] ) || $p['active_until'] < $today ) ) {
						$out[] = $p;
					}
				}
				break;
			case 'volunteers':
				foreach ( $all as $p ) {
					if ( MemberType::can_teach( $p['type'] ) ) {
						$out[] = $p;
					}
				}
				break;
			case 'board':
				foreach ( $people->board() as $p ) {
					$out[] = $p;
				}
				break;
			case 'athletes':
				foreach ( $all as $p ) {
					if ( MemberType::ATHLETE === $p['type'] && empty( $p['suspended_at'] ) && ! empty( $p['active_until'] ) && $p['active_until'] >= $today ) {
						$out[] = $p;
					}
				}
				break;
			case 'guests':
				foreach ( $all as $p ) {
					if ( MemberType::GUEST === $p['type'] ) {
						$out[] = $p;
					}
				}
				break;
			case 'norules':
				foreach ( $all as $p ) {
					if ( Regulation::applies_to( $p ) && ! Regulation::accepted( $p ) ) {
						$out[] = $p;
					}
				}
				break;
			case 'activity':
				$a = Plugin::activities()->get( $ref );
				if ( $a && ActivityKind::uses_sessions( $a['kind'] ) ) {
					foreach ( Plugin::activities()->booked_people( $ref ) as $b ) {
						$p = $people->get( (int) $b['person_id'] );
						if ( $p ) {
							$out[] = $p;
						}
					}
				} elseif ( $a ) {
					foreach ( Plugin::activities()->status_for_activity( $ref ) as $s ) {
						if ( null === $s['enrollment']['end_month'] ) {
							$p = $people->get( (int) $s['enrollment']['person_id'] );
							if ( $p ) {
								$out[] = $p;
							}
						}
					}
				}
				break;
			case 'session':
				foreach ( Plugin::activities()->bookings_for_session( $ref ) as $b ) {
					if ( $b['active'] ) {
						$p = $people->get( (int) $b['person_id'] );
						if ( $p ) {
							$out[] = $p;
						}
					}
				}
				break;
			default:
				throw new \InvalidArgumentException( 'Gruppo di destinatari non valido.' );
		}
		return $out;
	}

	/**
	 * Destinatari con una email (la propria o, per gli ospiti senza email, quella del socio che li ospita), senza doppioni.
	 *
	 * @return array{list:array[],no_email:int} list: person_id, email, name
	 */
	public static function recipients( string $audience, int $ref = 0 ): array {
		$seen  = array();
		$list  = array();
		$no    = 0;
		foreach ( self::people_of( $audience, $ref ) as $p ) {
			$to = Reminders::recipient( $p );
			if ( ! $to ) {
				$no++;
				continue;
			}
			$key = Text::lower( $to['email'] );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$list[]       = array( 'person_id' => (int) $p['id'], 'email' => $to['email'], 'name' => $to['name'] );
		}
		return array( 'list' => $list, 'no_email' => $no );
	}

	/**
	 * Destinatari degli SMS: chi ha un numero valido e il consenso agli SMS, senza doppioni.
	 *
	 * @return array{list:array[],no_phone:int,no_consent:int} list: person_id, phone, name
	 */
	public static function sms_recipients( string $audience, int $ref = 0 ): array {
		return Sms::recipients_from( self::people_of( $audience, $ref ) );
	}

	// ---------- Invio ----------

	private static function text_for( string $body, string $name ): string {
		$assoc = (string) Settings::get( 'association_name' );
		return str_replace( array( '{nome}', '{associazione}' ), array( $name, $assoc ), $body )
			. "\n\n—\n" . ( '' !== $assoc ? $assoc . "\n" : '' ) . 'Area soci: ' . Gatekeeper::area_url() . "\nComunicazione di servizio ai soci e ai partecipanti.";
	}

	/**
	 * Crea la comunicazione e manda il primo gruppo di messaggi; il resto continua in background.
	 * I canali sono `email` e/o `sms` (l'SMS solo con la funzione SMS, un fornitore configurato e il consenso di ogni destinatario).
	 *
	 * @param string[] $channels
	 * @return int id della comunicazione
	 * @throws \InvalidArgumentException
	 */
	public static function create( string $subject, string $body, string $audience, int $ref = 0, array $channels = array( 'email' ) ): int {
		if ( ! Edition::has( 'broadcasts' ) ) {
			throw new \InvalidArgumentException( Edition::missing_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$channels = array_values( array_intersect( array( 'email', 'sms' ), array_map( 'strval', $channels ) ) );
		if ( ! $channels ) {
			throw new \InvalidArgumentException( 'Scegli almeno un canale: email o SMS.' );
		}
		$use_email = in_array( 'email', $channels, true );
		$use_sms   = in_array( 'sms', $channels, true );
		if ( $use_sms && ! Sms::available() ) {
			throw new \InvalidArgumentException( 'Gli SMS non sono disponibili: scegli e configura un fornitore in Strumenti → Integrazioni.' );
		}
		$subject = trim( (string) preg_replace( '/\s+/', ' ', $subject ) ); // una sola riga: niente a capo nell'oggetto
		$body    = trim( str_replace( "\r\n", "\n", $body ) );
		if ( '' === $body || ( $use_email && '' === $subject ) ) {
			throw new \InvalidArgumentException( 'Scrivi l\'oggetto e il testo del messaggio.' );
		}
		if ( '' === $subject ) {
			$subject = SmsRules::truncate( 'SMS: ' . preg_replace( '/\s+/', ' ', $body ), 60 ); // solo SMS: serve un titolo per lo storico
		}
		if ( mb_strlen( $subject ) > self::MAX_SUBJ || mb_strlen( $body ) > self::MAX_BODY ) {
			throw new \InvalidArgumentException( 'Messaggio troppo lungo: oggetto fino a ' . self::MAX_SUBJ . ' caratteri, testo fino a ' . self::MAX_BODY . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( $use_sms && null !== SmsRules::check_text( $body ) ) {
			throw new \InvalidArgumentException( (string) SmsRules::check_text( $body ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$db    = self::db();
		$today = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'broadcasts' ) . ' WHERE created_at >= %s', gmdate( 'Y-m-d H:i:s', strtotime( Db::now() . ' -1 day' ) ) ) );
		if ( $today >= Limits::get( 'broadcast_per_day' ) ) {
			throw new \InvalidArgumentException( 'Sono già state inviate ' . Limits::get( 'broadcast_per_day' ) . ' comunicazioni nelle ultime 24 ore: riprova più tardi.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$r   = $use_email ? self::recipients( $audience, $ref ) : array( 'list' => array(), 'no_email' => 0 );
		$sms = $use_sms ? self::sms_recipients( $audience, $ref ) : array( 'list' => array(), 'no_phone' => 0, 'no_consent' => 0 );
		if ( ! $r['list'] && ! $sms['list'] ) {
			throw new \InvalidArgumentException( $use_sms && ! $use_email ? 'Nessun destinatario con un numero valido e il consenso agli SMS in questo gruppo.' : 'Nessun destinatario con un indirizzo email in questo gruppo.' );
		}
		$db->query( 'START TRANSACTION' ); // la comunicazione e i suoi destinatari si scrivono insieme: o c'è tutto o non c'è nulla
		$db->insert(
			Db::t( 'broadcasts' ),
			array(
				'subject' => $subject, 'body' => $body, 'audience' => mb_substr( $audience, 0, 40 ), 'audience_ref' => $ref ?: null, 'status' => $r['list'] ? 'sending' : 'done', 'total' => count( $r['list'] ),
				'sent' => 0, 'failed' => 0, 'created_by' => get_current_user_id() ?: null, 'created_at' => Db::now(), 'finished_at' => $r['list'] ? null : Db::now(),
			)
		);
		$id = (int) $db->insert_id;
		if ( $id <= 0 || ! self::queue_recipients( $id, $r['list'] ) ) {
			$db->query( 'ROLLBACK' );
			throw new \InvalidArgumentException( 'La comunicazione non è stata creata: non è partito nulla. Riprova.' );
		}
		$db->query( 'COMMIT' );
		$assoc = (string) Settings::get( 'association_name' );
		foreach ( $sms['list'] as $x ) {
			Sms::enqueue( $x['person_id'], $x['phone'], $x['name'], SmsRules::personalize( $body, (string) strtok( $x['name'], ' ' ), $assoc ), 'broadcast', $id );
		}
		Audit::log( 'broadcast.created', 'broadcast', $id, array( 'audience' => $audience, 'recipients' => count( $r['list'] ), 'sms' => count( $sms['list'] ) ) ); // senza il testo
		if ( $r['list'] ) {
			self::process( $id );
		}
		if ( $sms['list'] ) {
			Sms::process( null, $id );
		}
		return $id;
	}

	/** Mette in coda i destinatari a blocchi di 500 per volta (una sola query a blocco). @return bool false se il database ha rifiutato un blocco */
	private static function queue_recipients( int $id, array $list ): bool {
		$db  = self::db();
		$tbl = Db::t( 'broadcast_rcpt' );
		foreach ( array_chunk( $list, self::QUEUE_CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $x ) {
				$values[] = $db->prepare( "(%d, %d, %s, %s, 'queued')", $id, (int) $x['person_id'], mb_substr( (string) $x['email'], 0, 190 ), mb_substr( (string) $x['name'], 0, 120 ) );
			}
			if ( false === $db->query( 'INSERT INTO ' . $tbl . ' (broadcast_id, person_id, email, name, status) VALUES ' . implode( ',', $values ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome tabella interno, valori già passati da prepare()
				return false;
			}
		}
		return true;
	}

	/** Le email prese in carico da un passaggio interrotto (timeout, errore fatale) tornano in coda dopo qualche minuto. */
	private static function recover_stuck( int $id ): void {
		$db = self::db();
		$db->query( $db->prepare( 'UPDATE ' . Db::t( 'broadcast_rcpt' ) . " SET status = 'queued' WHERE broadcast_id = %d AND status = 'sending' AND (sent_at IS NULL OR sent_at < %s)", $id, gmdate( 'Y-m-d H:i:s', strtotime( Db::now() ) - self::STUCK_MIN * 60 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome tabella interno
	}

	/** Manda il prossimo gruppo di email di una comunicazione. @return int rimaste da mandare */
	public static function process( int $id, ?int $batch = null ): int {
		$batch = $batch ?: Limits::get( 'broadcast_batch' );
		$db = self::db();
		$b  = self::get( $id );
		if ( ! $b || 'sending' !== $b['status'] || ! Edition::has( 'broadcasts' ) ) {
			return 0; // con la licenza non in regola l'invio resta fermo: riprende da solo quando torna in regola
		}
		self::recover_stuck( $id );
		$batch = min( $batch, MailBudget::room_bulk() ); // tetto orario delle email del plugin: a tetto raggiunto non parte nulla e il resto riprende all'ora dopo
		$retry_at = gmdate( 'Y-m-d H:i:s', strtotime( Db::now() ) - self::RETRY_MIN * 60 );
		$rows  = $batch > 0 ? ( $db->get_results( $db->prepare( 'SELECT * FROM ' . Db::t( 'broadcast_rcpt' ) . " WHERE broadcast_id = %d AND status = 'queued' AND (error IS NULL OR error NOT LIKE %s OR sent_at <= %s) ORDER BY id LIMIT %d", $id, $db->esc_like( self::RETRY_MARK ) . '%', $retry_at, $batch ), ARRAY_A ) ?: array() ) : array(); // chi aspetta un nuovo tentativo torna pronto dopo un'ora
		$assoc = (string) Settings::get( 'association_name' );
		foreach ( $rows as $r ) {
			// si prende in carico la riga: se un altro passaggio (cron e pagina insieme) sta mandando le stesse email, non si manda due volte
			if ( 1 !== (int) $db->update( Db::t( 'broadcast_rcpt' ), array( 'status' => 'sending', 'sent_at' => Db::now() ), array( 'id' => (int) $r['id'], 'status' => 'queued' ) ) ) { // sent_at ricorda da quando è «in invio»
				continue;
			}
			$ok = Texts::mail( $r['email'], \AssociazioneSemplice\Texts::subject( $b['subject'] ), self::text_for( $b['body'], $r['name'] ), '', array(), false ); // ha già la sua coda e i suoi nuovi tentativi
			$first = (string) strtok( (string) $r['name'], ' ' );
			Push::notify_email( (string) $r['email'], (string) $b['subject'], strtr( (string) $b['body'], array( '{nome}' => $first, '{associazione}' => $assoc ) ) ); // anche sul telefono, se ha attivato le notifiche
			$tries = $ok ? 0 : 1 + ( 0 === strpos( (string) $r['error'], self::RETRY_MARK ) ? (int) substr( (string) $r['error'], strlen( self::RETRY_MARK ) ) : 0 );
			if ( ! $ok && $tries < self::MAX_TRIES ) { // il server ha rifiutato: la email resta da mandare e si riprova nel giro dell'ora dopo
				$db->update( Db::t( 'broadcast_rcpt' ), array( 'status' => 'queued', 'sent_at' => Db::now(), 'error' => self::RETRY_MARK . $tries ), array( 'id' => (int) $r['id'] ) );
				continue;
			}
			$db->update( Db::t( 'broadcast_rcpt' ), array( 'status' => $ok ? 'sent' : 'failed', 'sent_at' => Db::now(), 'error' => $ok ? null : 'invio non riuscito' ), array( 'id' => (int) $r['id'] ) );
		}
		$left = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'broadcast_rcpt' ) . " WHERE broadcast_id = %d AND status IN ('queued','sending')", $id ) ); // anche quelle in invio: la comunicazione non è finita finché una email è a metà
		$sent = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'broadcast_rcpt' ) . " WHERE broadcast_id = %d AND status = 'sent'", $id ) );
		$fail = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'broadcast_rcpt' ) . " WHERE broadcast_id = %d AND status = 'failed'", $id ) );
		$db->update( Db::t( 'broadcasts' ), array( 'sent' => $sent, 'failed' => $fail, 'status' => $left > 0 ? 'sending' : 'done', 'finished_at' => $left > 0 ? null : Db::now() ), array( 'id' => $id ) );
		MailBudget::flush(); // il conteggio dell'ora si scrive subito: un altro passaggio (cron o pagina) lo trova aggiornato
		if ( $left > 0 && ! wp_next_scheduled( self::HOOK ) ) {
			$ready = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'broadcast_rcpt' ) . " WHERE broadcast_id = %d AND status = 'queued' AND (error IS NULL OR error NOT LIKE %s)", $id, $db->esc_like( self::RETRY_MARK ) . '%' ) ); // pronte subito: le altre aspettano un nuovo tentativo
			if ( $ready > 0 ) {
				$when = MailBudget::room_bulk() > 0 ? time() + 60 : MailBudget::resume_at(); // a tetto raggiunto si riprova all'ora piena dopo, non ogni minuto
			} else {
				$when = max( time() + ( self::RETRY_MIN + 1 ) * 60, MailBudget::room_bulk() > 0 ? 0 : MailBudget::resume_at() ); // solo email in attesa di un nuovo tentativo: all'ora dopo
			}
			wp_schedule_single_event( $when, self::HOOK );
		}
		return $left;
	}

	/** Chiamata da WP-Cron: avanza tutte le comunicazioni in corso. */
	public static function process_all(): void {
		if ( ! Edition::has( 'broadcasts' ) ) { // licenza scaduta: gli invii in coda restano fermi
			return;
		}
		$ids = self::db()->get_col( 'SELECT id FROM ' . Db::t( 'broadcasts' ) . " WHERE status = 'sending' ORDER BY id LIMIT 5" ) ?: array();
		foreach ( $ids as $id ) {
			self::process( (int) $id );
		}
	}

	/** Invia una prova al solo utente collegato (non viene registrata). */
	public static function send_test( string $subject, string $body ): bool {
		$u = wp_get_current_user();
		if ( ! $u || ! is_email( $u->user_email ) ) {
			throw new \InvalidArgumentException( 'Il tuo utente non ha un indirizzo email: aggiungilo nel tuo profilo.' );
		}
		return Texts::mail( $u->user_email, Texts::subject( '[Prova] ' . trim( $subject ) ), self::text_for( trim( $body ), (string) ( $u->first_name ?: $u->display_name ) ), '', array(), false );
	}

	// ---------- Storico ----------

	public static function get( int $id ): ?array {
		$r = self::db()->get_row( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'broadcasts' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $r ?: null;
	}

	public static function recent( int $limit = 30 ): array {
		return self::db()->get_results( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'broadcasts' ) . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A ) ?: array();
	}

	/** Mesi in cui si conserva l'elenco dei destinatari dopo la fine dell'invio: impostazione dell'ente «broadcast_keep_months», tra 1 e 120 (altrimenti il valore di partenza). */
	public static function keep_months(): int {
		$n = (int) Settings::get( 'broadcast_keep_months' );
		return $n >= 1 && $n <= 120 ? $n : self::KEEP_RECIPIENTS_MONTHS;
	}

	/**
	 * Data prima della quale l'invio di una comunicazione finita è abbastanza vecchio da cancellarne i destinatari.
	 *
	 * @param string $now    data e ora attuali
	 * @param int    $months mesi di conservazione (di solito {@see keep_months()})
	 */
	public static function recipients_cutoff( string $now, int $months = self::KEEP_RECIPIENTS_MONTHS ): string {
		return gmdate( 'Y-m-d H:i:s', strtotime( '-' . max( 1, $months ) . ' months', strtotime( $now ) ) );
	}

	/**
	 * Lavoro giornaliero: cancella, a blocchi, i destinatari delle comunicazioni finite da più dei mesi impostati dall'ente (email e nomi). Le comunicazioni restano con i loro
	 * totali (destinatari, inviate, non partite), che sono già salvati nella loro riga. Non tocca le comunicazioni ancora in corso.
	 *
	 * @return int destinatari cancellati
	 */
	public static function purge_recipients(): int {
		$db      = self::db();
		$cutoff  = self::recipients_cutoff( Db::now(), self::keep_months() );
		$started = microtime( true );
		$total   = 0;
		for ( $i = 0; $i < self::PURGE_MAX_CHUNKS && microtime( true ) - $started < 15; $i++ ) {
			$ids = $db->get_col( $db->prepare( 'SELECT r.id FROM ' . Db::t( 'broadcast_rcpt' ) . ' r JOIN ' . Db::t( 'broadcasts' ) . " b ON b.id = r.broadcast_id WHERE b.status = 'done' AND COALESCE(b.finished_at, b.created_at) < %s LIMIT %d", $cutoff, self::PURGE_CHUNK ) ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi tabella interni
			if ( ! $ids ) {
				break;
			}
			$total += (int) $db->query( 'DELETE FROM ' . Db::t( 'broadcast_rcpt' ) . ' WHERE id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome tabella interno, identificativi interi
			if ( count( $ids ) < self::PURGE_CHUNK ) {
				break;
			}
		}
		return $total;
	}

	/**
	 * Pulizia manuale: le comunicazioni finite prima del giorno indicato che hanno ancora nomi e contatti dei destinatari. Quelle con email o SMS
	 * ancora da mandare non ci sono.
	 *
	 * @param string $before giorno (AAAA-MM-GG), escluso
	 * @return array[] id, subject, ended, emails, sms
	 * @throws \InvalidArgumentException
	 */
	public static function clean_plan( string $before ): array {
		if ( ! LoanRules::is_date( $before ) || $before > Db::today() ) {
			throw new \InvalidArgumentException( 'Scegli una data valida, non futura.' );
		}
		$db = self::db();
		$r  = Db::t( 'broadcast_rcpt' );
		$s  = Db::t( 'sms_queue' );
		// phpcs:disable WordPress.DB.PreparedSQL -- nomi tabella interni
		return $db->get_results(
			$db->prepare(
				'SELECT * FROM ( SELECT b.id, b.subject, COALESCE(b.finished_at, b.created_at) AS ended,'
				. " (SELECT COUNT(*) FROM $r r WHERE r.broadcast_id = b.id) AS emails,"
				. " (SELECT COUNT(*) FROM $s s WHERE s.broadcast_id = b.id AND s.phone <> '') AS sms"
				. ' FROM ' . Db::t( 'broadcasts' ) . " b WHERE b.status = 'done' AND COALESCE(b.finished_at, b.created_at) < %s"
				. " AND NOT EXISTS (SELECT 1 FROM $s q WHERE q.broadcast_id = b.id AND q.status IN ('queued','sending')) ) x"
				. ' WHERE x.emails > 0 OR x.sms > 0 ORDER BY x.ended, x.id',
				$before . ' 00:00:00'
			),
			ARRAY_A
		) ?: array();
		// phpcs:enable
	}

	/**
	 * Pulizia manuale: cancella nomi ed email dei destinatari (e nomi, numeri e testi personali degli SMS) delle comunicazioni di {@see clean_plan()}.
	 * Testo e totali restano. Si ferma dopo 15 secondi: il resto si cancella ripetendo. Nel registro azioni resta solo il numero.
	 *
	 * @return array{deleted:int,left:int} destinatari cancellati e ancora da cancellare
	 * @throws \InvalidArgumentException
	 */
	public static function clean_recipients( string $before ): array {
		$db      = self::db();
		$started = microtime( true );
		$done    = 0;
		foreach ( self::clean_plan( $before ) as $b ) {
			do {
				$n     = (int) $db->query( $db->prepare( 'DELETE FROM ' . Db::t( 'broadcast_rcpt' ) . ' WHERE broadcast_id = %d LIMIT %d', (int) $b['id'], self::PURGE_CHUNK ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome tabella interno
				$done += $n;
			} while ( $n >= self::PURGE_CHUNK && microtime( true ) - $started < 15 );
			$done += Sms::clear_contacts( (int) $b['id'] );
			if ( microtime( true ) - $started >= 15 ) {
				break;
			}
		}
		if ( $done > 0 ) {
			Audit::log( 'broadcast.recipients_cleaned', 'broadcast', null, array( 'count' => $done ) );
		}
		$left = 0;
		foreach ( self::clean_plan( $before ) as $b ) {
			$left += (int) $b['emails'] + (int) $b['sms'];
		}
		return array( 'deleted' => $done, 'left' => $left );
	}

	public static function recipients_of( int $id ): array {
		return self::db()->get_results( self::db()->prepare( 'SELECT * FROM ' . Db::t( 'broadcast_rcpt' ) . ' WHERE broadcast_id = %d ORDER BY id', $id ), ARRAY_A ) ?: array();
	}

	/** Rimette in coda le email non partite di una comunicazione. @return int rimesse in coda */
	public static function retry_failed( int $id ): int {
		$n = (int) self::db()->query( self::db()->prepare( 'UPDATE ' . Db::t( 'broadcast_rcpt' ) . " SET status = 'queued', error = NULL WHERE broadcast_id = %d AND status = 'failed'", $id ) );
		if ( $n > 0 ) {
			self::db()->update( Db::t( 'broadcasts' ), array( 'status' => 'sending', 'finished_at' => null ), array( 'id' => $id ) );
			self::process( $id );
		}
		return $n;
	}

	public static function audience_label( array $b ): string {
		if ( 'activity' === $b['audience'] ) {
			$a = Plugin::activities()->get( (int) $b['audience_ref'] );
			return 'Attività: ' . ( $a ? $a['name'] : '—' );
		}
		if ( 'session' === $b['audience'] ) {
			$s = Plugin::activities()->session( (int) $b['audience_ref'] );
			$a = $s ? Plugin::activities()->get( (int) $s['activity_id'] ) : null;
			return 'Prenotati: ' . ( $a ? $a['name'] : '—' ) . ( $s ? ' · ' . ( new \DateTimeImmutable( $s['session_date'] ) )->format( 'd/m/Y' ) : '' );
		}
		return self::audiences()[ $b['audience'] ] ?? $b['audience'];
	}
}
