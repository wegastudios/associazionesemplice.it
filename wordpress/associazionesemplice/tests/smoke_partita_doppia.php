<?php
/** Partita doppia (Pro Fiscale): spenta di partenza, scritture ricavate dalla prima nota sempre in pari, mastrini, sottoconti e conti delle categorie, apertura dall'anno prima. Si carica da smoke.php. */

use AssociazioneSemplice\AssetRegister;
use AssociazioneSemplice\ChartOfAccounts;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\DoubleEntry;
use AssociazioneSemplice\DoubleEntryBook;
use AssociazioneSemplice\FinancialStatements;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

wp_set_current_user( 1 );
asem_ok( ! DoubleEntry::enabled(), 'partita doppia: spenta di partenza' );
asem_ok( 'SP.C.IV.3' === ChartOfAccounts::base_of( 'SP.C.IV.3.2' ) && null === ChartOfAccounts::base_of( 'SP.C.IV.3.x' ) && ChartOfAccounts::REVENUE === ChartOfAccounts::nature( 'RG.A.R1' ) && ChartOfAccounts::is_economic( 'RG.E.C2' ) && ! ChartOfAccounts::is_economic( 'SP.DB.9' ), 'partita doppia: piano dei conti e sottoconti' );
asem_ok( 'RG.A.R1' === ChartOfAccounts::default_for( 'membership', true ) && 'RG.E.C2' === ChartOfAccounts::default_for( 'general_cost', false ) && 'RG.A.C7' === ChartOfAccounts::default_for( 'adjustment', false ), 'partita doppia: conto di partenza delle categorie come nel gestionale' );
Settings::update( array( 'double_entry_on' => 1 ) );
asem_ok( DoubleEntry::enabled(), 'partita doppia: si accende' );

$pd_l    = Plugin::ledger();
$pd_cash = null;
foreach ( $pd_l->accounts() as $pd_a ) {
	if ( 'cash' === $pd_a['type'] ) {
		$pd_cash = $pd_a;
		break;
	}
}
$pd_today = Db::today();
$pd_in    = $pd_l->record_receipt( array( 'date' => $pd_today, 'account_id' => (int) $pd_cash['id'], 'method' => 'cash', 'lines' => array( array( 'category_id' => $pd_l->category_id_of_kind( 'donation' ), 'amount_cents' => 12345 ) ) ) );
$pd_out   = $pd_l->record_expense( array( 'date' => $pd_today, 'account_id' => (int) $pd_cash['id'], 'method' => 'cash', 'category_id' => $pd_l->category_id_of_kind( 'general_cost' ), 'amount_cents' => 2345, 'description' => 'Cancelleria partita doppia' ) );
$pd_y     = \AssociazioneSemplice\FiscalYears::year_of( $pd_today );
$pd_j     = array();
foreach ( DoubleEntry::journal( $pd_y ) as $pd_e ) {
	$pd_j[ $pd_e['id'] ] = $pd_e;
}
$pd_ok = true;
foreach ( DoubleEntry::journal( $pd_y ) as $pd_e ) {
	$pd_ok = $pd_ok && array_sum( array_column( $pd_e['lines'], 'debit' ) ) === array_sum( array_column( $pd_e['lines'], 'credit' ) );
}
asem_ok( $pd_ok, 'partita doppia: ogni scrittura è in pari' );
asem_ok( isset( $pd_j[ (string) $pd_out ] ) && 'RG.E.C2' === $pd_j[ (string) $pd_out ]['lines'][0]['code'] && 2345 === $pd_j[ (string) $pd_out ]['lines'][0]['debit'] && ChartOfAccounts::CASH === $pd_j[ (string) $pd_out ]['lines'][1]['code'], 'partita doppia: la spesa va in dare al costo e in avere alla cassa' );
$pd_t = DoubleEntry::trial_balance( $pd_y );
asem_ok( $pd_t['debit'] === $pd_t['credit'] && $pd_t['debit'] > 0, 'partita doppia: bilancio di verifica in pari' );
$pd_m = DoubleEntry::ledger( $pd_y, 'RG.A.R4' );
asem_ok( $pd_m && in_array( 12345, array_column( $pd_m, 'credit' ), true ), 'partita doppia: il mastrino delle erogazioni liberali ha l\'incasso' );

