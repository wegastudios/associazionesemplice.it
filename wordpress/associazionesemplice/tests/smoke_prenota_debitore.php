<?php
/**
 * Prenotazione fatta da un socio per un altro: il contributo è a carico di chi prenota e mai dell'altro. Pagamenti, incassi, tolleranza, rimborsi vedono il debito su chi
 * prenota; cassa e prima nota restano quelle di una prenotazione normale (stessi importi, stessa voce, stesso intestatario). Si carica da smoke.php dopo smoke_prenota_gruppo.php.
 */

use AssociazioneSemplice\ActivityReset;
use AssociazioneSemplice\ActivityService;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\PaymentItems;
use AssociazioneSemplice\Plugin;

wp_set_current_user( 1 );
$gd_ledger = Plugin::ledger();
$gd_cash   = $gd_ledger->default_account_for( 'cash' );
$gd_cat    = $gd_ledger->category_id_of_kind( 'activity_fee' );
$gd_sum    = function () use ( $gd_ledger ): int {
	return (int) array_sum( array_column( $gd_ledger->balances(), 'balance' ) );
};
$gd_tx     = function ( int $sid, int $pid ) use ( $wpdb ): array {
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'transactions' ) . ' WHERE session_id = %d AND person_id = %d AND voided_at IS NULL ORDER BY id', $sid, $pid ), ARRAY_A );
};
$gd_dues   = function ( int $pid, int $sid ) use ( $gb_peo ): array {
	return array_values( array_filter( Plugin::payments()->dues_for( $gb_peo->get( $pid ) ), function ( $i ) use ( $sid ) { return (int) ( $i['session_id'] ?? 0 ) === $sid; } ) );
};
$gd_receipt = function ( int $payer, int $for, int $aid, int $sid, int $cents ) use ( $gd_ledger, $gd_cash, $gd_cat ): void {
	$gd_ledger->record_receipt(
		array(
			'date' => current_time( 'Y-m-d' ), 'account_id' => (int) $gd_cash['id'], 'method' => 'cash', 'person_id' => $payer, 'check_due' => true,
			'lines' => array( array( 'category_id' => $gd_cat, 'amount_cents' => $cents, 'activity_id' => $aid, 'session_id' => $sid, 'person_id' => $for ) ),
		)
	);
};

// ---------- Il debito ----------
list( $gd_a1, $gd_s1 ) = $gb_event( 'Debitore uno', 10, 800 );
$gb_acts->book_many( $gd_s1, array( $gb_booker, $gb_gino ), $gb_booker, array() );
$gd_d = $gd_dues( $gb_booker, $gd_s1 );
asem_ok( 2 === count( $gd_d ) && 1600 === PaymentItems::total( $gd_d ) && array() === $gd_dues( $gb_gino, $gd_s1 ), 'debitore: le due voci sono di chi ha prenotato, nessuna dell\'altro socio' );
$gd_i = array_values( array_filter( $gd_d, function ( $i ) use ( $gb_gino ) { return (int) $i['person_id'] === $gb_gino; } ) )[0];
asem_ok( $gb_booker === (int) $gd_i['payer_id'] && 'socio con tessera n. 7002' === $gd_i['person_name'], 'debitore: la voce resta di chi partecipa, la paga chi ha prenotato e il nome dell\'altro socio non compare' );
asem_ok( 0 === count( array_filter( $gb_acts->unpaid_bookings_for_person( $gb_gino ), function ( $b ) use ( $gd_s1 ) { return (int) $b['session_id'] === $gd_s1; } ) ), 'debitore: in fase di incasso l\'altro socio non deve nulla' );
$gb_acts->confirm_booking( $gd_s1, $gb_gino );
asem_ok( 2 === count( $gd_dues( $gb_booker, $gd_s1 ) ) && array() === $gd_dues( $gb_gino, $gd_s1 ), 'debitore: anche dopo la conferma dell\'interessato il debito resta di chi ha prenotato' );
$gd_err = (string) asem_throws( function () use ( $gd_receipt, $gb_gino, $gd_a1, $gd_s1 ) { $gd_receipt( $gb_gino, $gb_gino, $gd_a1, $gd_s1, 800 ); } );
asem_ok( false !== strpos( $gd_err, 'a carico di chi ha prenotato' ) && array() === $gd_tx( $gd_s1, $gb_gino ), 'debitore: non si incassa dall\'altro socio' );

