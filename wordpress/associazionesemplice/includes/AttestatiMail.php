<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Invio per email degli attestati di partecipazione (Associazione Semplice Pro): uno alla volta dal pannello, oppure «Manda a tutti» a tappe con
 * il motore dei lavori lunghi ({@see LongJob}). Il PDF si prepara nella cartella dei file riservati e si toglie subito dopo l'invio, come per le
 * ricevute. I destinatari sono quelli di {@see Attestati::recipients()}: la persona, i responsabili del minore, chi ospita il non socio senza email.
 *
 * L'invio passa da {@see Texts::mail()}, quindi conta nel tetto orario delle email. Non usa la coda dei nuovi tentativi: l'allegato è temporaneo.
 * Chi non lo riceve resta «da mandare» e il prossimo «Manda a tutti» lo riprende.
 */
final class AttestatiMail {

	/** Il lavoro lungo dell'invio a tutti (uno alla volta sul sito). */
	const JOB = 'asem_attestati_send';

	/** Filtro `asem_long_jobs`: l'invio a tutti lo avanza, lo vede e lo annulla la segreteria con l'area di corsi o eventi. */
	public static function long_jobs( $jobs ): array {
		$jobs              = (array) $jobs;
		$jobs[ self::JOB ] = array(
			'step' => array( __CLASS__, 'job_step' ),
			'cap'  => Plugin::CAP_OPS,
			'need' => array( 'any' => array( EmployeeRules::COURSES, EmployeeRules::EVENTS ) ),
		);
		return $jobs;
	}

	// ---------- Un attestato ----------

