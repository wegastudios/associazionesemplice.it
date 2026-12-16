<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Ciò che la partita doppia salva, oltre a ciò che ricava dalla prima nota: scritture di assestamento e libere, quote dei soci da incassare, saldi di
 * partenza e registro dei beni ({@see AssetRegister}). Sta in un'opzione, compresa nella copia di sicurezza. Un anno fiscale chiuso non si tocca.
 * Dei soci si salva solo il numero interno, mai il nome. DA FAR CONTROLLARE AI CONSULENTI, come nel gestionale.
 */
final class DoubleEntryBook {

	const OPTION = 'asem_double_entry_data';

	const MAX_LINES = 50;
	const MAX_START = 200;

	const DUES      = 'member_receivable';
	const DUES_LOSS = 'member_receivable_loss';

	// ---------- Dati salvati ----------

	/** @return array{seq:int,entries:array<int,array>,assets:array<int,array>,start:array[],small:?int,quota:bool} */
	public static function data(): array {
		$d = get_option( self::OPTION, array() );
		$d = is_array( $d ) ? $d : array();
		return array(
			'seq'     => (int) ( $d['seq'] ?? 0 ),
			'entries' => is_array( $d['entries'] ?? null ) ? $d['entries'] : array(),
			'assets'  => is_array( $d['assets'] ?? null ) ? $d['assets'] : array(),
			'start'   => is_array( $d['start'] ?? null ) ? $d['start'] : array(),
			'small'   => isset( $d['small'] ) ? (int) $d['small'] : null,
			'quota'   => ! isset( $d['quota'] ) || (bool) $d['quota'],
		);
	}

	/**
	 * Cambia i dati salvati, una richiesta alla volta.
	 *
	 * @param callable $fn riceve i dati per riferimento; il suo risultato torna al chiamante
	 * @return mixed
	 */
	public static function change( callable $fn ) {
		return Db::with_lock(
			'asem_double_entry',
			function () use ( $fn ) {
				wp_cache_delete( self::OPTION, 'options' ); // un'altra richiesta può aver appena scritto
				$d   = self::data();
				$out = $fn( $d );
				update_option( self::OPTION, $d, false );
				DoubleEntry::forget();
				return $out;
			}
		);
	}

	/** Gli anni fiscali da $year in poi devono essere aperti. @throws \InvalidArgumentException */
	public static function assert_open_from( int $year ): void {
		$last = FiscalYears::last_closed();
		if ( null !== $last && $last >= $year ) {
			DoubleEntryRules::fail( 'L\'anno fiscale {anno} è chiuso: le sue scritture non si cambiano.', array( 'anno' => FiscalYears::label( $last ) ) );
		}
	}

	// ---------- Scritture di assestamento e libere ----------

	/** Le scritture salvate dell'anno, annullate comprese. @return array<int,array> */
	public static function entries( int $year ): array {
		$out = array();
		foreach ( self::data()['entries'] as $e ) {
			if ( (int) $e['year'] === $year ) {
				$out[] = $e;
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return array( $a['date'], (int) $a['id'] ) <=> array( $b['date'], (int) $b['id'] );
			}
		);
		return $out;
	}

	public static function template_label( string $template ): string {
		if ( self::DUES === $template ) {
			return Texts::t( 'Quota di un socio da incassare' );
		}
		if ( self::DUES_LOSS === $template ) {
			return Texts::t( 'Perdita sul credito di una quota' );
		}
		return Texts::t( DoubleEntryRules::TEMPLATES[ $template ][0] ?? 'Scrittura libera' );
	}

