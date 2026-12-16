<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Soci, ospiti e tessere. Ogni socio (fondatore, ordinario, volontario) corrisponde a un utente
 * WordPress (email obbligatoria); l'ospite è una persona collegata al socio che lo ospita.
 * Gli errori di regola sono \InvalidArgumentException con un messaggio mostrabile all'utente.
 */
class PeopleService {

	private function db(): \wpdb {
		return Db::db();
	}

	// ---------- Lettura ----------

	public function get( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE id = %d AND deleted_at IS NULL', $id ), ARRAY_A );
		return $row ?: null;
	}

	/** Le schede (non cancellate) delle persone con gli id dati, in una sola lettura: id => riga, come {@see get()}. */
	public function get_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		foreach ( $this->db()->get_results( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND id IN (' . implode( ',', $ids ) . ')', ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- id interi
			$out[ (int) $r['id'] ] = $r;
		}
		return $out;
	}

	public function full_name( array $p ): string {
		return trim( $p['first_name'] . ' ' . $p['last_name'] );
	}

	public function find_by_card( string $card, ?int $except_id = null ): ?array {
		$row = $this->db()->get_row(
			$this->db()->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND card_number = %s AND id <> %d LIMIT 1', $card, (int) $except_id ), // il confronto del database non distingue maiuscole e minuscole: usa l'indice della tessera
			ARRAY_A
		);
		return $row ?: null;
	}

	public function find_by_email( string $email, ?int $except_id = null ): ?array {
		$row = $this->db()->get_row(
			$this->db()->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND email = %s AND id <> %d LIMIT 1', strtolower( trim( $email ) ), (int) $except_id ), // le email si salvano in minuscolo: il confronto usa l'indice
			ARRAY_A
		);
		return $row ?: null;
	}

	/** Prossimo numero libero: massimo tra le tessere puramente numeriche + 1. */
	public function next_free_card(): string {
		$max = (int) $this->db()->get_var( 'SELECT MAX(CAST(card_number AS UNSIGNED)) FROM ' . Db::t( 'people' ) . " WHERE deleted_at IS NULL AND card_number REGEXP '^[0-9]{1,18}\$'" ); // il massimo lo calcola il database: niente elenco di tutte le tessere in memoria
		return (string) ( $max + 1 );
	}

	/**
	 * @param array $f type, q (testo libero), status (active|expired), host_id
	 * @return array[] righe con 'active_until' (ultimo giorno di validità della tessera) e 'host_name'
	 */
	public function search( array $f = array() ): array {
		return $this->query_people( $f, false, true );
	}

	/** Colonne dell'elenco leggero: quanto serve a scegliere una persona e ai filtri di stato (non tutte le colonne della scheda). */
	const LIGHT_COLUMNS = 'p.id, p.type, p.first_name, p.last_name, p.card_number, p.level_id, p.family_head_id, p.host_person_id, p.suspended_at, p.wp_user_id, p.privacy_consent_at, p.rules_accepted_at, p.rules_accepted_version';

	/**
	 * Le stesse persone di {@see search()}, con gli stessi filtri e nello stesso ordine, ma con le sole colonne per scegliere una persona
	 * (id, tipo, nome, cognome, tessera, livello, nucleo, ospitante e i dati dei filtri di stato). Per le tendine e per gli elenchi che poi
	 * leggono per intero solo le righe mostrate. 'active_until' c'è solo se lo chiedi o se il filtro di stato lo richiede.
	 *
	 * @param array $f stessi filtri di search()
	 */
	public function search_light( array $f = array(), bool $with_until = false ): array {
		return $this->query_people( $f, true, $with_until );
	}

