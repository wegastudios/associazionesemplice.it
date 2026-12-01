<?php
/**
 * Moneta a fine anno sociale (decisione del titolare 1/12/2026): di partenza resta valida; se l'associazione la fa scadere, dalla prossima fine
 * d'anno (mai all'indietro) il saldo diventa una voce «Scaduti» nel libro, una volta sola, senza prima nota; una sola email un mese prima;
 * «Riattiva» con motivo, tutto o in parte, una volta sola, come moneta nuova senza incasso. Solo con le funzioni Pro.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\AssociazioneSemplice\CoinExpiry' ) || ! \AssociazioneSemplice\Edition::has( 'credits' ) ) {
	return;
}

use AssociazioneSemplice\CoinExpiry;
use AssociazioneSemplice\Credits;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$ce_y    = Settings::social_year();
$ce_in   = $ce_y->start()->modify( '+5 days' )->format( 'Y-m-d' );
$ce_next = $ce_y->end()->modify( '+1 day' )->format( 'Y-m-d' );
$ce_mk   = function ( string $first ): int {
	$id = (int) Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => 'Scadenza', 'email' => strtolower( $first ) . '.scadenza@example.com' ) );
	Plugin::people()->set_membership( $id, Settings::membership_year()->label(), true );
	return $id;
};
$ce_tx  = function () use ( $wpdb ): int {
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::t( 'transactions' ) );
};
$ce_mails = array();
$ce_trap  = function ( $r, $a ) use ( &$ce_mails ) {
	$ce_mails[] = $a;
	return true;
};
add_filter( 'pre_wp_mail', $ce_trap, 10, 2 );
delete_option( 'asem_' . CoinExpiry::FROM );
Settings::update( array( CoinExpiry::SETTING => 0 ) );

$ce_a = $ce_mk( 'Aldo' );
Credits::adjust( $ce_a, 30, 'prova della scadenza' );
asem_ok( ! CoinExpiry::on() && 30 === Credits::balance( $ce_a ), 'moneta scadenza: di partenza la moneta resta valida' );
asem_ok( 0 === CoinExpiry::expire( $ce_next ) && 30 === Credits::balance( $ce_a ), 'moneta scadenza: con la scelta spenta a fine anno non scade nulla' );

// accesa a metà anno: vale dalla prossima fine d'anno, non per gli anni già finiti
Db::$today_fake = $ce_in;
CoinExpiry::set( true );
asem_ok( CoinExpiry::on() && null === CoinExpiry::year_to_close( $ce_in ) && 0 === CoinExpiry::expire( $ce_in ), 'moneta scadenza: accesa a metà anno non fa scadere all\'indietro l\'anno passato' );

// avviso: una sola email per persona e anno, al socio con un saldo
$ce_warn = $ce_y->end()->modify( '-10 days' )->format( 'Y-m-d' );
Db::$today_fake = $ce_warn;
$ce_m0 = count( $ce_mails );
$ce_n1 = CoinExpiry::notify( $ce_warn );
$ce_ok = false;
foreach ( array_slice( $ce_mails, $ce_m0 ) as $ce_ml ) {
	$ce_ok = $ce_ok || ( 'aldo.scadenza@example.com' === ( is_array( $ce_ml['to'] ) ? $ce_ml['to'][0] : $ce_ml['to'] ) && false !== strpos( (string) $ce_ml['message'], 'scade alla fine dell\'anno sociale' ) );
}
Credits::adjust( $ce_a, 5, 'saldo cambiato dopo l\'avviso' );
asem_ok( $ce_n1 >= 1 && $ce_ok && 0 === CoinExpiry::notify( $ce_warn ) && 0 === CoinExpiry::notify( $ce_y->end()->format( 'Y-m-d' ) ), 'moneta scadenza: un mese prima una sola email, anche se poi il saldo cambia' );

// scadenza il primo giorno del nuovo anno sociale: voce «Scaduti», niente prima nota, una volta sola
Db::$today_fake = $ce_next;
$ce_t0 = $ce_tx();
for ( $ce_i = 0; $ce_i < 30 && ! get_option( 'asem_coin_expired_' . $ce_y->label() ); $ce_i++ ) {
	CoinExpiry::expire( $ce_next );
}
$ce_e = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'credit_entries' ) . ' WHERE person_id = %d AND kind = %s', $ce_a, CoinExpiry::KIND ), ARRAY_A );
asem_ok( 0 === Credits::balance( $ce_a ) && $ce_e && -35 === (int) $ce_e['delta'] && CoinExpiry::label( $ce_y ) === $ce_e['label'] && $ce_t0 === $ce_tx(), 'moneta scadenza: il saldo scade con la voce «Scaduti…», senza movimenti in prima nota' );
asem_ok( 0 === CoinExpiry::expire( $ce_next ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'credit_entries' ) . ' WHERE person_id = %d AND kind = %s', $ce_a, CoinExpiry::KIND ) ), 'moneta scadenza: una volta sola per persona e anno' );

// riattivazione: motivo obbligatorio, al massimo lo scaduto, una volta sola, senza incasso
$ce_eid = (int) $ce_e['id'];
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ce_eid ) { CoinExpiry::revive( $ce_eid, 10, '' ); } ), 'motivo' ), 'moneta scadenza: senza motivo non si riattiva' );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ce_eid ) { CoinExpiry::revive( $ce_eid, 36, 'troppo' ); } ), 'al massimo' ), 'moneta scadenza: non più di quanto è scaduto' );
$ce_t1 = $ce_tx();
CoinExpiry::revive( $ce_eid, 20, 'malattia documentata' );
asem_ok( 20 === Credits::balance( $ce_a ) && $ce_t1 === $ce_tx() && false !== strpos( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT label FROM ' . Db::t( 'credit_entries' ) . ' WHERE person_id = %d AND kind = %s', $ce_a, CoinExpiry::KIND_BACK ) ), 'malattia documentata' ), 'moneta scadenza: riattivati in parte, nel saldo come nuovi e senza incasso, con il motivo' );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ce_eid ) { CoinExpiry::revive( $ce_eid, 5, 'ancora' ); } ), 'già stata riattivata' ) && array() === CoinExpiry::revivable( $ce_a ), 'moneta scadenza: una scadenza si riattiva una volta sola' );
asem_ok( false !== strpos( \AssociazioneSemplice\CourseCoins::rules_draft(), 'scadono alla fine dell\'anno sociale' ) && false !== strpos( \AssociazioneSemplice\CourseCoins::rules_draft( array( 'expiry' => false ) ), 'non scadono' ), 'moneta scadenza: il regolamento di esempio segue la scelta' );
asem_ok( array( 'all' => array( \AssociazioneSemplice\EmployeeRules::FUNDS ) ) === \AssociazioneSemplice\EmployeeRules::action_need( 'asem_coin_revive' ), 'moneta scadenza: «Riattiva» è dell\'area Conti e fondi' );

// fondo dell'istruttore liquidato nel frattempo: la moneta riattivata va nel fondo aperto dello stesso referente e attività, o in uno nuovo
$ce_fund = function ( ?string $closed ) use ( $wpdb, $ce_a ): int {
	$wpdb->insert( Db::t( 'funds' ), array( 'name' => 'Rimborso prova scadenza', 'activity_id' => 999777, 'person_id' => $ce_a, 'created_at' => Db::now(), 'closed_at' => $closed ) );
	return (int) $wpdb->insert_id;
};
$ce_f1 = $ce_fund( Db::now() );
$wpdb->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $ce_f1, 'kind' => CoinExpiry::KIND, 'cents' => 0, 'coins' => 12, 'entry_date' => Db::today(), 'note' => CoinExpiry::label( $ce_y ), 'created_at' => Db::now() ) );
$ce_x1 = (int) $wpdb->insert_id;
CoinExpiry::revive_fund( $ce_x1, 12, 'fondo liquidato' );
$ce_nf = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT fund_id FROM ' . Db::t( 'fund_entries' ) . " WHERE kind = 'share' AND note LIKE %s", '%[scadenza ' . $ce_x1 . ']%' ) );
asem_ok( $ce_nf > 0 && $ce_nf !== $ce_f1 && null === $wpdb->get_var( $wpdb->prepare( 'SELECT closed_at FROM ' . Db::t( 'funds' ) . ' WHERE id = %d', $ce_nf ) ) && 999777 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT activity_id FROM ' . Db::t( 'funds' ) . ' WHERE id = %d', $ce_nf ) ), 'moneta scadenza: fondo liquidato, la moneta riattivata va in un fondo nuovo dello stesso referente e attività' );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ce_x1 ) { CoinExpiry::revive_fund( $ce_x1, 1, 'ancora' ); } ), 'già stata riattivata' ), 'moneta scadenza: anche nel fondo nuovo, una volta sola' );
$ce_f2 = $ce_fund( Db::now() );
$wpdb->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $ce_f2, 'kind' => CoinExpiry::KIND, 'cents' => 0, 'coins' => 5, 'entry_date' => Db::today(), 'note' => CoinExpiry::label( $ce_y ), 'created_at' => Db::now() ) );
$ce_x2 = (int) $wpdb->insert_id;
CoinExpiry::revive_fund( $ce_x2, 5, 'secondo fondo liquidato' );
asem_ok( $ce_nf === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT fund_id FROM ' . Db::t( 'fund_entries' ) . " WHERE kind = 'share' AND note LIKE %s", '%[scadenza ' . $ce_x2 . ']%' ) ), 'moneta scadenza: con un fondo aperto dello stesso referente e attività, la moneta va lì' );
Db::$today_fake = '';
Settings::update( array( CoinExpiry::SETTING => 0 ) );
delete_option( 'asem_' . CoinExpiry::FROM );
remove_filter( 'pre_wp_mail', $ce_trap, 10 );