	/** Una scrittura da modello: il conto economico scelto contro il conto fisso del modello. @throws \InvalidArgumentException */
	public static function add_from_template( int $year, string $date, string $description, string $template, string $code, int $cents, string $proposal = '' ): int {
		$t = DoubleEntryRules::TEMPLATES[ $template ] ?? null;
		if ( null === $t ) {
			DoubleEntryRules::fail( 'Scegli il modello della scrittura.' );
		}
		if ( ! isset( DoubleEntry::names()[ $code ] ) || ChartOfAccounts::nature( $code ) !== $t[4] ) {
			DoubleEntryRules::fail( ChartOfAccounts::COST === $t[4] ? 'Scegli un conto di costo.' : 'Scegli un conto di ricavo.' );
		}
		if ( $cents <= 0 ) {
			DoubleEntryRules::fail( 'L\'importo deve essere maggiore di zero.' );
		}
		return self::store( $year, array( array( 'date' => $date, 'description' => '' === trim( $description ) ? Texts::t( $t[0] ) : $description, 'template' => $template, 'lines' => DoubleEntryRules::template_lines( $template, $code, $cents ), 'reverse' => true, 'proposal' => $proposal ) ) );
	}

	/** Una scrittura libera: almeno due righe, con dare e avere uguali. @param array[] $lines @throws \InvalidArgumentException */
	public static function add_free( int $year, string $date, string $description, array $lines, bool $reverse ): int {
		$clean = DoubleEntryRules::clean_lines( $lines, DoubleEntry::names(), self::MAX_LINES );
		if ( count( $clean ) < 2 ) {
			DoubleEntryRules::fail( 'Servono almeno due righe.' );
		}
		if ( array_sum( array_column( $clean, 'debit' ) ) !== array_sum( array_column( $clean, 'credit' ) ) ) {
			DoubleEntryRules::fail( 'Dare e avere non coincidono.' );
		}
		if ( '' === trim( $description ) ) {
			DoubleEntryRules::fail( 'Scrivi la descrizione della scrittura.' );
		}
		return self::store( $year, array( array( 'date' => $date, 'description' => $description, 'template' => DoubleEntryRules::FREE, 'lines' => $clean, 'reverse' => $reverse, 'proposal' => '' ) ) );
	}

	/** @throws \InvalidArgumentException */
	public static function void( int $id ): void {
		self::change(
			function ( array &$d ) use ( $id ) {
				if ( ! isset( $d['entries'][ $id ] ) || '' !== $d['entries'][ $id ]['voided'] ) {
					DoubleEntryRules::fail( 'Scrittura non trovata.' );
				}
				self::assert_open_from( (int) $d['entries'][ $id ]['year'] );
				foreach ( $d['entries'] as $e ) {
					if ( 'perdita:' . $id === $e['proposal'] && '' === $e['voided'] ) {
						DoubleEntryRules::fail( 'Il credito è già chiuso come perdita: annulla prima quella scrittura.' );
					}
				}
				$d['entries'][ $id ]['voided'] = Db::now();
			}
		);
		Audit::log( 'double_entry.entry_voided', 'setting', null, array( 'id' => $id ) );
	}

	/**
	 * Salva una o più scritture dello stesso anno, tutte o nessuna.
	 *
	 * @param array[] $items
	 * @return int il numero dell'ultima scrittura
	 * @throws \InvalidArgumentException
	 */
	private static function store( int $year, array $items ): int {
		if ( $year < DoubleEntry::start_year() || ! FiscalYears::get( $year ) ) {
			DoubleEntryRules::fail( 'L\'anno scelto non è tenuto in partita doppia.' );
		}
		self::assert_open_from( $year );
		list( $from, $to ) = FiscalYears::range( $year );
		foreach ( $items as $i => $e ) {
			if ( ! DoubleEntryRules::is_date( $e['date'] ) || $e['date'] < $from || $e['date'] > $to ) {
				DoubleEntryRules::fail( 'La data deve stare nell\'anno fiscale {anno}.', array( 'anno' => FiscalYears::label( $year ) ) );
			}
			$items[ $i ]['description'] = trim( sanitize_text_field( $e['description'] ) );
			if ( mb_strlen( $items[ $i ]['description'] ) > 200 ) {
				DoubleEntryRules::fail( 'La descrizione è troppo lunga (al massimo 200 caratteri).' );
			}
		}
		$id = (int) self::change(
			function ( array &$d ) use ( $year, $items ) {
				$taken = array();
				foreach ( $d['entries'] as $e ) {
					if ( '' !== $e['proposal'] && (int) $e['year'] === $year && '' === $e['voided'] ) {
						$taken[ $e['proposal'] ] = true;
					}
				}
				foreach ( $items as $e ) {
					if ( isset( $taken[ $e['proposal'] ] ) ) {
						DoubleEntryRules::fail( 'Questa scrittura è già registrata.' );
					}
					++$d['seq'];
					$d['entries'][ $d['seq'] ] = array( 'id' => $d['seq'], 'year' => $year, 'voided' => '' ) + $e;
				}
				return $d['seq'];
			}
		);
		Audit::log( 'double_entry.entry_added', 'setting', null, array( 'id' => $id, 'template' => $items[0]['template'], 'count' => count( $items ) ) );
		return $id;
	}

