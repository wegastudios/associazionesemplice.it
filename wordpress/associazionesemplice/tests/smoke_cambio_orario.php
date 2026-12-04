<?php
/**
 * Cambio orario da un giorno in poi (richiesta del titolare, 4/12/2026: «da gennaio dalle 12:30 alle 18»):
 * eventi ricorrenti (le date dal giorno scelto cambiano orario, i prenotati restano e si elencano) e corsi (la lezione settimanale si spezza).
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Admin;
use AssociazioneSemplice\ActivityService;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

$co_acts  = Plugin::activities();
$co_today = Db::today();
$co_year  = Settings::social_year();
if ( (int) ( ( $co_year->end()->getTimestamp() - strtotime( $co_today ) ) / DAY_IN_SECONDS ) < 45 ) { // a fine anno le cinque settimane di prova cadrebbero nell'anno dopo: si prova nell'anno successivo
	$co_year = $co_year->next();
}
$co_base  = $co_year->start()->format( 'Y-m-d' ) > $co_today ? $co_year->start()->format( 'Y-m-d' ) : $co_today;
$co_sy    = $co_year->label();
$co_d1    = gmdate( 'Y-m-d', strtotime( $co_base . ' +1 day' ) );
$co_d2    = gmdate( 'Y-m-d', strtotime( $co_base . ' +35 days' ) );

// evento ricorrente: tutti i giovedì dalle 10 alle 18
$co_ev = $co_acts->create( array( 'name' => 'Bagno sonoro', 'social_year' => $co_sy, 'kind' => 'recurring', 'fee_cents' => 1500 ) );
$co_n  = $co_acts->add_dates( $co_ev, array( array( 'type' => 'weekly', 'days' => array( 4 ), 'from' => '10:00', 'to' => '18:00', 'start' => $co_d1, 'end' => $co_d2 ) ) );
$co_ss = $co_acts->sessions( $co_ev );
asem_ok( $co_n >= 4 && count( $co_ss ) === $co_n, 'cambio orario: l\'evento ha i suoi giovedì dalle 10 alle 18 (' . $co_n . ' date)' );
$co_mid = (string) $co_ss[2]['session_date']; // dal terzo giovedì
$co_p   = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Sara', 'last_name' => 'Sonora', 'email' => 'sara.sonora@example.com' ) );
Plugin::people()->set_membership( $co_p, Settings::membership_year()->label(), true );
$co_acts->book( (int) $co_ss[3]['id'], $co_p );

$co_res = $co_acts->change_sessions_time( $co_ev, $co_mid, 4, null, '12:30', '18:00' );
$co_after = $co_acts->sessions( $co_ev );
$co_ok    = true;
foreach ( $co_after as $s ) {
	$want  = (string) $s['session_date'] >= $co_mid ? '12:30' : '10:00';
	$co_ok = $co_ok && $want === substr( (string) $s['start_time'], 0, 5 ) && '18:00' === substr( (string) $s['end_time'], 0, 5 );
}
asem_ok( $co_ok && $co_n - 2 === $co_res['changed'], 'cambio orario: dal giorno scelto le date passano alle 12:30, quelle prima restano alle 10' );
asem_ok( 1 === count( $co_res['booked'] ) && in_array( 'Sara Sonora', $co_res['booked'][0]['names'], true ) && $co_acts->has_active_booking( (int) $co_ss[3]['id'], $co_p ), 'cambio orario: chi era prenotato resta prenotato e compare nell\'elenco da avvisare' );
asem_ok( null !== asem_throws( function () use ( $co_acts, $co_ev, $co_mid ) { $co_acts->change_sessions_time( $co_ev, $co_mid, 4, null, '18:00', '12:00' ); } ), 'cambio orario: la fine prima dell\'inizio non si accetta' );
asem_ok( null !== asem_throws( function () use ( $co_acts, $co_ev, $co_d2 ) { $co_acts->change_sessions_time( $co_ev, gmdate( 'Y-m-d', strtotime( $co_d2 . ' +1 day' ) ), 0, null, '09:00', '10:00' ); } ), 'cambio orario: senza date da quel giorno lo dice' );
$co_extra = $co_acts->add_dates( $co_ev, array( array( 'type' => 'single', 'date' => (string) $co_ss[4]['session_date'], 'from' => '20:00', 'to' => '21:00' ) ) );
asem_ok( 1 === $co_extra && null !== asem_throws( function () use ( $co_acts, $co_ev, $co_mid ) { $co_acts->change_sessions_time( $co_ev, $co_mid, 4, null, '12:00', '13:00' ); } ), 'cambio orario: con due date nello stesso giorno chiede quale orario cambiare' );
$co_r2 = $co_acts->change_sessions_time( $co_ev, $co_mid, 4, '20:00', '19:00', '20:30' );
asem_ok( 1 === $co_r2['changed'], 'cambio orario: «solo le date delle ore» cambia solo quelle' );
$co_h = asem_render( array( Admin\ActivitiesPage::class, 'render_detail' ), 'Cambia orario da un giorno in poi', array( 'id' => $co_ev ) );

// corso: il giovedì dalle 10 alle 18 diventa dalle 12:30 dal giorno scelto; prima resta com'era
$co_c   = $co_acts->create( array( 'name' => 'Corso sonoro', 'social_year' => $co_sy, 'kind' => 'course', 'fee_cents' => 3000, 'starts_on' => $co_base, 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 4, 'start' => '10:00', 'end' => '18:00' ) ) ) );
$co_acts->change_course_time( $co_c, 0, $co_mid, '12:30', '18:00' );
$co_w = ActivityService::slots( $co_acts->get( $co_c ) );
$co_old = array_values( array_filter( $co_w, function ( $w ) {
	return '10:00' === $w['start'];
} ) );
$co_new = array_values( array_filter( $co_w, function ( $w ) {
	return '12:30' === $w['start'];
} ) );
asem_ok( 2 === count( $co_w ) && 1 === count( $co_old ) && 1 === count( $co_new ) && gmdate( 'Y-m-d', strtotime( $co_mid . ' -1 day' ) ) === $co_old[0]['until'] && $co_mid === $co_new[0]['from'] && '18:00' === $co_new[0]['end'] && 4 === (int) $co_new[0]['day'], 'cambio orario corso: fino al giorno prima alle 10, dal giorno scelto alle 12:30' );
$co_dates = array_values( array_filter( \AssociazioneSemplice\Calendar::occurrences( $co_base, $co_d2 ), function ( $o ) use ( $co_c ) {
	return (int) $o['activity_id'] === $co_c;
} ) );
$co_cok   = true;
foreach ( $co_dates as $l ) {
	$co_cok = $co_cok && ( (string) $l['date'] >= $co_mid ? '12:30' : '10:00' ) === substr( (string) $l['start'], 0, 5 );
}
asem_ok( $co_dates && $co_cok, 'cambio orario corso: il calendario delle lezioni segue il nuovo orario solo dal giorno scelto' );
$co_acts->change_course_time( $co_c, 0, $co_base, '09:00', '17:00' );
$co_w2 = ActivityService::slots( $co_acts->get( $co_c ) );
asem_ok( 2 === count( $co_w2 ) && in_array( '09:00', array_column( $co_w2, 'start' ), true ), 'cambio orario corso: dal primo giorno cambia solo l\'orario, senza spezzare' );
$co_hc = asem_render( array( Admin\ActivitiesPage::class, 'render_detail' ), 'Cambia orario da un giorno in poi', array( 'id' => $co_c ) );