$pd_sub = DoubleEntry::add_subaccount( 'RG.E.C2', 'Cancelleria' );
asem_ok( 'RG.E.C2.1' === $pd_sub && 'Cancelleria' === DoubleEntry::names()[ $pd_sub ], 'partita doppia: sottoconto col primo numero libero' );
asem_ok( null !== asem_throws( function () { DoubleEntry::add_subaccount( 'XX', 'Nulla' ); } ) && null !== asem_throws( function () { DoubleEntry::save_categories( array( 999999 => 'RG.E.C2' ) ); } ), 'partita doppia: conto e categoria controllati' );
$pd_cat = $pd_l->category_id_of_kind( 'general_cost' );
asem_ok( null !== asem_throws( function () use ( $pd_cat ) { DoubleEntry::save_categories( array( $pd_cat => 'SP.C.IV.3' ) ); } ), 'partita doppia: una categoria va solo su un conto del rendiconto gestionale' );
DoubleEntry::save_categories( array( $pd_cat => $pd_sub ) );
$pd_j2 = array();
foreach ( DoubleEntry::journal( $pd_y ) as $pd_e ) {
	$pd_j2[ $pd_e['id'] ] = $pd_e;
}
asem_ok( $pd_sub === $pd_j2[ (string) $pd_out ]['lines'][0]['code'], 'partita doppia: la categoria segue il conto scelto' );
asem_ok( null !== asem_throws( function () use ( $pd_sub ) { DoubleEntry::remove_subaccount( $pd_sub ); } ), 'partita doppia: un sottoconto legato a una categoria non si toglie' );
DoubleEntry::save_categories( array( $pd_cat => '' ) );
DoubleEntry::remove_subaccount( $pd_sub );
asem_ok( ! isset( DoubleEntry::names()[ $pd_sub ] ), 'partita doppia: sottoconto tolto' );

// Apertura dell'anno dopo: la chiusura di quest'anno, col risultato negli avanzi da destinare.
$pd_close = DoubleEntry::closing( $pd_y );
$pd_open  = DoubleEntry::journal( $pd_y + 1 )[0] ?? array( 'source' => '' );
asem_ok( 'apertura' === $pd_open['source'] && array_sum( array_column( $pd_open['lines'], 'debit' ) ) === array_sum( array_column( $pd_open['lines'], 'credit' ) ) && ( $pd_close[ ChartOfAccounts::CASH ] ?? 0 ) === ( array_sum( array_map( function ( $l ) { return ChartOfAccounts::CASH === $l['code'] ? $l['debit'] - $l['credit'] : 0; }, $pd_open['lines'] ) ) ), 'partita doppia: l\'anno dopo si apre con la chiusura di quest\'anno' );

asem_render( array( \AssociazioneSemplice\Admin\DoubleEntryPage::class, 'render' ), 'Cancelleria partita doppia', array( 'page' => 'asem-double-entry', 'tab' => 'giornale' ) );
asem_render( array( \AssociazioneSemplice\Admin\DoubleEntryPage::class, 'render' ), 'Dare e avere coincidono', array( 'page' => 'asem-double-entry', 'tab' => 'verifica' ) );
asem_render( array( \AssociazioneSemplice\Admin\DoubleEntryPage::class, 'render' ), 'Riserve di utili o avanzi di gestione', array( 'page' => 'asem-double-entry', 'tab' => 'piano' ) );
asem_ok( false !== strpos( DoubleEntry::journal_csv( $pd_y ), 'Cancelleria partita doppia' ), 'partita doppia: libro giornale in CSV' );