// ---------- Cassa e prima nota: identiche a una prenotazione normale ----------
list( $gd_a2, $gd_s2 ) = $gb_event( 'Debitore confronto', 10, 800 );
$gb_acts->book( $gd_s2, $gb_rina );
$gd_before = $gd_sum();
$gd_receipt( $gb_rina, 0, $gd_a2, $gd_s2, 800 );
$gd_normal = $gd_tx( $gd_s2, $gb_rina )[0];
asem_ok( $gd_before + 800 === $gd_sum(), 'debitore: cassa di riferimento, prenotazione normale' );
$gd_before = $gd_sum();
$gd_receipt( $gb_booker, $gb_gino, $gd_a1, $gd_s1, 800 );
$gd_rows = $gd_tx( $gd_s1, $gb_gino );
asem_ok( $gd_before + 800 === $gd_sum() && 1 === count( $gd_rows ), 'debitore: la cassa cresce di quanto incassato, con un solo movimento' );
foreach ( array( 'type', 'amount_cents', 'account_id', 'method', 'category_id', 'discount_cents', 'vat_rate', 'vat_cents', 'competence_month', 'social_year' ) as $gd_f ) {
	asem_ok( (string) $gd_normal[ $gd_f ] === (string) $gd_rows[0][ $gd_f ], 'debitore: prima nota invariata, ' . $gd_f );
}
asem_ok( $gb_gino === (int) $gd_rows[0]['person_id'] && $gb_booker === (int) $gd_rows[0]['payer_person_id'], 'debitore: intestatario chi partecipa, pagante chi ha prenotato' );
asem_ok( 1 === count( $gd_dues( $gb_booker, $gd_s1 ) ) && 0 === (int) $gb_acts->booking_left( $gd_s1, $gb_gino ), 'debitore: pagata la voce dell\'altro socio resta solo la propria' );
asem_ok( '' !== (string) asem_throws( function () use ( $gd_receipt, $gb_booker, $gb_gino, $gd_a1, $gd_s1 ) { $gd_receipt( $gb_booker, $gb_gino, $gd_a1, $gd_s1, 800 ); } ) && 1 === count( $gd_tx( $gd_s1, $gb_gino ) ), 'debitore: la stessa voce non si incassa due volte' );
$gd_before = $gd_sum();
$gd_receipt( $gb_booker, 0, $gd_a1, $gd_s1, 800 );
asem_ok( $gd_before + 800 === $gd_sum() && array() === $gd_dues( $gb_booker, $gd_s1 ) && null === $gd_tx( $gd_s1, $gb_booker )[0]['payer_person_id'], 'debitore: la propria voce si incassa come sempre' );

// ---------- Ricevute dei pagamenti online: un gruppo per persona e per pagante ----------
$gd_b = PaymentItems::receipt_batches( array( array( 'type' => PaymentItems::BOOKING, 'person_id' => $gb_booker, 'amount_cents' => 800 ), $gd_i ) );
asem_ok( 2 === count( $gd_b ) && $gb_gino === $gd_b[1][0] && $gb_booker === (int) $gd_b[1][1][0]['payer_id'], 'debitore: pagamento online, voci separate per persona e pagante' );

// ---------- Rimborso: torna a chi ha pagato, cassa in pari ----------
$gd_before = $gd_sum();
ActivityReset::delete_registration( $gd_a1, $gb_gino, $gd_s1, ActivityReset::REFUND );
$gd_exp = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'transactions' ) . " WHERE type = 'expense' AND activity_id = %d ORDER BY id DESC LIMIT 1", $gd_a1 ), ARRAY_A );
asem_ok( $gd_before - 800 === $gd_sum() && 800 === (int) $gd_exp['amount_cents'] && $gb_booker === (int) $gd_exp['person_id'], 'debitore: la restituzione è a chi ha pagato e la cassa scende dello stesso importo' );

// ---------- Versamento di chi pagava prima: non paga il debito di un altro ----------
list( $gd_a3, $gd_s3 ) = $gb_event( 'Debitore versato', 10, 800 );
$gb_acts->book_many( $gd_s3, array( $gb_gino ), $gb_booker, array() );
$gd_receipt( $gb_booker, $gb_gino, $gd_a3, $gd_s3, 800 );
$gb_acts->decline_booking( $gd_s3, $gb_gino );
asem_ok( $gb_acts->paid_by_another( $gd_s3, $gb_gino, $gb_gino ) && ! $gb_acts->paid_by_another( $gd_s3, $gb_gino, $gb_booker ), 'debitore: il versamento di chi aveva prenotato non copre una nuova prenotazione dell\'interessato' );

