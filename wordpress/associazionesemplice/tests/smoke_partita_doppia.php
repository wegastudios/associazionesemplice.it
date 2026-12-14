<?php
/** Partita doppia (Pro Fiscale, fase 1): spenta di partenza, scritture ricavate dalla prima nota sempre in pari, mastrini, sottoconti e conti delle categorie, apertura dall'anno prima. Si carica da smoke.php. */

use AssociazioneSemplice\ChartOfAccounts;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\DoubleEntry;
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

$pd_l->void( $pd_out, 'prova' );
Settings::update( array( 'double_entry_on' => 0 ) );
delete_option( DoubleEntry::OPTION );
unset( $pd_l, $pd_cash, $pd_a, $pd_today, $pd_in, $pd_out, $pd_y, $pd_j, $pd_e, $pd_ok, $pd_t, $pd_m, $pd_sub, $pd_cat, $pd_j2, $pd_close, $pd_open );