// ---------- Fasi 2, 3 e 4: assestamento, quote da incassare, rimborsi, beni, prospetti ----------
$pd_find = function ( int $year, string $id ) {
	foreach ( DoubleEntry::journal( $year ) as $e ) {
		if ( $id === (string) $e['id'] ) {
			return $e;
		}
	}
	return null;
};
$pd_even = function ( int $year ): bool {
	foreach ( DoubleEntry::journal( $year ) as $e ) {
		if ( array_sum( array_column( $e['lines'], 'debit' ) ) !== array_sum( array_column( $e['lines'], 'credit' ) ) ) {
			return false;
		}
	}
	return true;
};
DoubleEntry::set_start_year( $pd_y );
asem_ok( $pd_y === DoubleEntry::start_year() && $pd_even( $pd_y ), 'partita doppia: primo anno scelto, apertura in pari' );
$pd_end = \AssociazioneSemplice\FiscalYears::range( $pd_y )[1];

$pd_m1 = DoubleEntryBook::add_from_template( $pd_y, $pd_end, 'Affitto di dicembre', 'accrued_expense', 'RG.E.C2', 10000 );
$pd_s1 = $pd_find( $pd_y + 1, 'storno-' . $pd_m1 );
asem_ok( null !== $pd_find( $pd_y, 'man-' . $pd_m1 ) && $pd_s1 && 'RG.E.C2' === $pd_s1['lines'][0]['code'] && 10000 === $pd_s1['lines'][0]['credit'] && 10000 === $pd_s1['lines'][1]['debit'], 'partita doppia: il rateo si registra e si storna da solo l\'anno dopo' );
asem_ok(
	null !== asem_throws( function () use ( $pd_y, $pd_end ) { DoubleEntryBook::add_from_template( $pd_y, $pd_end, '', 'accrued_expense', 'RG.A.R1', 100 ); } )
	&& null !== asem_throws( function () use ( $pd_y ) { DoubleEntryBook::add_from_template( $pd_y, ( $pd_y - 3 ) . '-01-10', '', 'accrued_expense', 'RG.E.C2', 100 ); } )
	&& null !== asem_throws( function () use ( $pd_y, $pd_end ) { DoubleEntryBook::add_free( $pd_y, $pd_end, 'x', array( array( 'code' => 'RG.E.C2', 'debit' => 100 ), array( 'code' => 'SP.DB.7', 'credit' => 90 ) ), false ); } ),
	'partita doppia: conto, data e pareggio controllati'
);
$pd_m2 = DoubleEntryBook::add_free( $pd_y, $pd_end, 'Delibera di prova', array( array( 'code' => 'RG.E.C2', 'debit' => 100 ), array( 'code' => 'SP.DB.7', 'credit' => 100 ) ), false );
DoubleEntryBook::void( $pd_m2 );
asem_ok( null === $pd_find( $pd_y, 'man-' . $pd_m2 ) && null === $pd_find( $pd_y + 1, 'storno-' . $pd_m2 ), 'partita doppia: una scrittura annullata non conta' );

$wpdb->update( Db::t( 'transactions' ), array( 'competence_month' => ( $pd_y + 2 ) . '-01' ), array( 'id' => $pd_out ) );
$pd_prop = array_values( array_filter( DoubleEntryBook::proposals( $pd_y ), function ( $p ) { return 'prepaid_expense:RG.E.C2' === $p['key']; } ) );
asem_ok( $pd_prop && $pd_prop[0]['cents'] >= 2345 && ! $pd_prop[0]['done'], 'partita doppia: il risconto si propone dal mese di competenza' );
asem_ok( 1 === DoubleEntryBook::accept_proposals( $pd_y, array( 'prepaid_expense:RG.E.C2' ) ) && 0 === DoubleEntryBook::accept_proposals( $pd_y, array( 'prepaid_expense:RG.E.C2' ) ), 'partita doppia: il risconto si registra una volta sola' );