// ---------- Paga chi partecipa, con la conferma della segreteria ----------
list( $gd_a5, $gd_s5 ) = $gb_event( 'Debitore paga chi partecipa', 10, 800 );
$gb_acts->book_many( $gd_s5, array( $gb_gino ), $gb_booker, array() );
$gd_before = $gd_sum();
$gd_ledger->record_receipt(
	array(
		'date' => current_time( 'Y-m-d' ), 'account_id' => (int) $gd_cash['id'], 'method' => 'cash', 'person_id' => $gb_gino, 'check_due' => true,
		'lines' => array( array( 'category_id' => $gd_cat, 'amount_cents' => 800, 'activity_id' => $gd_a5, 'session_id' => $gd_s5, 'participant_pays' => true ) ),
	)
);
$gd_t5 = $gd_tx( $gd_s5, $gb_gino );
asem_ok( $gd_before + 800 === $gd_sum() && 1 === count( $gd_t5 ) && null === $gd_t5[0]['payer_person_id'], 'debitore: con la conferma della segreteria paga chi partecipa, con il suo nome' );
asem_ok( array() === $gd_dues( $gb_booker, $gd_s5 ) && array() === $gd_dues( $gb_gino, $gd_s5 ), 'debitore: se paga chi partecipa il debito di chi ha prenotato sparisce' );
$gb_acts->cancel_booking( $gd_s5, $gb_gino );
asem_ok( $gb_acts->paid_by_another( $gd_s5, $gb_gino, $gb_booker ) && ! $gb_acts->paid_by_another( $gd_s5, $gb_gino, $gb_gino ), 'debitore: il versamento di chi partecipa copre solo una sua prenotazione, non una nuova di chi aveva prenotato' );

// ---------- Cambio di nominativo dopo la conferma e lista d'attesa: chi riceve il posto ne risponde ----------
list( $gd_a6, $gd_s6 ) = $gb_event( 'Debitore nominativo', 10, 800 );
$gb_acts->book_many( $gd_s6, array( $gb_gino ), $gb_booker, array() );
$gb_acts->confirm_booking( $gd_s6, $gb_gino );
$gb_acts->transfer_booking( $gd_s6, $gb_gino, $gb_rina, false );
asem_ok( array() === $gd_dues( $gb_booker, $gd_s6 ) && array() === $gd_dues( $gb_gino, $gd_s6 ) && 1 === count( $gd_dues( $gb_rina, $gd_s6 ) ), 'debitore: ceduto il posto, il contributo è di chi lo riceve' );
asem_ok( null === $gb_row( $gd_s6, $gb_rina )['booked_by'], 'debitore: cambio dall\'area soci (senza il parametro della segreteria), chi riceve il posto non ha più un pagante' );

// ---------- Cambio di nominativo fatto dalla segreteria: il pagante resta ----------
list( $gd_a6b, $gd_s6b ) = $gb_event( 'Debitore nominativo segreteria', 10, 800 );
$gb_acts->book_many( $gd_s6b, array( $gb_gino ), $gb_booker, array() );
$gb_acts->confirm_booking( $gd_s6b, $gb_gino );
$gb_acts->transfer_booking( $gd_s6b, $gb_gino, $gb_rina, false, true );
asem_ok( $gb_booker === (int) $gb_row( $gd_s6b, $gb_rina )['booked_by'] && 'transferred' === $gb_row( $gd_s6b, $gb_gino )['status'], 'cambio segreteria: il nuovo partecipante resta prenotato da chi pagava' );
asem_ok( 1 === count( $gd_dues( $gb_booker, $gd_s6b ) ) && array() === $gd_dues( $gb_rina, $gd_s6b ) && array() === $gd_dues( $gb_gino, $gd_s6b ), 'cambio segreteria: il residuo resta a carico di chi pagava, non del nuovo partecipante' );
$gd_item = $gd_dues( $gb_booker, $gd_s6b )[0];
asem_ok( $gb_rina === (int) $gd_item['person_id'], 'cambio segreteria: nel riepilogo di chi paga la voce porta il nuovo partecipante' );
asem_ok( ! empty( $gb_row( $gd_s6b, $gb_rina )['confirmed_at'] ), 'cambio segreteria: la conferma di prima resta com\'era' );
// con un versamento già fatto: la ricevuta resta di chi ha pagato, il movimento passa al nuovo partecipante
list( $gd_a6c, $gd_s6c ) = $gb_event( 'Debitore nominativo versato', 10, 800 );
$gb_acts->book_many( $gd_s6c, array( $gb_gino ), $gb_booker, array() );
$gd_receipt( $gb_booker, $gb_gino, $gd_a6c, $gd_s6c, 800 );
$gb_acts->transfer_booking( $gd_s6c, $gb_gino, $gb_rina, false, true );
$gd_c = $gd_tx( $gd_s6c, $gb_rina );
asem_ok( 1 === count( $gd_c ) && $gb_booker === (int) $gd_c[0]['payer_person_id'] && array() === $gd_tx( $gd_s6c, $gb_gino ) && array() === $gd_dues( $gb_booker, $gd_s6c ), 'cambio segreteria: il versamento resta intestato a chi ha pagato (ricevuta sua) e il saldo è a posto' );
// se non c'era un pagante (prenotazione normale) il parametro non cambia nulla
list( $gd_a6d, $gd_s6d ) = $gb_event( 'Debitore nominativo normale', 10, 800 );
$gb_acts->book( $gd_s6d, $gb_gino );
$gb_acts->transfer_booking( $gd_s6d, $gb_gino, $gb_rina, false, true );
asem_ok( null === $gb_row( $gd_s6d, $gb_rina )['booked_by'] && 1 === count( $gd_dues( $gb_rina, $gd_s6d ) ), 'cambio segreteria: senza un pagante la prenotazione resta della persona, come prima' );

