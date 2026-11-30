<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\AttestatiMail;
use AssociazioneSemplice\AttestatoDownload;
use AssociazioneSemplice\AttestatoPdf;
use AssociazioneSemplice\AttestatoRules;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\EmployeeRules;
use AssociazioneSemplice\Employees;
use AssociazioneSemplice\LongJob;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/**
 * Pannello «Attestati di partecipazione» di un corso o di un evento (Associazione Semplice Pro), aperto dal registro presenze: periodo, partecipanti
 * con presenze, ore e soglia, «Scarica» e «Manda per email» per ognuno, «Manda a tutti» per chi è sopra la soglia e non l'ha ancora ricevuto.
 * Le azioni sono delle aree Corsi o Eventi, secondo il tipo dell'attività (vedi {@see EmployeeRules::activity_actions()}), come le presenze.
 */
final class AttestatiPage {

	const PAGE = 'asem-attestati';

	public static function register(): void {
		Actions::add_handler( 'asem_attestato_email', self::guarded( 'email' ), false );
		Actions::add_handler( 'asem_attestati_send', self::guarded( 'send_all' ), false );
		add_action( 'admin_post_asem_attestato_pdf', array( __CLASS__, 'pdf' ) );
	}

	private static function guarded( string $method ): callable {
		return function ( array $p ) use ( $method ) {
			if ( ! Edition::has( 'attestati' ) ) {
				throw new \InvalidArgumentException( Edition::missing_message( 'attestati' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			return self::$method( $p );
		};
	}

	/** L'indirizzo del pannello di un'attività (con il periodo scelto, se diverso da quello di partenza). */
	public static function url( int $activity_id, string $from = '', string $to = '' ): string {
		$args = array( 'activity_id' => $activity_id );
		if ( '' !== $from || '' !== $to ) {
			$args += array( 'from' => $from, 'to' => $to );
		}
		return Ui::url( self::PAGE, $args );
	}

	/** L'indirizzo da cui la segreteria scarica (e rilascia) l'attestato di una persona, nel periodo indicato. */
	public static function pdf_url( int $activity_id, int $person_id, string $from = '', string $to = '' ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => 'asem_attestato_pdf', 'activity_id' => $activity_id, 'person_id' => $person_id, 'from' => $from, 'to' => $to ), admin_url( 'admin-post.php' ) ), 'asem_attestato_pdf' );
	}

	/** Data scritta come Y-m-d, altrimenti vuota. */
	private static function date_arg( string $v ): string {
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
	}

	// ---------- Pagina ----------

