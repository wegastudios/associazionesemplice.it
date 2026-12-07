<?php
/**
 * Eventi a turni (richiesta del titolare, 4/12/2026: bagno sonoro, ogni giovedì dalle 10 alle 18, incontri da mezz'ora):
 * le date si dividono in turni; «un turno = una prenotazione» (persona o gruppo) oppure «posti per turno»; cambio orario con i turni;
 * promemoria e calendario con il turno della persona.
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\PublicEvents;
use AssociazioneSemplice\Schedule;
use AssociazioneSemplice\Settings;

$tu_acts  = Plugin::activities();
$tu_today = Db::today();
$tu_year  = Settings::social_year();
if ( (int) ( ( $tu_year->end()->getTimestamp() - strtotime( $tu_today ) ) / DAY_IN_SECONDS ) < 45 ) { // a fine anno le settimane di prova cadrebbero nell'anno dopo
	$tu_year = $tu_year->next();
}
$tu_base = $tu_year->start()->format( 'Y-m-d' ) > $tu_today ? $tu_year->start()->format( 'Y-m-d' ) : $tu_today;
$tu_sy   = $tu_year->label();
$tu_d1   = gmdate( 'Y-m-d', strtotime( $tu_base . ' +1 day' ) );
$tu_d2   = gmdate( 'Y-m-d', strtotime( $tu_base . ' +21 days' ) );

// divisione in turni
$tu_split = Schedule::split( array( array( 'date' => '2030-01-03', 'start' => '10:00', 'end' => '18:00' ) ), 30 );
asem_ok( 16 === count( $tu_split ) && '10:00' === $tu_split[0]['start'] && '10:30' === $tu_split[0]['end'] && '17:30' === $tu_split[15]['start'] && '18:00' === $tu_split[15]['end'], 'turni: un giovedì 10–18 a mezz\'ora sono 16 turni' );
asem_ok( 2 === count( Schedule::split( array( array( 'date' => '2030-01-03', 'start' => '10:00', 'end' => '11:15' ) ), 30 ) ), 'turni: l\'ultimo pezzo più corto di un turno non si crea' );
asem_ok( null !== asem_throws( function () {
	Schedule::split( array( array( 'date' => '2030-01-03', 'start' => '10:00', 'end' => null ) ), 30 );
} ), 'turni: senza ora di fine non si divide' );

// evento «un turno = una prenotazione»
$tu_ev = $tu_acts->create( array( 'name' => 'Bagno sonoro a turni', 'social_year' => $tu_sy, 'kind' => 'recurring', 'fee_cents' => 1500, 'slot_minutes' => 30, 'slot_mode' => 'single' ) );
$tu_a  = $tu_acts->get( $tu_ev );
asem_ok( 30 === (int) $tu_a['slot_minutes'] && 'single' === $tu_a['slot_mode'], 'turni: l\'evento ricorrente ricorda durata e modalità' );
$tu_n  = $tu_acts->add_dates( $tu_ev, array( array( 'type' => 'weekly', 'days' => array( 4 ), 'from' => '10:00', 'to' => '18:00', 'start' => $tu_d1, 'end' => $tu_d2 ) ) );
$tu_ss = $tu_acts->sessions( $tu_ev );
asem_ok( $tu_n >= 32 && 0 === $tu_n % 16 && count( $tu_ss ) === $tu_n, 'turni: ogni giovedì diventa 16 turni (' . $tu_n . ' in tutto)' );
$tu_one = $tu_acts->create( array( 'name' => 'Evento senza turni', 'social_year' => $tu_sy, 'kind' => 'event', 'slot_minutes' => 30, 'session' => array( 'session_date' => $tu_d1, 'start_time' => '10:00' ) ) );
asem_ok( 0 === (int) $tu_acts->get( $tu_one )['slot_minutes'], 'turni: solo per gli eventi ricorrenti' );

$tu_p1 = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Tina', 'last_name' => 'Turno', 'email' => 'tina.turno@example.com' ) );
$tu_p2 = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Ugo', 'last_name' => 'Turno', 'email' => 'ugo.turno@example.com' ) );
foreach ( array( $tu_p1, $tu_p2 ) as $tu_pid ) {
	Plugin::people()->set_membership( $tu_pid, Settings::membership_year()->label(), true );
}
$tu_s0 = (int) $tu_ss[0]['id'];
$tu_acts->book( $tu_s0, $tu_p1 );
asem_ok( $tu_acts->slot_taken( $tu_a, $tu_s0 ), 'turni: prenotato da una persona, il turno è occupato' );
asem_ok( \AssociazioneSemplice\ActivityService::SLOT_TAKEN === asem_throws( function () use ( $tu_acts, $tu_s0, $tu_p2 ) {
	$tu_acts->book( $tu_s0, $tu_p2 );
} ), 'turni: un\'altra persona non può prenotare lo stesso turno' );
$tu_acts->book( (int) $tu_ss[1]['id'], $tu_p2 );
asem_ok( $tu_acts->slot_taken( $tu_a, (int) $tu_ss[1]['id'] ) && ! $tu_acts->slot_taken( $tu_a, (int) $tu_ss[2]['id'] ), 'turni: il turno dopo si prenota, quello ancora dopo resta libero' );
$tu_acts->book( (int) $tu_ss[2]['id'], $tu_p1, array( 'slot_group' => true ) );
$tu_acts->book( (int) $tu_ss[2]['id'], $tu_p2, array( 'slot_group' => true ) );
asem_ok( 2 === (int) Db::db()->get_var( Db::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'bookings' ) . " WHERE session_id = %d AND status = 'booked'", (int) $tu_ss[2]['id'] ) ), 'turni: un gruppo prenotato insieme occupa lo stesso turno' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabella interna

// pagina pubblica: turni raggruppati per giorno, liberi e occupati
$tu_html = \AssociazioneSemplice\Frontend\Views::event_booking( $tu_a );
asem_ok( false !== strpos( $tu_html, 'asemf-day' ) && false !== strpos( $tu_html, 'Turno occupato' ) && false !== strpos( $tu_html, 'Turno libero' ) && false !== strpos( $tu_html, '10:00–10:30' ), 'turni: la pagina dell\'evento mostra i giorni con i turni liberi e occupati' );

// calendario: chi ha prenotato vede solo i suoi turni, gli altri un appuntamento per giorno
$tu_up   = $tu_acts->upcoming_sessions( 200, $tu_ev );
$tu_mine = PublicEvents::ics_sessions( $tu_a, $tu_up, $tu_p2 );
$tu_days = PublicEvents::ics_sessions( $tu_a, $tu_up, 0 );
asem_ok( 2 === count( $tu_mine ) && count( $tu_days ) === count( array_unique( array_column( $tu_up, 'session_date' ) ) ) && '10:00' === substr( (string) $tu_days[0]['start_time'], 0, 5 ) && '18:00' === substr( (string) $tu_days[0]['end_time'], 0, 5 ), 'turni: nel calendario i propri turni, oppure un appuntamento per giorno dalle 10 alle 18' );

// cambio orario: i turni con prenotazioni fuori dal nuovo orario fermano tutto
$tu_first = (string) $tu_ss[0]['session_date'];
$tu_msg = asem_throws( function () use ( $tu_acts, $tu_ev, $tu_first ) {
	$tu_acts->change_sessions_time( $tu_ev, $tu_first, 4, null, '12:30', '18:00' );
} );
asem_ok( null !== $tu_msg && false !== strpos( $tu_msg, 'Tina Turno' ) && false !== strpos( $tu_msg, 'Ugo Turno' ), 'turni: cambio orario bloccato dai turni prenotati fuori dal nuovo orario, con chi spostare' );
$tu_second = (string) $tu_ss[16]['session_date']; // dal secondo giovedì: nessuna prenotazione
$tu_res    = $tu_acts->change_sessions_time( $tu_ev, $tu_second, 4, null, '12:30', '18:00' );
$tu_live   = array_values( array_filter( $tu_acts->sessions( $tu_ev ), function ( $s ) use ( $tu_second ) {
	return empty( $s['cancelled_at'] ) && (string) $s['session_date'] === $tu_second;
} ) );
asem_ok( 11 === count( $tu_live ) && '12:30' === substr( (string) $tu_live[0]['start_time'], 0, 5 ) && $tu_res['changed'] > 0, 'turni: dal giorno scelto 11 turni dalle 12:30 alle 18, quelli prima si tolgono' );
$tu_first_live = array_filter( $tu_acts->sessions( $tu_ev ), function ( $s ) use ( $tu_first ) {
	return empty( $s['cancelled_at'] ) && (string) $s['session_date'] === $tu_first;
} );
asem_ok( 16 === count( $tu_first_live ), 'turni: il primo giovedì, prima del giorno scelto, resta com\'era' );

// «posti per turno»: come le date di oggi, con i posti del turno
$tu_ev2 = $tu_acts->create( array( 'name' => 'Laboratorio a turni', 'social_year' => $tu_sy, 'kind' => 'recurring', 'slot_minutes' => 60, 'slot_mode' => 'seats' ) );
$tu_acts->add_dates( $tu_ev2, array( array( 'type' => 'weekly', 'days' => array( 4 ), 'from' => '10:00', 'to' => '12:00', 'start' => $tu_d1, 'end' => $tu_d2 ) ), null, 2 );
$tu_ss2 = $tu_acts->sessions( $tu_ev2 );
$tu_acts->book( (int) $tu_ss2[0]['id'], $tu_p1 );
$tu_acts->book( (int) $tu_ss2[0]['id'], $tu_p2 );
asem_ok( 2 === (int) $tu_ss2[0]['capacity'] && ! $tu_acts->slot_taken( $tu_acts->get( $tu_ev2 ), (int) $tu_ss2[0]['id'] ), 'turni a posti: due persone nello stesso turno da due posti' );

// date intere create prima di dividere l'evento in turni (segnalazione del titolare, 4/12/2026): il cambio orario cambia solo l'orario,
// le prenotazioni dentro il nuovo orario non lo bloccano e i giorni liberi cambiano anche loro
$tu_ev3 = $tu_acts->create( array( 'name' => 'Bagno sonoro a date intere', 'social_year' => $tu_sy, 'kind' => 'recurring' ) );
$tu_acts->add_dates( $tu_ev3, array( array( 'type' => 'weekly', 'days' => array( 4 ), 'from' => '10:00', 'to' => '18:30', 'start' => $tu_d1, 'end' => $tu_d2 ) ), null, 10 );
Db::db()->update( Db::t( 'activities' ), array( 'slot_minutes' => 30, 'slot_mode' => 'seats' ), array( 'id' => $tu_ev3 ) ); // phpcs:ignore -- turni accesi dopo aver creato le date
$tu_ss3 = $tu_acts->sessions( $tu_ev3 );
$tu_acts->book( (int) $tu_ss3[0]['id'], $tu_p1 );
$tu_res3 = $tu_acts->change_sessions_time( $tu_ev3, (string) $tu_ss3[0]['session_date'], 4, null, '12:30', '18:30' );
$tu_ss3b = array_values( array_filter( $tu_acts->sessions( $tu_ev3 ), function ( $s ) {
	return empty( $s['cancelled_at'] );
} ) );
asem_ok( count( $tu_ss3b ) === count( $tu_ss3 ) && $tu_res3['changed'] === count( $tu_ss3 ) && 0 === count( array_filter( $tu_ss3b, function ( $s ) {
	return '12:30' !== substr( (string) $s['start_time'], 0, 5 ) || '18:30' !== substr( (string) $s['end_time'], 0, 5 );
} ) ), 'turni: le date intere cambiano orario e restano intere, anche quelle con prenotati' );
asem_ok( (int) $tu_ss3b[0]['id'] === (int) $tu_ss3[0]['id'] && 1 === count( $tu_res3['booked'] ) && in_array( 'Tina Turno', $tu_res3['booked'][0]['names'], true ), 'turni: la prenotazione segue la data e la persona è nell\'elenco da avvisare' );

// «Dividi in turni le date future» (scelta del titolare, 7/12/2026): le date intere senza prenotazioni si dividono, quelle con prenotazioni restano
$tu_h3 = asem_render( array( \AssociazioneSemplice\Admin\ActivitiesPage::class, 'render_detail' ), 'Dividi in turni le date future', array( 'id' => $tu_ev3 ) );
asem_ok( false !== strpos( $tu_h3, 'asem_split_future_dates' ), 'turni: nella scheda dell\'evento c\'è il pulsante «Dividi in turni le date future»' );
$tu_sp = $tu_acts->split_future_dates( $tu_ev3 );
$tu_ss4 = array_values( array_filter( $tu_acts->sessions( $tu_ev3 ), function ( $s ) {
	return empty( $s['cancelled_at'] );
} ) );
asem_ok( count( $tu_ss3 ) - 1 === $tu_sp['split'] && 12 * $tu_sp['split'] === $tu_sp['slots'] && 1 + $tu_sp['slots'] === count( $tu_ss4 ), 'turni: ogni data libera dalle 12:30 alle 18:30 diventa 12 turni da 30 minuti' );
asem_ok( 1 === count( $tu_sp['kept'] ) && in_array( 'Tina Turno', $tu_sp['kept'][0]['names'], true ) && in_array( (int) $tu_ss3[0]['id'], array_map( 'intval', array_column( $tu_ss4, 'id' ) ), true ), 'turni: la data con prenotazioni resta intera e si elenca' );
asem_ok( 10 === (int) $tu_ss4[1]['capacity'] && '12:30' === substr( (string) $tu_ss4[1]['start_time'], 0, 5 ) && '13:00' === substr( (string) $tu_ss4[1]['end_time'], 0, 5 ), 'turni: i turni nuovi hanno i posti della data' );
asem_ok( null !== asem_throws( function () use ( $tu_acts, $tu_ev2 ) {
	$tu_acts->split_future_dates( $tu_ev2 );
} ), 'turni: un evento già a turni non ha date da dividere e lo dice' );