// ---------- Riepilogo di chi paga: nome, cognome e tessera; le ricevute solo la tessera ----------
list( $gd_a6e, $gd_s6e ) = $gb_event( 'Debitore riepilogo', 10, 800 );
$gb_acts->book_many( $gd_s6e, array( $gb_gino ), $gb_booker, array() );
$gd_sec = \AssociazioneSemplice\Frontend\Views::section_activities( $gb_peo->get( $gb_booker ) );
asem_ok( false !== strpos( $gd_sec, 'Prenotazioni fatte per altri soci' ) && false !== strpos( $gd_sec, 'Gino Socio (socio con tessera n. 7002)' ), 'riepilogo di chi paga: «Prenotazioni fatte per altri soci» porta nome, cognome e tessera' );
$gb_acts->transfer_booking( $gd_s6e, $gb_gino, $gb_rina, false, true );
$gd_sec = \AssociazioneSemplice\Frontend\Views::section_activities( $gb_peo->get( $gb_booker ) );
asem_ok( false !== strpos( $gd_sec, 'Rina Socia (socio con tessera n. 7003)' ), 'riepilogo di chi paga: dopo il cambio della segreteria compare il nuovo partecipante' );
asem_ok( 'Rina Socia (socio con tessera n. 7003)' === ActivityService::participant_name_for_payer( $gb_peo->get( $gb_rina ), $gb_booker ) && 'socio con tessera n. 7003' === ActivityService::participant_name( $gb_peo->get( $gb_rina ), $gb_booker ), 'riepilogo di chi paga: la ricevuta (participant_name) resta con la sola tessera' );
$gd_msg = '';
$gd_cap = function ( $null, $atts ) use ( &$gd_msg ) {
	if ( false !== strpos( implode( ',', (array) $atts['to'] ), 'paola.gruppo@example.com' ) ) {
		$gd_msg = (string) $atts['message'];
	}
	return true;
};
add_filter( 'pre_wp_mail', $gd_cap, 10, 2 );
$gd_bgm = new \ReflectionMethod( \AssociazioneSemplice\Frontend\Actions::class, 'book_group_mails' );
$gd_bgm->setAccessible( true );
$gd_bgm->invoke( null, $gb_peo->get( $gb_booker ), $gb_acts->session( $gd_s6e ), $gb_acts->get( $gd_a6e ), array(), array( $gb_gino ), array( $gb_gino => '7002' ) );
remove_filter( 'pre_wp_mail', $gd_cap, 10 );
asem_ok( false !== strpos( $gd_msg, 'Gino Socio (socio con tessera n. 7002)' ), 'riepilogo di chi paga: l\'email di chi prenota per altri soci porta nome, cognome e tessera' );
list( $gd_a7, $gd_s7 ) = $gb_event( 'Debitore attesa', 1, 800 );
$gb_acts->book_many( $gd_s7, array( $gb_gino ), $gb_booker, array() );
\AssociazioneSemplice\Waitlist::join( $gd_s7, $gb_rina, $gb_rina, '' );
$gb_acts->decline_booking( $gd_s7, $gb_gino );
asem_ok( 'booked' === ( $gb_row( $gd_s7, $gb_rina )['status'] ?? '' ) && null === $gb_row( $gd_s7, $gb_rina )['booked_by'] && 1 === count( $gd_dues( $gb_rina, $gd_s7 ) ) && array() === $gd_dues( $gb_booker, $gd_s7 ), 'debitore: chi entra dalla lista d\'attesa risponde del proprio contributo' );