// Quote da incassare: il credito si chiude con l'incasso, o come perdita con la sospensione.
$pd_act = (int) $wpdb->get_var( 'SELECT MIN(id) FROM ' . Db::t( 'activities' ) );
$pd_p   = array();
foreach ( array( 'Pagante', 'Sospesa' ) as $pd_n ) {
	$pd_id  = (int) Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => $pd_n, 'last_name' => 'Partitadoppia' ) );
	$pd_p[] = $pd_id;
	$wpdb->insert( Db::t( 'attendance' ), array( 'activity_id' => $pd_act, 'lesson_date' => $pd_today, 'person_id' => $pd_id, 'present' => 1, 'marked_by' => 1, 'marked_at' => Db::now() ) );
}
$pd_cand = DoubleEntryBook::dues_candidates( $pd_y );
asem_ok( isset( $pd_cand[ $pd_p[0] ], $pd_cand[ $pd_p[1] ] ), 'partita doppia: chi ha una presenza e non la tessera è tra le quote da incassare' );
asem_ok( 2 === DoubleEntryBook::book_dues( $pd_y, 'RG.A.R1', array( $pd_p[0] => 1000, $pd_p[1] => 1000 ) ) && ! isset( DoubleEntryBook::dues_candidates( $pd_y )[ $pd_p[0] ] ), 'partita doppia: crediti registrati, uno per socio' );
$pd_l->record_receipt( array( 'date' => $pd_today, 'account_id' => (int) $pd_cash['id'], 'method' => 'cash', 'lines' => array( array( 'category_id' => $pd_l->category_id_of_kind( 'donation' ), 'amount_cents' => 1500 ) ) ) );
$pd_paid = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . Db::t( 'transactions' ) );
$wpdb->update( Db::t( 'transactions' ), array( 'category_id' => $pd_l->category_id_of_kind( 'membership' ), 'person_id' => $pd_p[0], 'social_year' => DoubleEntryBook::dues_label( $pd_y ) ), array( 'id' => $pd_paid ) );
DoubleEntry::forget();
$pd_e = $pd_find( $pd_y, (string) $pd_paid );
asem_ok( $pd_e && array( ChartOfAccounts::CASH, 'SP.C.II.2', 'RG.A.R1' ) === array_column( $pd_e['lines'], 'code' ) && array( 0, 1000, 500 ) === array_column( $pd_e['lines'], 'credit' ), 'partita doppia: l\'incasso chiude il credito e solo il di più è ricavo' );
asem_ok( false === strpos( (string) wp_json_encode( DoubleEntryBook::data() ), 'Partitadoppia' ), 'partita doppia: nelle scritture salvate non c\'è il nome del socio' );
do_action( 'asem_members_suspended_expired', array( $pd_p[1] ) );
$pd_rows = array_column( DoubleEntryBook::dues_rows( $pd_y ), null, 'person' );
asem_ok( 1000 === $pd_rows[ $pd_p[0] ]['paid'] && 1000 === $pd_rows[ $pd_p[1] ]['lost'] && $pd_even( $pd_y ), 'partita doppia: la quota di chi viene sospeso diventa una perdita' );

// Rimborso spese approvato e non pagato: costo dell'anno della spesa e debito.
$pd_ref = \AssociazioneSemplice\Refunds::request( $pd_p[0], array( 'kind' => \AssociazioneSemplice\RefundRules::SELFCERT, 'expense_date' => $pd_today, 'description' => 'Parcheggio partita doppia', 'amount' => '6,00' ) );
\AssociazioneSemplice\Refunds::approve( $pd_ref );
DoubleEntry::forget();
$pd_e = $pd_find( $pd_y, 'rimborsi-' . $pd_y );
asem_ok( $pd_e && 'SP.DB.12' === $pd_e['lines'][1]['code'] && $pd_e['lines'][1]['credit'] >= 600, 'partita doppia: il rimborso approvato e non pagato è un debito dell\'anno' );

