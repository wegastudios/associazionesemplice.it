<?php
/**
 * Posti ceduti: la restituzione va a chi ha pagato; gli incassi ceduti prima della 1.5.0 ritrovano una volta sola chi aveva pagato, negli anni fiscali aperti e solo
 * nei casi certi. Si carica da smoke.php dopo smoke_cedi_posto_ricevuta.php; usa persone e funzioni di smoke_prenota_gruppo.php e smoke_prenota_debitore.php.
 */

use AssociazioneSemplice\ActivityReset;
use AssociazioneSemplice\CededPayers;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;

wp_set_current_user( 1 );

// ---------- Restituzione a chi ha pagato ----------
foreach ( array( 'prenotazione cancellata', 'evento eliminato' ) as $ch_how ) {
	list( $ch_a, $ch_s ) = $gb_event( 'Ceduto e restituito, ' . $ch_how, 10, 800 );
	$gb_acts->book( $ch_s, $gb_booker );
	$gd_receipt( $gb_booker, 0, $ch_a, $ch_s, 800 );
	$gb_acts->transfer_booking( $ch_s, $gb_booker, $gb_rina );
	$ch_before = $gd_sum();
	$ch_last   = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . Db::t( 'transactions' ) );
	if ( 'evento eliminato' === $ch_how ) {
		ActivityReset::delete( $ch_a, ActivityReset::REFUND );
	} else {
		ActivityReset::delete_registration( $ch_a, $gb_rina, $ch_s, ActivityReset::REFUND );
	}
	$ch_exp = $wpdb->get_results( $wpdb->prepare( 'SELECT person_id, amount_cents FROM ' . Db::t( 'transactions' ) . " WHERE type = 'expense' AND id > %d", $ch_last ), ARRAY_A );
	asem_ok( 1 === count( $ch_exp ) && $gb_booker === (int) $ch_exp[0]['person_id'] && 800 === (int) $ch_exp[0]['amount_cents'] && $ch_before - 800 === $gd_sum(), 'posto ceduto, ' . $ch_how . ': la restituzione è a chi ha pagato' );
}