// ---------- Solleciti: all'altro socio non arriva nessuna richiesta di denaro ----------
list( $gd_a8, $gd_s8 ) = $gb_event( 'Debitore solleciti', 10, 800 );
$gb_acts->book_many( $gd_s8, array( $gb_gino ), $gb_booker, array() );
$wpdb->update( Db::t( 'sessions' ), array( 'session_date' => gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' +1 day' ) ) ), array( 'id' => $gd_s8 ) );
wp_cache_flush();
$gd_to   = array();
$gd_mail = function ( $null, $atts ) use ( &$gd_to ) {
	$gd_to[] = implode( ',', (array) $atts['to'] ) . '|' . (string) $atts['message'];
	return true;
};
$gd_ev = new \ReflectionMethod( \AssociazioneSemplice\Reminders::class, 'events' );
$gd_ev->setAccessible( true );
add_filter( 'pre_wp_mail', $gd_mail, 10, 2 );
$gd_ev->invoke( null, current_time( 'Y-m-d' ), true );
remove_filter( 'pre_wp_mail', $gd_mail, 10 );
$gd_gino = array_values( array_filter( $gd_to, function ( $m ) { return 0 === strpos( $m, 'gino.gruppo@example.com|' ); } ) );
asem_ok( $gd_gino && ! preg_grep( '/contributo|pagare|versare|€/iu', $gd_gino ), 'debitore: il promemoria dell\'evento arriva all\'altro socio senza richieste di denaro' );
ob_start();
$gd_pd = new \ReflectionMethod( \AssociazioneSemplice\Admin\DashboardPage::class, 'payments_due' );
$gd_pd->setAccessible( true );
wp_set_current_user( 1 );
$gd_pd->invoke( null );
$gd_dash = (string) ob_get_clean();
asem_ok( false === strpos( $gd_dash, 'Debitore solleciti' ), 'debitore: «Pagamenti da incassare» non chiede all\'altro socio il contributo dell\'evento' );
$gd_sect = \AssociazioneSemplice\Frontend\Views::section_activities( $gb_peo->get( $gb_gino ) );
asem_ok( false !== strpos( $gd_sect, 'a carico di chi ha prenotato' ), 'debitore: nell\'area soci dell\'altro socio si legge che il contributo è a carico di chi ha prenotato' );

// ---------- Ospite prenotato in gruppo e incassato sul posto: il pagante è chi ha prenotato ----------
if ( class_exists( '\AssociazioneSemplice\DoorSales' ) ) {
	list( $gd_a9, $gd_s9 ) = $gb_event( 'Debitore ospite', 10, 800 );
	$gd_guest = (int) $gb_peo->create( array( 'type' => 'guest', 'host_person_id' => $gb_booker, 'first_name' => 'Olga', 'last_name' => 'Ospite', 'phone' => '333 8880001' ) );
	$gb_acts->book_many( $gd_s9, array( $gd_guest ), $gb_booker, array() );
	asem_ok( 1 === count( $gd_dues( $gb_booker, $gd_s9 ) ), 'debitore: il contributo dell\'ospite è una sola voce di chi l\'ha prenotato' );
	$gd_receipt( $gb_booker, $gd_guest, $gd_a9, $gd_s9, 800 );
	$gd_g = $gd_tx( $gd_s9, $gd_guest )[0];
	asem_ok( $gd_guest === (int) $gd_g['person_id'] && $gb_booker === (int) $gd_g['payer_person_id'] && array() === $gd_dues( $gb_booker, $gd_s9 ), 'debitore: ospite, intestatario chi partecipa e pagante chi ha prenotato' );
}

// ---------- Sul posto (DoorSales): ospite, altro socio ----------
if ( class_exists( '\AssociazioneSemplice\DoorSales' ) ) {
	list( $gd_a12, $gd_s12 ) = $gb_event( 'Debitore sul posto', 10, 800 );
	$gd_g2 = (int) $gb_peo->create( array( 'type' => 'guest', 'host_person_id' => $gb_booker, 'first_name' => 'Orso', 'last_name' => 'Ospite', 'phone' => '333 8880002' ) );
	$gb_acts->book_many( $gd_s12, array( $gd_g2, $gb_gino ), $gb_booker, array() );
	$gd_before = $gd_sum();
	$gd_door   = array( 'session_id' => $gd_s12, 'activity_id' => $gd_a12, 'pay' => 1, 'account_id' => (int) $gd_cash['id'], 'method' => 'cash' );
	\AssociazioneSemplice\DoorSales::sell( $gd_door + array( 'person_id' => $gd_g2 ) );
	$gd_o = $gd_tx( $gd_s12, $gd_g2 );
	asem_ok( $gd_before + 800 === $gd_sum() && 1 === count( $gd_o ) && $gd_g2 === (int) $gd_o[0]['person_id'] && $gb_booker === (int) $gd_o[0]['payer_person_id'], 'debitore: sul posto l\'ospite è intestatario e il pagante è chi ha prenotato' );
	$gd_msg = \AssociazioneSemplice\DoorSales::sell( $gd_door + array( 'person_id' => $gb_gino ) );
	asem_ok( false !== strpos( $gd_msg, 'a carico di chi ha prenotato' ) && array() === $gd_tx( $gd_s12, $gb_gino ) && $gd_before + 800 === $gd_sum(), 'debitore: sul posto all\'altro socio non si incassa nulla' );
	$gb_acts->book( $gd_s12, $gb_rina );
	\AssociazioneSemplice\DoorSales::sell( $gd_door + array( 'person_id' => $gb_rina ) );
	$gd_o = $gd_tx( $gd_s12, $gb_rina );
	asem_ok( 1 === count( $gd_o ) && null === $gd_o[0]['payer_person_id'] && $gd_before + 1600 === $gd_sum(), 'debitore: sul posto una prenotazione normale si incassa come sempre' );
}

