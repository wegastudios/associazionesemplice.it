<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Lavoro sportivo dilettantistico (D.Lgs. 36/2021 artt. 25, 28-36), come nel gestionale. Pro, funzione «affiliations», spento di partenza.
 *
 * DA FAR CONTROLLARE AI CONSULENTI prima di accenderlo (regole del gestionale del 2/12/2026, da confermare sui testi di legge):
 * - compensi fino a 5.000 € l'anno senza contributi previdenziali; fino a 15.000 € fuori dal reddito; oltre i 15.000 € la ritenuta solo sulla
 *   parte che eccede (interpello AdE 14/2025). Il limite si cumula su tutti gli incarichi sportivi: il collaboratore dichiara gli altri;
 * - comunicazione del rapporto (RASD / UNILAV-Sport) entro il 30 del mese dopo l'inizio.
 * Soglie, ritenuta e giorno della comunicazione sono regole fiscali dell'ente ({@see FiscalRules}). Le aliquote INPS non stanno qui: si calcola
 * solo la base su cui si applicano. I compensi NON entrano in prima nota da soli. Importi in centesimi.
 */
final class SportWork {

	const BAND_FREE          = 'free';
	const BAND_CONTRIBUTIONS = 'contributions';
	const BAND_TAXABLE       = 'taxable';

	public static function enabled(): bool {
		return Edition::has( 'affiliations' ) && ! empty( Settings::get( 'sport_work_on' ) );
	}

	/** @return array<string,string> */
	public static function kinds(): array {
		return array(
			'cococo'        => Texts::t( 'Collaborazione coordinata e continuativa sportiva' ),
			'occasional'    => Texts::t( 'Prestazione occasionale' ),
			'employee'      => Texts::t( 'Lavoro subordinato sportivo' ),
			'self_employed' => Texts::t( 'Lavoro autonomo con partita IVA' ),
		);
	}

	/** Le figure del lavoratore sportivo (art. 25 D.Lgs. 36/2021). @return array<string,string> */
	public static function roles(): array {
		return array(
			'athlete'            => Texts::t( 'Atleta' ),
			'coach'              => Texts::t( 'Allenatore' ),
			'instructor'         => Texts::t( 'Istruttore' ),
			'technical_director' => Texts::t( 'Direttore tecnico' ),
			'sports_director'    => Texts::t( 'Direttore sportivo' ),
			'trainer'            => Texts::t( 'Preparatore atletico' ),
			'referee'            => Texts::t( 'Direttore di gara' ),
			'other'              => Texts::t( 'Altra mansione necessaria all\'attività' ),
		);
	}

	// ---------- Regole pure ----------

	public static function band( int $cumulative, int $contribution_free, int $tax_free ): string {
		if ( $cumulative > $tax_free ) {
			return self::BAND_TAXABLE;
		}
		return $cumulative > $contribution_free ? self::BAND_CONTRIBUTIONS : self::BAND_FREE;
	}

	/**
	 * Come si divide un compenso se nell'anno sono già stati percepiti $prior centesimi (altri incarichi dichiarati più quelli già pagati qui).
	 *
	 * @return array{taxable:int,exempt:int,base:int,withholding:int,net:int}
	 */
	public static function split( int $prior, int $gross, int $contribution_free, int $tax_free, int $withholding_bp ): array {
		$after       = $prior + $gross;
		$taxable     = max( 0, $after - $tax_free ) - max( 0, $prior - $tax_free );
		$base        = max( 0, $after - $contribution_free ) - max( 0, $prior - $contribution_free );
		$withholding = intdiv( $taxable * $withholding_bp * 2 + 10000, 20000 ); // percentuale in centesimi di punto, arrotondata al centesimo
		return array( 'taxable' => $taxable, 'exempt' => $gross - $taxable, 'base' => $base, 'withholding' => $withholding, 'net' => $gross - $withholding );
	}

	/** Entro quando comunicare un rapporto iniziato il $start: il giorno $due_day del mese dopo (l'ultimo se il mese è più corto). */
	public static function communication_due( string $start, int $due_day ): string {
		$first = ( new \DateTimeImmutable( $start ) )->modify( 'first day of next month' );
		return $first->format( 'Y-m-' ) . sprintf( '%02d', min( $due_day, (int) $first->format( 't' ) ) );
	}

