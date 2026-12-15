<?php
/** Registri IVA (Pro): spenti di partenza, scadenze, registri dalla prima nota, pro-rata, riepilogo con credito, chiusura in ordine, riapertura dell'ultima, versamento. Si carica da smoke.php. */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\DoubleEntry;
use AssociazioneSemplice\ExpenseVat;
use AssociazioneSemplice\Plugin;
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
// prima del primo movimento con IVA non c'è niente da chiudere; con un credito di partenza sì
asem_ok( array( VatRegisters::UNUSED ) === array_values( array_unique( array_column( VatRegisters::settlements( 2001 ), 'status' ) ) ) && null !== asem_throws( function () { VatRegisters::close( 2001, '2001-01' ); } ), 'registri IVA: i periodi prima del primo movimento con IVA non si chiudono' );
VatRegisters::save_year( 2001, VatRegisters::MONTHLY, 100, null );
asem_ok( VatRegisters::TO_CLOSE === VatRegisters::settlements( 2001 )[0]['status'], 'registri IVA: con un credito di partenza si chiude dal primo periodo' );
$vr_al = implode( ' ', VatRegisters::alerts( '2002-03-20' ) );
asem_ok( false === strpos( $vr_al, '/02/2002' ) && false !== strpos( $vr_al, '/01/2002' ), 'registri IVA: nessun promemoria prima del primo movimento con IVA' );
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

// Si comincia a marzo: chiuso marzo, gennaio e febbraio non tornano da chiudere e si passa ad aprile
$wpdb->insert( Db::t( 'transactions' ), array( 'tx_date' => '2003-03-10', 'type' => 'income', 'amount_cents' => 12200, 'vat_cents' => 2200, 'vat_rate' => 22, 'document_ref' => 'FE n. 1/2003', 'account_id' => $vr_acc, 'category_id' => $vr_cat, 'method' => 'cash', 'description' => 'Prova', 'created_at' => Db::now() ) );
$vr_ids[] = (int) $wpdb->insert_id;
$vr_st     = function (): array {
	return array_slice( array_column( VatRegisters::settlements( 2003 ), 'status' ), 0, 4 );
};
asem_ok( array( VatRegisters::UNUSED, VatRegisters::UNUSED, VatRegisters::TO_CLOSE, VatRegisters::TO_CLOSE ) === $vr_st(), 'registri IVA: si comincia dal mese del primo movimento con IVA' );
VatRegisters::close( 2003, '2003-03' );
asem_ok( array( VatRegisters::UNUSED, VatRegisters::UNUSED, VatRegisters::CLOSED, VatRegisters::TO_CLOSE ) === $vr_st() && false === strpos( implode( ' ', VatRegisters::alerts( '2003-05-20' ) ), '/02/2003' ), 'registri IVA: chiuso il primo mese vero, quelli prima restano senza niente da chiudere' );
VatRegisters::close( 2003, '2003-04' );
asem_ok( VatRegisters::CLOSED === $vr_st()[3], 'registri IVA: dopo il primo mese si chiude il successivo' );
$wpdb->update( Db::t( 'transactions' ), array( 'tx_date' => '2003-05-10' ), array( 'id' => end( $vr_ids ) ) );
asem_ok( VatRegisters::CLOSED === $vr_st()[2] && VatRegisters::TO_CLOSE === VatRegisters::settlements( 2003 )[4]['status'], 'registri IVA: le liquidazioni già chiuse restano e si continua in ordine' );
unset( $vr_st );