// Beni: la spesa collegata va sul conto del bene, con la quota dell'anno e la dismissione.
$pd_l->record_receipt( array( 'date' => $pd_today, 'account_id' => (int) $pd_cash['id'], 'method' => 'cash', 'lines' => array( array( 'category_id' => $pd_l->category_id_of_kind( 'donation' ), 'amount_cents' => 200000 ) ) ) );
$pd_buy = $pd_l->record_expense( array( 'date' => $pd_today, 'account_id' => (int) $pd_cash['id'], 'method' => 'cash', 'category_id' => $pd_cat, 'amount_cents' => 100000, 'description' => 'Tappeti partita doppia' ) );
asem_ok( in_array( (int) $pd_buy, array_column( AssetRegister::linkable( $pd_y ), 'id' ), true ) && ! in_array( (int) $pd_out, array_column( AssetRegister::linkable( $pd_y ), 'id' ), true ), 'partita doppia: si propongono solo le spese sopra la soglia' );
$pd_asset = AssetRegister::add( array( 'name' => 'Tappeti', 'kind' => 'equipment', 'rate_bp' => 2000, 'half' => true, 'tx_id' => (int) $pd_buy ) );
$pd_pos   = array_column( AssetRegister::register( $pd_y ), null, 'id' )[ $pd_asset ];
asem_ok( 'SP.B.II' === $pd_find( $pd_y, (string) $pd_buy )['lines'][0]['code'] && 10000 === $pd_pos['quota'] && 90000 === $pd_pos['residual'] && null !== $pd_find( $pd_y, 'ammortamenti-' . $pd_y ), 'partita doppia: il bene va nello stato patrimoniale con metà quota il primo anno' );
asem_ok( null !== asem_throws( function () use ( $pd_buy ) { AssetRegister::add( array( 'name' => 'Doppio', 'kind' => 'equipment', 'rate_bp' => 2000, 'tx_id' => (int) $pd_buy ) ); } ) && null !== asem_throws( function () use ( $pd_y ) { DoubleEntry::set_start_year( $pd_y - 1 ); } ), 'partita doppia: una spesa è un solo bene, e con i beni il primo anno non cambia' );
AssetRegister::dispose( $pd_asset, $pd_today );
$pd_e = $pd_find( $pd_y, 'dismissione-' . $pd_asset );
asem_ok( $pd_e && 100000 === array_sum( array_map( function ( $l ) { return 'SP.B.II' === $l['code'] ? $l['credit'] : 0; }, $pd_e['lines'] ) ) && $pd_even( $pd_y ), 'partita doppia: la dismissione toglie il bene' );
AssetRegister::dispose( $pd_asset, '' );

// Partenza e prospetti.
DoubleEntryBook::save_start( array( array( 'code' => 'SP.DB.7', 'credit' => 5000, 'detail' => 'Fornitore di prima' ) ) );
asem_ok( in_array( 'SP.DB.7', array_column( $pd_find( $pd_y, 'apertura-' . $pd_y )['lines'], 'code' ), true ) && $pd_even( $pd_y ) && null !== asem_throws( function () { DoubleEntryBook::save_start( array( array( 'code' => ChartOfAccounts::CASH, 'debit' => 100 ) ) ); } ), 'partita doppia: saldi di partenza in pari, la cassa non si scrive a mano' );
$pd_st = FinancialStatements::year( $pd_y );
asem_ok( $pd_st['sheet']['total_assets'][0] === $pd_st['sheet']['total_liabilities'][0] && $pd_st['operating']['result'][0] === DoubleEntry::trial_balance( $pd_y )['result'], 'partita doppia: attivo e passivo coincidono e il risultato è quello del bilancio di verifica' );
$pd_st = FinancialStatements::year( $pd_y + 1 );
asem_ok( $pd_st['sheet']['previous'] && $pd_st['sheet']['total_assets'][0] === $pd_st['sheet']['total_liabilities'][0] && $pd_st['sheet']['total_assets'][1] === $pd_st['sheet']['total_liabilities'][1], 'partita doppia: i prospetti dell\'anno dopo hanno l\'anno prima accanto' );

foreach ( array( 'assestamento' => 'Affitto di dicembre', 'beni' => 'Tappeti', 'bilancio' => 'Attivo e passivo coincidono', 'piano' => 'Fornitore di prima' ) as $pd_tab => $pd_txt ) {
	asem_render( array( \AssociazioneSemplice\Admin\DoubleEntryPage::class, 'render' ), $pd_txt, array( 'page' => 'asem-double-entry', 'tab' => $pd_tab, 'year' => (string) $pd_y ) );
}
asem_ok( false !== strpos( AssetRegister::csv( $pd_y ), 'Tappeti' ) && false !== strpos( FinancialStatements::csv( $pd_y ), 'Rendiconto gestionale' ), 'partita doppia: beni e prospetti in CSV' );

