<?php
/** Prospetto L. 398/1991 (Pro): spento di partenza, regole pure, proventi per mese e tipo al netto dell'IVA, contatore, versamenti, avvisi. Si carica da smoke.php. */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Regime398;
use AssociazioneSemplice\Settings;

wp_set_current_user( 1 );
asem_ok( '2026-05-18' === Regime398::due_date( '2026-05-16' ) && '2026-08-20' === Regime398::due_date( '2026-08-16' ) && '2027-02-16' === Regime398::quarters( 2026 )[3]['due'], 'L. 398: scadenze al 16 del secondo mese, agosto al 20, fine settimana al lunedì' );
$l3_l = array( 'cap' => 40000000, 'warn' => 30000000, 'fixed' => 38000000 );
asem_ok( Regime398::OK === Regime398::counter( 29999999, $l3_l ) && Regime398::NEAR === Regime398::counter( 30000000, $l3_l ) && Regime398::CLOSE === Regime398::counter( 38000000, $l3_l ) && Regime398::CLOSE === Regime398::counter( 40000000, $l3_l ) && Regime398::OVER === Regime398::counter( 40000001, $l3_l ), 'L. 398: contatore del limite e delle due soglie' );
asem_ok( '2027-01' === Regime398::ends_from( '2026-12' ), 'L. 398: superato il limite, cessa dal mese dopo' );
asem_ok( ! Regime398::enabled() && array() === Regime398::alerts(), 'L. 398: spento di partenza, nessun avviso' );

global $wpdb;
$l3_vat = Settings::get( 'has_vat' );
Settings::update( array( 'has_vat' => 0 ) );
asem_ok( null !== asem_throws( function () { Regime398::save_option( '2025-01-01' ); } ), 'L. 398: senza partita IVA non si opta' );
Settings::update( array( 'has_vat' => 1, 'l398_on' => 1 ) );
$l3_y = (int) substr( Db::today(), 0, 4 );
Regime398::save_option( $l3_y . '-01-01' );
$wpdb->insert( Db::t( 'categories' ), array( 'name' => 'Bar (prova 398)', 'kind' => 'other_income' ) );
$l3_cat = (int) $wpdb->insert_id;
$l3_acc = (int) $wpdb->get_var( 'SELECT id FROM ' . Db::t( 'accounts' ) . ' WHERE closed_at IS NULL ORDER BY id LIMIT 1' );
$l3_ids = array();
foreach ( array( array( $l3_y . '-01-15', 'income', 31000000, 0 ), array( $l3_y . '-01-20', 'income', 12200, 2200 ), array( $l3_y . '-01-25', 'expense', 100000, 0 ) ) as $l3_r ) {
	$wpdb->insert( Db::t( 'transactions' ), array( 'tx_date' => $l3_r[0], 'type' => $l3_r[1], 'amount_cents' => $l3_r[2], 'vat_cents' => $l3_r[3], 'account_id' => $l3_acc, 'category_id' => $l3_cat, 'method' => 'cash', 'description' => 'Prova 398', 'created_at' => Db::now() ) );
	$l3_ids[] = (int) $wpdb->insert_id;
}
asem_ok( null !== asem_throws( function () use ( $l3_cat ) { Regime398::save_categories( array( $l3_cat => 'inventato' ) ); } ), 'L. 398: tipo di provento non valido rifiutato' );
Regime398::save_categories( array( $l3_cat => Regime398::GENERAL ) );
$l3 = Regime398::year( $l3_y );
asem_ok( 31000000 + 10000 - 100000 === $l3['proceeds'] && 2200 === $l3['months'][0]['vat'] && 30910000 === $l3['months'][0]['kinds'][ Regime398::GENERAL ]['taxable'], 'L. 398: proventi al netto dell\'IVA, meno le restituzioni nella stessa voce' );
$l3_lim = function () { return count( array_filter( Regime398::alerts(), function ( $a ) { return false !== strpos( $a['text'], 'il limite' ); } ) ); };
asem_ok( Regime398::NEAR === $l3['counter'] && $l3['months'][0]['in_regime'] && 1 === $l3_lim(), 'L. 398: dalla prima soglia un avviso' );
Regime398::dismiss_warning( $l3_y );
asem_ok( 0 === $l3_lim(), 'L. 398: il primo avviso si chiude per l\'anno' );
asem_ok( null !== asem_throws( function () use ( $l3_y ) { Regime398::paid( $l3_y, 5, '' ); } ) && null !== asem_throws( function () use ( $l3_y ) { Regime398::paid( $l3_y, 1, '2099-01-01' ); } ), 'L. 398: trimestre e data controllati' );
Regime398::paid( $l3_y, 1, Db::today() );
asem_ok( Db::today() === Regime398::year( $l3_y )['quarters'][0]['paid_on'], 'L. 398: versamento segnato' );
asem_render( array( \AssociazioneSemplice\Admin\Regime398Page::class, 'render' ), 'Versamenti trimestrali', array( 'page' => 'asem-l398', 'year' => $l3_y ) );

foreach ( $l3_ids as $l3_id ) {
	$wpdb->delete( Db::t( 'transactions' ), array( 'id' => $l3_id ) );
}
$wpdb->delete( Db::t( 'categories' ), array( 'id' => $l3_cat ) );
Settings::update( array( 'has_vat' => $l3_vat, 'l398_on' => 0, 'l398_since' => '', 'l398_categories' => array(), 'l398_paid' => array(), 'l398_dismissed' => array() ) );
unset( $l3_lim, $l3_l, $l3_vat, $l3_y, $l3_cat, $l3_acc, $l3_ids, $l3_r, $l3, $l3_id );
