<?php
/**
 * Sposta una prenotazione su un'altra data o un altro turno dello stesso evento (richiesta del titolare, 4/12/2026: la segreteria e il socio).
 * È la stessa prenotazione: contributo e incassi seguono la data; il socio solo entro i termini di disdetta e verso date con posto.
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

$sp_acts  = Plugin::activities();
$sp_today = Db::today();
$sp_year  = Settings::social_year();
if ( (int) ( ( $sp_year->end()->getTimestamp() - strtotime( $sp_today ) ) / DAY_IN_SECONDS ) < 45 ) {
	$sp_year = $sp_year->next();
}
$sp_base = $sp_year->start()->format( 'Y-m-d' ) > $sp_today ? $sp_year->start()->format( 'Y-m-d' ) : $sp_today;
$sp_ev   = $sp_acts->create( array( 'name' => 'Laboratorio da spostare', 'social_year' => $sp_year->label(), 'kind' => 'recurring', 'fee_cents' => 1000, 'cancellable' => 1 ) );
$sp_acts->add_dates( $sp_ev, array( array( 'type' => 'weekly', 'days' => array( 4 ), 'from' => '10:00', 'to' => '12:00', 'start' => gmdate( 'Y-m-d', strtotime( $sp_base . ' +8 days' ) ), 'end' => gmdate( 'Y-m-d', strtotime( $sp_base . ' +36 days' ) ) ) ), null, 1 );
$sp_ss = $sp_acts->sessions( $sp_ev );
$sp_p1 = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Sara', 'last_name' => 'Sposta', 'email' => 'sara.sposta@example.com' ) );
$sp_p2 = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Piero', 'last_name' => 'Sposta', 'email' => 'piero.sposta@example.com' ) );
foreach ( array( $sp_p1, $sp_p2 ) as $sp_pid ) {
	Plugin::people()->set_membership( $sp_pid, Settings::membership_year()->label(), true );
}
$sp_s0 = (int) $sp_ss[0]['id'];
$sp_s1 = (int) $sp_ss[1]['id'];
$sp_s2 = (int) $sp_ss[2]['id'];
$sp_bid = $sp_acts->book( $sp_s0, $sp_p1 );
$sp_acts->book( $sp_s1, $sp_p2 );
$ledger->record_receipt(
	array(
		'date' => $sp_today, 'account_id' => (int) $cash['id'], 'method' => 'cash', 'person_id' => $sp_p1,
		'lines' => array( array( 'category_id' => $cat['activity_fee'], 'amount_cents' => 1000, 'activity_id' => $sp_ev, 'session_id' => $sp_s0 ) ),
	)
);

// segreteria: posti esauriti e stessa data rifiutati, poi lo spostamento su una data libera
asem_ok( null !== asem_throws( function () use ( $sp_acts, $sp_s0, $sp_p1, $sp_s1 ) {
	$sp_acts->move_booking( $sp_s0, $sp_p1, $sp_s1 );
} ), 'sposta: verso una data senza posti non si può' );
asem_ok( null !== asem_throws( function () use ( $sp_acts, $sp_s0, $sp_p1 ) {
	$sp_acts->move_booking( $sp_s0, $sp_p1, $sp_s0 );
} ), 'sposta: serve un\'altra data' );
$sp_acts->move_booking( $sp_s0, $sp_p1, $sp_s2 );
$sp_b = $sp_acts->booking( $sp_s2, $sp_p1 );
asem_ok( $sp_b && (int) $sp_b['id'] === $sp_bid && 'booked' === $sp_b['status'] && null === $sp_acts->booking( $sp_s0, $sp_p1 ), 'sposta: è la stessa prenotazione, sulla nuova data' );
$sp_paid = (int) Db::db()->get_var( Db::db()->prepare( 'SELECT SUM(amount_cents) FROM ' . Db::t( 'transactions' ) . " WHERE session_id = %d AND person_id = %d AND type = 'income' AND voided_at IS NULL", $sp_s2, $sp_p1 ) ); // phpcs:ignore
asem_ok( 1000 === $sp_paid && 'paid' === ( array_values( array_filter( $sp_acts->bookings_for_session( $sp_s2 ), function ( $r ) use ( $sp_p1 ) {
	return (int) $r['person_id'] === $sp_p1;
} ) )[0]['state'] ?? '' ), 'sposta: l\'incasso segue la data e la prenotazione resta pagata' );

// socio: solo date con posto; la data piena non è proposta
$sp_t = array_map( 'intval', array_column( $sp_acts->move_targets( $sp_s2, $sp_p1, true ), 'id' ) );
asem_ok( in_array( $sp_s0, $sp_t, true ) && ! in_array( $sp_s1, $sp_t, true ) && ! in_array( $sp_s2, $sp_t, true ), 'sposta: al socio si propongono solo le altre date con posto' );
asem_ok( count( $sp_acts->move_targets( $sp_s2, $sp_p1 ) ) > count( $sp_t ), 'sposta: la segreteria vede anche le date piene (il controllo dei posti lo fa lo spostamento)' );
$sp_acts->move_booking( $sp_s2, $sp_p1, $sp_s0, true );
asem_ok( null !== $sp_acts->booking( $sp_s0, $sp_p1 ) && 'booked' === $sp_acts->booking( $sp_s0, $sp_p1 )['status'], 'sposta: il socio sposta la sua prenotazione entro i termini' );

// a ingresso registrato non si sposta
Db::db()->update( Db::t( 'bookings' ), array( 'checked_in_at' => Db::now() ), array( 'id' => $sp_bid ) ); // phpcs:ignore
asem_ok( null !== asem_throws( function () use ( $sp_acts, $sp_s0, $sp_p1, $sp_s2 ) {
	$sp_acts->move_booking( $sp_s0, $sp_p1, $sp_s2 );
} ), 'sposta: con l\'ingresso già registrato non si sposta' );