// Conto dei fondi e contropartite: li sceglie l'ente nelle Regole fiscali, come nel gestionale; il risultato non cambia.
$pd_rules = Settings::get( 'fiscal_rules' );
$pd_fund  = Plugin::funds()->create( 'Fondo partita doppia', 700, null, $pd_today );
DoubleEntry::forget();
$pd_net = function ( int $year, string $code ): int {
	return -( DoubleEntry::closing( $year )[ $code ] ?? 0 );
};
$pd_res = DoubleEntry::trial_balance( $pd_y )['result'];
$pd_b3  = $pd_net( $pd_y, 'SP.FR.3' );
$pd_db  = $pd_net( $pd_y, 'SP.DB.12' );
asem_ok( 'SP.FR.3' === DoubleEntry::fund_account( $pd_y ) && $pd_b3 >= 700 && null === $pd_find( $pd_y + 1, 'fondi-conto-' . ( $pd_y + 1 ) ), 'partita doppia: di partenza i fondi stanno in B.3' );
\AssociazioneSemplice\FiscalRules::set( \AssociazioneSemplice\FiscalRules::FUND_ACCOUNT, 'debito', gmdate( 'Y-m-d', strtotime( $pd_end . ' +1 day' ) ) );
$pd_e = $pd_find( $pd_y + 1, 'fondi-conto-' . ( $pd_y + 1 ) );
asem_ok( 'SP.FR.3' === DoubleEntry::fund_account( $pd_y ) && $pd_e && 'SP.DB.12' === $pd_e['lines'][1]['code'] && 0 === $pd_net( $pd_y + 1, 'SP.FR.3' ) && $pd_even( $pd_y + 1 ), 'partita doppia: il conto scelto dall\'anno dopo sposta il saldo dei fondi il primo giorno' );
\AssociazioneSemplice\FiscalRules::set( \AssociazioneSemplice\FiscalRules::FUND_ACCOUNT, 'debito', $pd_today );
\AssociazioneSemplice\FiscalRules::set( \AssociazioneSemplice\FiscalRules::FUND_COST, 'proventi', $pd_today );
\AssociazioneSemplice\FiscalRules::set( \AssociazioneSemplice\FiscalRules::FUND_RELEASE, 'ricavi', $pd_today );
asem_ok( 0 === $pd_net( $pd_y, 'SP.FR.3' ) && $pd_db + $pd_b3 === $pd_net( $pd_y, 'SP.DB.12' ) && $pd_res === DoubleEntry::trial_balance( $pd_y )['result'] && $pd_even( $pd_y ), 'partita doppia: le scelte sui fondi cambiano i conti, non il risultato' );
asem_ok( null !== asem_throws( function () use ( $pd_today ) { \AssociazioneSemplice\FiscalRules::set( \AssociazioneSemplice\FiscalRules::FUND_ACCOUNT, 'cassa', $pd_today ); } ), 'partita doppia: un conto fuori elenco si rifiuta' );
asem_render( array( \AssociazioneSemplice\Admin\FiscalRulesPage::class, 'render' ), 'Debito: D.12 Altri debiti', array( 'page' => 'asem-fiscal-rules' ) );
asem_render( array( \AssociazioneSemplice\Admin\DoubleEntryPage::class, 'render' ), 'Cambia nelle Regole fiscali', array( 'page' => 'asem-double-entry', 'tab' => 'piano' ) );