	/** Per il libro giornale: le scritture dell'anno e lo storno, il primo giorno, di quelle di assestamento dell'anno prima. @return array[] */
	public static function for_year( int $year, string $from ): array {
		$out = array();
		foreach ( self::data()['entries'] as $e ) {
			if ( '' !== $e['voided'] ) {
				continue;
			}
			if ( (int) $e['year'] === $year ) {
				$out[] = array( 'id' => 'man-' . $e['id'], 'date' => $e['date'], 'ref' => '', 'description' => $e['description'], 'source' => 'manuale', 'lines' => $e['lines'] );
			} elseif ( (int) $e['year'] === $year - 1 && ! empty( $e['reverse'] ) ) {
				$lines = array();
				foreach ( $e['lines'] as $l ) {
					$lines[] = array( 'debit' => $l['credit'], 'credit' => $l['debit'] ) + $l;
				}
				$out[] = array( 'id' => 'storno-' . $e['id'], 'date' => $from, 'ref' => '', 'description' => Texts::t( 'Storno: {descrizione}', array( 'descrizione' => $e['description'] ) ), 'source' => 'storno', 'lines' => $lines );
			}
		}
		return $out;
	}

	// ---------- Assestamento guidato: i risconti ----------

	/**
	 * I risconti proposti, per conto: movimenti dell'anno con il mese di competenza dopo la sua fine (le spese pagate da un fondo restano fuori).
	 *
	 * @return array<int,array{key:string,template:string,code:string,name:string,cents:int,description:string,done:bool}>
	 */
	public static function proposals( int $year ): array {
		list( $from, $to ) = FiscalYears::range( $year );
		$map               = DoubleEntry::chosen_accounts();
		$payouts           = Plugin::funds()->payout_transactions();
		$t                 = Db::t( 'transactions' );
		$rows              = Db::db()->get_results( Db::db()->prepare( "SELECT t.id, t.type, t.category_id, t.amount_cents, t.vat_rate, t.vat_cents, c.kind FROM $t t JOIN " . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE t.voided_at IS NULL AND t.type IN ('income','expense') AND t.tx_date BETWEEN %s AND %s AND t.competence_month > %s", $from, $to, substr( $to, 0, 7 ) ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
		$sums              = array();
		foreach ( $rows as $r ) {
			if ( isset( $payouts[ (int) $r['id'] ] ) ) {
				continue;
			}
			$income       = 'income' === $r['type'];
			$reversal     = ! $income && in_array( $r['kind'], Labels::reversal_kinds(), true );
			$code         = $map[ (int) $r['category_id'] ] ?? ChartOfAccounts::default_for_category( (int) $r['category_id'], (string) $r['kind'], $income || $reversal );
			$net          = (int) $r['amount_cents'] - ( null !== $r['vat_rate'] ? (int) $r['vat_cents'] : 0 );
			$key          = ( $income || $reversal ? 'deferred_income' : 'prepaid_expense' ) . ':' . $code;
			$sums[ $key ] = ( $sums[ $key ] ?? 0 ) + ( $reversal ? -$net : $net );
		}
		$done = array();
		foreach ( self::entries( $year ) as $e ) {
			if ( '' !== $e['proposal'] && '' === $e['voided'] ) {
				$done[ $e['proposal'] ] = true;
			}
		}
		ksort( $sums );
		$names = DoubleEntry::names();
		$out   = array();
		foreach ( $sums as $key => $cents ) {
			list( $template, $code ) = explode( ':', $key, 2 );
			if ( $cents > 0 && isset( $names[ $code ] ) ) {
				$out[] = array( 'key' => $key, 'template' => $template, 'code' => $code, 'name' => $names[ $code ], 'cents' => $cents, 'description' => Texts::t( DoubleEntryRules::TEMPLATES[ $template ][0] ) . ': ' . $names[ $code ], 'done' => isset( $done[ $key ] ) );
			}
		}
		return $out;
	}

	/** Registra le proposte scelte all'ultimo giorno dell'anno; quelle già registrate si saltano. @param string[] $keys @throws \InvalidArgumentException */
	public static function accept_proposals( int $year, array $keys ): int {
		$n = 0;
		foreach ( self::proposals( $year ) as $p ) {
			if ( ! $p['done'] && in_array( $p['key'], $keys, true ) ) {
				self::add_from_template( $year, FiscalYears::range( $year )[1], mb_substr( $p['description'], 0, 200 ), $p['template'], $p['code'], $p['cents'], $p['key'] );
				++$n;
			}
		}
		return $n;
	}

	// ---------- Quote dei soci da incassare ----------

	/** La tessera dell'anno fiscale. */
	public static function dues_label( int $year ): string {
		return Settings::membership_year( FiscalYears::range( $year )[1] )->label(); // la tessera segue l'anno fiscale, non quello delle attività
	}

	/**
	 * I soci con almeno una presenza nell'anno, senza la tessera di quell'anno e non ancora tra i crediti, con la quota che resta da versare.
	 *
	 * @return array<int,array{id:int,name:string,cents:int}> per persona
	 */
	public static function dues_candidates( int $year ): array {
		list( $from, $to ) = FiscalYears::range( $year );
		$label             = self::dues_label( $year );
		$db                = Db::db();
		$rows              = $db->get_results( $db->prepare( 'SELECT p.* FROM ' . Db::t( 'people' ) . ' p WHERE p.deleted_at IS NULL AND EXISTS (SELECT 1 FROM ' . Db::t( 'attendance' ) . ' a WHERE a.person_id = p.id AND a.present = 1 AND a.lesson_date BETWEEN %s AND %s) AND NOT EXISTS (SELECT 1 FROM ' . Db::t( 'memberships' ) . ' m WHERE m.person_id = p.id AND m.social_year = %s AND m.deleted_at IS NULL) ORDER BY p.last_name, p.first_name', $from, $to, $label ), ARRAY_A ) ?: array();
		$booked            = array();
		foreach ( self::entries( $year ) as $e ) {
			if ( self::DUES === $e['template'] && '' === $e['voided'] ) {
				$booked[ (int) $e['person'] ] = true;
			}
		}
		$paid = self::dues_paid( array( $label ) );
		$out  = array();
		foreach ( $rows as $p ) {
			$id = (int) $p['id'];
			if ( isset( $booked[ $id ] ) || ! MemberType::is_member( $p['type'] ) || MemberType::is_auto_renewed( $p['type'] ) ) {
				continue;
			}
			$left       = Levels::fee_for( $p ) - array_sum( array_column( $paid[ $id . '|' . $label ] ?? array(), 'cents' ) );
			$out[ $id ] = array( 'id' => $id, 'name' => trim( $p['last_name'] . ' ' . $p['first_name'] ), 'cents' => max( 0, $left ) );
		}
		return $out;
	}

	/** Registra i crediti scelti, uno per socio, alla fine dell'anno. @param array<int,int> $chosen persona => centesimi @throws \InvalidArgumentException */
	public static function book_dues( int $year, string $code, array $chosen ): int {
		if ( ! $chosen ) {
			DoubleEntryRules::fail( 'Scegli almeno un socio.' );
		}
		if ( ! isset( DoubleEntry::names()[ $code ] ) || ChartOfAccounts::REVENUE !== ChartOfAccounts::nature( $code ) ) {
			DoubleEntryRules::fail( 'Scegli un conto di ricavo.' );
		}
		$known = self::dues_candidates( $year );
		$last  = (int) Db::db()->get_var( 'SELECT COALESCE(MAX(id), 0) FROM ' . Db::t( 'transactions' ) ); // gli incassi già registrati sono già stati tolti dalla quota proposta
		$text  = Texts::t( 'Quota associativa {anno} da incassare', array( 'anno' => self::dues_label( $year ) ) );
		$items = array();
		foreach ( $chosen as $id => $cents ) {
			$id = (int) $id;
			if ( ! isset( $known[ $id ] ) ) {
				DoubleEntryRules::fail( 'Una delle persone scelte non è nell\'elenco: ricarica la pagina.' );
			}
			if ( $cents <= 0 ) {
				DoubleEntryRules::fail( 'La quota di {nome} deve essere maggiore di zero.', array( 'nome' => $known[ $id ]['name'] ) );
			}
			$items[] = array(
				'date'        => FiscalYears::range( $year )[1],
				'description' => $text,
				'template'    => self::DUES,
				'lines'       => array(
					array( 'code' => DoubleEntryRules::MEMBER_RECEIVABLE, 'debit' => $cents, 'credit' => 0, 'detail' => '', 'person' => $id ),
					array( 'code' => $code, 'debit' => 0, 'credit' => $cents, 'detail' => '' ),
				),
				'reverse'     => false, // non si storna: la chiude l'incasso della tessera
				'proposal'    => 'quota:' . $id,
				'person'      => $id,
				'after'       => $last,
			);
		}
		self::store( $year, $items );
		return count( $items );
	}

	/** Incassi validi delle tessere chieste, in ordine di data, al netto dell'IVA. @param string[] $labels @return array<string,array<int,array{tx:int,cents:int}>> «persona|tessera» => incassi */
	private static function dues_paid( array $labels ): array {
		if ( ! $labels ) {
			return array();
		}
		$db   = Db::db();
		$in   = implode( ',', array_fill( 0, count( $labels ), '%s' ) );
		$rows = $db->get_results( $db->prepare( 'SELECT t.id, t.person_id, t.social_year, t.amount_cents, t.vat_rate, t.vat_cents FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE t.voided_at IS NULL AND t.type = 'income' AND c.kind = 'membership' AND c.id <> " . Athletes::category_id() . " AND t.person_id IS NOT NULL AND t.social_year IN ($in) ORDER BY t.tx_date, t.id", $labels ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- un segnaposto per tessera
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['person_id'] . '|' . $r['social_year'] ][] = array( 'tx' => (int) $r['id'], 'cents' => (int) $r['amount_cents'] - ( null !== $r['vat_rate'] ? (int) $r['vat_cents'] : 0 ) );
		}
		return $out;
	}

	/** Tutti i crediti per quote non annullati, con quanto è stato incassato e quanto è già chiuso come perdita. @return array<int,array> numero della scrittura => credito */
	private static function credits(): array {
		$out  = array();
		$lost = array();
		foreach ( self::data()['entries'] as $e ) {
			if ( '' !== $e['voided'] ) {
				continue;
			}
			if ( self::DUES_LOSS === $e['template'] ) {
				$lost[ (int) substr( $e['proposal'], strlen( 'perdita:' ) ) ] = (int) $e['lines'][0]['debit'];
			} elseif ( self::DUES === $e['template'] ) {
				$out[ (int) $e['id'] ] = array( 'id' => (int) $e['id'], 'year' => (int) $e['year'], 'person' => (int) $e['person'], 'label' => self::dues_label( (int) $e['year'] ), 'cents' => (int) $e['lines'][0]['debit'], 'after' => (int) $e['after'], 'lost' => 0, 'paid' => 0, 'tx' => array() );
			}
		}
		$paid = self::dues_paid( array_values( array_unique( array_column( $out, 'label' ) ) ) );
		foreach ( $out as $id => $c ) {
			$out[ $id ]['lost'] = $lost[ $id ] ?? 0;
			$left               = $c['cents'];
			foreach ( $paid[ $c['person'] . '|' . $c['label'] ] ?? array() as $p ) {
				$part = $p['tx'] > $c['after'] ? min( $left, $p['cents'] ) : 0;
				if ( $part > 0 ) {
					$out[ $id ]['tx'][ $p['tx'] ] = $part;
					$out[ $id ]['paid']          += $part;
					$left                        -= $part;
				}
			}
		}
		return $out;
	}

	/** I crediti dell'anno con il nome e lo stato. @return array[] */
	public static function dues_rows( int $year ): array {
		$out = array();
		foreach ( self::credits() as $c ) {
			if ( $c['year'] === $year ) {
				$out[] = $c + array( 'name' => DoubleEntry::person_name( $c['person'] ) );
			}
		}
		return $out;
	}

	/**
	 * Per il libro giornale: gli incassi che chiudono un credito invece di andare a ricavo; la parte già persa è una sopravvenienza attiva.
	 *
	 * @return array<int,array<int,array{code:string,cents:int,person:int}>> movimento => parti
	 */
	public static function settlements(): array {
		$out = array();
		foreach ( self::credits() as $c ) {
			$open = $c['cents'] - $c['lost']; // prima si chiude il credito ancora aperto
			foreach ( $c['tx'] as $tx => $cents ) {
				$a = max( 0, min( $open, $cents ) );
				if ( $a > 0 ) {
					$out[ $tx ][] = array( 'code' => DoubleEntryRules::MEMBER_RECEIVABLE, 'cents' => $a, 'person' => $c['person'] );
					$open        -= $a;
				}
				if ( $cents > $a ) {
					$out[ $tx ][] = array( 'code' => DoubleEntryRules::CONTINGENT_GAIN, 'cents' => $cents - $a, 'person' => $c['person'] );
				}
			}
		}
		return $out;
	}

	/** Soci sospesi perché non hanno rinnovato: i loro crediti non pagati si chiudono come perdita (azione `asem_members_suspended_expired`). @param mixed $ids */
	public static function on_suspended( $ids ): void {
		if ( ! DoubleEntry::enabled() ) {
			return;
		}
		$ids   = array_map( 'intval', (array) $ids );
		$today = Db::today();
		$items = array();
		foreach ( self::credits() as $c ) {
			$left = $c['cents'] - $c['paid'];
			if ( $c['lost'] || $left <= 0 || ! in_array( $c['person'], $ids, true ) ) {
				continue;
			}
			$items[] = array(
				'date'        => $today,
				'description' => Texts::t( 'Quota associativa {anno} non pagata: socio sospeso', array( 'anno' => $c['label'] ) ),
				'template'    => self::DUES_LOSS,
				'lines'       => array(
					array( 'code' => DoubleEntryRules::CONTINGENT_LOSS, 'debit' => $left, 'credit' => 0, 'detail' => '', 'person' => $c['person'] ),
					array( 'code' => DoubleEntryRules::MEMBER_RECEIVABLE, 'debit' => 0, 'credit' => $left, 'detail' => '', 'person' => $c['person'] ),
				),
				'reverse'     => false,
				'proposal'    => 'perdita:' . $c['id'],
				'person'      => $c['person'],
			);
		}
		if ( $items ) {
			FiscalYears::ensure_current_open();
			self::store( FiscalYears::year_of( $today ), $items );
		}
	}

	// ---------- Rimborsi spese per competenza ----------

	/**
	 * Rimborsi approvati e non pagati entro $to, della spesa tra $from e $to ($from vuoto = di sempre). Un rimborso approvato dopo la chiusura dell'anno
	 * della spesa resta un costo dell'anno in cui si paga.
	 *
	 * @return array{cents:int,ids:int[]}
	 */
	public static function refunds_due( string $from, string $to ): array {
		$out = array( 'cents' => 0, 'ids' => array() );
		foreach ( self::refunds() as $r ) {
			if ( ( '' === $from || $r['expense'] >= $from ) && $r['expense'] <= $to && ( null === $r['paid'] || $r['paid'] > $to ) ) {
				$out['cents'] += $r['cents'];
				$out['ids'][]  = $r['id'];
			}
		}
		return $out;
	}

	/** I pagamenti che chiudono un debito di un anno prima. @return array<int,int> movimento => anno della spesa */
	public static function refunds_settled( string $from, string $to ): array {
		$out = array();
		foreach ( self::refunds() as $r ) {
			if ( $r['tx'] && null !== $r['paid'] && $r['paid'] >= $from && $r['paid'] <= $to && $r['expense'] < $from ) {
				$out[ $r['tx'] ] = FiscalYears::year_of( $r['expense'] );
			}
		}
		return $out;
	}

	/** Rimborsi approvati o pagati che contano per competenza. @return array<int,array{id:int,tx:int,expense:string,paid:?string,cents:int}> */
	private static function refunds(): array {
		$db     = Db::db();
		$closed = array();
		$out    = array();
		foreach ( FiscalYears::all() as $y ) {
			$closed[ (int) $y['year'] ] = 'closed' === $y['status'] && ! empty( $y['closed_at'] ) ? substr( (string) $y['closed_at'], 0, 10 ) : null;
		}
		foreach ( $db->get_results( $db->prepare( 'SELECT r.id, r.expense_date, r.amount_cents, r.decided_on, t.id AS tx, t.tx_date FROM ' . Db::t( 'refunds' ) . ' r LEFT JOIN ' . Db::t( 'transactions' ) . ' t ON t.id = r.tx_id AND t.voided_at IS NULL WHERE r.decided_on IS NOT NULL AND r.status IN (%s, %s) ORDER BY r.id', RefundRules::APPROVED, RefundRules::PAID ), ARRAY_A ) ?: array() as $r ) {
			$at = $closed[ FiscalYears::year_of( (string) $r['expense_date'] ) ] ?? null;
			if ( null === $at || (string) $r['decided_on'] <= $at ) {
				$out[] = array( 'id' => (int) $r['id'], 'tx' => (int) $r['tx'], 'expense' => (string) $r['expense_date'], 'paid' => null === $r['tx_date'] ? null : (string) $r['tx_date'], 'cents' => (int) $r['amount_cents'] );
			}
		}
		return $out;
	}

	// ---------- Saldi di partenza ----------

	/** I conti che non si scrivono a mano nella partenza, perché li porta già il programma. */
	public static function automatic( string $code ): bool {
		return in_array( $code, array( ChartOfAccounts::CASH, ChartOfAccounts::BANK, DoubleEntryRules::TANGIBLE, DoubleEntryRules::INTANGIBLE, 'SP.B.I.F', 'SP.B.II.F', ChartOfAccounts::FUNDS, ChartOfAccounts::OPENING, ChartOfAccounts::RESULT ), true );
	}

	/** I conti che si possono scrivere nella partenza. @return array<string,string> */
	public static function start_accounts(): array {
		$out = array();
		foreach ( DoubleEntry::names() as $code => $name ) {
			if ( ! ChartOfAccounts::is_economic( (string) $code ) && ! self::automatic( (string) $code ) ) {
				$out[ (string) $code ] = $name;
			}
		}
		return $out;
	}

	/** Crediti, debiti e patrimonio che il programma non conosce: la differenza va nelle riserve di avanzi. @param array[] $lines @throws \InvalidArgumentException */
	public static function save_start( array $lines ): void {
		$clean = DoubleEntryRules::clean_lines( $lines, self::start_accounts(), self::MAX_START );
		if ( self::data()['start'] === $clean ) {
			return;
		}
		self::assert_open_from( DoubleEntry::start_year() );
		self::change(
			function ( array &$d ) use ( $clean ) {
				$d['start'] = $clean;
			}
		);
		Audit::log( 'double_entry.start_saved', 'setting', null, array( 'lines' => count( $clean ) ) );
	}

	/** Un conto è usato in una scrittura valida, nella partenza o in un bene? */
	public static function uses_account( string $code ): bool {
		$d = self::data();
		foreach ( $d['entries'] as $e ) {
			if ( '' === $e['voided'] && in_array( $code, array_column( $e['lines'], 'code' ), true ) ) {
				return true;
			}
		}
		return in_array( $code, array_column( $d['start'], 'code' ), true ) || in_array( $code, array_column( $d['assets'], 'cost_code' ), true );
	}
}