	/**
	 * Rilascia l'attestato (o ritrova quello già rilasciato) e lo manda per email con il PDF allegato. Se nessuno ha un indirizzo non rilascia nulla.
	 *
	 * @return array{sent:int,record:array|null} sent = email partite (0 = nessun indirizzo)
	 * @throws \InvalidArgumentException se la persona non lo può avere o nessuna email parte
	 */
	public static function send( int $activity_id, int $person_id, string $from = '', string $to = '' ): array {
		$rcpt = Attestati::recipients( $person_id );
		if ( ! $rcpt ) {
			return array( 'sent' => 0, 'record' => null );
		}
		$row  = Attestati::issue( $activity_id, $person_id, $from, $to );
		$doc  = Attestati::document( (int) $row['id'] );
		$pdf  = AttestatoPdf::build( $doc );
		$base = PrivateFolder::temp_dir(); // il PDF in chiaro sta dentro la cartella riservata, mai in quella temporanea del server
		$dir  = '' !== $base ? $base . '/asem-' . bin2hex( random_bytes( 12 ) ) : '';
		if ( '' === $dir || ! wp_mkdir_p( $dir ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Email non inviata: l\'attestato non si può preparare. Controlla i permessi della cartella dei file riservati.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$dst  = $dir . '/' . AttestatoPdf::filename( $doc );
		$sent = 0;
		try {
			chmod( $dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			if ( false === file_put_contents( $dst, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- allegato temporaneo, tolto subito dopo
				throw new \InvalidArgumentException( Texts::t( 'Email non inviata: il PDF non si può salvare. Controlla lo spazio e i permessi della cartella dei file riservati.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			foreach ( $rcpt as $r ) {
				list( $subject, $body ) = self::compose( $doc, $r );
				if ( Texts::mail( (string) $r['email'], $subject, $body, array(), array( $dst ), false ) ) { // senza la coda dei nuovi tentativi: l'allegato non resta sul disco
					++$sent;
				}
			}
		} finally { // anche se l'invio lancia un errore il PDF in chiaro non resta sul disco
			wp_delete_file( $dst );
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		if ( ! $sent ) {
			throw new \InvalidArgumentException( Texts::t( 'Email non inviata: controlla le impostazioni di posta del sito.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		Attestati::mark_sent( (int) $row['id'] );
		return array( 'sent' => $sent, 'record' => Attestati::get( (int) $row['id'] ) );
	}

	/**
	 * Oggetto e testo dell'email.
	 *
	 * @param array $doc dati di {@see Attestati::document()}
	 * @param array $r   destinatario: email, name, about (di chi è l'attestato, se non è il destinatario)
	 * @return array{0:string,1:string}
	 */
	public static function compose( array $doc, array $r ): array {
		$act     = (string) ( $doc['activity']['name'] ?? '' );
		$subject = Texts::subject( Texts::t( 'Attestato di partecipazione: {attivita}', array( 'attivita' => $act ) ) );
		$vars    = array( 'nome' => (string) ( $r['name'] ?? '' ), 'attivita' => $act, 'persona' => (string) ( $r['about'] ?? '' ), 'numero' => (string) ( $doc['number'] ?? '' ) );
		$body    = '' === (string) ( $r['about'] ?? '' )
			? Texts::t( "Ciao {nome},\n\nin allegato trovi il tuo attestato di partecipazione a «{attivita}» (n. {numero}).\n\nGrazie per aver partecipato!", $vars )
			: Texts::t( "Ciao {nome},\n\nin allegato trovi l'attestato di partecipazione di {persona} a «{attivita}» (n. {numero}).\n\nGrazie!", $vars );
		return array( $subject, $body );
	}

	// ---------- Chi deve ancora riceverlo ----------

	/**
	 * Gli attestati già rilasciati per l'attività in quel periodo.
	 *
	 * @param array{from:string,to:string} $period
	 * @return array<int,array> person_id => riga del registro
	 */
	public static function issued_map( int $activity_id, array $period ): array {
		$out = array();
		foreach ( Attestati::issued_for_activity( $activity_id ) as $r ) {
			if ( (string) $r['period_from'] === (string) $period['from'] && (string) $r['period_to'] === (string) $period['to'] && ! isset( $out[ (int) $r['person_id'] ] ) ) {
				$out[ (int) $r['person_id'] ] = $r;
			}
		}
		return $out;
	}

	/**
	 * Chi riceve «Manda a tutti»: sopra la soglia, con l'attestato già rilasciabile e non ancora mandato per email in questo periodo.
	 *
	 * @param array $overview il risultato di {@see Attestati::overview()}
	 * @return int[]
	 */
	public static function pending( int $activity_id, array $overview ): array {
		$issued = self::issued_map( $activity_id, $overview['period'] );
		$out    = array();
		foreach ( $overview['people'] as $p ) {
			$r = $issued[ (int) $p['person_id'] ] ?? null;
			if ( ! empty( $p['eligible'] ) && ( ! $r || empty( $r['sent_at'] ) ) ) {
				$out[] = (int) $p['person_id'];
			}
		}
		return $out;
	}

	// ---------- Manda a tutti ----------

	/**
	 * Avvia l'invio a tutti quelli sopra la soglia che non l'hanno ancora ricevuto.
	 *
	 * @return array lo stato leggibile del lavoro (vedi LongJob::status())
	 * @throws \InvalidArgumentException periodo non valido, nessuno da mandare, un altro invio in corso
	 */
	public static function start_bulk( int $activity_id, string $from = '', string $to = '' ): array {
		if ( ! Attestati::enabled( $activity_id ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Questa attività non rilascia l\'attestato di partecipazione.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$ids = self::pending( $activity_id, Attestati::overview( $activity_id, $from, $to ) );
		if ( ! $ids ) {
			throw new \InvalidArgumentException( Texts::t( 'Non c\'è nessun attestato da mandare: chi raggiunge la soglia l\'ha già ricevuto.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$old = LongJob::status( self::JOB );
		if ( $old && 'running' === $old['status'] ) {
			throw new \InvalidArgumentException( Texts::t( 'Un invio di attestati è già in corso: aspetta che finisca.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( $old ) {
			LongJob::forget( self::JOB );
		}
		return LongJob::start(
			self::JOB,
			array(
				'activity_id' => $activity_id,
				'from'        => $from,
				'to'          => $to,
				'ids'         => $ids,
				'pos'         => 0,
				'sent'        => 0,
				'noaddr'      => 0,
				'failed'      => 0,
				'waiting'     => 0,
				'uid'         => get_current_user_id(),
				'done'        => 0,
				'total'       => count( $ids ),
			)
		);
	}

	/** Un passo dell'invio a tutti: una persona. Rifarlo non manda due volte: chi ha già ricevuto l'attestato si salta. */
	public static function job_step( array $s, float $deadline = INF ): array {
		$ids = array_values( array_map( 'intval', (array) ( $s['ids'] ?? array() ) ) );
		$pos = max( 0, (int) ( $s['pos'] ?? 0 ) );
		if ( $pos >= count( $ids ) ) {
			return self::finish( $s );
		}
		if ( ! get_current_user_id() && ! empty( $s['uid'] ) ) {
			wp_set_current_user( (int) $s['uid'] ); // dal cron: l'attestato porta chi ha chiesto l'invio
		}
		$aid  = (int) $s['activity_id'];
		$pid  = $ids[ $pos ];
		$from = (string) ( $s['from'] ?? '' );
		$to   = (string) ( $s['to'] ?? '' );
		$need = count( Attestati::recipients( $pid ) );
		if ( $need > 0 && MailBudget::room_bulk() < $need ) { // tetto orario delle email raggiunto: ci si ferma, gli altri restano da mandare
			$s['waiting'] = count( $ids ) - $pos;
			return self::finish( $s );
		}
		try {
			$done = self::already_sent( $aid, $pid, $from, $to ) ? array( 'sent' => -1 ) : self::send( $aid, $pid, $from, $to );
			if ( 0 === $done['sent'] ) {
				$s['noaddr'] = (int) ( $s['noaddr'] ?? 0 ) + 1;
			} elseif ( $done['sent'] > 0 ) {
				$s['sent'] = (int) ( $s['sent'] ?? 0 ) + 1;
			}
		} catch ( \InvalidArgumentException $e ) {
			$s['failed'] = (int) ( $s['failed'] ?? 0 ) + 1;
		}
		$s['pos']  = $pos + 1;
		$s['done'] = $s['pos'];
		return $s['pos'] >= count( $ids ) ? self::finish( $s ) : $s;
	}

	/** L'attestato di questa persona per questo periodo è già stato mandato (passo rifatto dopo un'interruzione)? */
	private static function already_sent( int $activity_id, int $person_id, string $from, string $to ): bool {
		try {
			$period = Attestati::period( (array) Plugin::activities()->get( $activity_id ), $from, $to );
		} catch ( \InvalidArgumentException $e ) {
			return false;
		}
		$r = self::issued_map( $activity_id, $period )[ $person_id ] ?? null;
		return $r && ! empty( $r['sent_at'] );
	}

	private static function finish( array $s ): array {
		$s['finished'] = true;
		$s['result']   = array(
			'activity_id' => (int) ( $s['activity_id'] ?? 0 ),
			'sent'        => (int) ( $s['sent'] ?? 0 ),
			'noaddr'      => (int) ( $s['noaddr'] ?? 0 ),
			'failed'      => (int) ( $s['failed'] ?? 0 ),
			'waiting'     => (int) ( $s['waiting'] ?? 0 ),
		);
		return $s;
	}

	/** L'avviso con l'esito dell'invio a tutti: quanti mandati, quanti senza indirizzo, quanti non partiti, quanti aspettano il tetto orario. */
	public static function result_message( array $r ): string {
		$out = array( Texts::n( (int) ( $r['sent'] ?? 0 ), 'Attestato mandato a 1 persona.', 'Attestati mandati: {n}.' ) );
		if ( ! empty( $r['noaddr'] ) ) {
			$out[] = Texts::t( '{n} senza indirizzo email.', array( 'n' => (int) $r['noaddr'] ) );
		}
		if ( ! empty( $r['failed'] ) ) {
			$out[] = Texts::t( '{n} non partiti: controlla le impostazioni di posta e riprova.', array( 'n' => (int) $r['failed'] ) );
		}
		if ( ! empty( $r['waiting'] ) ) {
			$out[] = Texts::t( '{n} aspettano: è stato raggiunto il tetto orario delle email. Più tardi premi di nuovo «Manda a tutti».', array( 'n' => (int) $r['waiting'] ) );
		}
		return implode( ' ', $out );
	}
}
