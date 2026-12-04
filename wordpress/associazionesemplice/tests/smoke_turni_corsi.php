<?php
/**
 * Corsi a turni (scelta del titolare, 4/12/2026): ogni lezione si divide in turni; per corso si sceglie «turno fisso all'iscrizione» oppure
 * «turno da prenotare ogni settimana», e «un turno = una iscrizione (persona o gruppo)» oppure «posti per turno». Lezioni, presenze e
 * contributi restano quelli del corso; il cambio orario si blocca se lascia fuori turni assegnati o prenotati.
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Attendance;
use AssociazioneSemplice\CourseSlots;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\EventRequests;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
Db::$today_fake = '2031-03-04'; // un martedì: le lezioni del giovedì sono il 6, il 13, il 20 e il 27 marzo
$tc_acts = Plugin::activities();
$tc_peo  = Plugin::people();
$tc_lab  = Settings::social_year( '2031-03-04' )->label();
$tc_mem  = Settings::membership_year( '2031-03-04' )->label();
$tc_wk   = array( array( 'type' => 'weekly', 'day' => 4, 'start' => '10:00', 'end' => '12:00' ) );
$tc_ppl  = array();
foreach ( array( 'Anna', 'Bruno', 'Carla', 'Dario', 'Elsa' ) as $tc_i => $tc_name ) {
	$tc_ppl[ $tc_i ] = (int) $tc_peo->create( array( 'type' => 'ordinary', 'first_name' => $tc_name, 'last_name' => 'Turnista', 'email' => strtolower( $tc_name ) . '.turni.corsi@example.com', 'birth_date' => '1980-01-01' ) );
	$tc_peo->set_membership( $tc_ppl[ $tc_i ], $tc_mem, true );
}
list( $tc_p1, $tc_p2, $tc_p3, $tc_p4, $tc_p5 ) = $tc_ppl;

// ---------- turno fisso, un turno = una iscrizione ----------
$tc_id = (int) $tc_acts->create( array( 'name' => 'Corso a turni fissi', 'social_year' => $tc_lab, 'kind' => 'course', 'fee_cents' => 3000, 'first_month' => 'full', 'lesson_slots' => $tc_wk, 'slot_minutes' => 30, 'slot_book' => 'fixed' ) );
$tc_a  = $tc_acts->get( $tc_id );
asem_ok( 30 === (int) $tc_a['slot_minutes'] && 'single' === $tc_a['slot_mode'] && 'fixed' === $tc_a['slot_book'] && 0 === (int) $tc_a['slot_seats'] && CourseSlots::on( $tc_a ), 'corsi a turni: il corso ricorda durata, turno fisso e un\'iscrizione per turno' );
$tc_ch = CourseSlots::choices( $tc_a, '2031-03-04' );
asem_ok( 4 === count( $tc_ch ) && 4 === $tc_ch[0]['day'] && '10:00' === $tc_ch[0]['start'] && '11:30' === $tc_ch[3]['start'] && '12:00' === $tc_ch[3]['end'], 'corsi a turni: giovedì 10–12 a mezz\'ora sono 4 turni da scegliere' );
asem_ok( null !== asem_throws( function () use ( $tc_acts, $tc_lab ) {
	$tc_acts->create( array( 'name' => 'Corso a turni senza fine', 'social_year' => $tc_lab, 'kind' => 'course', 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 4, 'start' => '10:00', 'end' => '' ) ), 'slot_minutes' => 30 ) );
} ), 'corsi a turni: ogni lezione ha bisogno dell\'ora di fine' );
$tc_ev = (int) $tc_acts->create( array( 'name' => 'Evento con slot_book', 'social_year' => $tc_lab, 'kind' => 'recurring', 'slot_minutes' => 30, 'slot_book' => 'weekly', 'slot_seats' => 5 ) );
asem_ok( '' === (string) $tc_acts->get( $tc_ev )['slot_book'] && 0 === (int) $tc_acts->get( $tc_ev )['slot_seats'], 'corsi a turni: tipo di turno e posti valgono solo per i corsi' );

$tc_acts->enroll( $tc_id, $tc_p1, '2031-03' );
CourseSlots::assign( $tc_a, $tc_p1, 4, '10:30', '2031-03-04' );
asem_ok( ! CourseSlots::fixed_free( $tc_a, 4, '10:30', '2031-03-04', $tc_p2 ) && 0 === CourseSlots::fixed_left( $tc_a, 4, '10:30', '2031-03-04' ), 'corsi a turni: il turno di Anna è occupato' );
asem_ok( null !== asem_throws( function () use ( $tc_a, $tc_p2 ) {
	CourseSlots::assign( $tc_a, $tc_p2, 4, '10:30', '2031-03-04' );
} ), 'corsi a turni: un altro iscritto non prende lo stesso turno' );
asem_ok( null !== asem_throws( function () use ( $tc_a, $tc_p2 ) {
	CourseSlots::assign( $tc_a, $tc_p2, 3, '10:30', '2031-03-04' );
} ), 'corsi a turni: un turno che il corso non ha non si assegna' );
CourseSlots::assign( $tc_a, $tc_p3, 4, '10:00', '2031-03-04', 'gruppo1' );
CourseSlots::assign( $tc_a, $tc_p4, 4, '10:00', '2031-03-04', 'gruppo1' );
asem_ok( null !== asem_throws( function () use ( $tc_a, $tc_p5 ) {
	CourseSlots::assign( $tc_a, $tc_p5, 4, '10:00', '2031-03-04' );
} ), 'corsi a turni: un gruppo iscritto insieme occupa lo stesso turno, gli altri no' );

$tc_s = CourseSlots::person_slot( $tc_a, $tc_p1, '2031-03-13' );
asem_ok( $tc_s && '10:30' === $tc_s['start'] && '11:00' === $tc_s['end'], 'corsi a turni: il turno fisso vale ogni settimana' );
asem_ok( null === CourseSlots::person_slot( $tc_a, $tc_p1, '2031-03-12' ), 'corsi a turni: nessun turno nei giorni senza lezione' );
$tc_r = array();
foreach ( Attendance::roster( $tc_a, '2031-03-13' ) as $tc_row ) {
	$tc_r[ (int) $tc_row['id'] ] = $tc_row['slot'];
}
asem_ok( '10:30–11:00' === ( $tc_r[ $tc_p1 ] ?? null ), 'corsi a turni: il registro presenze mostra il turno di ognuno' );

// lezione spostata: il turno resta lo stesso per posizione
\AssociazioneSemplice\LessonExceptions::move( $tc_id, '2031-03-20', '2031-03-21', '15:00', '17:00' );
$tc_s = CourseSlots::person_slot( $tc_a, $tc_p1, '2031-03-21' );
asem_ok( $tc_s && '15:30' === $tc_s['start'], 'corsi a turni: nella lezione spostata il secondo turno resta il secondo (15:30)' );
asem_ok( 4 === count( CourseSlots::day_slots( $tc_a, '2031-03-21' ) ) && ! CourseSlots::day_slots( $tc_a, '2031-03-20' ), 'corsi a turni: i turni seguono la lezione spostata' );

// cambio turno da una data
CourseSlots::assign( $tc_a, $tc_p1, 4, '11:30', '2031-03-27' );
asem_ok( '10:30' === CourseSlots::person_slot( $tc_a, $tc_p1, '2031-03-13' )['start'] && '11:30' === CourseSlots::person_slot( $tc_a, $tc_p1, '2031-03-27' )['start'], 'corsi a turni: il cambio di turno vale dal giorno scelto, prima resta quello di prima' );
asem_ok( CourseSlots::fixed_free( $tc_a, 4, '10:30', '2031-03-27', $tc_p2 ) && ! CourseSlots::fixed_free( $tc_a, 4, '10:30', '2031-03-13', $tc_p2 ), 'corsi a turni: il turno lasciato si libera dal giorno del cambio' );

// cambio orario del corso
$tc_msg = asem_throws( function () use ( $tc_acts, $tc_id ) {
	$tc_acts->change_course_time( $tc_id, 0, '2031-03-25', '11:00', '12:00' );
} );
asem_ok( null !== $tc_msg && false !== strpos( (string) $tc_msg, 'Carla' ) && false === strpos( (string) $tc_msg, 'Anna' ), 'corsi a turni: il cambio orario si blocca e dice chi ha un turno fuori dal nuovo orario' );
asem_ok( null !== asem_throws( function () use ( $tc_acts, $tc_id ) {
	$tc_acts->change_course_time( $tc_id, 0, '2031-03-25', '10:00', null );
} ), 'corsi a turni: per cambiare orario serve anche la fine' );
asem_ok( null !== asem_throws( function () use ( $tc_acts, $tc_id ) {
	$tc_acts->update( $tc_id, array( 'slot_minutes' => 60 ) );
} ), 'corsi a turni: con turni assegnati la durata dei turni non si cambia' );
$tc_acts->change_course_time( $tc_id, 0, '2031-03-25', '10:00', '12:30' );
asem_ok( 5 === count( CourseSlots::day_slots( $tc_acts->get( $tc_id ), '2031-03-27' ) ), 'corsi a turni: un orario che tiene dentro tutti i turni si cambia' );

// «da gennaio» oltre la fine dell'anno delle attività: si cambia nell'attività dell'anno dopo
$tc_after = gmdate( 'Y-m-d', strtotime( Settings::social_year( '2031-03-04' )->end()->format( 'Y-m-d' ) . ' +10 days' ) );
$tc_msg   = asem_throws( function () use ( $tc_acts, $tc_id, $tc_after ) {
	$tc_acts->change_course_time( $tc_id, 0, $tc_after, '10:00', '12:00' );
} );
asem_ok( null !== $tc_msg && false !== strpos( (string) $tc_msg, 'Riproponi' ), 'cambio orario: un giorno oltre la fine dell\'anno delle attività rimanda all\'attività dell\'anno dopo' );
$tc_msg = asem_throws( function () use ( $tc_acts, $tc_ev, $tc_after ) {
	$tc_acts->change_sessions_time( $tc_ev, $tc_after, 0, null, '10:00', '12:00' );
} );
asem_ok( null !== $tc_msg && false !== strpos( (string) $tc_msg, 'Riproponi' ), 'cambio orario: anche per gli eventi ricorrenti' );

// cancellazione: il turno si libera dal mese dopo
$tc_acts->enroll( $tc_id, $tc_p3, '2031-03' );
$tc_acts->cancel( $tc_id, $tc_p3, '2031-03' );
asem_ok( null !== CourseSlots::fixed_of( $tc_id, $tc_p3, '2031-03-27' ) && null === CourseSlots::fixed_of( $tc_id, $tc_p3, '2031-04-03' ), 'corsi a turni: chi lascia il corso tiene il turno fino all\'ultimo mese, poi si libera' );

// ---------- turno da prenotare ogni settimana, posti per turno ----------
$tc_wid = (int) $tc_acts->create( array( 'name' => 'Corso a turni da prenotare', 'social_year' => $tc_lab, 'kind' => 'course', 'fee_cents' => 3000, 'first_month' => 'full', 'lesson_slots' => $tc_wk, 'slot_minutes' => 30, 'slot_book' => 'weekly', 'slot_mode' => 'seats', 'slot_seats' => 2 ) );
$tc_w   = $tc_acts->get( $tc_wid );
asem_ok( 'weekly' === CourseSlots::mode( $tc_w ) && 2 === CourseSlots::seats( $tc_w ), 'corsi a turni: turno da prenotare con 2 posti per turno' );
foreach ( array( $tc_p1, $tc_p2, $tc_p3 ) as $tc_pid ) {
	$tc_acts->enroll( $tc_wid, $tc_pid, '2031-03' );
}
CourseSlots::book( $tc_w, $tc_p1, '2031-03-13', '10:00' );
CourseSlots::book( $tc_w, $tc_p2, '2031-03-13', '10:00' );
asem_ok( 0 === CourseSlots::day_left( $tc_w, '2031-03-13', '10:00' ), 'corsi a turni: due prenotati, il turno a 2 posti è pieno' );
asem_ok( null !== asem_throws( function () use ( $tc_w, $tc_p3 ) {
	CourseSlots::book( $tc_w, $tc_p3, '2031-03-13', '10:00' );
} ), 'corsi a turni: nel turno pieno non si prenota' );
CourseSlots::book( $tc_w, $tc_p1, '2031-03-13', '11:00' );
asem_ok( '11:00' === CourseSlots::person_slot( $tc_w, $tc_p1, '2031-03-13' )['start'] && 1 === CourseSlots::day_left( $tc_w, '2031-03-13', '10:00' ), 'corsi a turni: un turno per lezione, prenotarne un altro cambia quello di prima' );
asem_ok( null === CourseSlots::person_slot( $tc_w, $tc_p1, '2031-03-20' ), 'corsi a turni: la settimana dopo il turno si prenota di nuovo' );
asem_ok( null !== asem_throws( function () use ( $tc_w, $tc_p4 ) {
	CourseSlots::book( $tc_w, $tc_p4, '2031-03-13', '10:30' );
} ), 'corsi a turni: senza iscrizione il turno non si prenota' );
asem_ok( null !== asem_throws( function () use ( $tc_w, $tc_p3 ) {
	CourseSlots::book( $tc_w, $tc_p3, '2031-03-12', '10:30' );
} ), 'corsi a turni: fuori dai giorni di lezione il turno non si prenota' );
asem_ok( null !== asem_throws( function () use ( $tc_w, $tc_p3 ) {
	CourseSlots::book( $tc_w, $tc_p3, '2031-02-27', '10:30' );
} ), 'corsi a turni: una lezione passata non si prenota' );
$tc_up = CourseSlots::upcoming( $tc_w, $tc_p2, 2 );
asem_ok( 2 === count( $tc_up ) && '2031-03-06' === $tc_up[0]['date'] && $tc_up[1]['mine'] && '10:00' === $tc_up[1]['mine']['start'], 'corsi a turni: le prossime lezioni con il turno prenotato' );
$tc_msg = asem_throws( function () use ( $tc_acts, $tc_wid ) {
	$tc_acts->change_course_time( $tc_wid, 0, '2031-03-10', '10:30', '12:00' );
} );
asem_ok( null !== $tc_msg && false !== strpos( (string) $tc_msg, 'Bruno' ) && false !== strpos( (string) $tc_msg, '13/03' ), 'corsi a turni: anche le prenotazioni settimanali fuori orario bloccano il cambio' );
CourseSlots::unbook( $tc_wid, $tc_p2, '2031-03-13' );
asem_ok( 2 === CourseSlots::day_left( $tc_w, '2031-03-13', '10:00' ), 'corsi a turni: tolta la prenotazione il posto si libera' );

// ---------- richiesta del socio con il turno ----------
$tc_rid = (int) $tc_acts->create( array( 'name' => 'Corso a turni su richiesta', 'social_year' => $tc_lab, 'kind' => 'course', 'fee_cents' => 3000, 'first_month' => 'full', 'lesson_slots' => $tc_wk, 'slot_minutes' => 30 ) );
EventRequests::course_member_request( $tc_rid, $tc_p5, 0, '', false, '4|11:00' );
$tc_req = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'event_requests' ) . ' WHERE activity_id = %d AND person_id = %d', $tc_rid, $tc_p5 ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna
asem_ok( $tc_req && false !== strpos( (string) $tc_req['data'], '4|11:00' ), 'corsi a turni: la richiesta ricorda il turno chiesto' );
EventRequests::approve( (int) $tc_req['id'] );
$tc_s = CourseSlots::person_slot( $tc_acts->get( $tc_rid ), $tc_p5, '2031-03-13' );
asem_ok( $tc_s && '11:00' === $tc_s['start'], 'corsi a turni: approvando la richiesta il turno chiesto si assegna' );

Db::$today_fake = '';
