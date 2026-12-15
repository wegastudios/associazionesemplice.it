<?php
/** Registri IVA (Pro): spenti di partenza, scadenze, registri dalla prima nota, pro-rata, riepilogo con credito, chiusura in ordine, riapertura dell'ultima, versamento. Si carica da smoke.php. */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\VatRegisters;

wp_set_current_user( 1 );
$vr_m = VatRegisters::periods( 2026, VatRegisters::MONTHLY );
$vr_q = VatRegisters::periods( 2026, VatRegisters::QUARTERLY );
asem_ok( 12 === count( $vr_m ) && '2026-02-16' === $vr_m[0]['due'] && '2026-08-20' === $vr_m[6]['due'] && 4 === count( $vr_q ) && '2027-03-16' === $vr_q[3]['due'] && '2026-05-18' === $vr_q[0]['due'], 'registri IVA: scadenze mensili e trimestrali, agosto al 20, il 4º trimestre al 16 marzo, sabato al lunedì' );
asem_ok( array( 'debit' => 500, 'credit' => 200, 'carried_in' => 100, 'balance' => 200, 'payable' => 200, 'carried_out' => 0 ) === VatRegisters::settle( 500, 200, 100 ) && 300 === VatRegisters::settle( 100, 300, 100 )['carried_out'], 'registri IVA: riepilogo indicativo con il credito che passa' );
asem_ok( 1000 === VatRegisters::deductible( 1000, null ) && 600 === VatRegisters::deductible( 1000, 6000 ), 'registri IVA: pro-rata sull\'IVA degli acquisti' );
asem_ok( ! VatRegisters::enabled() && array() === VatRegisters::alerts(), 'registri IVA: spenti di partenza' );

global $wpdb;
$vr_vat = Settings::get( 'has_vat' );
Settings::update( array( 'has_vat' => 1, 'vat_registers_on' => 1 ) );
$vr_y   = (int) substr( Db::today(), 0, 4 ) - 1;
$vr_acc = (int) $wpdb->get_var( 'SELECT id FROM ' . Db::t( 'accounts' ) . ' WHERE closed_at IS NULL ORDER BY id LIMIT 1' );
$vr_cat = (int) $wpdb->get_var( 'SELECT id FROM ' . Db::t( 'categories' ) . ' WHERE deleted_at IS NULL ORDER BY id LIMIT 1' );
$vr_ids = array();
foreach ( array(
	array( $vr_y . '-01-10', 'income', 12200, 2200, 22, 'FE n. 1/' . $vr_y ),
	array( $vr_y . '-01-11', 'income', 1100, 100, 10, '' ),
	array( $vr_y . '-01-11', 'income', 2200, 200, 10, '' ),
	array( $vr_y . '-01-20', 'expense', 6100, 1100, 22, 'Fatt. 9' ),
	array( $vr_y . '-02-05', 'expense', 61000, 11000, 22, '' ),
) as $vr_r ) {
	$wpdb->insert( Db::t( 'transactions' ), array( 'tx_date' => $vr_r[0], 'type' => $vr_r[1], 'amount_cents' => $vr_r[2], 'vat_cents' => $vr_r[3], 'vat_rate' => $vr_r[4], 'document_ref' => $vr_r[5], 'account_id' => $vr_acc, 'category_id' => $vr_cat, 'method' => 'bank', 'description' => 'Prova IVA', 'created_at' => Db::now() ) );
	$vr_ids[] = (int) $wpdb->insert_id;
}
$vr_reg = VatRegisters::registers( $vr_y . '-01-01', $vr_y . '-01-31' );
asem_ok( 1 === count( $vr_reg['sales'] ) && 1 === count( $vr_reg['fees'] ) && 300 === $vr_reg['fees'][0]['vat'] && 1 === count( $vr_reg['purchases'] ) && 10000 === $vr_reg['sales'][0]['taxable'], 'registri IVA: fattura nelle vendite, corrispettivi del giorno sommati, spesa negli acquisti' );
VatRegisters::save_year( $vr_y, VatRegisters::MONTHLY, 0, null );
$vr_s = VatRegisters::settlements( $vr_y );
asem_ok( VatRegisters::TO_CLOSE === $vr_s[0]['status'] && 2200 + 300 - 1100 === $vr_s[0]['settlement']['payable'] && 11000 === $vr_s[1]['settlement']['carried_out'], 'registri IVA: gennaio a debito, febbraio a credito' );
asem_ok( null !== asem_throws( function () use ( $vr_y ) { VatRegisters::close( $vr_y, $vr_y . '-02' ); } ), 'registri IVA: si chiude in ordine, prima gennaio' );
VatRegisters::close( $vr_y, $vr_y . '-01' );
asem_ok( null !== asem_throws( function () use ( $vr_y ) { VatRegisters::save_year( $vr_y, VatRegisters::QUARTERLY, 0, null ); } ), 'registri IVA: con liquidazioni chiuse la periodicità non cambia' );
VatRegisters::paid( $vr_y, $vr_y . '-01', Db::today() );
$wpdb->update( Db::t( 'transactions' ), array( 'amount_cents' => 24400, 'vat_cents' => 4400 ), array( 'id' => $vr_ids[0] ) );
$vr_s = VatRegisters::settlements( $vr_y );
asem_ok( VatRegisters::CLOSED === $vr_s[0]['status'] && 1400 === $vr_s[0]['settlement']['payable'] && $vr_s[0]['changed'] && Db::today() === $vr_s[0]['paid_on'], 'registri IVA: la liquidazione chiusa resta com\'era e segnala la prima nota cambiata' );
VatRegisters::save_year( $vr_y, VatRegisters::MONTHLY, 0, 5000 );
asem_ok( 5500 === VatRegisters::settlements( $vr_y )[1]['settlement']['carried_out'], 'registri IVA: il pro-rata riduce l\'IVA detraibile degli acquisti' );
asem_ok( null !== asem_throws( function () use ( $vr_y ) { VatRegisters::reopen( $vr_y, $vr_y . '-02' ); } ), 'registri IVA: si riapre solo l\'ultima chiusa' );
asem_render( array( \AssociazioneSemplice\Admin\VatRegistersPage::class, 'render' ), 'Registro dei corrispettivi', array( 'page' => 'asem-vat-registers', 'year' => $vr_y, 'period' => $vr_y . '-01' ) );
VatRegisters::reopen( $vr_y, $vr_y . '-01' );
asem_ok( VatRegisters::TO_CLOSE === VatRegisters::settlements( $vr_y )[0]['status'], 'registri IVA: liquidazione riaperta' );

foreach ( $vr_ids as $vr_id ) {
	$wpdb->delete( Db::t( 'transactions' ), array( 'id' => $vr_id ) );
}
delete_option( VatRegisters::OPTION );
Settings::update( array( 'has_vat' => $vr_vat, 'vat_registers_on' => 0 ) );
unset( $vr_m, $vr_q, $vr_vat, $vr_y, $vr_acc, $vr_cat, $vr_ids, $vr_r, $vr_reg, $vr_s, $vr_id );