// Anno chiuso: la fotografia non segue più la prima nota e le scritture si rifiutano.
$pd_memo = new ReflectionMethod( \AssociazioneSemplice\FiscalYears::class, 'forget_memo' );
if ( PHP_VERSION_ID < 80100 ) {
	$pd_memo->setAccessible( true );
}
$pd_fy = $wpdb->get_row( $wpdb->prepare( 'SELECT status, closed_at FROM ' . Db::t( 'fiscal_years' ) . ' WHERE year = %d', $pd_y ), ARRAY_A );
$wpdb->update( Db::t( 'fiscal_years' ), array( 'status' => 'closed', 'closed_at' => Db::now() ), array( 'year' => $pd_y ) );
$pd_memo->invoke( null );
DoubleEntry::on_closing( $pd_y );
$pd_res = DoubleEntry::trial_balance( $pd_y )['result'];
$wpdb->update( Db::t( 'transactions' ), array( 'amount_cents' => 99000 ), array( 'id' => $pd_buy ) );
Settings::update( array( 'fiscal_rules' => $pd_rules ) );
DoubleEntry::forget();
asem_ok( 'SP.DB.12' === DoubleEntry::fund_account( $pd_y ), 'partita doppia: l\'anno chiuso tiene il conto dei fondi di allora' );
asem_ok( null !== DoubleEntry::snapshot( $pd_y ) && $pd_res === DoubleEntry::trial_balance( $pd_y )['result'] && null !== asem_throws( function () use ( $pd_y, $pd_end ) { DoubleEntryBook::add_from_template( $pd_y, $pd_end, '', 'accrued_expense', 'RG.E.C2', 100 ); } ) && null !== asem_throws( function () use ( $pd_asset ) { AssetRegister::remove( $pd_asset ); } ), 'partita doppia: l\'anno chiuso si legge dalla fotografia e non si tocca' );
$wpdb->update( Db::t( 'transactions' ), array( 'amount_cents' => 100000 ), array( 'id' => $pd_buy ) );
$wpdb->update( Db::t( 'fiscal_years' ), $pd_fy, array( 'year' => $pd_y ) );
$pd_memo->invoke( null );
DoubleEntry::forget();
asem_ok( null === DoubleEntry::snapshot( $pd_y ), 'partita doppia: riaperto l\'anno, la fotografia non vale più' );
AssetRegister::remove( $pd_asset );
Plugin::funds()->release( $pd_fund, 700, $pd_today );
$wpdb->delete( Db::t( 'refunds' ), array( 'id' => $pd_ref ) );
$wpdb->query( 'DELETE FROM ' . Db::t( 'attendance' ) . ' WHERE person_id IN (' . implode( ',', array_map( 'intval', $pd_p ) ) . ')' );
$pd_l->void( $pd_buy, 'prova' );
$pd_l->void( $pd_paid, 'prova' );
delete_option( DoubleEntryBook::OPTION );
delete_option( DoubleEntry::SNAPSHOTS );
DoubleEntry::forget();
unset( $pd_find, $pd_even, $pd_end, $pd_m1, $pd_s1, $pd_m2, $pd_prop, $pd_act, $pd_p, $pd_n, $pd_id, $pd_cand, $pd_paid, $pd_rows, $pd_ref, $pd_buy, $pd_asset, $pd_pos, $pd_st, $pd_tab, $pd_txt, $pd_fy, $pd_res, $pd_memo, $pd_rules, $pd_fund, $pd_net, $pd_b3, $pd_db );

// «Spenta di partenza» accanto all'interruttore si legge solo da spenta
$pd_hint = function () {
	ob_start();
	\AssociazioneSemplice\Admin\DoubleEntryPage::render();
	return false !== strpos( (string) ob_get_clean(), 'Spenta di partenza.' );
};
$pd_hint_on = $pd_hint();
$pd_l->void( $pd_out, 'prova' );
Settings::update( array( 'double_entry_on' => 0 ) );
asem_ok( ! $pd_hint_on && $pd_hint(), 'partita doppia: «Spenta di partenza» si legge solo quando è spenta' );
unset( $pd_hint, $pd_hint_on );
delete_option( DoubleEntry::OPTION );
unset( $pd_l, $pd_cash, $pd_a, $pd_today, $pd_in, $pd_out, $pd_y, $pd_j, $pd_e, $pd_ok, $pd_t, $pd_m, $pd_sub, $pd_cat, $pd_j2, $pd_close, $pd_open );
