<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Partita doppia (Pro Fiscale), come nel gestionale. DA FAR CONTROLLARE AI CONSULENTI prima di accenderla: spenta di partenza.
 *
 * La prima nota resta la fonte: ogni movimento non annullato dell'anno fiscale diventa una scrittura, ricavata ogni volta e mai salvata,
 * quindi sempre allineata alla prima nota. Un anno chiuso si legge dalla sua fotografia, presa alla chiusura.
 * - incasso: dare la cassa o la banca, avere il conto della categoria (al netto dell'IVA) e l'IVA a debito;
 * - spesa: dare il conto della categoria (al netto dell'IVA) e l'IVA a credito, avere la cassa o la banca; il rimborso pagato da un fondo
 *   va in dare al fondo (la spesa è già entrata con l'accantonamento), la parte pagata oltre l'accantonato è costo;
 * - storno di un'entrata: dare il conto della categoria d'entrata (e l'IVA a debito);
 * - giroconto: dare il conto che riceve, avere quello che dà;
 * - apertura: la chiusura dell'anno prima (il risultato va negli avanzi da destinare); per il primo anno i saldi dei conti e dei fondi contro
 *   le riserve di avanzi;
 * - fondi: a fine anno l'accantonamento dell'anno meno il liberato.
 * - scritture salvate, quote dei soci da incassare e rimborsi spese per competenza: {@see DoubleEntryBook}; beni e ammortamenti: {@see AssetRegister};
 *   stato patrimoniale e rendiconto gestionale: {@see FinancialStatements}.
 */
final class DoubleEntry {

	const OPTION    = 'asem_double_entry';
	const SNAPSHOTS = 'asem_double_entry_snapshots';

	const PRIMA_NOTA = 'prima_nota';
	const OPENING    = 'apertura';
	const FUNDS      = 'fondi';

	/** Avanzo o disavanzo degli anni prima ancora da destinare: alla riapertura il risultato dell'anno prima arriva qui. */
	const PENDING_RESULT = 'SP.PN.IV.P';

	/** @var array<int,array> scritture per anno, nella richiesta */
	private static $memo = array();

	/** @var bool si sta chiudendo l'anno: la fotografia di adesso è quella definitiva */
	private static $closing = false;

	public static function enabled(): bool {
		return Edition::has( 'fiscal' ) && ! empty( Settings::get( 'double_entry_on' ) );
	}

	private static function opt(): array {
		$o = get_option( self::OPTION, array() );
		$o = is_array( $o ) ? $o : array();
		return array(
			'start' => isset( $o['start'] ) ? (int) $o['start'] : 0,
			'subs'  => is_array( $o['subs'] ?? null ) ? $o['subs'] : array(),
			'cats'  => is_array( $o['cats'] ?? null ) ? $o['cats'] : array(),
		);
	}

	private static function put( array $o ): void {
		update_option( self::OPTION, $o, false );
		self::forget();
	}

	/** Dimentica le scritture già ricavate in questa richiesta. */
	public static function forget(): void {
		self::$memo = array();
	}

	// ---------- Anni ----------

	/** Il primo anno tenuto in partita doppia: quello scelto, o il primo anno fiscale del programma. */
	public static function start_year(): int {
		$o = self::opt();
		return $o['start'] > 0 ? $o['start'] : FiscalYears::year_of( FiscalYears::first_start() );
	}

	/** @throws \InvalidArgumentException */
	public static function set_start_year( int $year ): void {
		$first = FiscalYears::year_of( FiscalYears::first_start() );
		if ( $year < $first || $year > FiscalYears::current() ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli un anno tra il primo anno fiscale e quello in corso.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$o = self::opt();
		if ( $o['start'] === $year ) {
			return;
		}
		$snaps = self::snapshots();
		foreach ( $snaps as $y => $s ) {
			if ( $o['start'] > 0 && $y >= $o['start'] && ! empty( $s['final'] ) && 'closed' === ( FiscalYears::get( (int) $y )['status'] ?? '' ) ) {
				DoubleEntryRules::fail( 'L\'anno fiscale {anno} è chiuso: la partenza della partita doppia non si cambia più.', array( 'anno' => FiscalYears::label( (int) $y ) ) );
			}
		}
		if ( DoubleEntryBook::data()['assets'] ) {
			DoubleEntryRules::fail( 'Il registro dei beni parte dal primo anno scelto: per cambiarlo togli prima i beni.' );
		}
		$o['start'] = $year;
		self::put( $o );
		delete_option( self::SNAPSHOTS ); // le fotografie degli anni già chiusi prima di accendere la partita doppia si rifanno con la nuova partenza
		Audit::log( 'double_entry.start_set', 'setting', null, array( 'year' => $year ) );
	}

	/** Gli anni tenuti in partita doppia, dal più recente. @return int[] */
	public static function years(): array {
		return range( max( self::start_year(), FiscalYears::current() ), self::start_year() );
	}

	// ---------- Piano dei conti ----------

	/** Il piano dei conti: i conti di base con i sottoconti dell'ente subito sotto. @return array<int,array{code:string,name:string,nature:string,section:string,sub:bool}> */
	public static function chart(): array {
		$subs = array();
		foreach ( self::opt()['subs'] as $code => $s ) {
			$subs[ (string) $s['parent'] ][ (string) $code ] = (string) $s['name'];
		}
		$out = array();
		foreach ( ChartOfAccounts::base() as $a ) {
			$out[] = $a + array( 'sub' => false );
			$list  = $subs[ $a['code'] ] ?? array();
			uksort(
				$list,
				function ( $x, $y ) {
					return (int) substr( strrchr( $x, '.' ), 1 ) <=> (int) substr( strrchr( $y, '.' ), 1 );
				}
			);
			foreach ( $list as $code => $name ) {
				$out[] = array( 'code' => $code, 'name' => $name, 'nature' => $a['nature'], 'section' => $a['section'], 'sub' => true );
			}
		}
		return $out;
	}

	/** @return array<string,string> codice => nome */
	public static function names(): array {
		return array_column( self::chart(), 'name', 'code' );
	}

	/** I conti scelti per le categorie (per le altre vale quello di partenza, secondo il verso del movimento). @return array<int,string> */
	public static function chosen_accounts(): array {
		$map = array();
		foreach ( self::categories() as $c ) {
			if ( $c['chosen'] ) {
				$map[ $c['id'] ] = $c['code'];
			}
		}
		return $map;
	}

	/** Aggiunge un sottoconto; il codice è il primo numero libero. @throws \InvalidArgumentException */
	public static function add_subaccount( string $parent, string $name ): string {
		$name = trim( sanitize_text_field( $name ) );
		if ( ! ChartOfAccounts::exists( $parent ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Scegli il conto sotto cui aggiungere il sottoconto.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( '' === $name || mb_strlen( $name ) > 120 ) {
			throw new \InvalidArgumentException( Texts::t( 'Scrivi il nome del sottoconto (al massimo 120 caratteri).' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$o = self::opt();
		$n = 1;
		while ( isset( $o['subs'][ $parent . '.' . $n ] ) ) {
			++$n;
		}
		if ( $n > 999 ) {
			throw new \InvalidArgumentException( Texts::t( 'Troppi sottoconti sotto questo conto.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$code               = $parent . '.' . $n;
		$o['subs'][ $code ] = array( 'parent' => $parent, 'name' => $name );
		self::put( $o );
		Audit::log( 'double_entry.subaccount_added', 'setting', null, array( 'code' => $code ) );
		return $code;
	}

	/** Toglie un sottoconto non legato a categorie e non usato negli anni chiusi. @throws \InvalidArgumentException */
	public static function remove_subaccount( string $code ): void {
		$o = self::opt();
		if ( ! isset( $o['subs'][ $code ] ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Sottoconto non trovato.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( in_array( $code, $o['cats'], true ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Il sottoconto è legato a una categoria: cambia prima il conto della categoria.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( DoubleEntryBook::uses_account( $code ) ) {
			DoubleEntryRules::fail( 'Il sottoconto è usato in una scrittura, nella partenza o in un bene: toglilo prima da lì.' );
		}
		foreach ( self::snapshots() as $snap ) {
			foreach ( (array) ( $snap['journal'] ?? array() ) as $e ) {
				foreach ( $e['lines'] as $l ) {
					if ( $l['code'] === $code ) {
						throw new \InvalidArgumentException( Texts::t( 'Il sottoconto è usato in un anno chiuso: non si può togliere.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
					}
				}
			}
		}
		unset( $o['subs'][ $code ] );
		self::put( $o );
		Audit::log( 'double_entry.subaccount_removed', 'setting', null, array( 'code' => $code ) );
	}

	/** Le categorie della prima nota con il loro conto (scelto o di partenza). @return array<int,array{id:int,name:string,kind:string,income:bool,code:string,chosen:bool}> */
	public static function categories(): array {
		$kinds = Labels::category_kinds();
		$cats  = self::opt()['cats'];
		$out   = array();
		foreach ( Plugin::ledger()->categories() as $c ) {
			if ( 'adjustment' === $c['kind'] ) {
				continue; // le rettifiche di cassa seguono il verso del movimento
			}
			$income = ! empty( $kinds[ $c['kind'] ][1] ) && empty( $kinds[ $c['kind'] ][2] );
			$chosen = isset( $cats[ (int) $c['id'] ] ) ? (string) $cats[ (int) $c['id'] ] : '';
			$out[]  = array( 'id' => (int) $c['id'], 'name' => (string) $c['name'], 'kind' => (string) $c['kind'], 'income' => $income, 'code' => '' !== $chosen ? $chosen : ChartOfAccounts::default_for_category( (int) $c['id'], (string) $c['kind'], $income ), 'chosen' => '' !== $chosen );
		}
		return $out;
	}

	/** Il conto di ogni categoria: solo conti del rendiconto gestionale; vuoto torna al conto di partenza. @param array<int,string> $codes @throws \InvalidArgumentException */
	public static function save_categories( array $codes ): void {
		$names = self::names();
		$known = array_column( self::categories(), 'id' );
		$o     = self::opt();
		foreach ( $codes as $id => $code ) {
			$id   = (int) $id;
			$code = trim( (string) $code );
			if ( ! in_array( $id, $known, true ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Categoria non trovata.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			if ( '' === $code ) {
				unset( $o['cats'][ $id ] );
				continue;
			}
			if ( ! isset( $names[ $code ] ) || ! ChartOfAccounts::is_economic( $code ) ) {
				throw new \InvalidArgumentException( Texts::t( 'Il conto {codice} non è un conto del rendiconto gestionale.', array( 'codice' => $code ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			$o['cats'][ $id ] = $code;
		}
		self::put( $o );
		Audit::log( 'double_entry.categories_saved', 'setting', null, array( 'count' => count( $codes ) ) );
	}

	// ---------- Scritture ----------

	/**
	 * Le scritture dell'anno fiscale, in ordine di data (l'apertura per prima).
	 *
	 * @return array<int,array{id:string,date:string,ref:string,description:string,source:string,lines:array<int,array{code:string,debit:int,credit:int,detail:string}>}>
	 */
	public static function journal( int $year ): array {
		if ( isset( self::$memo[ $year ] ) ) {
			return self::$memo[ $year ];
		}
		$fy   = FiscalYears::get( $year );
		$snap = self::snapshot( $year );
		if ( null !== $snap ) {
			self::$memo[ $year ] = (array) $snap['journal'];
			return self::$memo[ $year ];
		}
		self::$memo[ $year ] = self::build( $year );
		if ( $fy && 'closed' === $fy['status'] && $year >= self::start_year() ) { // la fotografia dell'anno chiuso: non cambia più, anche se poi cambiano i conti delle categorie o lo schema dei prospetti
			$new            = array( 'closed_at' => (string) ( $fy['closed_at'] ?? '' ), 'journal' => self::$memo[ $year ], 'names' => self::names(), 'late' => self::late( $year ), 'statements' => FinancialStatements::compute( $year ), 'final' => self::$closing, 'fund_account' => self::fund_account( $year ) );
			$snaps          = self::snapshots(); // il calcolo può aver appena fotografato gli anni prima
			$snaps[ $year ] = $new;
			update_option( self::SNAPSHOTS, $snaps, false );
		}
		return self::$memo[ $year ];
	}

	/** @return array<int,array> */
	private static function snapshots(): array {
		$s = get_option( self::SNAPSHOTS, array() );
		return is_array( $s ) ? $s : array();
	}

	/** La fotografia valida di un anno chiuso (quella della sua ultima chiusura), o null. */
	public static function snapshot( int $year ): ?array {
		$fy = FiscalYears::get( $year );
		if ( ! $fy || 'closed' !== $fy['status'] ) {
			return null;
		}
		$s = self::snapshots()[ $year ] ?? null;
		return is_array( $s ) && (string) ( $s['closed_at'] ?? '' ) === (string) ( $fy['closed_at'] ?? '' ) ? $s : null;
	}

	/** Alla chiusura dell'anno (azione `asem_year_closing`) si prende la fotografia; se non riesce, la chiusura non avviene. @param int|string $year */
	public static function on_closing( $year ): void {
		if ( ! self::enabled() || (int) $year < self::start_year() ) {
			return;
		}
		self::forget();
		self::$closing = true;
		try {
			self::journal( (int) $year );
		} finally {
			self::$closing = false;
		}
	}

	// ---------- Rimborsi oltre l'accantonato ----------

	/** Le parti dei rimborsi pagate oltre l'accantonato, con la data di competenza (nel primo anno aperto se il suo è chiuso). @return array<int,array{tx:int,cents:int,date:string}> */
	private static function excess(): array {
		$out   = array();
		$snaps = null;
		foreach ( Plugin::funds()->payout_excess() as $tx => $x ) {
			foreach ( $x['pieces'] as $p ) {
				if ( null !== ( $p['closed'] ?? null ) ) {
					$snaps = $snaps ?? self::snapshots();
					if ( isset( $snaps[ (int) $p['closed'] ]['late'][ $tx ] ) && null !== self::snapshot( (int) $p['closed'] ) ) {
						$out[] = array( 'tx' => (int) $tx, 'cents' => (int) $p['cents'], 'date' => (string) $p['date'] ); // già contata in quell'anno prima di chiuderlo
						continue;
					}
					$out[] = array( 'tx' => (int) $tx, 'cents' => (int) $p['cents'], 'date' => FundService::competence_date( (string) $p['date'] )['date'] );
					continue;
				}
				$out[] = array( 'tx' => (int) $tx, 'cents' => (int) $p['cents'], 'date' => (string) $p['date'] );
			}
		}
		return $out;
	}

	/** Parti di competenza di quest'anno ma pagate in un altro: un accantonamento in più qui, e là il fondo paga tutto. @return array<int,int> movimento => centesimi */
	private static function late( int $year ): array {
		list( $from, $to ) = FiscalYears::range( $year );
		$sum               = array();
		foreach ( self::excess() as $x ) {
			if ( $x['date'] >= $from && $x['date'] <= $to ) {
				$sum[ $x['tx'] ] = ( $sum[ $x['tx'] ] ?? 0 ) + $x['cents'];
			}
		}
		if ( ! $sum ) {
			return array();
		}
		$here = Db::db()->get_col( Db::db()->prepare( 'SELECT id FROM ' . Db::t( 'transactions' ) . ' WHERE tx_date BETWEEN %s AND %s AND id IN (' . implode( ',', array_map( 'intval', array_keys( $sum ) ) ) . ')', $from, $to ) ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- solo numeri interi
		return array_diff_key( $sum, array_flip( array_map( 'intval', $here ) ) );
	}

	/** La parte dell'IVA di una spesa che si detrae, con la percentuale della spesa e il pro-rata dell'anno (registri IVA accesi); il resto è costo. */
	public static function deductible( int $vat, string $date, int $tx_id = 0 ): int {
		return $vat && VatRegisters::enabled() ? VatRegisters::deductible( $vat, VatRegisters::year( (int) substr( $date, 0, 4 ) )['prorata'], $tx_id ? ExpenseVat::bp( $tx_id ) : null ) : $vat;
	}

	// ---------- Fondi per i rimborsi ----------

	/** Il conto dei fondi per i rimborsi nell'anno: la scelta dell'ente a fine anno (Regole fiscali); un anno chiuso tiene quello della sua fotografia. */
	public static function fund_account( int $year ): string {
		$snap = self::snapshot( $year );
		if ( null !== $snap ) {
			return (string) ( $snap['fund_account'] ?? ChartOfAccounts::FUNDS );
		}
		return DoubleEntryRules::FUND_ACCOUNTS[ FiscalRules::choice( FiscalRules::FUND_ACCOUNT, FiscalYears::range( $year )[1] ) ] ?? ChartOfAccounts::FUNDS;
	}

	/** Quanto devono i fondi a una data: il saldo più i rimborsi oltre l'accantonato, già costo degli anni fino a quella data. */
	private static function fund_owed( string $up_to ): int {
		$sum = self::fund_balance( $up_to );
		foreach ( self::excess() as $x ) {
			$sum += $x['date'] <= $up_to ? $x['cents'] : 0;
		}
		return $sum;
	}

	/**
	 * Se il conto dei fondi cambia da un anno all'altro, il saldo dei fondi passa dal conto vecchio al nuovo il primo giorno: solo la parte dei fondi, mai
	 * più di quanto c'è sul conto, dove possono esserci altre voci dell'ente. Il primo anno apre già sul conto scelto.
	 *
	 * @param array[] $opening righe dell'apertura
	 */
	private static function fund_account_change( int $year, string $from, string $account, array $opening ): ?array {
		$old = $year > self::start_year() ? self::fund_account( $year - 1 ) : $account;
		if ( $old === $account ) {
			return null;
		}
		$there = 0;
		foreach ( $opening as $l ) {
			$there += $l['code'] === $old ? $l['credit'] - $l['debit'] : 0;
		}
		$cents = min( $there, self::fund_owed( gmdate( 'Y-m-d', strtotime( $from . ' -1 day' ) ) ) );
		if ( $cents <= 0 ) {
			return null;
		}
		return array(
			'id'          => 'fondi-conto-' . $year,
			'date'        => $from,
			'ref'         => '',
			'description' => Texts::t( 'Fondi per i rimborsi: cambio del conto scelto nelle Regole fiscali' ),
			'source'      => 'cambio_conto',
			'lines'       => array(
				array( 'code' => $old, 'debit' => $cents, 'credit' => 0, 'detail' => Texts::t( 'Conto di prima' ) ),
				array( 'code' => $account, 'debit' => 0, 'credit' => $cents, 'detail' => Texts::t( 'Conto nuovo' ) ),
			),
		);
	}

	/** Le contropartite dei fondi nell'anno, secondo le scelte dell'ente a fine anno ({@see DoubleEntryRules::fund_counterpart()}). @param array<int,string> $map @return array<string,int> */
	private static function fund_counterpart( string $from, string $to, array $map ): array {
		$e    = Db::t( 'fund_entries' );
		$t    = Db::t( 'transactions' );
		$c    = Db::t( 'categories' );
		$rows = array();
		foreach ( Db::db()->get_results( Db::db()->prepare( "SELECT e.fund_id, e.kind, t.type, t.category_id, c.kind AS category_kind, SUM(e.cents) AS ever, SUM(CASE WHEN e.entry_date >= %s THEN e.cents ELSE 0 END) AS in_year FROM $e e LEFT JOIN $t t ON t.id = e.tx_id LEFT JOIN $c c ON c.id = t.category_id WHERE (e.tx_id IS NULL OR t.voided_at IS NULL) AND e.kind IN ('share', 'release') AND e.entry_date <= %s GROUP BY e.fund_id, e.kind, t.type, t.category_id, c.kind ORDER BY e.fund_id, e.kind, t.category_id", $from, $to ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
			$income = 'income' === $r['type'] && null !== $r['category_kind'];
			$rows[] = array( 'fund' => (int) $r['fund_id'], 'release' => 'release' === $r['kind'], 'code' => $income ? ( $map[ (int) $r['category_id'] ] ?? ChartOfAccounts::default_for_category( (int) $r['category_id'], (string) $r['category_kind'], true ) ) : '', 'ever' => (int) $r['ever'], 'year' => (int) $r['in_year'] );
		}
		return DoubleEntryRules::fund_counterpart( $rows, 'proventi' === FiscalRules::choice( FiscalRules::FUND_COST, $to ), 'ricavi' === FiscalRules::choice( FiscalRules::FUND_RELEASE, $to ), array_sum( self::late( FiscalYears::year_of( $to ) ) ) );
	}

	private static function build( int $year ): array {
		list( $from, $to ) = FiscalYears::range( $year );
		$db                = Db::db();
		$map               = self::chosen_accounts();
		$kinds   = Labels::category_kinds();
		$entries = array();
		$open    = self::opening( $year, $from );
		if ( $open['lines'] ) {
			$entries[] = $open;
		}
		$fund_acc = self::fund_account( $year );
		$moved    = self::fund_account_change( $year, $from, $fund_acc, $open['lines'] );
		if ( null !== $moved ) {
			$entries[] = $moved;
		}
		$payouts = Plugin::funds()->payout_transactions();
		$excess  = array();
		foreach ( self::excess() as $x ) {
			if ( $x['date'] >= $from && $x['date'] <= $to ) {
				$excess[ $x['tx'] ] = ( $excess[ $x['tx'] ] ?? 0 ) + $x['cents'];
			}
		}
		$assets  = AssetRegister::tx_accounts();
		$dues    = DoubleEntryBook::settlements();
		$owed    = DoubleEntryBook::refunds_settled( $from, $to );
		$t       = Db::t( 'transactions' );
		$rows    = $db->get_results( $db->prepare( "SELECT t.id, t.tx_date, t.type, t.amount_cents, t.vat_rate, t.vat_cents, t.transfer_id, t.description, COALESCE(t.document_ref, '') AS ref, t.category_id, c.kind AS category_kind, a.type AS account_type, a.name AS account_name FROM $t t JOIN " . Db::t( 'accounts' ) . ' a ON a.id = t.account_id JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id WHERE t.voided_at IS NULL AND t.amount_cents > 0 AND t.tx_date BETWEEN %s AND %s ORDER BY t.tx_date, t.id', $from, $to ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
		$transfers = array();
		foreach ( $rows as $r ) {
			$gross = (int) $r['amount_cents'];
			$fin   = ChartOfAccounts::financial_for( (string) $r['account_type'] );
			$acct  = (string) $r['account_name'];
			$type  = (string) $r['type'];
			if ( Labels::is_transfer( $type ) ) {
				$key = '' !== (string) $r['transfer_id'] ? (string) $r['transfer_id'] : 'tx' . $r['id'];
				if ( ! isset( $transfers[ $key ] ) ) {
					$transfers[ $key ] = array( 'id' => 'giro-' . $key, 'date' => (string) $r['tx_date'], 'ref' => (string) $r['ref'], 'description' => '' !== (string) $r['description'] ? (string) $r['description'] : Texts::t( 'Giroconto' ), 'source' => self::PRIMA_NOTA, 'lines' => array() );
				}
				$transfers[ $key ]['lines'][] = array( 'code' => $fin, 'debit' => 'transfer_in' === $type ? $gross : 0, 'credit' => 'transfer_out' === $type ? $gross : 0, 'detail' => $acct );
				continue;
			}
			$kind     = (string) $r['category_kind'];
			$income   = 'income' === $type;
			$reversal = ! $income && in_array( $kind, Labels::reversal_kinds(), true );
			$is_in    = 'adjustment' === $kind ? $income : ( ! empty( $kinds[ $kind ][1] ) && empty( $kinds[ $kind ][2] ) );
			$code     = $map[ (int) $r['category_id'] ] ?? ChartOfAccounts::default_for_category( (int) $r['category_id'], $kind, $is_in );
			$vat      = null !== $r['vat_rate'] ? (int) $r['vat_cents'] : 0;
			$net      = $gross - $vat;
			$lines    = array();
			if ( $income ) {
				$lines[] = array( 'code' => $fin, 'debit' => $gross, 'credit' => 0, 'detail' => $acct );
				$rest    = $net;
				foreach ( $dues[ (int) $r['id'] ] ?? array() as $d ) { // la quota era già tra i crediti: si chiude il credito, il ricavo non si conta due volte
					$part = min( $rest, $d['cents'] );
					if ( $part > 0 ) {
						$lines[] = array( 'code' => $d['code'], 'debit' => 0, 'credit' => $part, 'detail' => '', 'person' => $d['person'] );
						$rest   -= $part;
					}
				}
				if ( $rest > 0 ) {
					$lines[] = array( 'code' => $code, 'debit' => 0, 'credit' => $rest, 'detail' => '' );
				}
				if ( $vat ) {
					$lines[] = array( 'code' => ChartOfAccounts::VAT_DEBT, 'debit' => 0, 'credit' => $vat, 'detail' => Texts::t( 'IVA' ) );
				}
			} else {
				if ( isset( $payouts[ (int) $r['id'] ] ) ) {
					$extra = min( $gross, $excess[ (int) $r['id'] ] ?? 0 );
					if ( $gross - $extra > 0 ) {
						$lines[] = array( 'code' => $fund_acc, 'debit' => $gross - $extra, 'credit' => 0, 'detail' => Texts::t( 'Rimborso pagato dal fondo' ) );
					}
					if ( $extra > 0 ) {
						$lines[] = array( 'code' => $code, 'debit' => $extra, 'credit' => 0, 'detail' => Texts::t( 'Rimborso pagato oltre l\'accantonato' ) );
					}
				} else {
					$off = $reversal ? $vat : self::deductible( $vat, (string) $r['tx_date'], (int) $r['id'] );
					if ( isset( $owed[ (int) $r['id'] ] ) ) {
						$lines[] = array( 'code' => DoubleEntryRules::REFUND_DEBT, 'debit' => $gross - $off, 'credit' => 0, 'detail' => Texts::t( 'Rimborso spese di competenza del {anno}', array( 'anno' => FiscalYears::label( $owed[ (int) $r['id'] ] ) ) ) );
					} else {
						$lines[] = array( 'code' => $reversal ? $code : ( $assets[ (int) $r['id'] ] ?? $code ), 'debit' => $gross - $off, 'credit' => 0, 'detail' => $reversal ? Texts::t( 'Storno dell\'entrata' ) : ( $off !== $vat ? Texts::t( 'con l\'IVA che non si detrae' ) : '' ) );
					}
					if ( $off ) {
						$lines[] = array( 'code' => $reversal ? ChartOfAccounts::VAT_DEBT : ChartOfAccounts::VAT_CREDIT, 'debit' => $off, 'credit' => 0, 'detail' => Texts::t( 'IVA' ) );
					}
				}
				$lines[] = array( 'code' => $fin, 'debit' => 0, 'credit' => $gross, 'detail' => $acct );
			}
			$entries[] = array( 'id' => (string) $r['id'], 'date' => (string) $r['tx_date'], 'ref' => (string) $r['ref'], 'description' => (string) $r['description'], 'source' => self::PRIMA_NOTA, 'lines' => $lines );
		}
		foreach ( $transfers as $tr ) {
			$entries[] = $tr;
		}
		$entries = array_merge( $entries, DoubleEntryBook::for_year( $year, $from ), AssetRegister::for_year( $year, $to ) );
		$net     = 0;
		$lines   = array();
		foreach ( self::fund_counterpart( $from, $to, $map ) as $code => $cents ) {
			$lines[] = array( 'code' => (string) $code, 'debit' => max( 0, $cents ), 'credit' => max( 0, -$cents ), 'detail' => '' );
			$net    += $cents;
		}
		if ( $net ) {
			$lines[] = array( 'code' => $fund_acc, 'debit' => max( 0, -$net ), 'credit' => max( 0, $net ), 'detail' => '' );
		}
		if ( $lines ) {
			$entries[] = array( 'id' => 'fondi-' . $year, 'date' => $to, 'ref' => '', 'description' => Texts::t( 'Accantonamenti dell\'anno ai fondi per i rimborsi, meno il liberato' ), 'source' => self::FUNDS, 'lines' => $lines );
		}
		$due = DoubleEntryBook::refunds_due( $from, $to );
		if ( $due['cents'] ) {
			$cat = 0;
			foreach ( self::categories() as $c ) {
				$cat = ! $cat && 'member_reimbursement' === $c['kind'] ? $c['id'] : $cat;
			}
			$entries[] = array(
				'id'          => 'rimborsi-' . $year,
				'date'        => $to,
				'ref'         => '',
				'description' => Texts::t( 'Rimborsi spese dell\'anno approvati e non ancora pagati' ),
				'source'      => 'rimborsi',
				'lines'       => array(
					array( 'code' => $map[ $cat ] ?? ChartOfAccounts::default_for( 'member_reimbursement', false ), 'debit' => $due['cents'], 'credit' => 0, 'detail' => Texts::t( 'Rimborsi n. {numeri}', array( 'numeri' => implode( ', ', $due['ids'] ) ) ) ),
					array( 'code' => DoubleEntryRules::REFUND_DEBT, 'debit' => 0, 'credit' => $due['cents'], 'detail' => Texts::t( 'Debito verso i volontari' ) ),
				),
			);
		}
		$rank = array( self::OPENING => 0, 'cambio_conto' => 1, 'storno' => 1, self::FUNDS => 3 );
		$keys = array();
		foreach ( array_values( $entries ) as $i => $e ) {
			$keys[ $i ] = array( $e['date'], $rank[ $e['source'] ] ?? 2, $i );
		}
		asort( $keys ); // a parità di data resta l'ordine in cui le scritture sono nate
		$out = array();
		foreach ( array_keys( $keys ) as $i ) {
			$out[] = $entries[ $i ];
		}
		return $out;
	}

	/** L'apertura: la chiusura dell'anno prima, o per il primo anno i saldi di conti e fondi contro le riserve di avanzi. */
	private static function opening( int $year, string $from ): array {
		$lines = array();
		if ( $year > self::start_year() ) {
			$nets = array();
			foreach ( self::closing( $year - 1 ) as $code => $net ) {
				$code          = ChartOfAccounts::RESULT === $code ? self::PENDING_RESULT : (string) $code;
				$nets[ $code ] = ( $nets[ $code ] ?? 0 ) + $net;
			}
			foreach ( array_filter( $nets ) as $code => $net ) {
				$lines[] = array( 'code' => $code, 'debit' => max( 0, $net ), 'credit' => max( 0, -$net ), 'detail' => '' );
			}
		} else {
			$before = gmdate( 'Y-m-d', strtotime( $from . ' -1 day' ) );
			$total  = 0;
			foreach ( Plugin::ledger()->balances( $before, true ) as $a ) {
				$b = (int) $a['balance'];
				if ( $b ) {
					$lines[] = array( 'code' => ChartOfAccounts::financial_for( (string) $a['type'] ), 'debit' => max( 0, $b ), 'credit' => max( 0, -$b ), 'detail' => (string) $a['name'] );
					$total  += $b;
				}
			}
			$fund = self::fund_owed( $before );
			if ( $fund ) {
				$lines[] = array( 'code' => self::fund_account( $year ), 'debit' => max( 0, -$fund ), 'credit' => max( 0, $fund ), 'detail' => Texts::t( 'Fondi per i rimborsi' ) );
				$total  -= $fund;
			}
			$due = DoubleEntryBook::refunds_due( '', $before )['cents'];
			if ( $due ) {
				$lines[] = array( 'code' => DoubleEntryRules::REFUND_DEBT, 'debit' => 0, 'credit' => $due, 'detail' => Texts::t( 'Rimborsi spese approvati e non ancora pagati' ) );
				$total  -= $due;
			}
			foreach ( array_merge( AssetRegister::opening_lines( $from ), DoubleEntryBook::data()['start'] ) as $l ) {
				$lines[] = $l;
				$total  += $l['debit'] - $l['credit'];
			}
			if ( $total ) {
				$lines[] = array( 'code' => ChartOfAccounts::OPENING, 'debit' => max( 0, -$total ), 'credit' => max( 0, $total ), 'detail' => '' );
			}
		}
		return array( 'id' => 'apertura-' . $year, 'date' => $from, 'ref' => '', 'description' => Texts::t( 'Apertura dei conti' ), 'source' => self::OPENING, 'lines' => $lines );
	}

	/** Saldo dei fondi per i rimborsi a una data: accantonato meno liberato e pagato. */
	private static function fund_balance( string $up_to ): int {
		$e = Db::t( 'fund_entries' );
		$t = Db::t( 'transactions' );
		return (int) Db::db()->get_var( Db::db()->prepare( "SELECT COALESCE(SUM(CASE WHEN e.kind = 'share' THEN e.cents ELSE -e.cents END), 0) FROM $e e LEFT JOIN $t t ON t.id = e.tx_id WHERE (e.tx_id IS NULL OR t.voided_at IS NULL) AND e.entry_date <= %s", $up_to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nomi di tabella interni
	}

	// ---------- Viste ----------

	/** Nome di una persona per le righe delle quote (nelle scritture c'è solo il suo numero). */
	public static function person_name( int $id ): string {
		static $names = array();
		if ( ! isset( $names[ $id ] ) ) {
			$p            = Plugin::people()->get( $id );
			$names[ $id ] = $p ? trim( $p['last_name'] . ' ' . $p['first_name'] ) : Texts::t( 'scheda n. {n}', array( 'n' => $id ) );
		}
		return $names[ $id ];
	}

	/** Il dettaglio di una riga, con il nome del socio se c'è. */
	public static function detail( array $l ): string {
		return trim( (string) ( $l['detail'] ?? '' ) . ( empty( $l['person'] ) ? '' : ' ' . self::person_name( (int) $l['person'] ) ) );
	}

	/**
	 * Il bilancio di verifica: dare, avere e saldo di ogni conto usato, con il risultato (ricavi meno costi).
	 *
	 * @return array{rows:array<int,array{code:string,name:string,nature:string,debit:int,credit:int,balance:int}>,debit:int,credit:int,result:int}
	 */
	public static function trial_balance( int $year ): array {
		$sum = array();
		foreach ( self::journal( $year ) as $e ) {
			foreach ( $e['lines'] as $l ) {
				$sum[ $l['code'] ]     = $sum[ $l['code'] ] ?? array( 0, 0 );
				$sum[ $l['code'] ][0] += (int) $l['debit'];
				$sum[ $l['code'] ][1] += (int) $l['credit'];
			}
		}
		$names = self::names();
		$rows  = array();
		$td    = 0;
		$tc    = 0;
		$res   = 0;
		foreach ( self::chart() as $a ) {
			if ( ! isset( $sum[ $a['code'] ] ) ) {
				continue;
			}
			list( $d, $c ) = $sum[ $a['code'] ];
			$rows[]        = array( 'code' => $a['code'], 'name' => $names[ $a['code'] ], 'nature' => $a['nature'], 'debit' => $d, 'credit' => $c, 'balance' => ChartOfAccounts::balance( $a['code'], $d, $c ) );
			$td           += $d;
			$tc           += $c;
			if ( ChartOfAccounts::is_economic( $a['code'] ) ) {
				$res += $c - $d;
			}
			unset( $sum[ $a['code'] ] );
		}
		foreach ( $sum as $code => $dc ) { // un sottoconto tolto dopo la fotografia di un anno chiuso
			$rows[] = array( 'code' => (string) $code, 'name' => (string) $code, 'nature' => (string) ChartOfAccounts::nature( (string) $code ), 'debit' => $dc[0], 'credit' => $dc[1], 'balance' => ChartOfAccounts::balance( (string) $code, $dc[0], $dc[1] ) );
			$td    += $dc[0];
			$tc    += $dc[1];
			if ( ChartOfAccounts::is_economic( (string) $code ) ) {
				$res += $dc[1] - $dc[0];
			}
		}
		return array( 'rows' => $rows, 'debit' => $td, 'credit' => $tc, 'result' => $res );
	}

	/** I saldi di fine anno dei conti dello stato patrimoniale (dare meno avere), con il risultato nell'avanzo d'esercizio. @return array<string,int> */
	public static function closing( int $year ): array {
		$trial = self::trial_balance( $year );
		$out   = array();
		foreach ( $trial['rows'] as $r ) {
			$net = $r['debit'] - $r['credit'];
			if ( $net && ! ChartOfAccounts::is_economic( $r['code'] ) ) {
				$out[ $r['code'] ] = $net;
			}
		}
		$out[ ChartOfAccounts::RESULT ] = ( $out[ ChartOfAccounts::RESULT ] ?? 0 ) - $trial['result'];
		return array_filter( $out );
	}

	/** Il mastrino di un conto: le righe dell'anno con il saldo progressivo (col segno della natura). @return array<int,array> */
	public static function ledger( int $year, string $code ): array {
		$out = array();
		$d   = 0;
		$c   = 0;
		foreach ( self::journal( $year ) as $e ) {
			foreach ( $e['lines'] as $l ) {
				if ( $l['code'] !== $code ) {
					continue;
				}
				$d    += (int) $l['debit'];
				$c    += (int) $l['credit'];
				$out[] = array( 'date' => $e['date'], 'ref' => $e['ref'], 'description' => $e['description'], 'detail' => self::detail( $l ), 'debit' => (int) $l['debit'], 'credit' => (int) $l['credit'], 'balance' => ChartOfAccounts::balance( $code, $d, $c ) );
			}
		}
		return $out;
	}

	/** Righe del libro giornale per il CSV. */
	public static function journal_csv( int $year ): string {
		$names = self::names();
		$rows  = array();
		$n     = 0;
		foreach ( self::journal( $year ) as $e ) {
			++$n;
			foreach ( $e['lines'] as $l ) {
				$rows[] = array( $n, mysql2date( 'd/m/Y', $e['date'] ), $e['ref'], $e['description'], $l['code'], $names[ $l['code'] ] ?? $l['code'], self::detail( $l ), Money::plain( (int) $l['debit'] ), Money::plain( (int) $l['credit'] ) );
			}
		}
		return Docs::csv( array( array( 'label' => 'N.' ), array( 'label' => 'Data' ), array( 'label' => 'Documento' ), array( 'label' => 'Descrizione' ), array( 'label' => 'Conto' ), array( 'label' => 'Nome del conto' ), array( 'label' => 'Dettaglio' ), array( 'label' => 'Dare' ), array( 'label' => 'Avere' ) ), $rows );
	}

	public static function trial_csv( int $year ): string {
		$rows = array();
		foreach ( self::trial_balance( $year )['rows'] as $r ) {
			$rows[] = array( $r['code'], $r['name'], Money::plain( $r['debit'] ), Money::plain( $r['credit'] ), Money::plain( $r['balance'] ) );
		}
		return Docs::csv( array( array( 'label' => 'Conto' ), array( 'label' => 'Nome' ), array( 'label' => 'Dare' ), array( 'label' => 'Avere' ), array( 'label' => 'Saldo' ) ), $rows );
	}
}