// IVA detraibile in parte e reverse charge, dal modulo della spesa
asem_ok( 360 === VatRegisters::deductible( 1000, 6000, 6000 ) && 0 === VatRegisters::deductible( 1000, null, 0 ), 'registri IVA: prima la percentuale della spesa, poi il pro-rata' );
asem_ok( array( 'bp' => 6050, 'reverse' => false ) === ExpenseVat::parse( 22, '60,5%', false ) && null === ExpenseVat::parse( 22, '100', false )['bp'] && null === ExpenseVat::parse( 22, '', false )['bp'], 'IVA delle spese: percentuale letta dal modulo, 100 e vuoto = tutta detraibile' );
foreach ( array( array( 22, '', true ), array( null, '60', false ), array( 22, '101', false ), array( 22, 'abc', false ), array( 22, '-5', false ) ) as $vr_r ) {
	asem_ok( null !== asem_throws( function () use ( $vr_r ) { ExpenseVat::parse( $vr_r[0], $vr_r[1], $vr_r[2] ); } ), 'IVA delle spese: rifiutato ' . wp_json_encode( $vr_r ) );
}
$vr_led  = Plugin::ledger();
$vr_cash = $vr_led->default_account_for( 'cash' );
$vr_ec   = (int) $wpdb->get_var( 'SELECT id FROM ' . Db::t( 'categories' ) . " WHERE deleted_at IS NULL AND kind = 'general_cost' ORDER BY id LIMIT 1" );
$vr_exp  = function ( array $p ) use ( $vr_led, $vr_cash, $vr_ec ) {
	apply_filters( 'asem_expense_person', 0, $p );
	return $vr_led->record_expense( array( 'date' => Db::today(), 'account_id' => (int) $vr_cash['id'], 'method' => 'cash', 'category_id' => $vr_ec, 'amount_cents' => 12200, 'vat_rate' => $p['vat_rate'] ) );
};
$vr_a = $vr_exp( array( 'vat_rate' => '22', 'vat_deductible' => '60' ) );
$vr_b = $vr_exp( array( 'vat_rate' => 'none', 'vat_reverse_charge' => '1' ) );
$vr_c = $vr_exp( array( 'vat_rate' => '22' ) );
array_push( $vr_ids, $vr_a, $vr_b, $vr_c );
asem_ok( 6000 === ExpenseVat::bp( $vr_a ) && null === ExpenseVat::bp( $vr_c ) && ! isset( ExpenseVat::map()[ $vr_c ] ), 'IVA delle spese: la percentuale resta sulla sua spesa e non passa alla successiva' );
$vr_reg = array_column( VatRegisters::registers( Db::today(), Db::today() )['purchases'], 'deductible', 'id' );
asem_ok( 1320 === $vr_reg[ $vr_a ] && 2200 === $vr_reg[ $vr_c ] && ! isset( $vr_reg[ $vr_b ] ), 'registri IVA: si detrae solo la parte scritta; il reverse charge sta fuori dagli acquisti' );
asem_ok( array( $vr_b ) === array_column( ExpenseVat::reverse_charges( Db::today(), Db::today() ), 'id' ) && 'Reverse charge' === ExpenseVat::label( $vr_b ) && 'IVA detraibile al 60%' === ExpenseVat::label( $vr_a ), 'registri IVA: elenco del reverse charge e scritte' );
asem_ok( 1320 === DoubleEntry::deductible( 2200, Db::today(), $vr_a ) && 2200 === DoubleEntry::deductible( 2200, Db::today(), $vr_c ), 'partita doppia: la parte che non si detrae è costo' );
asem_render( array( \AssociazioneSemplice\Admin\VatRegistersPage::class, 'render' ), 'non ha l', array( 'page' => 'asem-vat-registers', 'year' => (int) substr( Db::today(), 0, 4 ), 'period' => substr( Db::today(), 0, 7 ) ) );
asem_render( array( \AssociazioneSemplice\Admin\ExpensePage::class, 'render' ), 'vat_reverse_charge', array( 'page' => 'asem-expense' ) );
ob_start();
ExpenseVat::close_form( \AssociazioneSemplice\FiscalYears::year_of( Db::today() ) );
asem_ok( false !== strpos( (string) ob_get_clean(), 'reverse charge' ), 'chiusura dell\'anno: promemoria per il reverse charge' );
Settings::update( array( 'vat_registers_on' => 0 ) );
ob_start();
ExpenseVat::form_rows();
asem_ok( '' === (string) ob_get_clean() && 2200 === DoubleEntry::deductible( 2200, Db::today(), $vr_a ), 'IVA delle spese: con i registri spenti non compare e non conta' );
$wpdb->query( 'DELETE FROM ' . Db::t( 'expense_vat' ) );
ExpenseVat::forget();
unset( $vr_led, $vr_cash, $vr_ec, $vr_exp, $vr_a, $vr_b, $vr_c );

foreach ( $vr_ids as $vr_id ) {
	$wpdb->delete( Db::t( 'transactions' ), array( 'id' => $vr_id ) );
}
delete_option( VatRegisters::OPTION );
Settings::update( array( 'has_vat' => $vr_vat, 'vat_registers_on' => 0 ) );
unset( $vr_al, $vr_m, $vr_q, $vr_vat, $vr_y, $vr_acc, $vr_cat, $vr_ids, $vr_r, $vr_reg, $vr_s, $vr_id );