	/** @return array{0:int,1:int,2:int} soglia contributi, soglia imponibile, ritenuta in vigore il giorno dato */
	private static function rules( string $day ): array {
		return array( FiscalRules::int( FiscalRules::SPORT_CONTRIB, $day ), FiscalRules::int( FiscalRules::SPORT_TAX, $day ), FiscalRules::int( FiscalRules::SPORT_WITHHOLDING, $day ) );
	}

	// ---------- Rapporti ----------

	private static function person_ok( int $person_id ): void {
		$p = Plugin::people()->get( $person_id );
		if ( ! $p || ! empty( $p['deleted_at'] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Persona non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
	}

	/** @throws \InvalidArgumentException */
	public static function add_contract( int $person_id, array $in ): int {
		self::person_ok( $person_id );
		$kind  = (string) ( $in['kind'] ?? '' );
		$role  = (string) ( $in['role'] ?? '' );
		$start = (string) ( $in['starts_on'] ?? '' );
		$end   = trim( (string) ( $in['ends_on'] ?? '' ) );
		if ( ! isset( self::kinds()[ $kind ] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli il tipo di rapporto.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! isset( self::roles()[ $role ] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli la figura del lavoratore sportivo.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! LoanRules::is_date( $start ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Indica la data di inizio del rapporto.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( '' !== $end && ( ! LoanRules::is_date( $end ) || $end < $start ) ) {
			throw new \InvalidArgumentException( Texts::t( 'La data di fine non è valida: non può essere prima dell\'inizio.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		Db::db()->insert(
			Db::t( 'sport_contracts' ),
			array(
				'person_id'   => $person_id,
				'kind'        => $kind,
				'role'        => $role,
				'role_detail' => mb_substr( sanitize_text_field( (string) ( $in['role_detail'] ?? '' ) ), 0, 120 ),
				'starts_on'   => $start,
				'ends_on'     => '' === $end ? null : $end,
				'fee_note'    => mb_substr( sanitize_text_field( (string) ( $in['fee_note'] ?? '' ) ), 0, 255 ),
				'created_at'  => Db::now(),
			)
		);
		self::$has_rows = true;
		$id = (int) Db::db()->insert_id;
		Audit::log( 'sport.contract_added', 'person', $person_id, array( 'kind' => $kind, 'role' => $role ) );
		return $id;
	}

	public static function contract( int $id ): ?array {
		$r = Db::db()->get_row( Db::db()->prepare( 'SELECT * FROM ' . Db::t( 'sport_contracts' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
		return $r ?: null;
	}

	/** @throws \InvalidArgumentException */
	public static function delete_contract( int $id ): void {
		$c = self::contract( $id );
		if ( ! $c ) {
			throw new \InvalidArgumentException( Texts::t( 'Rapporto non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( Db::db()->get_var( Db::db()->prepare( 'SELECT id FROM ' . Db::t( 'sport_payments' ) . ' WHERE contract_id = %d LIMIT 1', $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
			throw new \InvalidArgumentException( Texts::t( 'Il rapporto ha compensi registrati: togli prima quelli.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		Db::db()->delete( Db::t( 'sport_contracts' ), array( 'id' => $id ) );
		Audit::log( 'sport.contract_deleted', 'person', (int) $c['person_id'], array() );
	}

	/** Segna (data) o toglie (vuoto) la comunicazione del rapporto. @throws \InvalidArgumentException */
	public static function mark_communicated( int $id, string $on ): void {
		$c  = self::contract( $id );
		$on = trim( $on );
		if ( ! $c ) {
			throw new \InvalidArgumentException( Texts::t( 'Rapporto non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( '' !== $on && ! LoanRules::is_date( $on ) ) {
			throw new \InvalidArgumentException( Texts::t( 'La data della comunicazione non è valida.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		Db::db()->update( Db::t( 'sport_contracts' ), array( 'communicated_on' => '' === $on ? null : $on ), array( 'id' => $id ) );
		Audit::log( 'sport.contract_communicated', 'person', (int) $c['person_id'], array( 'on' => $on ) );
	}

	/** I rapporti, dal più recente, con la scadenza della comunicazione e lo stato. */
	public static function contracts( ?string $today = null ): array {
		$today = $today ?: Db::today();
		$out   = array();
		foreach ( Db::db()->get_results( 'SELECT * FROM ' . Db::t( 'sport_contracts' ) . ' ORDER BY starts_on DESC, id DESC', ARRAY_A ) ?: array() as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- nome di tabella interno
			$due   = self::communication_due( (string) $c['starts_on'], FiscalRules::int( FiscalRules::SPORT_RASD_DAY, (string) $c['starts_on'] ) );
			$p     = Plugin::people()->get( (int) $c['person_id'] );
			$out[] = $c + array( 'person' => $p ? trim( $p['last_name'] . ' ' . $p['first_name'] ) : '', 'due_on' => $due, 'comm_status' => ! empty( $c['communicated_on'] ) ? 'done' : ( $due < $today ? 'overdue' : 'pending' ) );
		}
		return $out;
	}

	// ---------- Compensi ----------

	/** @throws \InvalidArgumentException */
	public static function add_payment( int $contract_id, string $paid_on, int $gross, string $notes = '' ): int {
		$c = self::contract( $contract_id );
		if ( ! $c ) {
			throw new \InvalidArgumentException( Texts::t( 'Rapporto non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! LoanRules::is_date( $paid_on ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Indica la data del pagamento.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $paid_on < (string) $c['starts_on'] ) {
			throw new \InvalidArgumentException( Texts::t( 'Il pagamento non può essere prima dell\'inizio del rapporto.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $gross <= 0 ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'importo deve essere maggiore di zero.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		Db::db()->insert( Db::t( 'sport_payments' ), array( 'contract_id' => $contract_id, 'person_id' => (int) $c['person_id'], 'paid_on' => $paid_on, 'gross_cents' => $gross, 'notes' => mb_substr( sanitize_text_field( $notes ), 0, 255 ), 'created_at' => Db::now() ) );
		$id = (int) Db::db()->insert_id;
		Audit::log( 'sport.payment_added', 'person', (int) $c['person_id'], array( 'cents' => $gross ) );
		return $id;
	}

	/** @throws \InvalidArgumentException */
	public static function delete_payment( int $id ): void {
		$p = Db::db()->get_row( Db::db()->prepare( 'SELECT * FROM ' . Db::t( 'sport_payments' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
		if ( ! $p ) {
			throw new \InvalidArgumentException( Texts::t( 'Compenso non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		Db::db()->delete( Db::t( 'sport_payments' ), array( 'id' => $id ) );
		Audit::log( 'sport.payment_deleted', 'person', (int) $p['person_id'], array() );
	}

	/** Compensi dichiarati dal collaboratore per gli altri incarichi sportivi dell'anno (autodichiarazione firmata). @throws \InvalidArgumentException */
	public static function declare_other( int $person_id, int $year, int $cents, string $signed_on ): void {
		self::person_ok( $person_id );
		if ( $year < 2000 || $year > 2100 ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'anno non è valido.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $cents < 0 ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'importo non può essere negativo.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! LoanRules::is_date( $signed_on ) || $signed_on > Db::today() ) {
			throw new \InvalidArgumentException( Texts::t( 'Indica la data in cui il collaboratore ha firmato l\'autodichiarazione (non nel futuro).' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$t  = Db::t( 'sport_other_income' );
		$id = (int) Db::db()->get_var( Db::db()->prepare( "SELECT id FROM $t WHERE person_id = %d AND year = %d", $person_id, $year ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome di tabella interno
		$row = array( 'other_cents' => $cents, 'declared_on' => Db::today(), 'signed_on' => $signed_on );
		if ( $id ) {
			Db::db()->update( $t, $row, array( 'id' => $id ) );
		} else {
			Db::db()->insert( $t, $row + array( 'person_id' => $person_id, 'year' => $year ) );
		}
		self::$has_rows = true;
		Audit::log( 'sport.other_income_declared', 'person', $person_id, array( 'year' => $year, 'cents' => $cents ) );
	}

	/** I compensi dell'anno solare con la divisione calcolata in ordine di pagamento per persona. @return array<int,array> */
	public static function payments( int $year ): array {
		$db     = Db::db();
		$others = array();
		foreach ( $db->get_results( $db->prepare( 'SELECT person_id, other_cents FROM ' . Db::t( 'sport_other_income' ) . ' WHERE year = %d', $year ), ARRAY_A ) ?: array() as $o ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
			$others[ (int) $o['person_id'] ] = (int) $o['other_cents'];
		}
		$running = $others;
		$out     = array();
		foreach ( $db->get_results( $db->prepare( 'SELECT p.*, c.role FROM ' . Db::t( 'sport_payments' ) . ' p JOIN ' . Db::t( 'sport_contracts' ) . ' c ON c.id = p.contract_id WHERE p.paid_on BETWEEN %s AND %s ORDER BY p.paid_on, p.created_at, p.id', $year . '-01-01', $year . '-12-31' ), ARRAY_A ) ?: array() as $p ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
			$pid                             = (int) $p['person_id'];
			$prior                           = $running[ $pid ] ?? 0;
			list( $cfree, $tfree, $wh )      = self::rules( (string) $p['paid_on'] );
			$s                               = self::split( $prior, (int) $p['gross_cents'], $cfree, $tfree, $wh );
			$running[ $pid ]                 = $prior + (int) $p['gross_cents'];
			$person                          = Plugin::people()->get( $pid );
			$out[]                           = array( 'id' => (int) $p['id'], 'person_id' => $pid, 'person' => $person ? trim( $person['last_name'] . ' ' . $person['first_name'] ) : '', 'role' => self::roles()[ $p['role'] ] ?? (string) $p['role'], 'paid_on' => (string) $p['paid_on'], 'gross' => (int) $p['gross_cents'], 'prior' => $prior, 'notes' => (string) $p['notes'] ) + $s;
		}
		return $out;
	}

	/** Riepilogo dell'anno per persona: altri incarichi, compensi, cumulo, imponibile, base contributiva, ritenuta, netto, fascia. */
	public static function summary( int $year ): array {
		$by = array();
		foreach ( self::payments( $year ) as $p ) {
			$r = $by[ $p['person_id'] ] ?? array( 'name' => $p['person'], 'gross' => 0, 'taxable' => 0, 'exempt' => 0, 'base' => 0, 'withholding' => 0, 'net' => 0 );
			foreach ( array( 'gross', 'taxable', 'exempt', 'base', 'withholding', 'net' ) as $k ) {
				$r[ $k ] += $p[ $k ];
			}
			$by[ $p['person_id'] ] = $r;
		}
		$db = Db::db();
		foreach ( $db->get_results( $db->prepare( 'SELECT * FROM ' . Db::t( 'sport_other_income' ) . ' WHERE year = %d', $year ), ARRAY_A ) ?: array() as $o ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
			$pid = (int) $o['person_id'];
			if ( ! isset( $by[ $pid ] ) ) {
				$person     = Plugin::people()->get( $pid );
				$by[ $pid ] = array( 'name' => $person ? trim( $person['last_name'] . ' ' . $person['first_name'] ) : '', 'gross' => 0, 'taxable' => 0, 'exempt' => 0, 'base' => 0, 'withholding' => 0, 'net' => 0 );
			}
			$by[ $pid ] += array( 'other' => (int) $o['other_cents'], 'signed_on' => (string) $o['signed_on'] );
		}
		list( $cfree, $tfree ) = self::rules( $year . '-12-31' );
		$out                   = array();
		foreach ( $by as $pid => $r ) {
			$r    += array( 'other' => 0, 'signed_on' => null );
			$out[] = $r + array( 'person_id' => $pid, 'cumulative' => $r['other'] + $r['gross'], 'band' => self::band( $r['other'] + $r['gross'], $cfree, $tfree ) );
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	/** Persona eliminata o resa anonima: rapporti, compensi e dichiarazioni si cancellano. @param int|string $person_id */
	/** C'è almeno un rapporto o una dichiarazione? Si chiede una volta per richiesta: senza dati l'eliminazione di una persona non costa query. @var bool|null */
	private static $has_rows = null;

	public static function person_deleted( $person_id ): void {
		if ( null === self::$has_rows ) {
			self::$has_rows = (bool) Db::db()->get_var( 'SELECT 1 FROM ' . Db::t( 'sport_contracts' ) . ' LIMIT 1' ) || (bool) Db::db()->get_var( 'SELECT 1 FROM ' . Db::t( 'sport_other_income' ) . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- nomi di tabella interni
		}
		if ( ! self::$has_rows ) {
			return;
		}
		foreach ( array( 'sport_payments', 'sport_contracts', 'sport_other_income' ) as $t ) {
			Db::db()->delete( Db::t( $t ), array( 'person_id' => (int) $person_id ) );
		}
	}
}
