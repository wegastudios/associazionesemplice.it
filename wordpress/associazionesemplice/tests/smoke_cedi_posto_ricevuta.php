<?php
/**
 * «Cedi il posto»: l'incasso passa a chi riceve il posto, ma chi ha pagato resta scritto. Ricevuta e attestazione annuale restano sue e l'altro socio non le apre
 * (decisione del titolare, 15/12/2026). Si carica da smoke.php dopo smoke_prenota_debitore.php, di cui usa persone e funzioni.
 */

use AssociazioneSemplice\Db;

wp_set_current_user( 1 );
$cp_uid = wp_insert_user( array( 'user_login' => 'cedi_' . strtolower( wp_generate_password( 8, false ) ), 'user_pass' => wp_generate_password(), 'user_email' => 'cedi.' . strtolower( wp_generate_password( 8, false ) ) . '@example.org', 'role' => 'subscriber' ) );
$cp_old = $wpdb->get_var( $wpdb->prepare( 'SELECT wp_user_id FROM ' . Db::t( 'people' ) . ' WHERE id = %d', $gb_rina ) );
$wpdb->update( Db::t( 'people' ), array( 'wp_user_id' => $cp_uid ), array( 'id' => $gb_rina ) );
wp_cache_flush();

foreach ( array( 'area soci' => array( true, false ), 'segreteria' => array( false, true ) ) as $cp_who => $cp_args ) {
	wp_set_current_user( 1 );
	list( $cp_a, $cp_s ) = $gb_event( 'Cedi il posto ' . $cp_who, 10, 800 );
	$gb_acts->book( $cp_s, $gb_booker );
	$gd_receipt( $gb_booker, 0, $cp_a, $cp_s, 800 );
	$cp_before = $gd_sum();
	$cp_stat   = function ( int $pid ): int { // totale dell'attestazione annuale
		return (int) \AssociazioneSemplice\Receipts::statement( $pid, (int) current_time( 'Y' ) )['total_cents'];
	};
	$cp_year   = class_exists( \AssociazioneSemplice\Receipts::class ) ? $cp_stat( $gb_booker ) : 0;
	$gb_acts->transfer_booking( $cp_s, $gb_booker, $gb_rina, $cp_args[0], $cp_args[1] );
	$cp_tx = $gd_tx( $cp_s, $gb_rina );
	asem_ok( 1 === count( $cp_tx ) && $gb_booker === (int) $cp_tx[0]['payer_person_id'] && array() === $gd_tx( $cp_s, $gb_booker ), 'cedi il posto (' . $cp_who . '): partecipa chi riceve il posto, il pagante resta chi ha pagato' );
	asem_ok( 0 === (int) $gb_acts->booking_left( $cp_s, $gb_rina ) && $cp_before === $gd_sum(), 'cedi il posto (' . $cp_who . '): il posto risulta pagato e la cassa non cambia' );

	if ( class_exists( \AssociazioneSemplice\Receipts::class ) ) {
		$cp_key  = \AssociazioneSemplice\Receipts::key_of( $cp_tx[0] );
		$cp_rows = \AssociazioneSemplice\Receipts::rows( $cp_key );
		wp_set_current_user( $cp_uid );
		asem_ok( $gb_rina === (int) \AssociazioneSemplice\Access::current_person()['id'] && ! \AssociazioneSemplice\Receipts::can_view( $cp_key ), 'cedi il posto (' . $cp_who . '): chi riceve il posto non apre la ricevuta dell\'altro socio' );
		wp_set_current_user( $gb_uid );
		asem_ok( \AssociazioneSemplice\Receipts::can_view( $cp_key ), 'cedi il posto (' . $cp_who . '): chi ha pagato apre ancora la sua ricevuta' );
		wp_set_current_user( 1 );
		$cp_in = function ( int $pid ) use ( $cp_key ): bool {
			return in_array( $cp_key, array_column( \AssociazioneSemplice\Receipts::list_for_payer( $pid, 200 ), 'key' ), true );
		};
		asem_ok( $cp_in( $gb_booker ) && ! $cp_in( $gb_rina ), 'cedi il posto (' . $cp_who . '): la ricevuta è nell\'elenco di chi ha pagato e non in quello dell\'altro' );
		asem_ok( $cp_year === $cp_stat( $gb_booker ) && ! in_array( (int) $cp_tx[0]['id'], array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'transactions' ) . " WHERE type = 'income' AND voided_at IS NULL AND COALESCE(payer_person_id, person_id) = %d", $gb_rina ) ) ), true ), 'cedi il posto (' . $cp_who . '): l\'attestazione annuale resta a chi ha pagato e non conta all\'altro' );
		$cp_txt = \AssociazioneSemplice\Receipts::describe( $cp_rows[0], $gb_peo->get( $gb_booker ) );
		asem_ok( false !== strpos( $cp_txt, 'tessera n. 7003' ) && false === strpos( $cp_txt, 'Rina' ), 'cedi il posto (' . $cp_who . '): nella ricevuta l\'altro socio compare solo con la tessera' );
	}

	// il posto torna a chi aveva pagato: pagante e partecipante coincidono, campo vuoto come in ogni incasso normale
	$gb_acts->transfer_booking( $cp_s, $gb_rina, $gb_booker, $cp_args[0], $cp_args[1] );
	$cp_tx = $gd_tx( $cp_s, $gb_booker );
	asem_ok( 1 === count( $cp_tx ) && null === $cp_tx[0]['payer_person_id'], 'cedi il posto (' . $cp_who . '): se il posto torna indietro l\'incasso è come prima' );
}

// due cessioni di seguito: il pagante resta il primo
list( $cp_a, $cp_s ) = $gb_event( 'Cedi il posto due volte', 10, 800 );
$gb_acts->book( $cp_s, $gb_booker );
$gd_receipt( $gb_booker, 0, $cp_a, $cp_s, 800 );
$gb_acts->transfer_booking( $cp_s, $gb_booker, $gb_gino );
$gb_acts->transfer_booking( $cp_s, $gb_gino, $gb_rina );
asem_ok( $gb_booker === (int) $gd_tx( $cp_s, $gb_rina )[0]['payer_person_id'], 'cedi il posto: dopo due cessioni il pagante è sempre chi ha pagato' );

$wpdb->update( Db::t( 'people' ), array( 'wp_user_id' => $cp_old ), array( 'id' => $gb_rina ) );
wp_delete_user( $cp_uid );
wp_cache_flush();
wp_set_current_user( 1 );
