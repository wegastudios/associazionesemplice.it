<?php
/**
 * Corsi a lezioni: lezione annullata in un mese già fissato. Esce dal dovuto; chi aveva pagato ha l'importo a favore, che si scala dal rinnovo, si
 * restituisce o si chiude scaduto; il recupero concordato la lascia dovuta. Quota dell'istruttore: ripresa all'annullamento, rimessa allo scalo.
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\CourseCredits;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\LessonExceptions;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$cf_acts = Plugin::activities();
$cf_n    = 0;
$cf_man  = function ( string $email = '' ) use ( &$cf_n ): int {
	$cf_n++;
	return (int) Plugin::people()->create( array( 'type' => 'ordinary', 'card_number' => '55' . $cf_n, 'first_name' => 'Favore', 'last_name' => 'Persona ' . $cf_n, 'email' => $email, 'birth_date' => '1985-01-01' ) );
};
$cf_lab  = Settings::social_year( '2031-05-13' )->label();
$cf_ins  = (int) Plugin::people()->create( array( 'type' => 'volunteer', 'first_name' => 'Istruttrice', 'last_name' => 'Favore', 'email' => 'istruttrice.favore@example.com' ) ); // referente: solo un volontario
$cf_c    = (int) $cf_acts->create( array( 'name' => 'Martedì, lezioni annullate', 'social_year' => $cf_lab, 'kind' => 'course', 'billing' => 'lessons', 'fee_cents' => 1000, 'instructor_person_id' => $cf_ins, 'fund_mode' => 'percent', 'fund_value' => 5000, 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 2, 'start' => '18:00', 'end' => '19:00' ) ) ) );
$cf_cash = Plugin::ledger()->default_account_for( 'cash' );
$cf_pay  = function ( int $pid, string $month, int $cents ) use ( $cf_cash, $cf_c ) {
	Plugin::ledger()->record_receipt( array( 'date' => current_time( 'Y-m-d' ), 'account_id' => (int) $cf_cash['id'], 'method' => 'cash', 'person_id' => $pid, 'check_due' => true, 'lines' => array( array( 'category_id' => Plugin::ledger()->category_id_of_kind( 'activity_fee' ), 'amount_cents' => $cents, 'activity_id' => $cf_c, 'competence_month' => $month ) ) ) );
};
$cf_left = function ( int $pid, string $m ) use ( $cf_acts, $cf_c ): int {
	return (int) $cf_acts->enrollment_left( $cf_c, $pid, $m );
};
$cf_fund = function () use ( $cf_c ): int {
	$id = Plugin::funds()->instructor_fund_id( $cf_c );
	$f  = $id ? Plugin::funds()->get( $id ) : null;
	return $f ? (int) $f['balance'] : 0;
};
$cf_mails = array();
$cf_hook  = function ( $r, $atts ) use ( &$cf_mails ) {
	$cf_mails[] = wp_json_encode( $atts['to'] ) . ' ' . $atts['subject'] . ' ' . $atts['message'];
	return true;
};
add_filter( 'pre_wp_mail', $cf_hook, 1, 2 );
$cf_rem = Settings::get( 'reminders_enabled' );
Settings::update( array( 'reminders_enabled' => 1 ) );

// ---------- Maggio 2031 (martedì 6, 13, 20, 27): chi ha pagato e chi no ----------
Db::$today_fake = '2031-05-02';
$cf_p = $cf_man( 'favore.pagato@example.com' );
$cf_q = $cf_man( 'favore.nonpagato@example.com' );
foreach ( array( $cf_p, $cf_q ) as $cf_x ) {
	$cf_acts->enroll( $cf_c, $cf_x, '2031-05', '2031-05-01' );
}
$cf_pay( $cf_p, '2031-05', 4000 );
$cf_f0 = $cf_fund();
asem_ok( 2000 === $cf_f0, 'importo a favore: la quota dell\'istruttore è accantonata sull\'incasso (' . $cf_f0 . ')' );
LessonExceptions::cancel( $cf_c, '2031-05-13' );
asem_ok( 2 === count( CourseCredits::of_activity( $cf_c ) ), 'importo a favore: una riga per ogni iscritto per cui la lezione contava' );
asem_ok( 0 === $cf_left( $cf_p, '2031-05' ) && 3000 === $cf_left( $cf_q, '2031-05' ), 'importo a favore: la lezione esce dal dovuto del mese, per chi ha pagato e per chi no' );
asem_ok( 1500 === $cf_fund(), 'importo a favore: la quota dell\'istruttore su quella lezione torna all\'associazione, solo per chi aveva pagato' );
$cf_got = implode( "\n", $cf_mails );
asem_ok( false !== strpos( $cf_got, 'favore.pagato' ) && false !== strpos( $cf_got, '10,00' ) && false === strpos( $cf_got, 'favore.nonpagato' ), 'importo a favore: avviso a chi aveva pagato, con importo e scadenza; a chi non aveva pagato no' );
$cf_pr = null;
foreach ( CourseCredits::of_activity( $cf_c ) as $cf_r ) {
	if ( (int) $cf_r['person_id'] === $cf_p ) {
		$cf_pr = $cf_r;
	}
}
asem_ok( $cf_pr && 1000 === CourseCredits::available( $cf_pr ), 'importo a favore: 10,00 a favore di chi aveva pagato' );

// ---------- Si scala dal rinnovo; dopo, la lezione non si rimette ----------
asem_ok( 3000 === $cf_left( $cf_p, '2031-06' ) && 4000 === $cf_left( $cf_q, '2031-06' ), 'importo a favore: il mese dopo si paga meno di quanto a favore' );
$cf_pay( $cf_p, '2031-06', 3000 );
asem_ok( 0 === $cf_left( $cf_p, '2031-06' ) && 0 === CourseCredits::available( $cf_pr ) && 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credit_uses' ) ), 'importo a favore: con l\'incasso del rinnovo lo scalo resta scritto' );
asem_ok( 1500 + 3000 * 0.5 + 500 === (float) $cf_fund(), 'importo a favore: allo scalo la quota torna all\'istruttore (' . $cf_fund() . ')' );
asem_ok( '' !== (string) asem_throws( function () use ( $cf_c ) { LessonExceptions::restore( $cf_c, '2031-05-13' ); } ), 'importo a favore: scalato, la lezione non si rimette in calendario' );

// ---------- Recupero concordato, tolto; restituzione; chi non ha pagato non ha nulla da restituire ----------
LessonExceptions::cancel( $cf_c, '2031-05-20' );
$cf_r2 = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d AND person_id = %d AND lesson_date = %s', $cf_c, $cf_p, '2031-05-20' ), ARRAY_A );
$cf_fa = $cf_fund();
CourseCredits::set_makeup( (int) $cf_r2['id'], $cf_c, '2031-05-27' );
asem_ok( 0 === CourseCredits::available( $cf_r2 ) && $cf_fa + 500 === $cf_fund(), 'importo a favore: con il recupero la lezione resta dovuta e la quota torna all\'istruttore' );
asem_ok( '' !== (string) asem_throws( function () use ( $cf_r2, $cf_c ) { CourseCredits::set_makeup( (int) $cf_r2['id'], $cf_c, '2031-05-28' ); } ), 'importo a favore: il recupero va in un giorno con lezione' );
CourseCredits::set_makeup( (int) $cf_r2['id'], $cf_c, '' );
asem_ok( 1000 === CourseCredits::available( $cf_r2 ) && $cf_fa === $cf_fund(), 'importo a favore: recupero saltato, torna l\'importo a favore e la quota si riprende una volta sola' );
$cf_bal = function () use ( $cf_cash ): int {
	return (int) Plugin::ledger()->expected_balance( (int) $cf_cash['id'], '2099-12-31' );
};
$cf_b0 = $cf_bal();
$cf_fy = \AssociazioneSemplice\FiscalYears::year_of( '2031-05-20' );
\AssociazioneSemplice\FiscalYears::ensure( $cf_fy );
$wpdb->update( Db::t( 'fiscal_years' ), array( 'status' => 'closed' ), array( 'year' => $cf_fy ) );
\AssociazioneSemplice\RequestMemo::forget();
wp_cache_flush();
$cf_lock = (string) asem_throws( function () use ( $cf_r2, $cf_c, $cf_cash ) { CourseCredits::refund( (int) $cf_r2['id'], $cf_c, (int) $cf_cash['id'], '', '2031-05-21' ); } );
$wpdb->update( Db::t( 'fiscal_years' ), array( 'status' => 'open' ), array( 'year' => $cf_fy ) );
\AssociazioneSemplice\RequestMemo::forget();
wp_cache_flush();
asem_ok( '' !== $cf_lock && 1000 === CourseCredits::available( $cf_r2 ) && $cf_b0 === $cf_bal(), 'importo a favore: in un anno fiscale chiuso non si restituisce e non cambia nulla' );
asem_ok( 1000 === CourseCredits::refund( (int) $cf_r2['id'], $cf_c, (int) $cf_cash['id'], '', '2031-05-21' ) && 0 === CourseCredits::available( $cf_r2 ) && $cf_b0 - 1000 === $cf_bal(), 'importo a favore: restituito, l\'uscita entra in prima nota e il saldo del conto scende di 10,00' );
asem_ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'transactions' ) . " WHERE type = 'expense' AND activity_id = %d AND person_id = %d AND amount_cents = 1000 AND tx_date = '2031-05-21'", $cf_c, $cf_p ) ), 'importo a favore: una sola uscita, con il corso, la persona e la data' );
$cf_q2 = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d AND person_id = %d AND lesson_date = %s', $cf_c, $cf_q, '2031-05-20' ), ARRAY_A );
asem_ok( '' !== (string) asem_throws( function () use ( $cf_q2, $cf_c, $cf_cash ) { CourseCredits::refund( (int) $cf_q2['id'], $cf_c, (int) $cf_cash['id'], '', '2031-05-21' ); } ) && 2000 === $cf_left( $cf_q, '2031-05' ) && $cf_b0 - 1000 === $cf_bal(), 'importo a favore: chi non aveva pagato deve meno, ma non ha nulla da restituire' );
// permessi: un dipendente senza Incassi non restituisce
$cf_emp = (int) wp_insert_user( array( 'user_login' => 'dipendente.favore', 'user_email' => 'dipendente.favore@example.com', 'user_pass' => wp_generate_password(), 'role' => Plugin::ROLE_EMPLOYEE ) );
\AssociazioneSemplice\Employees::set_denied( $cf_emp, array( 'collect' ) );
$cf_cr = new \ReflectionMethod( \AssociazioneSemplice\Admin\Actions::class, 'course_credit' );
$cf_cr->setAccessible( true );
wp_set_current_user( $cf_emp );
$cf_den = (string) asem_throws( function () use ( $cf_cr, $cf_q2, $cf_c, $cf_cash ) { $cf_cr->invoke( null, array( 'activity_id' => $cf_c, 'credit_id' => (int) $cf_q2['id'], 'mode' => 'refunded', 'account_id' => (int) $cf_cash['id'], 'refund_date' => '2031-05-21' ) ); } );
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $cf_emp );
asem_ok( '' !== $cf_den && false === strpos( $cf_den, 'niente a favore' ), 'importo a favore: senza il permesso Incassi la restituzione si rifiuta (' . $cf_den . ')' );
// ospite (non socio): l'importo scade l'ultimo giorno dell'anno fiscale della lezione, senza proroghe; il socio resta alla fine del primo mese dopo
$cf_fm = function ( int $m ): callable {
	return function () use ( $m ) {
		return $m;
	};
};
$cf_jan = $cf_fm( 1 );
add_filter( 'asem_fiscal_start_month', $cf_jan, 99 );
asem_ok( '2031-12-31' === CourseCredits::expires_on_guest( '2031-05-20' ) && '2032-01-31' === CourseCredits::expires_on( '2031-05-20' ), 'importo a favore: anno fiscale solare, lezione di maggio: l\'ospite fino al 31/12, il socio fino al 31/01' );
remove_filter( 'asem_fiscal_start_month', $cf_jan, 99 );
$cf_sep = $cf_fm( 9 );
add_filter( 'asem_fiscal_start_month', $cf_sep, 99 );
asem_ok( '2031-08-31' === CourseCredits::expires_on_guest( '2031-05-20' ) && '2032-08-31' === CourseCredits::expires_on_guest( '2031-09-02' ) && '2031-09-30' === CourseCredits::expires_on( '2031-05-20' ), 'importo a favore: anno fiscale da settembre, lezione di maggio: l\'ospite fino al 31/08, il socio fino al 30/09' );
remove_filter( 'asem_fiscal_start_month', $cf_sep, 99 );
$cf_g = (int) Plugin::people()->create( array( 'type' => 'guest', 'host_person_id' => $cf_p, 'first_name' => 'Ospite', 'last_name' => 'Favore', 'phone' => '333 4440077', 'email' => 'ospite.favore@example.com' ) );
$cf_acts->enroll( $cf_c, $cf_g, '2031-06', '2031-06-01' );
$cf_pay( $cf_g, '2031-06', 4000 );
$cf_mails = array();
LessonExceptions::cancel( $cf_c, '2031-06-17' );
$cf_gr = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d AND person_id = %d', $cf_c, $cf_g ), ARRAY_A );
$cf_ge = CourseCredits::expires_for( $cf_gr );
asem_ok( $cf_gr && \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::year_of( '2031-06-17' ) )[1] === $cf_ge && 1000 === CourseCredits::available( $cf_gr ), 'importo a favore: per un ospite vale fino alla fine dell\'anno fiscale della lezione (' . $cf_ge . ')' );
$cf_gm = implode( "\n", array_filter( $cf_mails, function ( $m ) { return false !== strpos( $m, 'ospite.favore' ); } ) );
asem_ok( false !== strpos( $cf_gm, 'Lezione annullata' ) && false !== strpos( $cf_gm, 'vale fino al ' . ( new \DateTimeImmutable( $cf_ge ) )->format( 'd/m/Y' ) ), 'importo a favore: l\'email della lezione annullata dice anche all\'ospite fino a quando vale' );
// ospite senza email: gli avvisi vanno al socio che lo ospita
$cf_h  = (int) $cf_acts->create( array( 'name' => 'Martedì sera, ospiti', 'social_year' => $cf_lab, 'kind' => 'course', 'billing' => 'lessons', 'fee_cents' => 1000, 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 2, 'start' => '20:00', 'end' => '21:00' ) ) ) );
$cf_g2 = (int) Plugin::people()->create( array( 'type' => 'guest', 'host_person_id' => $cf_p, 'first_name' => 'Ospite', 'last_name' => 'Senzamail', 'phone' => '333 4440078' ) );
$cf_acts->enroll( $cf_h, $cf_g2, '2031-06', '2031-06-01' );
Plugin::ledger()->record_receipt( array( 'date' => current_time( 'Y-m-d' ), 'account_id' => (int) $cf_cash['id'], 'method' => 'cash', 'person_id' => $cf_g2, 'check_due' => true, 'lines' => array( array( 'category_id' => Plugin::ledger()->category_id_of_kind( 'activity_fee' ), 'amount_cents' => 4000, 'activity_id' => $cf_h, 'competence_month' => '2031-06' ) ) ) );
$cf_mails = array();
LessonExceptions::cancel( $cf_h, '2031-06-10' );
$cf_g2r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d AND person_id = %d', $cf_h, $cf_g2 ), ARRAY_A );
$cf_hm  = implode( "\n", array_filter( $cf_mails, function ( $m ) { return false !== strpos( $m, 'favore.pagato' ); } ) );
asem_ok( $cf_g2r && 1000 === CourseCredits::available( $cf_g2r ) && false !== strpos( $cf_hm, 'a favore di Ospite Senzamail' ), 'importo a favore: ospite senza email, l\'avviso della lezione annullata va al socio che lo ospita' );
Db::$today_fake = gmdate( 'Y-m-d', strtotime( $cf_ge . ' -20 days' ) );
$cf_mails = array();
$cf_nn    = CourseCredits::expiry_notices( Db::today(), true );
$cf_to    = function ( string $who, string $needle ) use ( &$cf_mails ): bool {
	foreach ( $cf_mails as $m ) {
		if ( false !== strpos( $m, $who ) && false !== strpos( $m, $needle ) ) {
			return true;
		}
	}
	return false;
};
asem_ok( $cf_nn >= 2 && $cf_to( 'ospite.favore', 'Importo a favore in scadenza' ) && $cf_to( 'ospite.favore', 'hai 10,00' ), 'importo a favore: l\'ospite riceve l\'avviso prima della scadenza (' . $cf_nn . ')' );
asem_ok( $cf_to( 'favore.pagato', 'a favore di Ospite Senzamail fino al' ), 'importo a favore: per l\'ospite senza email l\'avviso di scadenza va al socio che lo ospita' );
Db::$today_fake = '2031-05-02';

// ---------- Scadenza: fine del primo mese dell'anno fiscale dopo; si chiude dalla Bacheca ----------
$cf_s = $cf_man();
$cf_acts->enroll( $cf_c, $cf_s, '2031-05', '2031-05-01' );
$cf_pay( $cf_s, '2031-05', 2000 ); // il 13 e il 20 sono già tolti: due lezioni
LessonExceptions::cancel( $cf_c, '2031-05-27' );
$cf_sr = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d AND person_id = %d AND lesson_date = %s', $cf_c, $cf_s, '2031-05-27' ), ARRAY_A );
$cf_exp = CourseCredits::expires_on( '2031-05-27' );
asem_ok( $cf_sr && 1000 === CourseCredits::available( $cf_sr ) && substr( $cf_exp, 0, 4 ) === (string) ( \AssociazioneSemplice\FiscalYears::year_of( '2031-05-27' ) + 1 ), 'importo a favore: vale fino al ' . $cf_exp );
asem_ok( '' !== (string) asem_throws( function () use ( $cf_sr, $cf_c ) { CourseCredits::close( (int) $cf_sr['id'], $cf_c, 'expired' ); } ), 'importo a favore: prima della scadenza non si chiude come scaduto' );
Db::$today_fake = gmdate( 'Y-m-d', strtotime( $cf_exp . ' -10 days' ) );
$cf_mails = array();
\AssociazioneSemplice\Reminders::run( Db::today() );
asem_ok( false !== strpos( implode( "\n", $cf_mails ), 'in scadenza' ) || '' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT email FROM ' . Db::t( 'people' ) . ' WHERE id = %d', $cf_s ) ), 'importo a favore: avviso prima della scadenza (se c\'è un indirizzo)' );
Db::$today_fake = gmdate( 'Y-m-d', strtotime( $cf_exp . ' +1 day' ) );
$cf_list = CourseCredits::expired_open();
asem_ok( 1 === count( array_filter( $cf_list, function ( $r ) use ( $cf_s ) { return (int) $r['person_id'] === $cf_s; } ) ), 'importo a favore: scaduto, è nell\'elenco da chiudere' );
asem_ok( 1 === count( array_filter( $cf_list, function ( $r ) use ( $cf_g ) { return (int) $r['person_id'] === $cf_g; } ) ) && 1 === count( array_filter( $cf_list, function ( $r ) use ( $cf_g2 ) { return (int) $r['person_id'] === $cf_g2; } ) ) && ! $cf_to( 'ospite.favore', 'in scadenza' ), 'importo a favore: gli importi degli ospiti, scaduti con l\'anno fiscale della lezione, sono tra gli scaduti da chiudere; nessun avviso dopo la scadenza' );
// riga vecchia di un anno fiscale già chiuso: compare tra gli scaduti e si chiude dalla Bacheca, la prima nota non cambia e l'anno resta chiuso
$cf_gy = \AssociazioneSemplice\FiscalYears::year_of( '2031-06-17' );
\AssociazioneSemplice\FiscalYears::ensure( $cf_gy );
$wpdb->update( Db::t( 'fiscal_years' ), array( 'status' => 'closed' ), array( 'year' => $cf_gy ) );
\AssociazioneSemplice\RequestMemo::forget();
wp_cache_flush();
$cf_tx0 = (string) wp_json_encode( $wpdb->get_row( 'SELECT COUNT(*) n, SUM(amount_cents) s FROM ' . Db::t( 'transactions' ), ARRAY_A ) );
asem_render( array( \AssociazioneSemplice\Admin\DashboardPage::class, 'render' ), 'Importi a favore scaduti da chiudere' );
$cf_x = new \ReflectionMethod( \AssociazioneSemplice\Admin\Actions::class, 'course_credits_expire' );
$cf_x->setAccessible( true );
asem_ok( '' !== (string) asem_throws( function () use ( $cf_x ) { $cf_x->invoke( null, array() ); } ), 'importo a favore: senza la conferma non si chiude' );
$cf_x->invoke( null, array( 'confirm' => 1 ) );
$cf_closed = 'closed' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Db::t( 'fiscal_years' ) . ' WHERE year = %d', $cf_gy ) );
$wpdb->update( Db::t( 'fiscal_years' ), array( 'status' => 'open' ), array( 'year' => $cf_gy ) );
\AssociazioneSemplice\RequestMemo::forget();
wp_cache_flush();
asem_ok( array() === CourseCredits::expired_open() && 0 === $cf_left( $cf_s, '2031-05' ) && $cf_closed && $cf_tx0 === (string) wp_json_encode( $wpdb->get_row( 'SELECT COUNT(*) n, SUM(amount_cents) s FROM ' . Db::t( 'transactions' ), ARRAY_A ) ), 'importo a favore: chiusi come contributo per le attività anche con l\'anno fiscale chiuso: il mese risulta pagato, la prima nota non cambia' );
asem_ok( 0 === CourseCredits::available( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE id = %d', (int) $cf_gr['id'] ), ARRAY_A ) ) && 1000 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT expired_cents FROM ' . Db::t( 'course_credits' ) . ' WHERE id = %d', (int) $cf_gr['id'] ) ), 'importo a favore: la riga dell\'ospite è segnata scaduta (10,00), nient\'altro' );

// ---------- Mesi non fissati, chiusura dell'anno, dati scaricati, iscrizione cancellata ----------
Db::$today_fake = '2031-05-02';
$cf_d = (int) $cf_acts->create( array( 'name' => 'Martedì, mese non fissato', 'social_year' => $cf_lab, 'kind' => 'course', 'billing' => 'lessons', 'fee_cents' => 1000, 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 2, 'start' => '18:00', 'end' => '19:00' ) ) ) );
$cf_dp = $cf_man();
$cf_acts->enroll( $cf_d, $cf_dp, '2031-08' );
LessonExceptions::cancel( $cf_d, '2031-08-05' ); // agosto non è ancora fissato: nessuno ha pagato e non è iniziato
asem_ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d', $cf_d ) ) && 3000 === (int) $cf_acts->enrollment_left( $cf_d, $cf_dp, '2031-08' ), 'importo a favore: in un mese non ancora fissato la lezione esce da sola dal conteggio, nessuna riga' );
ob_start();
\AssociazioneSemplice\YearEndCheck::close_form( 2031 );
ob_get_clean();
asem_ok( false !== strpos( (string) wp_json_encode( \AssociazioneSemplice\Privacy::export( $cf_p ), JSON_UNESCAPED_UNICODE ), 'lezioni annullate' ) || isset( \AssociazioneSemplice\Privacy::export( $cf_p )['lezioni_annullate'] ), 'importo a favore: nei dati scaricati' );
asem_render( array( \AssociazioneSemplice\Admin\ActivitiesPage::class, 'render_detail' ), 'Lezioni annullate', array( 'id' => $cf_c ) );
// iscrizione cancellata: rifiutata se una scrittura del fondo è in un anno fiscale chiuso
$wpdb->update( Db::t( 'fiscal_years' ), array( 'status' => 'closed' ), array( 'year' => $cf_fy ) );
\AssociazioneSemplice\RequestMemo::forget();
wp_cache_flush();
$cf_pc = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credits' ) . ' WHERE person_id = %d', $cf_p ) );
$cf_dl = (string) asem_throws( function () use ( $cf_c, $cf_p ) { CourseCredits::registration_deleted( $cf_c, $cf_p ); } );
$wpdb->update( Db::t( 'fiscal_years' ), array( 'status' => 'open' ), array( 'year' => $cf_fy ) );
\AssociazioneSemplice\RequestMemo::forget();
wp_cache_flush();
asem_ok( '' !== $cf_dl && $cf_pc === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credits' ) . ' WHERE person_id = %d', $cf_p ) ), 'importo a favore: con scritture del fondo in un anno chiuso le righe non si cancellano' );
$cf_fb = $cf_fund();
CourseCredits::registration_deleted( $cf_c, $cf_q );
asem_ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credits' ) . ' WHERE person_id = %d', $cf_q ) ) && $cf_fb === $cf_fund(), 'importo a favore: con l\'iscrizione cancellata le righe vanno via; chi non aveva pagato non aveva toccato il fondo' );
foreach ( array( 'asem_course_credits', 'asem_course_credit_uses' ) as $cf_t ) {
	asem_ok( in_array( $cf_t, \AssociazioneSemplice\Backup::tables(), true ) && in_array( $cf_t, \AssociazioneSemplice\Reset::tables( \AssociazioneSemplice\Reset::DATA ), true ), 'importo a favore: ' . $cf_t . ' nella copia e nell\'azzeramento' );
}
Db::$today_fake = '';
Settings::update( array( 'reminders_enabled' => $cf_rem ) );
remove_filter( 'pre_wp_mail', $cf_hook, 1 );