	/** Righe complete, come quelle di search(), delle sole persone con gli id dati e nell'ordine degli id (chi non è più in anagrafica manca). */
	public function search_ids( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$by = array();
		foreach ( $this->query_people( array( 'ids' => $ids ), false, true ) as $r ) {
			$by[ (int) $r['id'] ] = $r;
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $by[ $id ] ) ) {
				$out[] = $by[ $id ];
			}
		}
		return $out;
	}

	/** La scadenza della tessera (vedi active_until) come colonna calcolata: tre segnaposto con la data di oggi. */
	private function until_sql(): string {
		return '(SELECT MAX(m.valid_to) FROM ' . Db::t( 'memberships' ) . ' m WHERE m.person_id = p.id AND m.deleted_at IS NULL AND (m.valid_from <= %s OR EXISTS (SELECT 1 FROM ' . Db::t( 'memberships' ) . ' c WHERE c.person_id = p.id AND c.deleted_at IS NULL AND c.valid_from <= %s AND c.valid_to >= %s)))';
	}

	/**
	 * Condizioni dell'elenco (anche il filtro di stato, fatto dal database) e relativi valori, nell'ordine dei segnaposto.
	 *
	 * @return array{0:string[],1:array}
	 */
	private function people_filter( array $f, string $today ): array {
		$db    = $this->db();
		$where = array( 'p.deleted_at IS NULL', 'p.anonymized_at IS NULL' ); // le persone anonimizzate non compaiono più negli elenchi
		if ( empty( $f['applications'] ) ) {
			$where[] = 'p.application_status IS NULL'; // chi ha chiesto di aderire e non è ancora stato approvato non è nell'anagrafica
		} else {
			$where[] = 'p.application_status = \'requested\'';
		}
		$args = array();
		if ( ! empty( $f['ids'] ) ) {
			$where[] = 'p.id IN (' . implode( ',', array_map( 'intval', (array) $f['ids'] ) ) . ')';
		}
		if ( ! empty( $f['type'] ) ) {
			$where[] = 'p.type = %s';
			$args[]  = $f['type'];
		}
		if ( ! empty( $f['host_id'] ) ) {
			$where[] = 'p.host_person_id = %d';
			$args[]  = (int) $f['host_id'];
		}
		if ( isset( $f['q'] ) && '' !== trim( $f['q'] ) ) {
			$like    = '%' . $db->esc_like( trim( $f['q'] ) ) . '%';
			$where[] = '(p.first_name LIKE %s OR p.last_name LIKE %s OR CONCAT(p.first_name, " ", p.last_name) LIKE %s OR CONCAT(p.last_name, " ", p.first_name) LIKE %s OR p.card_number LIKE %s OR p.email LIKE %s OR p.tax_code LIKE %s)';
			array_push( $args, $like, $like, $like, $like, $like, $like, $like );
		}
		if ( ! empty( $f['status'] ) ) {
			$status  = (string) $f['status'];
			$members = MemberType::card_types();
			$in      = '(' . implode( ',', array_fill( 0, count( $members ), '%s' ) ) . ')';
			if ( 'norules' === $status ) {
				if ( ! Regulation::enabled() ) {
					$where[] = '1 = 0'; // senza regolamento nessuno deve accettarlo
				} else {
					$where[] = 'p.type IN ' . $in . ' AND NOT (p.rules_accepted_at IS NOT NULL AND COALESCE(BINARY p.rules_accepted_version, \'\') = %s)';
					array_push( $args, ...$members );
					$args[] = Regulation::version();
				}
			} elseif ( 'noconsent' === $status ) {
				$where[] = 'p.privacy_consent_at IS NULL';
			} elseif ( 'noaccess' === $status ) {
				$where[] = 'p.type <> %s AND (p.wp_user_id IS NULL OR p.wp_user_id = 0)'; // soci e genitori/tutori, non gli ospiti
				$args[]  = MemberType::GUEST;
			} elseif ( 'suspended' === $status ) {
				$where[] = 'p.type IN ' . $in . ' AND p.suspended_at IS NOT NULL';
				array_push( $args, ...$members );
			} else { // active: tessera valida; ogni altro valore (expired): scaduta o senza tessera
				$where[] = 'p.type IN ' . $in . ' AND ' . ( 'active' === $status ? $this->until_sql() . ' >= %s' : '(' . $this->until_sql() . ' IS NULL OR ' . $this->until_sql() . ' < %s)' );
				array_push( $args, ...$members );
				if ( 'active' === $status ) {
					array_push( $args, $today, $today, $today, $today );
				} else {
					array_push( $args, $today, $today, $today, $today, $today, $today, $today );
				}
			}
		}
		return array( $where, $args );
	}

	private function query_people( array $f, bool $light, bool $with_until ): array {
		$db    = $this->db();
		$today = Db::today();
		$state = isset( $f['status'] ) ? (string) $f['status'] : '';
		if ( '' !== $state && ! in_array( $state, array( 'norules', 'noconsent', 'noaccess', 'suspended' ), true ) ) {
			$with_until = true; // «tessera valida» e «scaduta»: la riga porta anche la scadenza
		}
		$flt  = $this->people_filter( $f, $today );
		$args = array_merge( $with_until ? array( $today, $today, $today ) : array(), $flt[1] ); // tre volte: serve alla scadenza della tessera (vedi active_until)
		$sql  = 'SELECT ' . ( $light ? self::LIGHT_COLUMNS : 'p.*' )
			. ( $with_until ? ', ' . $this->until_sql() . ' AS active_until' : '' )
			. ( $light ? '' : ', CONCAT(h.first_name, " ", h.last_name) AS host_name' )
			. ' FROM ' . Db::t( 'people' ) . ' p' . ( $light ? '' : ' LEFT JOIN ' . Db::t( 'people' ) . ' h ON h.id = p.host_person_id' )
			. ' WHERE ' . implode( ' AND ', $flt[0] ) . ' ORDER BY p.last_name, p.first_name, p.id';
		if ( ! empty( $f['limit'] ) ) { // una pagina dell'elenco, nello stesso ordine di sempre (le esportazioni lo leggono a blocchi)
			$sql   .= ' LIMIT %d OFFSET %d';
			$args[] = (int) $f['limit'];
			$args[] = max( 0, (int) ( $f['offset'] ?? 0 ) );
		}
		$sql = $args ? (string) $db->prepare( $sql, $args ) : $sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni, valori nei segnaposto
		$run = static function () use ( $db, $sql ): array {
			return $db->get_results( $sql, ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- già preparata sopra (senza segnaposto non c'è nulla da preparare)
		};
		// L'elenco leggero (tendine e scelte) con una cache degli oggetti persistente vale anche per le richieste dopo, finché nessuno scrive
		// persone o tessere. La chiave è la query intera: contiene filtri, data di oggi e versione del regolamento. Non dipende da chi guarda.
		return $light ? (array) SharedMemo::remember( 'people_light', $sql, $run ) : $run();
	}

	/** Quante persone ha {@see search()} con gli stessi filtri, contate dal database (senza portare in memoria le righe). */
	public function count_people( array $f = array() ): int {
		$db  = $this->db();
		$flt = $this->people_filter( $f, Db::today() );
		$sql = 'SELECT COUNT(*) FROM ' . Db::t( 'people' ) . ' p WHERE ' . implode( ' AND ', $flt[0] );
		return (int) $db->get_var( $flt[1] ? $db->prepare( $sql, $flt[1] ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- senza segnaposto non c'è nulla da preparare
	}

	public function guests_of( int $member_id ): array {
		return $this->search( array( 'host_id' => $member_id ) );
	}

	/** I minori (e i ragazzi ancora collegati) di cui il socio è tutore. */
	public function dependents_of( int $guardian_id ): array {
		return Guardians::dependents_of( $guardian_id );
	}

	/** Chi un socio gestisce dalla sua area: i suoi ospiti e le persone di cui è tutore. */
	public function managed_by( int $member_id ): array {
		return array_merge( $this->guests_of( $member_id ), $this->dependents_of( $member_id ) );
	}

	/**
	 * Fino a quando vale la tessera: la scadenza PIÙ LONTANA tra le tessere del socio. Se oggi è in regola e ha già pagato anche l'anno dopo,
	 * la scadenza è la fine di quell'anno. Se non è in regola, conta l'ultima tessera già iniziata (le future da sole non lo rendono socio in regola).
	 */
	public function active_until( int $person_id, ?string $date = null ): ?string {
		$date = $date ?? Db::today();
		$v    = $this->db()->get_var(
			$this->db()->prepare(
				'SELECT MAX(m.valid_to) FROM ' . Db::t( 'memberships' ) . ' m WHERE m.person_id = %d AND m.deleted_at IS NULL AND (m.valid_from <= %s OR EXISTS (SELECT 1 FROM ' . Db::t( 'memberships' ) . ' c WHERE c.person_id = m.person_id AND c.deleted_at IS NULL AND c.valid_from <= %s AND c.valid_to >= %s))',
				$person_id,
				$date,
				$date,
				$date
			)
		);
		return $v ?: null;
	}

	/** Quante persone in anagrafica hanno la tessera (a rinnovo manuale, non sospese) scaduta o in scadenza entro $until: stesso conto di search() ma fatto dal database. */
	public function count_renewals_due( string $until ): int {
		$db    = $this->db();
		$today = Db::today();
		$sql   = 'SELECT COUNT(*) FROM ' . Db::t( 'people' ) . ' p '
			. 'WHERE p.deleted_at IS NULL AND p.anonymized_at IS NULL AND p.application_status IS NULL AND p.suspended_at IS NULL AND p.type <> %s AND p.type <> %s '
			. 'AND (SELECT MAX(m.valid_to) FROM ' . Db::t( 'memberships' ) . ' m WHERE m.person_id = p.id AND m.deleted_at IS NULL AND (m.valid_from <= %s OR EXISTS (SELECT 1 FROM ' . Db::t( 'memberships' ) . ' c WHERE c.person_id = p.id AND c.deleted_at IS NULL AND c.valid_from <= %s AND c.valid_to >= %s))) <= %s';
		return (int) $db->get_var( $db->prepare( $sql, MemberType::GUEST, MemberType::FOUNDER, $today, $today, $today, $until ) );
	}

	public function is_active_member( int $person_id, ?string $date = null ): bool {
		if ( $this->is_suspended( $person_id ) ) {
			return false; // un socio sospeso è inattivo anche con la tessera valida
		}
		$date  = $date ?? Db::today();
		$until = $this->active_until( $person_id, $date );
		return null !== $until && $until >= $date;
	}

	// ---------- Consiglio direttivo ----------

	/** Soci con una carica: presidente, poi vicepresidente, poi consiglieri. Ognuno con 'in_regola' (tessera valida e non sospeso). */
	public function board(): array {
		$rows = $this->db()->get_results( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND board_role IS NOT NULL AND board_role <> \'\' ORDER BY last_name, first_name', ARRAY_A ) ?: array();
		$order = array_flip( array_keys( BoardRole::labels() ) );
		foreach ( $rows as &$r ) {
			$r['in_regola'] = $this->is_active_member( (int) $r['id'] );
		}
		unset( $r );
		usort(
			$rows,
			function ( $a, $b ) use ( $order ) {
				return ( $order[ $a['board_role'] ] ?? 9 ) <=> ( $order[ $b['board_role'] ] ?? 9 );
			}
		);
		return $rows;
	}

	/**
	 * Assegna (o toglie, con null) una carica. Solo soci fondatori e ordinari in regola; i posti sono limitati (1 presidente, 1 vicepresidente, N consiglieri).
	 *
	 * @throws \InvalidArgumentException
	 */
	public function set_board_role( int $person_id, ?string $role ): void {
		$p = $this->get( $person_id );
		if ( ! $p ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		$role = null === $role || '' === $role ? null : $role;
		if ( null !== $role ) {
			if ( ! BoardRole::is_valid( $role ) ) {
				throw new \InvalidArgumentException( 'Carica non valida.' );
			}
			if ( ! BoardRole::eligible_type( $p['type'] ) ) {
				throw new \InvalidArgumentException( 'Una carica può averla solo un socio fondatore o ordinario.' );
			}
			if ( ! $this->is_active_member( $person_id ) ) {
				throw new \InvalidArgumentException( 'Per avere una carica il socio deve essere in regola con la tessera.' );
			}
			if ( (string) $p['board_role'] !== $role ) {
				$taken = (int) $this->db()->get_var( $this->db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND board_role = %s AND id <> %d', $role, $person_id ) );
				$max   = BoardRole::seats( $role, Settings::councillors() );
				if ( $taken >= $max ) {
					throw new \InvalidArgumentException( 'Posti già coperti per questa carica (' . $max . '): togli prima la carica a qualcun altro.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
				}
			}
		}
		$this->db()->update( Db::t( 'people' ), array( 'board_role' => $role ), array( 'id' => $person_id ) );
		Audit::log( 'board.role', 'person', $person_id, array( 'role' => $role ) );
	}

	/**
	 * Livello di socio (null = quello predefinito della base) e capofamiglia (null = nessun nucleo familiare).
	 * Il livello deve avere la stessa base del tipo della persona; il capofamiglia deve essere un socio e non un familiare a sua volta.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function set_level_and_family( int $person_id, ?int $level_id, ?int $head_id ): void {
		$p = $this->get( $person_id );
		if ( ! $p ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		$level_id = $level_id ? $level_id : null;
		$head_id  = $head_id ? $head_id : null;
		if ( ! MemberType::is_member( $p['type'] ) ) {
			$level_id = null;
			$head_id  = null; // gli ospiti non hanno livello né nucleo familiare
		}
		if ( null !== $level_id ) {
			$lv = Levels::get( $level_id );
			if ( ! $lv ) {
				throw new \InvalidArgumentException( 'Livello non trovato.' );
			}
			if ( $lv['base_type'] !== $p['type'] ) {
				throw new \InvalidArgumentException( 'Il livello «' . $lv['name'] . '» non corrisponde al tipo scelto (' . MemberType::label( $p['type'] ) . ').' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
			if ( ! (int) $lv['active'] && (int) $p['level_id'] !== $level_id ) {
				throw new \InvalidArgumentException( 'Il livello «' . $lv['name'] . '» non è più attivo.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
		}
		if ( null !== $head_id ) {
			$head = $this->get( $head_id );
			if ( ! $head || ! MemberType::is_member( $head['type'] ) ) {
				throw new \InvalidArgumentException( 'Il capofamiglia deve essere un socio.' );
			}
			if ( $head_id === $person_id ) {
				throw new \InvalidArgumentException( 'Una persona non può essere capofamiglia di se stessa.' );
			}
			if ( ! empty( $head['family_head_id'] ) ) {
				throw new \InvalidArgumentException( 'Il capofamiglia scelto è a sua volta familiare di qualcun altro: scegli il capofamiglia del nucleo.' );
			}
			if ( (int) $this->db()->get_var( $this->db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND family_head_id = %d', $person_id ) ) > 0 ) {
				throw new \InvalidArgumentException( 'Questo socio è già capofamiglia di altri soci: togli prima loro dal nucleo.' );
			}
		}
		$this->db()->update( Db::t( 'people' ), array( 'level_id' => $level_id, 'family_head_id' => $head_id, 'updated_at' => Db::now() ), array( 'id' => $person_id ) );
		Audit::log( 'person.level', 'person', $person_id, array( 'level' => $level_id, 'head' => $head_id ) );
	}

	/** Familiari di un capofamiglia. @return array[] */
	public function family_of( int $head_id ): array {
		return $this->db()->get_results( $this->db()->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE deleted_at IS NULL AND family_head_id = %d ORDER BY last_name, first_name', $head_id ), ARRAY_A ) ?: array();
	}

	// ---------- Profilo completo (indirizzo e codice fiscale) ----------

	/**
	 * Che cosa manca al profilo di un socio per essere completo: codice fiscale valido, indirizzo, CAP e comune. La provincia è facoltativa.
	 *
	 * @return string[] etichette dei dati mancanti (vuoto = completo)
	 */
	public function profile_missing( array $p ): array {
		$out = array();
		if ( ! TaxCode::is_valid( (string) ( $p['tax_code'] ?? '' ) ) ) {
			$out[] = 'codice fiscale';
		}
		foreach ( array( 'address' => 'indirizzo', 'zip' => 'CAP', 'city' => 'comune' ) as $k => $label ) {
			if ( '' === trim( (string) ( $p[ $k ] ?? '' ) ) ) {
				$out[] = $label;
			}
		}
		return $out;
	}

	public function profile_complete( array $p ): bool {
		return array() === $this->profile_missing( $p );
	}

	/** Il socio sceglie se altri soci possono prenotare per suo conto (di partenza sì). */
	public function set_no_booking_by_others( int $person_id, bool $no ): void {
		$p = $this->get( $person_id );
		if ( ! $p || (bool) (int) $p['no_booking_by_others'] === $no ) {
			return;
		}
		$this->db()->update( Db::t( 'people' ), array( 'no_booking_by_others' => $no ? 1 : 0, 'updated_at' => Db::now() ), array( 'id' => $person_id ) );
		Audit::log( 'person.booking_by_others', 'person', $person_id, array( 'allowed' => $no ? 0 : 1 ) );
	}

	/** Segna che il socio deve completare il profilo (si è attivato dal sito) oppure che lo ha fatto. */
	public function set_profile_due( int $person_id, bool $due ): void {
		$this->db()->update( Db::t( 'people' ), array( 'profile_due' => $due ? 1 : 0 ), array( 'id' => $person_id ) );
	}

	/** Il socio si è attivato dal sito e non ha ancora completato il profilo: finché è così (e se il blocco è attivo) non può prenotare né pagare online. */
	public function profile_blocks( array $p ): bool {
		return ! empty( $p['profile_due'] ) && Limits::flag( 'profile_gate' ) && ! $this->profile_complete( $p );
	}

	public function is_suspended( int $person_id ): bool {
		return (bool) $this->db()->get_var( $this->db()->prepare( 'SELECT suspended_at FROM ' . Db::t( 'people' ) . ' WHERE id = %d', $person_id ) );
	}

	/** Sospende un socio (inattivo: non prenota e non compare tra quelli da rinnovare) finché non rinnova o non lo si riattiva. */
	public function suspend( int $person_id ): void {
		$p = $this->get( $person_id );
		if ( ! $p || ! MemberType::has_card( $p['type'] ) || MemberType::is_auto_renewed( $p['type'] ) ) {
			throw new \InvalidArgumentException( 'Si possono sospendere solo i soci (non i fondatori né gli ospiti).' );
		}
		$this->db()->update( Db::t( 'people' ), array( 'suspended_at' => Db::now() ), array( 'id' => $person_id ) );
		Audit::log( 'person.suspended', 'person', $person_id );
	}

	/**
	 * Sospende i soci con la tessera scaduta da più di $months mesi (non i fondatori, né chi non ha mai pagato).
	 *
	 * @return int soci sospesi
	 */
	public function suspend_expired( int $months = 8 ): int {
		$ids = array();
		foreach ( $this->expired_for_months( $months ) as $p ) {
			$this->suspend( (int) $p['id'] );
			$ids[] = (int) $p['id'];
		}
		if ( $ids ) {
			do_action( 'asem_members_suspended_expired', $ids ); // soci sospesi perché non hanno rinnovato: un'estensione ne chiude le quote da incassare
		}
		return count( $ids );
	}

	/** Soci attivi in anagrafica con la tessera scaduta da più di $months mesi. @return array[] */
	public function expired_for_months( int $months = 8 ): array {
		$limit = gmdate( 'Y-m-d', strtotime( Db::today() . ' -' . $months . ' months' ) );
		$out   = array();
		foreach ( $this->search_light( array(), true ) as $p ) { // servono solo tipo, sospensione e scadenza
			if ( ! MemberType::has_card( $p['type'] ) || MemberType::is_auto_renewed( $p['type'] ) || ! empty( $p['suspended_at'] ) || empty( $p['active_until'] ) ) {
				continue;
			}
			if ( $p['active_until'] < $limit ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	public function reactivate( int $person_id ): void {
		$p = $this->get( $person_id );
		if ( ! $p ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		if ( ! empty( $p['left_on'] ) ) {
			throw new \InvalidArgumentException( 'Ha lasciato l\'associazione: per riammettere il socio togli prima la cessazione dal riquadro «Libro soci».' );
		}
		$this->db()->update( Db::t( 'people' ), array( 'suspended_at' => null ), array( 'id' => $person_id ) );
		Audit::log( 'person.reactivated', 'person', $person_id );
	}

	/** Iscrizioni (tessere) di una persona, dalla più recente. */
	public function memberships( int $person_id ): array {
		return $this->db()->get_results(
			$this->db()->prepare( 'SELECT * FROM ' . Db::t( 'memberships' ) . ' WHERE person_id = %d AND deleted_at IS NULL ORDER BY valid_from DESC', $person_id ),
			ARRAY_A
		) ?: array();
	}

	/** Numero di soci iscritti nell'anno sociale, per tipo. @return array tipo => numero */
	public function count_by_type_for_year( SocialYear $year ): array {
		$db   = $this->db();
		$rows = $db->get_results(
			$db->prepare(
				'SELECT p.type, COUNT(DISTINCT p.id) AS n FROM ' . Db::t( 'people' ) . ' p JOIN ' . Db::t( 'memberships' ) . ' m ON m.person_id = p.id '
				. 'AND m.deleted_at IS NULL AND m.valid_from <= %s AND m.valid_to >= %s WHERE p.deleted_at IS NULL GROUP BY p.type',
				$year->end()->format( 'Y-m-d' ),
				$year->start()->format( 'Y-m-d' )
			),
			ARRAY_A
		) ?: array();
		$out = array();
		foreach ( $rows as $r ) {
			$out[ $r['type'] ] = (int) $r['n'];
		}
		return $out;
	}

	// ---------- Scrittura ----------

	private function normalize( array $d ): array {
		$t = function ( $k ) use ( $d ) {
			$v = isset( $d[ $k ] ) ? Text::plain( (string) $d[ $k ] ) : ''; // niente tag nei testi, da qualunque strada arrivino (modulo, import, ripristino)
			return '' === $v ? null : $v;
		};
		return array(
			'type'           => (string) ( $d['type'] ?? '' ),
			'card_number'    => $t( 'card_number' ),
			'first_name'     => (string) ( $t( 'first_name' ) ?? '' ),
			'last_name'      => (string) ( $t( 'last_name' ) ?? '' ),
			'email'          => null === $t( 'email' ) ? null : strtolower( $t( 'email' ) ),
			'phone'          => $t( 'phone' ),
			'tax_code'       => null === $t( 'tax_code' ) ? null : strtoupper( str_replace( ' ', '', $t( 'tax_code' ) ) ),
			'birth_date'     => null === $t( 'birth_date' ) ? null : ( Age::parse( (string) $t( 'birth_date' ) ) ?? (string) $t( 'birth_date' ) ),
			'birth_place'    => $t( 'birth_place' ),
			'address'        => $t( 'address' ),
			'zip'            => $t( 'zip' ),
			'city'           => $t( 'city' ),
			'province'       => null === $t( 'province' ) ? null : strtoupper( $t( 'province' ) ),
			'host_person_id' => ! empty( $d['host_person_id'] ) ? (int) $d['host_person_id'] : null,
			'joined_on'      => $t( 'joined_on' ),
			'approved_on'    => $t( 'approved_on' ),
			'notes'          => $t( 'notes' ),
			'prior_visits'   => max( 0, min( 9999, (int) ( $d['prior_visits'] ?? 0 ) ) ),
			'image_consent'  => isset( $d['image_consent'] ) && in_array( (string) $d['image_consent'], array( '0', '1' ), true ) ? (int) $d['image_consent'] : null,
			'affiliation_role' => MembershipRoles::is_valid( $d['affiliation_role'] ?? null ) ? (string) $d['affiliation_role'] : null,
			'subject_kind'   => RuntsRules::kind( $d['subject_kind'] ?? '' ), // persona fisica o ente (la denominazione sta in «cognome»)
			'runts_same_section' => isset( $d['runts_same_section'] ) && in_array( (string) $d['runts_same_section'], array( '0', '1' ), true ) ? (int) $d['runts_same_section'] : null,
		);
	}

	/** Chi risponde della liberatoria immagini: per un minore il tutore che opera sul sito, per un maggiorenne nessuno (è lui). */
	private function image_consent_giver( array $person ): ?int {
		if ( ! Age::is_minor( $person['birth_date'] ?? null, Db::today() ) ) {
			return null;
		}
		$g = Guardians::operative_of( (int) $person['id'] );
		return $g ? (int) $g['id'] : null;
	}

	private function assert_valid( array $d, ?int $except_id ): void {
		$host   = $d['host_person_id'] ? $this->get( (int) $d['host_person_id'] ) : null;
		$errors = Rules::validate_person( $d, $host, array( 'phone' => ! Limits::flag( 'guest_phone_required' ), 'host' => ! Limits::flag( 'guest_host_required' ) ) );
		if ( null !== $d['notes'] && mb_strlen( (string) $d['notes'] ) > 2000 ) {
			$errors[] = Texts::t( 'Le note sono troppo lunghe: al massimo 2.000 caratteri.' );
		}
		if ( $errors ) {
			throw new \InvalidArgumentException( implode( ' ', $errors ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( null !== $d['card_number'] ) {
			$holder = $this->find_by_card( $d['card_number'], $except_id );
			if ( $holder ) {
				$staff = current_user_can( Plugin::CAP ) || current_user_can( Plugin::CAP_OPS ); // il nome di chi ha già il dato lo vede solo la segreteria: gli altri non possono scoprire chi è socio
				throw new \InvalidArgumentException( $staff ? 'La tessera ' . $d['card_number'] . ' è già assegnata a ' . $this->full_name( $holder ) . '.' : 'Questo numero di tessera non si può usare: scrivi alla segreteria.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
		}
		if ( null !== $d['email'] ) {
			$holder = $this->find_by_email( $d['email'], $except_id );
			if ( $holder ) {
				$staff = current_user_can( Plugin::CAP ) || current_user_can( Plugin::CAP_OPS );
				throw new \InvalidArgumentException( $staff ? 'L\'email ' . $d['email'] . ' è già usata da ' . $this->full_name( $holder ) . '.' : 'Questa email non si può usare: scrivi alla segreteria.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
			}
		}
	}

	/** Crea una persona. Per i soci crea (o collega) l'utente WordPress con la stessa email. */
	public function create( array $input ): int {
		$d = $this->normalize( $input );
		if ( MemberType::GUEST === $d['type'] && ! Settings::guests_enabled() ) {
			throw new \InvalidArgumentException( 'L\'ente non accetta ospiti: si possono registrare solo soci.' );
		}
		$this->assert_valid( $d, null );

		$user_id = null;
		if ( MemberType::can_login( $d['type'] ) && null !== $d['email'] && MemberSession::wp_users_wanted() ) { // senza email: nessun utente finché il socio non si attiva col suo link; con l'accesso proprio i soci semplici non hanno un utente WordPress, salvo scelta dell'amministratore
			$user_id = $this->ensure_wp_user( $d, null ) ?: null; // 0 = l'email è di un dipendente: nessun collegamento
		}
		$now = Db::now();
		$ok  = $this->db()->insert(
			Db::t( 'people' ),
			array(
				'wp_user_id'     => $user_id,
				'type'           => $d['type'],
				'card_number'    => $d['card_number'],
				'first_name'     => $d['first_name'],
				'last_name'      => $d['last_name'],
				'email'          => $d['email'],
				'phone'          => $d['phone'],
				'tax_code'       => $d['tax_code'], 'birth_date' => $d['birth_date'],
				'birth_place'    => $d['birth_place'],
				'address'        => $d['address'],
				'zip'            => $d['zip'],
				'city'           => $d['city'],
				'province'       => $d['province'],
				'host_person_id' => $d['host_person_id'],
				'joined_on'      => $d['joined_on'] ?: Db::today(),
				'approved_on'    => $d['approved_on'],
				'notes'          => $d['notes'],
				'prior_visits'   => $d['prior_visits'],
				'affiliation_role' => $d['affiliation_role'],
				'subject_kind'   => $d['subject_kind'],
				'runts_same_section' => RuntsRules::ENTITY === $d['subject_kind'] ? $d['runts_same_section'] : null,
				'image_consent'  => $d['image_consent'],
				'image_consent_at' => null === $d['image_consent'] ? null : $now,
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
		if ( ! $ok ) {
			throw new \InvalidArgumentException( 'Persona non salvata: riprova.' );
		}
		$id = (int) $this->db()->insert_id;
		if ( MemberType::is_auto_renewed( $d['type'] ) ) {
			$this->set_founder_membership( $id, $d['joined_on'] ?: Db::today() );
		}
		MemberBook::ensure_matricola( $id ); // il socio ha la sua matricola, per sempre
		Audit::log( 'person.created', 'person', $id, array( 'type' => $d['type'] ) );
		return $id;
	}

	/**
	 * Attiva l'accesso di un socio registrato senza email: crea il suo utente WordPress con l'email e la password scelte da lui.
	 *
	 * @return int id dell'utente WordPress
	 * @throws \InvalidArgumentException
	 */
	public function activate( int $id, string $email, string $phone, string $password ): int {
		$p = $this->get( $id );
		if ( ! $p || ! MemberType::can_login( $p['type'] ) ) {
			throw new \InvalidArgumentException( 'Socio non trovato.' );
		}
		if ( ! empty( $p['wp_user_id'] ) ) {
			throw new \InvalidArgumentException( 'L\'accesso è già attivo.' );
		}
		if ( ! MemberSession::wp_users_wanted() ) {
			return $this->activate_own( $p, $email, $phone, $password );
		}
		$email = strtolower( trim( $email ) );
		if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new \InvalidArgumentException( 'Inserisci un indirizzo email valido.' );
		}
		if ( ! Phone::is_valid( $phone ) ) {
			throw new \InvalidArgumentException( 'Inserisci il tuo numero di cellulare.' );
		}
		if ( strlen( $password ) < MemberPassword::MIN_LENGTH ) {
			throw new \InvalidArgumentException( 'La password deve avere almeno ' . (int) MemberPassword::MIN_LENGTH . ' caratteri.' );
		}
		if ( get_user_by( 'email', $email ) ) {
			throw new \InvalidArgumentException( 'Questa email è già registrata sul sito: usa «Password dimenticata» oppure scrivi alla segreteria.' );
		}
		$this->update( $id, array( 'email' => $email, 'phone' => trim( $phone ) ) ); // crea l'utente WordPress
		$uid = (int) ( $this->get( $id )['wp_user_id'] ?? 0 );
		if ( ! $uid ) {
			throw new \InvalidArgumentException( 'Non è stato possibile creare l\'accesso: riprova o scrivi alla segreteria.' );
		}
		wp_set_password( $password, $uid );
		Audit::log( 'person.activated', 'person', $id );
		return $uid;
	}

	/**
	 * Attivazione con l'accesso proprio: email e cellulare sulla scheda, nessun utente WordPress. La password è obbligatoria (si sceglie qui).
	 *
	 * @return int 0: nessun utente WordPress
	 */
	private function activate_own( array $p, string $email, string $phone, string $password ): int {
		$id    = (int) $p['id'];
		$email = strtolower( trim( $email ) );
		if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new \InvalidArgumentException( 'Inserisci un indirizzo email valido.' );
		}
		if ( ! Phone::is_valid( $phone ) ) {
			throw new \InvalidArgumentException( 'Inserisci il tuo numero di cellulare.' );
		}
		$problem = MemberPassword::problem( $password ); // la password si sceglie subito, è obbligatoria
		if ( '' !== $problem ) {
			throw new \InvalidArgumentException( $problem ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$this->update( $id, array( 'email' => $email, 'phone' => trim( $phone ) ) );
		$err = MemberLogin::set_password( $id, $password );
		if ( '' !== $err ) {
			throw new \InvalidArgumentException( $err ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		Audit::log( 'person.activated', 'person', $id, array( 'own' => true ) );
		return 0;
	}

	/**
	 * Chi ha un potere (segreteria, tesoriere, staff) lavora con un utente WordPress: lo si crea (o si collega quello con la stessa email)
	 * solo quando il potere viene dato. I soci semplici non ne hanno.
	 *
	 * @return int id dell'utente WordPress
	 */
	public function ensure_user( int $id ): int {
		$p = $this->get( $id );
		if ( ! $p || ! MemberType::can_login( $p['type'] ) ) {
			throw new \InvalidArgumentException( 'Socio non trovato.' );
		}
		if ( ! empty( $p['wp_user_id'] ) ) {
			return (int) $p['wp_user_id'];
		}
		if ( '' === trim( (string) $p['email'] ) ) {
			throw new \InvalidArgumentException( 'Prima inserisci l\'email nella scheda: serve per l\'accesso.' );
		}
		$uid = $this->ensure_wp_user( $this->normalize( $p ), $id );
		if ( $uid <= 0 ) {
			throw new \InvalidArgumentException( 'Con questa email c\'è già un dipendente del sito: i due accessi restano separati. Per dare al socio un ruolo (segreteria, tesoriere, staff) serve un\'altra email nella sua scheda.' );
		}
		$this->db()->update( Db::t( 'people' ), array( 'wp_user_id' => $uid, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		Audit::log( 'person.wp_user_created', 'person', $id );
		return $uid;
	}

	/**
	 * Un socio che non ha più poteri torna all'accesso con link: l'utente WordPress si elimina. Lo decide l'amministratore, sempre caso per caso.
	 * Non si elimina un utente che ha ancora poteri, scritto contenuti o fatto ordini nel negozio: serve a loro.
	 *
	 * @throws \InvalidArgumentException con il motivo per cui non si può
	 */
	public function release_wp_user( int $id ): void {
		$p   = $this->get( $id );
		$uid = $p ? (int) $p['wp_user_id'] : 0;
		if ( ! $p || $uid <= 0 ) {
			throw new \InvalidArgumentException( 'Questo socio non ha un utente WordPress.' );
		}
		if ( ! MemberSession::enabled() ) {
			throw new \InvalidArgumentException( 'L\'accesso con link è spento (Impostazioni → Limiti e soglie): accendilo prima.' );
		}
		if ( '' === trim( (string) $p['email'] ) ) {
			throw new \InvalidArgumentException( 'Prima inserisci la sua email nella scheda: il link di accesso arriva lì.' );
		}
		if ( Access::has_powers( $uid ) ) {
			throw new \InvalidArgumentException( 'Ha ancora dei ruoli (segreteria, presidente o vicepresidente, tesoriere, staff o altri ruoli del sito): toglili prima.' );
		}
		if ( get_userdata( $uid ) ) {
			if ( count_user_posts( $uid, 'any' ) > 0 ) {
				throw new \InvalidArgumentException( 'L\'utente ha scritto contenuti sul sito: non si elimina da qui.' );
			}
			if ( function_exists( 'wc_get_customer_order_count' ) && (int) wc_get_customer_order_count( $uid ) > 0 ) {
				throw new \InvalidArgumentException( 'L\'utente ha ordini nel negozio WooCommerce: resta, serve allo storico degli ordini.' );
			}
			\WP_Session_Tokens::get_instance( $uid )->destroy_all();
			require_once ABSPATH . 'wp-admin/includes/user.php';
			if ( ! wp_delete_user( $uid ) ) {
				throw new \InvalidArgumentException( 'Non è stato possibile eliminare l\'utente WordPress.' );
			}
		}
		$this->db()->update( Db::t( 'people' ), array( 'wp_user_id' => null, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		do_action( 'asem_member_access_forgotten', $id, $uid ); // le funzioni avanzate tolgono ciò che avevano legato all'utente (ad esempio le notifiche)
		Audit::log( 'person.wp_user_released', 'person', $id );
	}

	/**
	 * Il socio ha un accesso: un utente WordPress oppure, quando i soci entrano con l'accesso proprio (cioè non si creano utenti WordPress),
	 * l'email con cui riceve il link. Con la scelta «anche un utente WordPress» chi non ce l'ha deve ancora attivarsi dal link.
	 */
	public static function has_access( array $p ): bool {
		if ( ! empty( $p['wp_user_id'] ) ) {
			return true;
		}
		return ! MemberSession::wp_users_wanted() && MemberType::can_login( (string) $p['type'] ) && '' !== trim( (string) $p['email'] ) && empty( $p['application_status'] );
	}

	/** Persone (soci e ospiti) con lo stesso cellulare, comunque sia scritto (+39, spazi, trattini). */
	public function find_by_phone( string $raw, ?int $except_id = null ): array {
		if ( ! Phone::is_valid( $raw ) ) {
			return array();
		}
		$key = Phone::key( $raw );
		$ids = array();
		// Prima si leggono solo id e cellulare di chi ne ha uno (la ricerca è chiamata anche da pagine pubbliche); le schede complete solo di chi corrisponde.
		$rows = $this->db()->get_results( 'SELECT id, phone FROM ' . Db::t( 'people' ) . " WHERE deleted_at IS NULL AND anonymized_at IS NULL AND application_status IS NULL AND phone IS NOT NULL AND phone <> '' ORDER BY id", ARRAY_A ) ?: array();
		foreach ( $rows as $p ) {
			if ( (int) $p['id'] !== (int) $except_id && Phone::key( (string) $p['phone'] ) === $key ) {
				$ids[] = (int) $p['id'];
			}
		}
		if ( ! $ids ) {
			return array();
		}
		return $this->db()->get_results( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE id IN (' . implode( ',', $ids ) . ') ORDER BY id', ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- id interi
	}

	/** Persone con lo stesso nome e cognome (senza maiuscole né accenti): serve a non registrare due volte lo stesso ospite. */
	public function find_homonyms( string $first, string $last, ?int $except_id = null ): array {
		$key = Text::normalize( $first . $last );
		$out = array();
		foreach ( $this->search( array( 'q' => $last ) ) as $p ) {
			if ( (int) $p['id'] !== (int) $except_id && Text::normalize( $p['first_name'] . $p['last_name'] ) === $key ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Un ospite diventa socio: la sua scheda resta la stessa, quindi tutte le sue partecipazioni (eventi, corsi, pagamenti) restano collegate.
	 *
	 * @param array $in email (obbligatoria), type (ordinary|volunteer), card_number (facoltativo), membership (bool: segna l'iscrizione all'anno sociale corrente)
	 * @throws \InvalidArgumentException
	 */
	public function promote_guest( int $id, array $in ): void {
		$p = $this->get( $id );
		if ( ! $p || MemberType::GUEST !== $p['type'] ) {
			throw new \InvalidArgumentException( 'Solo un ospite può essere iscritto come socio da qui.' );
		}
		$type = MemberType::pays_fee( (string) ( $in['type'] ?? '' ) ) ? (string) $in['type'] : MemberType::ORDINARY;
		$this->update(
			$id,
			array(
				'type' => $type, 'email' => trim( (string) ( $in['email'] ?? '' ) ), 'card_number' => isset( $in['card_number'] ) && '' !== trim( (string) $in['card_number'] ) ? trim( (string) $in['card_number'] ) : null,
				'host_person_id' => null, 'joined_on' => Db::today(),
			)
		);
		if ( ! empty( $in['membership'] ) ) {
			$this->set_membership( $id, Athletes::card_year( $type )->label(), true, 'manual', null, Texts::t( MemberType::ATHLETE === $type ? 'Passaggio da ospite a tesserato sportivo' : 'Passaggio da ospite a socio' ) );
		}
		Audit::log( 'person.promoted', 'person', $id, array( 'from' => 'guest', 'to' => $type ) );
		GuestInvite::forget_person( $id ); // è diventato socio: l'avviso «da invitare ad associarsi» non serve più
	}

	/** Chiavi con cui si riconosce la stessa persona registrata più volte: nome e cognome, email, telefono. @return array<string,string> chiave => motivo */
	private static function identity_keys( array $g ): array {
		$keys = array( 'n:' . Text::normalize( $g['first_name'] . $g['last_name'] ) => 'stesso nome' );
		if ( ! empty( $g['email'] ) ) {
			$keys[ 'e:' . Text::lower( (string) $g['email'] ) ] = 'stessa email';
		}
		$phone = Phone::key( (string) ( $g['phone'] ?? '' ) );
		if ( Phone::is_valid( (string) ( $g['phone'] ?? '' ) ) ) {
			$keys[ 'p:' . $phone ] = 'stesso cellulare';
		}
		return $keys;
	}

	/**
	 * Quadro degli ospiti per chi gestisce: quante volte è venuto ognuno e se lo stesso ospite risulta registrato più volte
	 * (stesso nome, email o telefono, anche da soci diversi): le partecipazioni delle registrazioni gemelle si sommano.
	 * Nessun blocco: serve a "intercettare" chi aggira il conto delle partecipazioni.
	 *
	 * @return array<int,array> ospite => count, total (sue + dei gemelli), twins [id, name, host, count, why], flag (total ha raggiunto la soglia)
	 */
	public function guest_overview( ?array $only = null ): array {
		$acts   = Plugin::activities();
		$guests = $this->guests_light();
		$wanted = null === $only ? null : array_flip( array_map( 'intval', $only ) );
		$by_key = array();
		foreach ( $guests as $g ) {
			foreach ( array_keys( self::identity_keys( $g ) ) as $k ) {
				$by_key[ $k ][] = (int) $g['id'];
			}
		}
		$by_id = array();
		foreach ( $guests as $g ) {
			$by_id[ (int) $g['id'] ] = $g;
		}
		$need = array(); // di chi servono le partecipazioni: gli ospiti chiesti e le loro registrazioni gemelle
		foreach ( $guests as $g ) {
			$id = (int) $g['id'];
			if ( null !== $wanted && ! isset( $wanted[ $id ] ) ) {
				continue;
			}
			$need[ $id ] = true;
			foreach ( array_keys( self::identity_keys( $g ) ) as $k ) {
				foreach ( $by_key[ $k ] as $other ) {
					$need[ $other ] = true;
				}
			}
		}
		$counts = $acts->participation_counts( array_keys( $need ) );
		foreach ( $need as $id => $unused ) { // le volte già venuto prima di usare il programma (da scheda o da importazione) si sommano a quelle registrate
			$counts[ $id ] = (int) ( $counts[ $id ] ?? 0 ) + (int) ( $by_id[ $id ]['prior_visits'] ?? 0 );
		}
		$limit = $acts->guest_limit();
		$out   = array();
		foreach ( $guests as $g ) {
			$id    = (int) $g['id'];
			if ( null !== $wanted && ! isset( $wanted[ $id ] ) ) {
				continue;
			}
			$twins = array();
			foreach ( self::identity_keys( $g ) as $k => $why ) {
				foreach ( $by_key[ $k ] as $other ) {
					if ( $other === $id ) {
						continue;
					}
					if ( ! isset( $twins[ $other ] ) ) {
						$o              = $by_id[ $other ];
						$twins[ $other ] = array( 'id' => $other, 'name' => trim( $o['first_name'] . ' ' . $o['last_name'] ), 'host' => (string) $o['host_name'], 'count' => (int) ( $counts[ $other ] ?? 0 ), 'why' => array() );
					}
					$twins[ $other ]['why'][] = $why;
				}
			}
			$total = (int) ( $counts[ $id ] ?? 0 ) + array_sum( array_column( $twins, 'count' ) );
			$out[ $id ] = array( 'count' => (int) ( $counts[ $id ] ?? 0 ), 'total' => $total, 'twins' => array_values( $twins ), 'flag' => $limit > 0 && $total >= $limit );
		}
		return $out;
	}

	/** Ospiti da invitare a iscriversi: hanno raggiunto la soglia di partecipazioni (anche sommando le registrazioni gemelle) e hanno una prenotazione in arrivo. @return array[] persone con 'overview' */
	public function guests_to_invite(): array {
		$ov  = $this->guest_overview();
		$out = array();
		foreach ( $this->search_ids( $this->invitable_ids( $ov ) ) as $g ) { // le schede intere solo di chi va invitato (stesso ordine di search())
			$g['overview'] = $ov[ (int) $g['id'] ];
			$out[]         = $g;
		}
		return $out;
	}

	/** Gli id degli ospiti di {@see PeopleService::guests_to_invite()}, senza leggere le loro schede (basta per contarli). @return int[] */
	public function guest_ids_to_invite(): array {
		return $this->invitable_ids( $this->guest_overview() );
	}

	/**
	 * Dal quadro degli ospiti, gli id di chi ha raggiunto la soglia e ha una prenotazione in arrivo (nell'ordine del quadro).
	 *
	 * @param array<int,array> $overview risultato di {@see PeopleService::guest_overview()}
	 * @return int[]
	 */
	public function invitable_ids( array $overview ): array {
		$flagged = array();
		foreach ( $overview as $id => $o ) {
			if ( ! empty( $o['flag'] ) ) {
				$flagged[] = (int) $id;
			}
		}
		if ( ! $flagged ) {
			return array();
		}
		$future = array_flip( Plugin::activities()->with_future_booking( $flagged ) );
		return array_values( array_filter( $flagged, function ( $id ) use ( $future ) {
			return isset( $future[ $id ] );
		} ) );
	}

	/** Gli ospiti con le sole colonne che servono al quadro delle partecipazioni, nello stesso ordine e con gli stessi filtri di {@see PeopleService::search()}. */
	private function guests_light(): array {
		$db  = $this->db();
		$flt = $this->people_filter( array( 'type' => MemberType::GUEST ), Db::today() );
		$sql = 'SELECT p.id, p.first_name, p.last_name, p.email, p.phone, p.prior_visits, CONCAT(h.first_name, " ", h.last_name) AS host_name FROM ' . Db::t( 'people' ) . ' p LEFT JOIN ' . Db::t( 'people' ) . ' h ON h.id = p.host_person_id WHERE ' . implode( ' AND ', $flt[0] ) . ' ORDER BY p.last_name, p.first_name, p.id';
		return $db->get_results( $flt[1] ? $db->prepare( $sql, $flt[1] ) : $sql, ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi tabella interni, valori già passati da prepare()
	}
	public function update( int $id, array $input ): void {
		$current = $this->get( $id );
		if ( ! $current ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		$d = $this->normalize( array_merge( $current, $input ) );
		if ( MemberType::is_member( $current['type'] ) && MemberType::GUEST === $d['type'] ) {
			throw new \InvalidArgumentException( 'Un socio non può diventare ospite.' );
		}
		$this->assert_valid( $d, $id );
		$to_athlete = MemberType::is_member( $current['type'] ) && MemberType::ATHLETE === $d['type'];
		$to_member  = MemberType::ATHLETE === $current['type'] && MemberType::is_member( $d['type'] );
		$passage    = $to_athlete ? Athletes::leave_fields( $current, (string) ( $input['ex_member'] ?? '' ) ) : array(); // controlla prima di scrivere
		if ( $to_member ) {
			$passage = array( 'ex_member_on' => null, 'ex_member_type' => null, 'ex_member_reason' => null );
			if ( empty( $input['keep_joined_on'] ) && (string) $d['joined_on'] === (string) $current['joined_on'] && Db::today() !== (string) ( $current['ex_member_on'] ?? '' ) ) { // chi era passato a tesserato oggi per sbaglio torna com'era
				$d['joined_on'] = Db::today(); // socio da oggi: il tesseramento di prima non conta nel libro soci
			}
		}

		$user_id = $current['wp_user_id'] ? (int) $current['wp_user_id'] : null;
		if ( MemberType::can_login( $d['type'] ) ) {
			if ( null === $user_id ) {
				if ( null !== $d['email'] && MemberSession::wp_users_wanted() ) {
					$user_id = $this->ensure_wp_user( $d, $id ) ?: null; // ad es. ospite diventato socio, o socio che ha dato l'email
				}
			} else {
				$this->sync_wp_user( $user_id, $d );
			}
		}

		$this->db()->update(
			Db::t( 'people' ),
			array(
				'wp_user_id'     => $user_id,
				'type'           => $d['type'],
				'card_number'    => $d['card_number'],
				'first_name'     => $d['first_name'],
				'last_name'      => $d['last_name'],
				'email'          => $d['email'],
				'phone'          => $d['phone'],
				'tax_code'       => $d['tax_code'], 'birth_date' => $d['birth_date'],
				'birth_place'    => $d['birth_place'],
				'address'        => $d['address'],
				'zip'            => $d['zip'],
				'city'           => $d['city'],
				'province'       => $d['province'],
				'host_person_id' => $d['host_person_id'],
				'joined_on'      => $d['joined_on'] ?: $current['joined_on'],
				'approved_on'    => $d['approved_on'],
				'notes'          => $d['notes'],
				'prior_visits'   => $d['prior_visits'],
				'affiliation_role' => $d['affiliation_role'],
				'subject_kind'   => $d['subject_kind'],
				'runts_same_section' => RuntsRules::ENTITY === $d['subject_kind'] ? $d['runts_same_section'] : null,
				'image_consent'  => $d['image_consent'],
				'image_consent_at' => $d['image_consent'] === ( null === $current['image_consent'] ? null : (int) $current['image_consent'] ) ? $current['image_consent_at'] : ( null === $d['image_consent'] ? null : Db::now() ),
				'image_consent_by' => $d['image_consent'] === ( null === $current['image_consent'] ? null : (int) $current['image_consent'] ) ? $current['image_consent_by'] : $this->image_consent_giver( $current ),
				'updated_at'     => Db::now(),
			) + $passage,
			array( 'id' => $id )
		);
		if ( $to_member ) {
			Athletes::end_season_cards( $id );
		}

		$was_founder = MemberType::is_auto_renewed( $current['type'] );
		$is_founder  = MemberType::is_auto_renewed( $d['type'] );
		if ( $is_founder ) {
			$this->set_founder_membership( $id, $d['joined_on'] ?: (string) $current['joined_on'] );
		} elseif ( $was_founder ) {
			$this->db()->update( Db::t( 'memberships' ), array( 'deleted_at' => Db::now() ), array( 'person_id' => $id, 'social_year' => 'FOUNDER' ) );
		}
		MemberBook::ensure_matricola( $id ); // un ospite diventato socio entra nel libro: prende la matricola
		Audit::log( 'person.updated', 'person', $id, $current['type'] === $d['type'] ? array() : array( 'type' => array( $current['type'], $d['type'] ) ) );
	}

	/**
	 * Scollega l'email di un socio: si riparte senza email (e senza accesso all'area soci) ma lo storico resta.
	 * L'utente WordPress non viene cancellato; si rifiuta se ha altri ruoli oltre a quello di socio.
	 */
	public function detach_email( int $id ): void {
		$p = $this->get( $id );
		if ( ! $p || ! MemberType::has_card( $p['type'] ) ) {
			throw new \InvalidArgumentException( 'L\'email si scollega solo dai soci.' );
		}
		if ( empty( $p['email'] ) && empty( $p['wp_user_id'] ) ) {
			throw new \InvalidArgumentException( 'Il socio non ha un\'email collegata.' );
		}
		if ( ! empty( $p['wp_user_id'] ) ) {
			$user = get_userdata( (int) $p['wp_user_id'] );
			if ( $user && array( Plugin::ROLE_MEMBER ) !== array_values( $user->roles ) ) {
				throw new \InvalidArgumentException( 'L\'utente collegato ha altri ruoli oltre a quello di socio (amministratore, segreteria…): togli prima quei ruoli.' );
			}
			if ( $user ) {
				\WP_Session_Tokens::get_instance( $user->ID )->destroy_all(); // chiude gli accessi aperti
			}
		}
		$this->db()->update( Db::t( 'people' ), array( 'email' => null, 'wp_user_id' => null, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		Audit::log( 'person.email_detached', 'person', $id );
	}

	/** Scollega il numero di telefono di un socio (gli ospiti no: il cellulare è il loro dato d'identità). */
	public function detach_phone( int $id ): void {
		$p = $this->get( $id );
		if ( ! $p || ! MemberType::has_card( $p['type'] ) ) {
			throw new \InvalidArgumentException( 'Il telefono si scollega solo dai soci.' );
		}
		if ( empty( $p['phone'] ) ) {
			throw new \InvalidArgumentException( 'Il socio non ha un numero di telefono collegato.' );
		}
		$this->db()->update( Db::t( 'people' ), array( 'phone' => null, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		Audit::log( 'person.phone_detached', 'person', $id );
	}

	/**
	 * Eliminazione: i dati personali si cancellano (anonimizzazione, decisione del titolare 1/12/2026: eliminare vuol dire anonimizzare) e la scheda
	 * esce dagli elenchi. Restano i movimenti in forma anonima. Si ferma con gli stessi blocchi dell'anonimizzazione. L'utente WordPress si cancella
	 * se era solo un socio; con altri ruoli (segreteria, amministratore) resta, scollegato.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function delete( int $id ): void {
		$p = $this->get( $id );
		if ( ! $p ) {
			return;
		}
		if ( $this->guests_of( $id ) ) {
			throw new \InvalidArgumentException( 'Il socio ha degli ospiti collegati: eliminali o spostali prima.' );
		}
		if ( Plugin::activities()->has_future_for_others( $id ) ) {
			throw new \InvalidArgumentException( 'Ha prenotato per altre persone a date future: annulla prima quelle prenotazioni.' );
		}
		if ( empty( $p['anonymized_at'] ) && Privacy::member_in_open_year( $id ) ) {
			$this->deactivate( $p );
			return;
		}
		Privacy::anonymize( $id, true ); // con i suoi controlli: carica nel direttivo, corsi aperti, prestiti, prenotazioni future
		$this->db()->update(
			Db::t( 'people' ),
			array( 'deleted_at' => Db::now(), 'card_number' => null, 'wp_user_id' => null ),
			array( 'id' => $id )
		);
		Guardians::forget( $id );
		MemberSession::forget_person( $id ); // sessioni, password e codici di accesso proprio
		Frontend\Actions::forget_group_draft( $id );
		Audit::log( 'person.deleted', 'person', $id, array( 'type' => $p['type'] ) );
		do_action( 'asem_person_deleted', $id, $p ); // le estensioni cancellano i dati che non servono più (per esempio dati sanitari e firme)
	}

	/**
	 * «Elimina persona» per chi è socio in un anno fiscale non chiuso (decisione del titolare del 10/12/2026) non anonimizza: disattiva.
	 * Si registra la cessazione (sospeso), si cancellano utente WordPress (se era solo socio), sessioni, accessi e legami di tutela; nome, dati,
	 * certificati e riga del libro soci restano. Dopo la chiusura dell'anno «Anonimizza» torna disponibile.
	 */
	public static function deactivates( int $id ): bool {
		$p = Plugin::people()->get( $id );
		return $p && empty( $p['deleted_at'] ) && empty( $p['anonymized_at'] ) && Privacy::member_in_open_year( $id );
	}

	/** @throws \InvalidArgumentException */
	private function deactivate( array $p ): void {
		$id  = (int) $p['id'];
		$why = Privacy::blocker( $id, false ); // gli stessi controlli dell'anonimizzazione: carica, ospiti, corsi aperti, prestiti, prenotazioni future
		if ( '' !== $why ) {
			throw new \InvalidArgumentException( $why ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( MemberType::is_member( (string) $p['type'] ) && empty( $p['left_on'] ) ) {
			MemberBook::set_left( $id, max( Db::today(), (string) $p['joined_on'] ) ); // cessazione: sospeso, niente prenotazioni, promemoria e comunicazioni ai soci
		} elseif ( empty( $p['suspended_at'] ) ) {
			$this->db()->update( Db::t( 'people' ), array( 'suspended_at' => Db::now() ), array( 'id' => $id ) );
		}
		$uid = (int) ( $p['wp_user_id'] ?? 0 );
		$this->db()->update( Db::t( 'people' ), array( 'wp_user_id' => null, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		Guardians::forget( $id );
		MemberSession::forget_person( $id ); // sessioni, password e codici di accesso proprio
		Frontend\Actions::forget_group_draft( $id );
		if ( $uid > 0 ) {
			$user = get_userdata( $uid );
			if ( $user && Gatekeeper::is_member_only( (array) $user->roles ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $uid );
			}
		}
		Audit::log( 'person.deactivated', 'person', $id, array( 'type' => $p['type'] ) ); // senza il nome
	}

	// ---------- Utenti WordPress ----------

	private function ensure_wp_user( array $d, ?int $person_id ): int {
		$existing = get_user_by( 'email', $d['email'] );
		if ( $existing && Employees::is_employee( $existing ) ) {
			return 0; // l'utente è un dipendente: non si collega mai a un socio. Da socio si entra con l'accesso personale (link o codice via email), da dipendente con l'utente del sito
		}
		if ( $existing ) {
			$linked = $this->db()->get_var(
				$this->db()->prepare( 'SELECT id FROM ' . Db::t( 'people' ) . ' WHERE wp_user_id = %d AND deleted_at IS NULL AND id <> %d', $existing->ID, (int) $person_id )
			);
			if ( $linked ) {
				throw new \InvalidArgumentException( 'L\'utente WordPress con questa email è già collegato a un altro socio.' );
			}
			if ( array_diff( (array) $existing->roles, array( 'subscriber', 'customer', Plugin::ROLE_MEMBER ) ) && ! current_user_can( Plugin::CAP ) ) {
				throw new \InvalidArgumentException( 'Con questa email esiste già un utente del sito con altri ruoli (ad esempio redattore o amministratore): solo un amministratore può collegarlo a un socio.' );
			}
			$this->secure_existing_user( $existing ); // si collega l'utente esistente senza cambiargli il ruolo
			return (int) $existing->ID;
		}
		$uid = wp_insert_user(
			array(
				'user_login'   => $this->unique_login( $d['email'] ),
				'user_email'   => $d['email'],
				'user_pass'    => wp_generate_password( 24 ),
				'first_name'   => $d['first_name'],
				'last_name'    => $d['last_name'],
				'display_name' => trim( $d['first_name'] . ' ' . $d['last_name'] ),
				'role'         => Plugin::ROLE_MEMBER,
			)
		);
		if ( is_wp_error( $uid ) ) {
			throw new \InvalidArgumentException( 'Non è stato possibile creare l\'utente WordPress: ' . $uid->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return (int) $uid;
	}

	/**
	 * Collegare a un socio un utente WordPress già esistente con la stessa email: se l'utente ha solo ruoli da semplice visitatore (iscritto da solo al
	 * sito, cliente del negozio) non si può sapere chi ha scelto la sua password. Si cambia con una casuale e si chiudono gli accessi aperti: il socio
	 * entra col «Primo accesso» (il link va all'email del socio). Chi ha altri ruoli (amministratori, segreteria…) non si tocca.
	 */
	private function secure_existing_user( \WP_User $user ): void {
		if ( $user->roles && ! array_diff( $user->roles, array( 'subscriber', 'customer' ) ) ) {
			wp_set_password( wp_generate_password( 32 ), (int) $user->ID );
			\WP_Session_Tokens::get_instance( (int) $user->ID )->destroy_all();
			Audit::log( 'person.wp_user_secured', 'user', (int) $user->ID );
		}
	}

	private function unique_login( string $email ): string {
		$base  = sanitize_user( $email, true );
		$login = $base;
		$i     = 2;
		while ( username_exists( $login ) ) {
			$login = $base . $i++;
		}
		return $login;
	}

	/**
	 * Chi ha una carica (presidente, vicepresidente), è tesoriere o staff dell'ente ha più poteri di un socio: la segreteria non può spostare la sua email
	 * di accesso (con «Password dimenticata» si entrerebbe al suo posto). Solo un amministratore, o la persona stessa, la cambia.
	 */
	private function email_change_needs_admin( \WP_User $user ): bool {
		if ( get_current_user_id() === (int) $user->ID || current_user_can( Plugin::CAP ) ) {
			return false;
		}
		$uid = (int) $user->ID;
		return Access::is_board_operator( $uid ) || Access::is_treasurer( $uid ) || Access::is_entity_staff( $uid );
	}

	/** Allinea email e nome dell'utente WordPress, ma solo se è un utente "solo socio" (mai admin o altri ruoli). */
	private function sync_wp_user( int $user_id, array $d ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || array( Plugin::ROLE_MEMBER ) !== array_values( $user->roles ) ) {
			return;
		}
		$args = array( 'ID' => $user_id, 'first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'display_name' => trim( $d['first_name'] . ' ' . $d['last_name'] ) );
		if ( null !== $d['email'] && strtolower( $user->user_email ) !== $d['email'] && ! $this->email_change_needs_admin( $user ) ) {
			$args['user_email'] = $d['email'];
		}
		$res = wp_update_user( $args );
		if ( is_wp_error( $res ) ) {
			throw new \InvalidArgumentException( 'Non è stato possibile aggiornare l\'utente WordPress: ' . $res->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
	}

	// ---------- Iscrizioni (tessere) ----------

	/** Ripristina la tessera sempre rinnovata di un fondatore (dopo una cessazione tolta). */
	public function refresh_founder_membership( int $person_id ): void {
		$p = $this->get( $person_id );
		if ( $p && MemberType::is_auto_renewed( $p['type'] ) ) {
			$this->set_founder_membership( $person_id, (string) $p['joined_on'] );
		}
	}

	/** Etichetta italiana dell'origine di una tessera (il valore salvato è un codice interno). Un valore sconosciuto si mostra com'è. */
	public static function membership_source_label( string $source ): string {
		$labels = array(
			'manual'      => 'Inserita a mano',
			'application' => 'Domanda di adesione',
			'import'      => 'Importata',
			'import-undo' => 'Importazione annullata',
			'payment'     => 'Quota incassata',
			'promo'       => 'Anno in omaggio',
			'founder'     => 'Socio fondatore',
		);
		return $labels[ $source ] ?? $source;
	}

	/** Il fondatore ha una sola iscrizione che dura N anni (default 99): sempre rinnovata. */
	private function set_founder_membership( int $person_id, string $joined_on ): void {
		$from = new \DateTimeImmutable( $joined_on ?: Db::today() );
		$to   = $from->modify( '+' . (int) Settings::get( 'founder_years' ) . ' years' );
		$this->upsert_membership( $person_id, 'FOUNDER', $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ), 'founder', null );
	}

	private function upsert_membership( int $person_id, string $label, string $from, string $to, string $source, ?int $tx_id ): void {
		$db  = $this->db();
		$tbl = Db::t( 'memberships' );
		$row = $db->get_row( $db->prepare( "SELECT id FROM $tbl WHERE person_id = %d AND social_year = %s", $person_id, $label ), ARRAY_A );
		$data = array( 'valid_from' => $from, 'valid_to' => $to, 'source' => $source, 'transaction_id' => $tx_id, 'deleted_at' => null );
		if ( $row ) {
			$db->update( $tbl, $data, array( 'id' => (int) $row['id'] ) );
		} else {
			$db->insert( $tbl, array_merge( $data, array( 'person_id' => $person_id, 'social_year' => $label, 'created_at' => Db::now() ) ) );
		}
	}

	/** Iscrive o toglie l'iscrizione per un anno sociale (es. "2025/2026"). Non vale per fondatori e ospiti. */
	/**
	 * Attiva o toglie la tessera di un anno. Il motivo di un'attivazione a mano (senza incasso) va nel registro delle azioni: dalla scheda del socio è obbligatorio ({@see Admin\Actions}), come nel gestionale.
	 *
	 * @param string $reason perché la tessera non passa da un incasso (per l'attivazione a mano)
	 */
	public function set_membership( int $person_id, string $year_label, bool $enabled, string $source = 'manual', ?int $tx_id = null, string $reason = '' ): void {
		$p = $this->get( $person_id );
		if ( ! $p ) {
			throw new \InvalidArgumentException( 'Persona non trovata.' );
		}
		if ( ! MemberType::has_card( $p['type'] ) ) {
			throw new \InvalidArgumentException( MemberType::GUARDIAN === $p['type'] ? 'Un genitore o tutore non è un socio: non ha iscrizione né tessera.' : 'Gli ospiti non sono soci: non hanno iscrizione.' );
		}
		if ( MemberType::is_auto_renewed( $p['type'] ) ) {
			throw new \InvalidArgumentException( 'Il socio fondatore ha la tessera sempre valida: non c\'è nulla da rinnovare o togliere.' );
		}
		$reason = mb_substr( trim( $reason ), 0, 200 );
		list( $label, $from, $to ) = $this->membership_span( $person_id, $year_label, (string) $p['type'] );
		YearLock::assert_range_open( $from, $to ); // una tessera che cade interamente in anni fiscali chiusi non si aggiunge né si toglie: l'anno fiscale va riaperto
		if ( $enabled ) {
			$this->upsert_membership( $person_id, $label, $from, $to, $source, $tx_id );
		} else {
			$this->db()->update( Db::t( 'memberships' ), array( 'deleted_at' => Db::now() ), array( 'person_id' => $person_id, 'social_year' => $label ) );
		}
		Audit::log( $enabled ? 'membership.set' : 'membership.removed', 'person', $person_id, array_filter( array( 'social_year' => $label, 'source' => $source, 'reason' => $reason ), 'strlen' ) );
	}

	/**
	 * Etichetta e date di una tessera. Se il socio ha già quella tessera valgono le sue date vere: non si spostano né si accorciano mai,
	 * nemmeno se nel frattempo è cambiato il mese di inizio dell'anno sociale. Altrimenti si parte dall'anno della tessera con il mese in vigore.
	 */
	/** @return array{0:string,1:string,2:string} etichetta, dal, al */
	private function membership_span( int $person_id, string $label, string $type = '' ): array {
		$row = $this->db()->get_row( $this->db()->prepare( 'SELECT social_year, valid_from, valid_to FROM ' . Db::t( 'memberships' ) . ' WHERE person_id = %d AND social_year = %s AND deleted_at IS NULL', $person_id, $label ), ARRAY_A );
		if ( $row ) {
			return array( (string) $row['social_year'], (string) $row['valid_from'], (string) $row['valid_to'] );
		}
		$year = MembershipRules::from_label( $label, Athletes::card_start_month( $type ) );
		return array( $year->label(), $year->start()->format( 'Y-m-d' ), $year->end()->format( 'Y-m-d' ) );
	}

	/** Il socio ha un'iscrizione (non cancellata) per quell'anno della tessera (es. "2026")? */
	public function has_membership( int $person_id, string $label ): bool {
		return (bool) $this->db()->get_var( $this->db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'memberships' ) . ' WHERE person_id = %d AND social_year = %s AND deleted_at IS NULL', $person_id, $label ) );
	}

	/**
	 * Per quale anno paga la quota un socio che versa oggi, e quale anno gli è regalato.
	 * L'anno della tessera segue l'anno sociale (non l'esercizio contabile). La quota va all'anno in corso; negli ultimi giorni dell'anno
	 * (gli stessi dell'avviso di scadenza) si apre il rinnovo per l'anno dopo:
	 *  - chi ha già l'anno in corso rinnova in anticipo (paga l'anno dopo);
	 *  - chi è nuovo (non aveva la tessera nemmeno l'anno scorso) paga l'anno dopo e ha l'anno in corso in omaggio;
	 *  - chi non ha rinnovato l'anno in corso, ma aveva la tessera l'anno scorso, paga prima l'anno in corso (poi la segreteria gestisce il resto a mano).
	 *
	 * @return array{year:string, free:?string}
	 */
	public function membership_plan( int $person_id, string $date ): array {
		$p    = $this->get( $person_id );
		$cur  = Athletes::card_year( $p ? (string) $p['type'] : '', $date );
		$open = MembershipRules::renewal_open( $cur, $date, Settings::renewal_days() );
		return MembershipRules::plan( $cur, $open, $open && $this->has_membership( $person_id, $cur->label() ), $open && $this->has_membership( $person_id, $cur->previous()->label() ) );
	}

	/** Quanto copre ciò che è stato incassato per la quota associativa di un anno della tessera (movimenti non annullati, sconti compresi). */
	public function membership_paid( int $person_id, string $year_label ): int {
		return (int) $this->db()->get_var(
			$this->db()->prepare(
				'SELECT COALESCE(SUM(t.amount_cents + t.discount_cents), 0) FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE t.person_id = %d AND t.social_year = %s AND t.type = 'income' AND t.voided_at IS NULL AND c.kind = 'membership'" . Athletes::fee_where(), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi tabella interni
				$person_id,
				$year_label
			)
		);
	}

	/**
	 * Quanto manca per completare la quota di quell'anno quando si paga a rate («tessera solo al saldo» attivo e almeno un versamento già fatto); altrimenti 0.
	 */
	public function membership_missing( array $person, string $year_label, ?int $paid = null ): int {
		if ( ! Limits::flag( 'membership_on_balance' ) ) {
			return 0;
		}
		$fee  = Levels::fee_for( $person );
		$paid = $paid ?? $this->membership_paid( (int) $person['id'], $year_label ); // $paid: già letto per più persone insieme (vedi membership_paid_many)
		return $fee > 0 && $paid > 0 ? max( 0, $fee - $paid ) : 0;
	}

	/**
	 * Quanto è stato incassato per la quota associativa, per più persone insieme (ognuna col suo anno della tessera): lo stesso numero di {@see membership_paid()}
	 * con una sola interrogazione. Chi non ha versato nulla vale 0.
	 *
	 * @param array<int,string> $year_of persona => anno della tessera
	 * @return array<int,int> persona => versato
	 */
	public function membership_paid_many( array $year_of ): array {
		$out = array_fill_keys( array_map( 'intval', array_keys( $year_of ) ), 0 );
		if ( ! $year_of ) {
			return $out;
		}
		$db    = $this->db();
		$years = array_values( array_unique( array_map( 'strval', $year_of ) ) );
		$in_y  = implode( ',', array_map( function ( $y ) use ( $db ) {
			return $db->prepare( '%s', $y );
		}, $years ) );
		$rows  = $db->get_results(
			'SELECT t.person_id, t.social_year, SUM(t.amount_cents + t.discount_cents) AS s FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE t.person_id IN (" . implode( ',', array_map( 'intval', array_keys( $year_of ) ) ) . ") AND t.social_year IN ($in_y) AND t.type = 'income' AND t.voided_at IS NULL AND c.kind = 'membership'" . Athletes::fee_where() . ' GROUP BY t.person_id, t.social_year', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- id interi e anni già preparati
			ARRAY_A
		) ?: array();
		foreach ( $rows as $r ) {
			$pid = (int) $r['person_id'];
			if ( isset( $year_of[ $pid ] ) && (string) $year_of[ $pid ] === (string) $r['social_year'] ) {
				$out[ $pid ] = (int) $r['s'];
			}
		}
		return $out;
	}

	/**
	 * Per quale anno paga la quota (e quale anno è in omaggio) ciascuna delle persone date: lo stesso risultato di {@see membership_plan()} per ognuna,
	 * ma le tessere di tutte si leggono insieme (e solo quando il rinnovo è aperto: fuori dal periodo di rinnovo non serve nessuna lettura).
	 *
	 * @param int[] $ids
	 * @return array<int,array{year:string,free:?string}>
	 */
	public function membership_plans_many( array $ids, string $date ): array {
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$ath  = $ids ? array_map( 'intval', $this->db()->get_col( 'SELECT id FROM ' . Db::t( 'people' ) . " WHERE type = '" . MemberType::ATHLETE . "' AND id IN (" . implode( ',', $ids ) . ')' ) ?: array() ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- id interi
		$sport = array();
		foreach ( $ath as $aid ) { // i tesserati seguono la stagione sportiva, non l'anno dei soci
			$sport[ $aid ] = $this->membership_plan( $aid, $date );
		}
		$all = $ids;
		$ids = array_values( array_diff( $ids, $ath ) );
		$cur  = Settings::membership_year( $date );
		$open = MembershipRules::renewal_open( $cur, $date, Settings::renewal_days() );
		$have = array();
		$prev = $cur->previous()->label();
		if ( $open && $ids ) {
			$db = $this->db();
			foreach ( $db->get_results(
				$db->prepare( 'SELECT DISTINCT person_id, social_year FROM ' . Db::t( 'memberships' ) . ' WHERE deleted_at IS NULL AND social_year IN (%s, %s) AND person_id IN (' . implode( ',', $ids ) . ')', $cur->label(), $prev ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- id interi
				ARRAY_A
			) ?: array() as $r ) {
				$have[ (int) $r['person_id'] ][ (string) $r['social_year'] ] = true;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = MembershipRules::plan( $cur, $open, $open && isset( $have[ $id ][ $cur->label() ] ), $open && isset( $have[ $id ][ $prev ] ) );
		}
		return $sport ? array_replace( array_fill_keys( $all, array() ), $out, $sport ) : $out;
	}

	/**
	 * La scadenza della tessera (vedi {@see active_until()}) per più persone insieme, con una sola interrogazione.
	 *
	 * @param int[] $ids
	 * @return array<int,?string> persona => scadenza (null se non ha tessere); chi non c'è più in anagrafica manca
	 */
	public function active_until_many( array $ids, ?string $date = null ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$date = $date ?? Db::today();
		$db   = $this->db();
		$out  = array();
		foreach ( $db->get_results(
			$db->prepare( 'SELECT p.id, ' . $this->until_sql() . ' AS until_on FROM ' . Db::t( 'people' ) . ' p WHERE p.id IN (' . implode( ',', $ids ) . ')', $date, $date, $date ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- id interi
			ARRAY_A
		) ?: array() as $r ) {
			$out[ (int) $r['id'] ] = $r['until_on'] ? (string) $r['until_on'] : null;
		}
		return $out;
	}

	/**
	 * Annulla l'iscrizione nata da un incasso (usato quando si annulla il movimento).
	 * La tessera decade solo se non resta un altro incasso valido (non annullato) della quota dello stesso anno per lo stesso socio:
	 * in quel caso (doppione già presente) la tessera resta e passa a quell'altro incasso.
	 */
	public function remove_membership_of_transaction( int $tx_id ): void {
		$tbl  = Db::t( 'memberships' );
		$rows = $this->db()->get_results( $this->db()->prepare( 'SELECT id, person_id, social_year, valid_from, valid_to FROM ' . $tbl . ' WHERE transaction_id = %d AND deleted_at IS NULL', $tx_id ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome tabella interno
		if ( ! $rows ) {
			return;
		}
		$keep = array();
		foreach ( $rows as $m ) {
			$other = $this->other_membership_payment( (int) $m['person_id'], (string) $m['social_year'], $tx_id );
			if ( $other ) {
				$keep[ (int) $m['id'] ] = $other;
			} else {
				YearLock::assert_range_open( (string) $m['valid_from'], (string) $m['valid_to'] ); // la tessera di un anno fiscale chiuso non decade
			}
		}
		foreach ( $rows as $m ) {
			if ( isset( $keep[ (int) $m['id'] ] ) ) {
				$this->db()->update( $tbl, array( 'transaction_id' => $keep[ (int) $m['id'] ] ), array( 'id' => (int) $m['id'] ) );
				Audit::log( 'membership.kept', 'person', (int) $m['person_id'], array( 'social_year' => $m['social_year'], 'source' => 'void_other_payment', 'transaction' => $tx_id, 'now_on' => $keep[ (int) $m['id'] ] ) );
				continue;
			}
			$this->db()->update( $tbl, array( 'deleted_at' => Db::now() ), array( 'id' => (int) $m['id'] ) );
			Audit::log( 'membership.removed', 'person', (int) $m['person_id'], array( 'social_year' => $m['social_year'], 'source' => 'void', 'transaction' => $tx_id ) );
		}
	}

	/** Un altro incasso valido (non annullato) della quota associativa di quell'anno per il socio, diverso da $except; 0 se non c'è. */
	private function other_membership_payment( int $person_id, string $year_label, int $except ): int {
		return (int) $this->db()->get_var(
			$this->db()->prepare(
				'SELECT t.id FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE t.person_id = %d AND t.social_year = %s AND t.id <> %d AND t.type = 'income' AND t.voided_at IS NULL AND (t.amount_cents + t.discount_cents) > 0 AND c.kind = 'membership' ORDER BY t.id LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi tabella interni
				$person_id,
				$year_label,
				$except
			)
		);
	}

	/** Dopo l'annullamento di un versamento: se la quota dell'anno non è più completa, la tessera data al saldo decade. */
	public function recheck_membership_after_void( int $tx_id ): void {
		$row = $this->db()->get_row( $this->db()->prepare( 'SELECT t.person_id, t.social_year FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE t.id = %d AND c.kind = 'membership' AND t.person_id IS NOT NULL", $tx_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi tabella interni
		$p   = $row ? $this->get( (int) $row['person_id'] ) : null;
		if ( ! $p || '' === (string) $row['social_year'] || ! $this->has_membership( (int) $p['id'], (string) $row['social_year'] ) ) {
			return;
		}
		if ( $this->membership_missing( $p, (string) $row['social_year'] ) > 0 ) {
			$span = $this->membership_span( (int) $p['id'], (string) $row['social_year'], (string) $p['type'] );
			YearLock::assert_range_open( $span[1], $span[2] ); // la tessera di un anno fiscale chiuso non decade
			$this->db()->update( Db::t( 'memberships' ), array( 'deleted_at' => Db::now() ), array( 'person_id' => (int) $p['id'], 'social_year' => (string) $row['social_year'] ) );
			Audit::log( 'membership.removed', 'person', (int) $p['id'], array( 'social_year' => $row['social_year'], 'source' => 'void_partial', 'transaction' => $tx_id ) );
		}
	}
}