// ---------- Pro che non conosce il pagante: prenotazione per altri soci non offerta ----------
asem_ok( ActivityService::others_allowed(), 'debitore: con il Pro di questa build si può prenotare per altri soci' );
list( $gd_a13, $gd_s13 ) = $gb_event( 'Debitore Pro vecchio', 10, 800 );
$gd_g3 = (int) $gb_peo->create( array( 'type' => 'guest', 'host_person_id' => $gb_booker, 'first_name' => 'Oreste', 'last_name' => 'Ospite', 'phone' => '333 8880003' ) );
$gb_acts->book_many( $gd_s13, array( $gb_gino, $gd_g3 ), $gb_booker, array() );
add_filter( 'asem_book_others_allowed', '__return_false' );
$gd_d13 = $gd_dues( $gb_booker, $gd_s13 );
asem_ok( 1 === count( $gd_d13 ) && $gd_g3 === (int) $gd_d13[0]['person_id'], 'debitore: con un Pro vecchio la voce dell\'altro socio non va nei pagamenti online, quella dell\'ospite sì' );
wp_set_current_user( $gb_uid );
$gd_no = (string) asem_throws( function () use ( $gb_book, $gd_s13 ) { $gb_book( array( 'session_id' => $gd_s13, 'me' => 1, 'other_last' => array( 'Socia' ), 'other_card' => array( '7003' ) ) ); } );
$gd_page = \AssociazioneSemplice\Frontend\Views::event_booking( Plugin::activities()->get( $gd_a13 ) );
wp_set_current_user( 1 );
remove_filter( 'asem_book_others_allowed', '__return_false' );
asem_ok( false !== strpos( $gd_no, 'non si possono prenotare altri soci' ) && 2 === $gb_count( $gd_s13 ), 'debitore: con un Pro vecchio l\'azione per altri soci è rifiutata e non prenota nessuno' );
asem_ok( false === strpos( $gd_page, 'other_card' ) && false !== strpos( $gd_page, 'asem_front_book_group' ), 'debitore: con un Pro vecchio il modulo resta per sé e gli ospiti, senza gli altri soci' );