// ---------- Cessioni registrate con le versioni di prima: il pagante non c'era ----------
$ch_old = function ( string $name, array $chain ) use ( $gb_event, $gb_acts, $gd_receipt, $wpdb ): array {
	list( $a, $s ) = $gb_event( $name, 10, 800 );
	$gb_acts->book( $s, $chain[0] );
	$gd_receipt( $chain[0], 0, $a, $s, 800 );
	$count = count( $chain );
	for ( $i = 1; $i < $count; $i++ ) {
		$gb_acts->transfer_booking( $s, $chain[ $i - 1 ], $chain[ $i ] );
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'transactions' ) . ' SET payer_person_id = NULL WHERE session_id = %d', $s ) );
	return array( $s, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'transactions' ) . ' WHERE session_id = %d', $s ) ) );
};
$ch_row = function ( int $id ) use ( $wpdb ): array {
	return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $id ), ARRAY_A );
};
$ch_log = function ( string $action, int $id ) use ( $wpdb ): array {
	return $wpdb->get_col( $wpdb->prepare( 'SELECT details FROM ' . Db::t( 'audit_log' ) . ' WHERE action = %s AND object_id = %d', $action, $id ) );
};
$ch_one    = $ch_old( 'Storico una cessione', array( $gb_booker, $gb_rina ) )[1];
$ch_two    = $ch_old( 'Storico due cessioni', array( $gb_booker, $gb_gino, $gb_rina ) )[1];
$ch_back   = $ch_old( 'Storico tornato indietro', array( $gb_booker, $gb_rina, $gb_booker ) )[1];
$ch_doubt  = $ch_old( 'Storico dubbio', array( $gb_booker, $gb_rina ) )[1];
$ch_closed = $ch_old( 'Storico anno chiuso', array( $gb_booker, $gb_rina ) )[1];
$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'transactions' ) . " SET description = REPLACE(description, 'Paola', 'Altra') WHERE id = %d", $ch_doubt ) ); // il nome della nota non torna più
$ch_y = 2002; // un anno che non c'è: quelli delle altre prove non si toccano
while ( \AssociazioneSemplice\FiscalYears::get( $ch_y ) ) {
	++$ch_y;
}
$wpdb->insert( Db::t( 'fiscal_years' ), array( 'year' => $ch_y, 'status' => 'closed', 'created_at' => Db::now(), 'closed_at' => Db::now() ) );
$wpdb->update( Db::t( 'transactions' ), array( 'tx_date' => \AssociazioneSemplice\FiscalYears::range( $ch_y )[0] ), array( 'id' => $ch_closed ) );
$ch_other = 0;
if ( class_exists( \AssociazioneSemplice\Receipts::class ) ) { // ricevuta uscita col nome di chi ha ricevuto il posto
	$ch_other = $ch_old( 'Storico ricevuta altrui', array( $gb_booker, $gb_rina ) )[1];
	\AssociazioneSemplice\Receipts::build( \AssociazioneSemplice\Receipts::key_of( $ch_row( $ch_other ) ) );
}
wp_cache_flush();
$ch_was = array_map( $ch_row, array( $ch_one, $ch_two, $ch_back, $ch_doubt, $ch_closed ) );
$ch_sum = $gd_sum();
delete_option( CededPayers::DONE );
delete_option( CededPayers::DONE . '_cursor' );
for ( $ch_i = 0; $ch_i < 200 && ! get_option( CededPayers::DONE ); $ch_i++ ) {
	CededPayers::migrate( 3 ); // a lotti piccoli: il segno riprende da dove era
}
$ch_now = array_map( $ch_row, array( $ch_one, $ch_two, $ch_back, $ch_doubt, $ch_closed ) );
asem_ok( $gb_booker === (int) $ch_now[0]['payer_person_id'] && $gb_booker === (int) $ch_now[1]['payer_person_id'], 'posti ceduti prima: ritrovato chi aveva pagato, anche dopo due cessioni' );
asem_ok( $ch_was[2] === $ch_now[2] && array() === $ch_log( 'booking.payer_unsure', $ch_back ), 'posti ceduti prima: il posto tornato a chi aveva pagato era già giusto' );
asem_ok( $ch_was[3] === $ch_now[3] && 1 === count( $ch_log( 'booking.payer_unsure', $ch_doubt ) ), 'posti ceduti prima: il caso dubbio resta com\'è ed è nel registro' );
asem_ok( $ch_was[4] === $ch_now[4] && array() === $ch_log( 'booking.payer_restored', $ch_closed ) && array() === $ch_log( 'booking.payer_unsure', $ch_closed ), 'posti ceduti prima: l\'anno fiscale chiuso non si tocca' );
foreach ( array( 0, 1 ) as $ch_i ) {
	unset( $ch_was[ $ch_i ]['payer_person_id'], $ch_now[ $ch_i ]['payer_person_id'], $ch_was[ $ch_i ]['updated_at'], $ch_now[ $ch_i ]['updated_at'] );
}
asem_ok( $ch_was[0] === $ch_now[0] && $ch_was[1] === $ch_now[1] && $ch_sum === $gd_sum(), 'posti ceduti prima: cambia solo il pagante, importi e cassa restano' );
$ch_l = $ch_log( 'booking.payer_restored', $ch_one );
asem_ok( 1 === count( $ch_l ) && false === strpos( $ch_l[0], 'Paola' ) && false === strpos( $ch_l[0], 'Rina' ), 'posti ceduti prima: una riga nel registro, senza nomi' );
if ( $ch_other ) {
	asem_ok( null === $ch_row( $ch_other )['payer_person_id'] && 1 === count( $ch_log( 'booking.payer_unsure', $ch_other ) ), 'posti ceduti prima: una ricevuta uscita con un altro nome non si sposta, si segnala' );
}
asem_ok( 0 === CededPayers::migrate() && isset( Plugin::jobs()['asem_ceded_payers'] ), 'posti ceduti prima: l\'aggiornamento non riparte' );

$wpdb->update( Db::t( 'transactions' ), array( 'tx_date' => current_time( 'Y-m-d' ) ), array( 'id' => $ch_closed ) );
$wpdb->delete( Db::t( 'fiscal_years' ), array( 'year' => $ch_y ) );
wp_cache_flush();