	public static function render(): void {
		$aid  = Ui::get_int( 'activity_id' );
		$from = self::date_arg( Ui::get_str( 'from' ) );
		$to   = self::date_arg( Ui::get_str( 'to' ) );
		$a    = $aid ? Plugin::activities()->get( $aid ) : null;
		Ui::header( Texts::t( 'Attestati di partecipazione' ) );
		echo '<p><a href="' . esc_url( Ui::url( 'asem-attendance', $aid ? array( 'activity' => $aid ) : array() ) ) . '">' . esc_html( Texts::t( '← Registro presenze' ) ) . '</a></p>';
		if ( ! $a || ! Edition::has( 'attestati' ) ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Scegli il corso o l\'evento dal registro presenze.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		if ( ! Employees::can( EmployeeRules::activity_key( (string) $a['kind'] ) ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( EmployeeRules::denied_message( EmployeeRules::activity_key( (string) $a['kind'] ) ) ) . '</p></div>';
			Ui::footer();
			return;
		}
		echo '<h2>' . esc_html( (string) $a['name'] ) . '</h2>';
		if ( ! Attestati::enabled( $aid ) ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Questa attività non rilascia l\'attestato di partecipazione. Lo accendi nella scheda del corso o dell\'evento.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		self::job_box( $aid );
		$error = '';
		try {
			$o = Attestati::overview( $aid, $from, $to );
		} catch ( \InvalidArgumentException $e ) {
			$error = $e->getMessage();
			$from  = '';
			$to    = '';
			$o     = Attestati::overview( $aid );
		}
		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . '</p></div>';
		}
		self::period_form( $aid, $o, $from, $to );
		if ( '' === $o['period']['from'] ) {
			echo '<p class="description">' . esc_html( Texts::t( 'L\'attività non ha date: non c\'è un periodo per l\'attestato.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		self::send_all_form( $aid, $o, $from, $to );
		self::table( $aid, $o, $from, $to );
		Ui::footer();
	}

	/** L'invio a tutti in corso (barra di avanzamento) o appena finito (l'esito, una volta). */
	private static function job_box( int $aid ): void {
		$st = LongJob::status( AttestatiMail::JOB );
		if ( ! $st ) {
			return;
		}
		$mine = (int) ( ( LongJob::state( AttestatiMail::JOB ) ?? array() )['activity_id'] ?? 0 ) === $aid;
		if ( 'running' === $st['status'] ) {
			if ( $mine ) {
				echo LongJob::panel( AttestatiMail::JOB, array( 'title' => Texts::t( 'Invio degli attestati in corso' ), 'done_url' => self::url( $aid ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML già protetto da LongJob::panel()
			}
			return;
		}
		if ( ! $mine ) {
			return;
		}
		if ( 'finished' === $st['status'] && is_array( $st['result'] ) ) {
			echo '<div class="notice notice-success inline asem-attestati-esito"><p>' . esc_html( AttestatiMail::result_message( $st['result'] ) ) . '</p></div>';
		} else {
			echo LongJob::panel( AttestatiMail::JOB ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML già protetto da LongJob::panel()
		}
		LongJob::forget( AttestatiMail::JOB );
	}

	private static function period_form( int $aid, array $o, string $from, string $to ): void {
		$p = $o['period'];
		echo '<form method="get" class="asem-filters"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="activity_id" value="' . (int) $aid . '">'
			. '<label>' . esc_html( Texts::t( 'dal' ) ) . ' <input type="date" name="from" value="' . esc_attr( (string) $p['from'] ) . '"></label> '
			. '<label>' . esc_html( Texts::t( 'al' ) ) . ' <input type="date" name="to" value="' . esc_attr( (string) $p['to'] ) . '"></label> '
			. '<button class="button">' . esc_html( Texts::t( 'Aggiorna' ) ) . '</button>';
		if ( '' !== $from || '' !== $to ) {
			echo ' <a href="' . esc_url( self::url( $aid ) ) . '">' . esc_html( Texts::t( 'Torna al periodo di partenza' ) ) . '</a>';
		}
		echo '</form>';
		if ( '' !== $p['from'] ) {
			echo '<p class="description">' . esc_html(
				Texts::t(
					'Periodo dell\'attestato: dal {dal} al {al}. Soglia: {soglia}% degli incontri registrati. Per un evento il periodo di partenza va dalla prima all\'ultima data, per un corso è l\'anno delle attività.',
					array( 'dal' => AttestatoRules::it_date( (string) $p['from'] ), 'al' => AttestatoRules::it_date( (string) $p['to'] ), 'soglia' => (int) $o['min_pct'] )
				)
			) . '</p>';
		}
	}

	private static function send_all_form( int $aid, array $o, string $from, string $to ): void {
		$n = count( AttestatiMail::pending( $aid, $o ) );
		if ( ! $n ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Nessun attestato da mandare: chi raggiunge la soglia l\'ha già ricevuto, oppure l\'attestato non è ancora disponibile.' ) ) . '</p>';
			return;
		}
		Ui::form_open( 'asem_attestati_send', self::url( $aid, $from, $to ) );
		echo Ui::hidden( 'activity_id', $aid ) . Ui::hidden( 'from', $from ) . Ui::hidden( 'to', $to ); // phpcs:ignore WordPress.Security.EscapeOutput
		$confirm = Texts::n( $n, 'Mandare l\'attestato per email a 1 persona sopra la soglia che non l\'ha ancora ricevuto?', 'Mandare l\'attestato per email alle {n} persone sopra la soglia che non l\'hanno ancora ricevuto?' );
		echo '<p><button class="button button-primary asem-attestati-tutti" data-confirm="' . esc_attr( $confirm ) . '">' . esc_html( Texts::t( 'Manda a tutti quelli sopra la soglia' ) ) . '</button> '
			. '<span class="description">' . esc_html( Texts::n( $n, '1 da mandare.', '{n} da mandare.' ) ) . '</span></p>';
		Ui::form_close();
	}

	private static function table( int $aid, array $o, string $from, string $to ): void {
		$issued = AttestatiMail::issued_map( $aid, $o['period'] );
		$back   = self::url( $aid, $from, $to );
		echo '<div style="overflow-x:auto"><table class="widefat striped asem-attestati-tabella"><thead><tr>'
			. '<th>' . esc_html( Texts::t( 'Persona' ) ) . '</th><th>' . esc_html( Texts::t( 'Presenze' ) ) . '</th><th>' . esc_html( Texts::t( 'Ore' ) ) . '</th><th>%</th>'
			. '<th>' . esc_html( Texts::t( 'Raggiunge la soglia' ) ) . '</th><th>' . esc_html( Texts::t( 'Attestato' ) ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $o['people'] ) {
			echo '<tr><td colspan="7">' . esc_html( Texts::t( 'Nel periodo non ci sono presenze registrate.' ) ) . '</td></tr>';
		}
		foreach ( $o['people'] as $p ) {
			$pid = (int) $p['person_id'];
			$r   = $issued[ $pid ] ?? null;
			echo '<tr><td>' . esc_html( trim( $p['last_name'] . ' ' . $p['first_name'] ) ) . '</td>'
				. '<td>' . (int) $p['presenze'] . '/' . (int) $p['totale'] . '</td>'
				. '<td>' . esc_html( null === $p['minuti'] ? '—' : AttestatoRules::hours_label( (int) $p['minuti'] ) ) . '</td>'
				. '<td>' . esc_html( (string) $p['pct'] ) . '%</td>'
				. '<td>' . esc_html( $p['reaches'] ? Texts::t( 'sì' ) : Texts::t( 'no (servono {n} presenze)', array( 'n' => (int) $p['needed'] ) ) ) . '</td>'
				. '<td>' . esc_html( $r ? Texts::t( 'n. {numero}', array( 'numero' => Attestati::number_label( $r ) ) ) . ( empty( $r['sent_at'] ) ? '' : ' · ' . Texts::t( 'mandato il {data}', array( 'data' => AttestatoRules::it_date( substr( (string) $r['sent_at'], 0, 10 ) ) ) ) ) : '—' ) . '</td><td>';
			if ( $p['eligible'] ) {
				echo '<a class="button button-small" href="' . esc_url( self::pdf_url( $aid, $pid, $from, $to ) ) . '">' . esc_html( Texts::t( 'Scarica' ) ) . '</a> ';
				Ui::form_open( 'asem_attestato_email', $back, false, 'asem-inline' );
				echo Ui::hidden( 'activity_id', $aid ) . Ui::hidden( 'person_id', $pid ) . Ui::hidden( 'from', $from ) . Ui::hidden( 'to', $to ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<button class="button button-small">' . esc_html( Texts::t( 'Manda per email' ) ) . '</button>';
				Ui::form_close();
			} elseif ( $p['reaches'] ) {
				echo '<span class="description">' . esc_html( Texts::t( 'dal {data}', array( 'data' => AttestatoRules::it_date( (string) $p['available_from'] ) ) ) ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	// ---------- Azioni ----------

	/** Le date del periodo dai dati del modulo: entrambe vuote (periodo di partenza) o entrambe valide. @return array{0:string,1:string} */
	private static function period_of( array $p ): array {
		$from = isset( $p['from'] ) && is_string( $p['from'] ) ? trim( $p['from'] ) : '';
		$to   = isset( $p['to'] ) && is_string( $p['to'] ) ? trim( $p['to'] ) : '';
		return array( $from, $to );
	}

	/** «Manda per email» di una riga. */
	public static function email( array $p ): array {
		$aid            = (int) ( $p['activity_id'] ?? 0 );
		$pid            = (int) ( $p['person_id'] ?? 0 );
		list( $f, $t ) = self::period_of( $p );
		$back           = ! empty( $p['_back'] ) ? esc_url_raw( (string) $p['_back'] ) : self::url( $aid );
		$res            = AttestatiMail::send( $aid, $pid, $f, $t );
		if ( ! $res['sent'] ) {
			throw new \InvalidArgumentException( Texts::t( 'Non c\'è un indirizzo email: né la persona né chi ne è responsabile o la ospita ne hanno uno. Aggiungilo nella scheda e riprova.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return array( $back, Texts::t( 'Attestato n. {numero} mandato per email.', array( 'numero' => Attestati::number_label( $res['record'] ) ) ) );
	}

	/** «Manda a tutti quelli sopra la soglia»: avvia l'invio e fa subito la prima tappa; se basta, l'esito arriva nell'avviso. */
	public static function send_all( array $p ): array {
		$aid            = (int) ( $p['activity_id'] ?? 0 );
		list( $f, $t ) = self::period_of( $p );
		AttestatiMail::start_bulk( $aid, $f, $t );
		$st = LongJob::run( AttestatiMail::JOB );
		if ( $st && 'finished' === $st['status'] && is_array( $st['result'] ) ) {
			LongJob::forget( AttestatiMail::JOB );
			return array( self::url( $aid, $f, $t ), AttestatiMail::result_message( $st['result'] ) );
		}
		return array( self::url( $aid, $f, $t ), Texts::t( 'Invio degli attestati avviato: lo vedi avanzare qui sotto.' ) );
	}

	/** «Scarica» di una riga: rilascia (o ritrova) l'attestato nel periodo scelto e manda il PDF. */
	public static function pdf(): void {
		if ( ! Edition::has( 'attestati' ) ) {
			wp_die( esc_html( Edition::missing_message( 'attestati' ) ), '', array( 'response' => 403, 'back_link' => true ) );
		}
		if ( ! current_user_can( Plugin::CAP_OPS ) ) {
			wp_die( esc_html( Texts::t( 'Non hai il permesso di scaricare questo attestato.' ) ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'asem_attestato_pdf' );
		$aid  = isset( $_GET['activity_id'] ) ? absint( $_GET['activity_id'] ) : 0;
		$pid  = isset( $_GET['person_id'] ) ? absint( $_GET['person_id'] ) : 0;
		$from = self::date_arg( isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '' );
		$to   = self::date_arg( isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '' );
		try {
			$row = Attestati::issue( $aid, $pid, $from, $to );
			$out = AttestatoPdf::for_record( (int) $row['id'] );
		} catch ( \InvalidArgumentException $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 404, 'back_link' => true ) );
		}
		AttestatoDownload::send_pdf( $out['pdf'], $out['filename'] );
	}
}