// ---------- Riepilogo scaduto: i dati scritti nel modulo non restano ----------
set_transient( 'asem_group_990001', array( 'token' => 'x', 'post' => array( 'new_guest_phone' => array( '333 0000000' ) ), 'total' => 0, 'lines' => array() ), 600 );
set_transient( 'asem_group_990002', array( 'token' => 'y', 'post' => array(), 'total' => 0, 'lines' => array() ), 600 );
if ( ! wp_using_ext_object_cache() ) {
	update_option( '_transient_timeout_asem_group_990001', time() - 5, false );
	wp_cache_flush();
	asem_ok( 1 <= \AssociazioneSemplice\Frontend\Actions::purge_group_drafts() && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%asem\\_group\\_990001'" ) && 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%asem\\_group\\_990002'" ), 'prenota gruppo: il giro orario toglie i riepiloghi scaduti e lascia quelli validi' );
}
\AssociazioneSemplice\Frontend\Actions::forget_group_draft( 990002 );
asem_ok( null === \AssociazioneSemplice\Frontend\Actions::group_draft( 990002 ), 'prenota gruppo: il riepilogo di chi viene cancellato si toglie subito' );

// ---------- Attestazione annuale: vale il pagante, come per ogni incasso pagato da un altro ----------
if ( class_exists( '\AssociazioneSemplice\Receipts' ) ) {
	// Nel documento di chi paga l'altro socio è il numero di tessera (fissato nell'istantanea); in segreteria e in prima nota resta il nome
	list( $gd_a10, $gd_s10 ) = $gb_event( 'Debitore ricevuta', 10, 800 );
	$gb_acts->book_many( $gd_s10, array( $gb_gino ), $gb_booker, array() );
	$gd_receipt( $gb_booker, $gb_gino, $gd_a10, $gd_s10, 800 );
	$gd_r10  = $gd_tx( $gd_s10, $gb_gino )[0];
	$gd_line = \AssociazioneSemplice\Receipts::rows( \AssociazioneSemplice\Receipts::key_of( $gd_r10 ) );
	$gd_pay  = $gb_peo->get( $gb_booker );
	$gd_txt  = \AssociazioneSemplice\Receipts::describe( $gd_line[0], $gd_pay );
	asem_ok( false !== strpos( $gd_txt, 'per socio con tessera n. 7002' ) && false === strpos( $gd_txt, 'Gino' ), 'debitore: nella ricevuta l\'altro socio è il numero di tessera: ' . $gd_txt );
	asem_ok( false !== strpos( \AssociazioneSemplice\Receipts::describe( $gd_line[0], $gd_pay, false ), 'Gino Socio' ), 'debitore: per la segreteria resta il nome' );
	$gd_cap = new \ReflectionMethod( \AssociazioneSemplice\Receipts::class, 'capture' );
	$gd_cap->setAccessible( true );
	$gd_snap = (string) wp_json_encode( $gd_cap->invoke( null, $gd_line, array( 'number' => 1, 'year' => (int) gmdate( 'Y' ) ) ) );
	asem_ok( false !== strpos( $gd_snap, 'tessera n. 7002' ) && false === strpos( $gd_snap, 'Gino' ), 'debitore: l\'istantanea della ricevuta porta la tessera e non il nome' );
	$wpdb->delete( Db::t( 'bookings' ), array( 'session_id' => $gd_s10, 'person_id' => $gb_gino ) );
	asem_ok( false === strpos( \AssociazioneSemplice\Receipts::describe( $gd_line[0], $gd_pay ), 'Gino' ), 'debitore: anche senza più la prenotazione il nome non compare nell\'attestazione' );
	// Ospite di chi paga, e incasso per un altro socio che si era prenotato da sé: col nome, come sempre
	$gd_og = \AssociazioneSemplice\Receipts::rows( \AssociazioneSemplice\Receipts::key_of( $gd_g ) );
	asem_ok( false !== strpos( \AssociazioneSemplice\Receipts::describe( $gd_og[0], $gd_pay ), 'per Olga Ospite' ), 'debitore: nella ricevuta l\'ospite di chi paga resta col nome' );
	list( $gd_a11, $gd_s11 ) = $gb_event( 'Debitore cassa per altri', 10, 800 );
	$gb_acts->book( $gd_s11, $gb_rina );
	$gd_receipt( $gb_booker, $gb_rina, $gd_a11, $gd_s11, 800 );
	$gd_l11 = \AssociazioneSemplice\Receipts::rows( \AssociazioneSemplice\Receipts::key_of( $gd_tx( $gd_s11, $gb_rina )[0] ) );
	asem_ok( false !== strpos( \AssociazioneSemplice\Receipts::describe( $gd_l11[0], $gd_pay ), 'per Rina Socia' ), 'debitore: senza prenotazione di gruppo la ricevuta non cambia' );
	$gd_keys = array_column( \AssociazioneSemplice\Receipts::list_for_payer( $gb_gino, 200 ), 'cents' );
	asem_ok( $gb_booker === (int) \AssociazioneSemplice\Receipts::payer( array( $gd_rows[0] ) )['id'] && array( 800 ) === array_map( 'intval', $gd_keys ), 'debitore: le ricevute sono di chi ha pagato; all\'altro socio resta solo quella che ha pagato da sé' );

	// Posto ceduto (scelta di Luca del 15/12/2026): ricevuta e attestazione restano a chi ha pagato, chi riceve il posto è solo partecipante
	list( $gd_a14, $gd_s14 ) = $gb_event( 'Debitore posto ceduto', 10, 800 );
	$gb_acts->book( $gd_s14, $gb_gino );
	$gd_receipt( $gb_gino, 0, $gd_a14, $gd_s14, 800 );
	$gd_year  = (int) current_time( 'Y' );
	$gd_stat  = function ( int $pid ) use ( $gd_year ): int { return (int) \AssociazioneSemplice\Receipts::statement( $pid, $gd_year )['total_cents']; };
	$gd_keys  = function ( int $pid ): array { return array_column( \AssociazioneSemplice\Receipts::list_for_payer( $pid, 200 ), 'key' ); };
	$gd_key14 = \AssociazioneSemplice\Receipts::key_of( $gd_tx( $gd_s14, $gb_gino )[0] );
	$gd_st_g  = $gd_stat( $gb_gino );
	$gd_st_b  = $gd_stat( $gb_booker );
	$gd_before = $gd_sum();
	$gb_acts->transfer_booking( $gd_s14, $gb_gino, $gb_booker, false );
	$gd_t14 = $gd_tx( $gd_s14, $gb_booker );
	asem_ok( 1 === count( $gd_t14 ) && $gb_gino === (int) $gd_t14[0]['payer_person_id'] && 800 === (int) $gd_t14[0]['amount_cents'] && $gd_before === $gd_sum() && 0 === (int) $gb_acts->booking_left( $gd_s14, $gb_booker ), 'posto ceduto: il movimento passa a chi riceve il posto, il pagante resta chi ha pagato, cassa e saldo non cambiano' );
	asem_ok( $gd_st_g === $gd_stat( $gb_gino ) && $gd_st_b === $gd_stat( $gb_booker ), 'posto ceduto: l\'attestazione annuale resta a chi ha pagato' );
	asem_ok( in_array( $gd_key14, $gd_keys( $gb_gino ), true ) && ! in_array( $gd_key14, $gd_keys( $gb_booker ), true ), 'posto ceduto: la ricevuta è nell\'elenco di chi ha pagato e non di chi riceve il posto' );
	$gd_own = \AssociazioneSemplice\Receipts::key_of( $gd_tx( $gd_s1, $gb_booker )[0] );
	wp_set_current_user( $gb_uid );
	$gd_see = array( \AssociazioneSemplice\Receipts::can_view( $gd_own ), \AssociazioneSemplice\Receipts::can_view( $gd_key14 ) );
	wp_set_current_user( 1 );
	asem_ok( array( true, false ) === $gd_see, 'posto ceduto: chi riceve il posto apre le proprie ricevute, non quella di chi ha pagato' );
	// Passa ancora di mano: il pagante è sempre il primo; torna a lui: pagante vuoto, come in ogni incasso per sé
	$gb_acts->transfer_booking( $gd_s14, $gb_booker, $gb_rina, false );
	asem_ok( $gb_gino === (int) $gd_tx( $gd_s14, $gb_rina )[0]['payer_person_id'], 'posto ceduto due volte: il pagante resta chi ha pagato davvero' );
	$gb_acts->transfer_booking( $gd_s14, $gb_rina, $gb_gino, false );
	asem_ok( null === $gd_tx( $gd_s14, $gb_gino )[0]['payer_person_id'] && $gd_st_g === $gd_stat( $gb_gino ), 'posto ceduto e poi tornato a chi ha pagato: nessun pagante diverso, attestazione uguale' );
}

// ---------- Tolleranza del pagamento ----------
list( $gd_a4, $gd_s4 ) = $gb_event( 'Debitore tolleranza', 10, 800 );
$wpdb->update( Db::t( 'activities' ), array( 'hold_hours' => 1 ), array( 'id' => $gd_a4 ) );
wp_cache_flush();
$gb_acts->book_many( $gd_s4, array( $gb_gino ), $gb_booker, array() );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'bookings' ) . ' SET created_at = DATE_SUB(created_at, INTERVAL 3 HOUR) WHERE session_id = %d', $gd_s4 ) );
$gd_to   = array();
$gd_mail = function ( $null, $atts ) use ( &$gd_to ) {
	$gd_to[ implode( ',', (array) $atts['to'] ) ] = (string) $atts['message'];
	return true;
};
add_filter( 'pre_wp_mail', $gd_mail, 10, 2 );
\AssociazioneSemplice\Holds::release_expired( $gd_s4 );
remove_filter( 'pre_wp_mail', $gd_mail, 10 );
asem_ok( 0 === $gb_count( $gd_s4 ) && isset( $gd_to['paola.gruppo@example.com'] ) && false !== strpos( $gd_to['paola.gruppo@example.com'], 'contributo' ) && false === strpos( $gd_to['paola.gruppo@example.com'], 'Gino' ), 'debitore: scaduta la tolleranza il sollecito va a chi ha prenotato, senza il nome dell\'altro socio' );
asem_ok( isset( $gd_to['gino.gruppo@example.com'] ) && false === strpos( $gd_to['gino.gruppo@example.com'], 'contributo' ), 'debitore: all\'altro socio si dice solo che la prenotazione non vale più' );

wp_set_current_user( 1 );
