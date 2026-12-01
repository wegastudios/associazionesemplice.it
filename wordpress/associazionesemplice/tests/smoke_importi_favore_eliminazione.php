<?php
/**
 * Corso a lezioni eliminato: gli importi a favore (lezioni annullate in mesi già pagati, parte non goduta dei mesi cominciati) si restituiscono con
 * qualunque scelta sulle somme, anche con «Annulla gli incassi». Niente due volte: importo già restituito dalla segreteria, già scalato da un rinnovo,
 * iscrizione già cancellata.
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\ActivityReset;
use AssociazioneSemplice\CourseCredits;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\LessonExceptions;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$ie_acts = Plugin::activities();
$ie_n    = 0;
$ie_man  = function () use ( &$ie_n ): int {
	$ie_n++;
	return (int) Plugin::people()->create( array( 'type' => 'ordinary', 'card_number' => '9731' . $ie_n, 'first_name' => 'Elimina', 'last_name' => 'Favore ' . $ie_n, 'birth_date' => '1985-01-01' ) );
};
$ie_lab    = Settings::social_year( '2031-05-13' )->label();
$ie_cash   = Plugin::ledger()->default_account_for( 'cash' );
$ie_course = function ( string $name ) use ( $ie_acts, $ie_lab ): int { // martedì: a maggio 2031 il 6, 13, 20 e 27; a giugno il 3, 10, 17 e 24
	return (int) $ie_acts->create( array( 'name' => $name, 'social_year' => $ie_lab, 'kind' => 'course', 'billing' => 'lessons', 'fee_cents' => 1000, 'starts_on' => '2031-05-01', 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 2, 'start' => '18:00', 'end' => '19:00' ) ) ) );
};
$ie_pay = function ( int $aid, int $pid, string $month, int $cents ) use ( $ie_cash ) {
	Plugin::ledger()->record_receipt( array( 'date' => current_time( 'Y-m-d' ), 'account_id' => (int) $ie_cash['id'], 'method' => 'cash', 'person_id' => $pid, 'check_due' => true, 'lines' => array( array( 'category_id' => Plugin::ledger()->category_id_of_kind( 'activity_fee' ), 'amount_cents' => $cents, 'activity_id' => $aid, 'competence_month' => $month ) ) ) );
};
$ie_bal = function () use ( $ie_cash ): int {
	return (int) Plugin::ledger()->expected_balance( (int) $ie_cash['id'], '2099-12-31' );
};
$ie_credit = function ( int $aid, int $pid ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d AND person_id = %d', $aid, $pid ), ARRAY_A );
};
$ie_back = function ( string $name, int $pid ) use ( $wpdb ): int { // restituzioni registrate dall'eliminazione, attive
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount_cents),0) FROM ' . Db::t( 'transactions' ) . " WHERE type = 'expense' AND voided_at IS NULL AND person_id = %d AND description LIKE %s", $pid, $wpdb->esc_like( 'Storno: [Evento eliminato: ' . $name . '] Restituzione di un incasso' ) . '%' ) ); // non la restituzione fatta prima dalla segreteria
};
$ie_kept = function ( string $name, int $pid, string $month ) use ( $wpdb ): int { // incassi del mese rimasti in prima nota, non annullati
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount_cents),0) FROM ' . Db::t( 'transactions' ) . " WHERE type = 'income' AND voided_at IS NULL AND person_id = %d AND competence_month = %s AND description LIKE %s", $pid, $month, $wpdb->esc_like( '[Evento eliminato: ' . $name . ']' ) . '%' ) );
};

// ---------- «Annulla gli incassi»: maggio pagato, lezione del 27 annullata, corso eliminato il 28 ----------
Db::$today_fake = '2031-05-02';
$ie_an = 'Favore eliminato annullando';
$ie_a  = $ie_course( $ie_an );
$ie_p  = $ie_man(); // importo a favore aperto: si restituisce
$ie_p2 = $ie_man(); // importo a favore già restituito dalla segreteria: niente
$ie_p3 = $ie_man(); // importo a favore scalato da giugno, mese non cominciato e annullato: si restituisce
$ie_r  = $ie_man(); // iscrizione già cancellata: niente
foreach ( array( $ie_p, $ie_p2, $ie_p3, $ie_r ) as $ie_x ) {
	$ie_acts->enroll( $ie_a, $ie_x, '2031-05', '2031-05-01' );
	$ie_pay( $ie_a, $ie_x, '2031-05', 4000 );
}
LessonExceptions::cancel( $ie_a, '2031-05-27' );
asem_ok( 1000 === CourseCredits::available( (array) $ie_credit( $ie_a, $ie_p ) ) && 1000 === CourseCredits::available( (array) $ie_credit( $ie_a, $ie_p2 ) ), 'eliminazione con importi a favore: 10,00 a favore di chi aveva pagato maggio' );
CourseCredits::refund( (int) $ie_credit( $ie_a, $ie_p2 )['id'], $ie_a, (int) $ie_cash['id'], 'cash', current_time( 'Y-m-d' ) );
$ie_pay( $ie_a, $ie_p3, '2031-06', 3000 );
asem_ok( 0 === CourseCredits::available( (array) $ie_credit( $ie_a, $ie_p3 ) ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credit_uses' ) . ' u JOIN ' . Db::t( 'course_credits' ) . ' c ON c.id = u.credit_id WHERE c.activity_id = %d', $ie_a ) ), 'eliminazione con importi a favore: per una persona l\'importo è già scalato da giugno' );
Db::$today_fake = '2031-05-28'; // le lezioni del 6, 13 e 20 sono tenute: maggio è fruito, giugno no
$ie_rr = ActivityReset::delete_registration( $ie_a, $ie_r, 0, ActivityReset::REFUND );
asem_ok( 0 === (int) $ie_rr['refunds'] && 1 === (int) $ie_rr['kept_count'], 'eliminazione con importi a favore: iscrizione cancellata, maggio resta (importo a favore da restituire a mano: ' . (int) $ie_rr['credit_cents'] . ')' );

$ie_pre = ActivityReset::preview( $ie_a );
asem_ok( 2 === (int) $ie_pre['income_partial']['count'] && 2000 === (int) $ie_pre['income_partial']['cents'] && 1 === (int) $ie_pre['income_void']['count'] && 3000 === (int) $ie_pre['income_void']['cents'], 'eliminazione con importi a favore: l\'anteprima conta 20,00 a favore e 30,00 di giugno da annullare (' . wp_json_encode( array( $ie_pre['income_partial'], $ie_pre['income_void']['cents'] ) ) . ')' );
$_GET = array( 'id' => (string) $ie_a );
ob_start();
\AssociazioneSemplice\Admin\DeleteActivityPage::render();
$ie_pg1 = (string) ob_get_clean();
$_GET = array( 'id' => (string) $ie_a, 'step' => '2', 'mode' => 'void' );
ob_start();
\AssociazioneSemplice\Admin\DeleteActivityPage::render();
$ie_pg2 = (string) ob_get_clean();
$_GET = array( 'id' => (string) $ie_a, 'step' => '2', 'mode' => 'refund' );
ob_start();
\AssociazioneSemplice\Admin\DeleteActivityPage::render();
$ie_pg3 = (string) ob_get_clean();
$_GET = array();
asem_ok( false !== strpos( $ie_pg1, 'Importi a favore: 20,00 €' ) && false !== strpos( $ie_pg1, 'con qualunque scelta sulle somme' ) && false !== strpos( $ie_pg1, 'tranne quella degli importi a favore (20,00 €)' ), 'eliminazione con importi a favore: il primo passaggio dice che si restituiscono con tutte e due le scelte, con l\'importo' );
asem_ok( false !== strpos( $ie_pg2, 'Gli importi a favore si restituiscono comunque.' ) && false !== strpos( $ie_pg2, 'Per 2 incassi di mesi già cominciati' ) && false !== strpos( $ie_pg2, '20,00 € in tutto' ) && false !== strpos( $ie_pg2, 'ANNULLATI' ) && false !== strpos( $ie_pg2, 'Il saldo dei conti scende di 50,00 €' ), 'eliminazione con importi a favore: con «Annulla» il riepilogo mostra la restituzione degli importi a favore' );
asem_ok( false !== strpos( $ie_pg3, 'Di queste restituzioni, 20,00 € sono importi a favore' ), 'eliminazione con importi a favore: con «Restituisci» il riepilogo indica la parte a favore' );

$ie_b0  = $ie_bal();
$ie_res = ActivityReset::delete( $ie_a, ActivityReset::VOID );
asem_ok( null === $ie_acts->get( $ie_a ) && 2 === (int) $ie_res['refunds'] && 2000 === (int) $ie_res['favor_cents'] && 2000 === (int) $ie_res['refund_cents'] && 1 === (int) $ie_res['voided'], 'eliminazione con «Annulla»: due restituzioni di importi a favore e giugno annullato (' . wp_json_encode( $ie_res ) . ')' );
asem_ok( 1000 === $ie_back( $ie_an, $ie_p ) && 4000 === $ie_kept( $ie_an, $ie_p, '2031-05' ), 'eliminazione con «Annulla»: l\'uscita di restituzione è uguale all\'importo a favore e l\'incasso di maggio resta' );
asem_ok( 1000 === $ie_back( $ie_an, $ie_p3 ) && 0 === $ie_kept( $ie_an, $ie_p3, '2031-06' ), 'eliminazione con «Annulla»: importo scalato da un mese non cominciato, si restituisce e giugno si annulla' );
asem_ok( 0 === $ie_back( $ie_an, $ie_p2 ) && 0 === $ie_back( $ie_an, $ie_r ), 'eliminazione con «Annulla»: niente due volte (già restituito dalla segreteria, iscrizione già cancellata)' );
asem_ok( $ie_bal() === $ie_b0 - 2000 - 3000, 'eliminazione con «Annulla»: il saldo scende delle restituzioni e dell\'incasso annullato' );
asem_ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d', $ie_a ) ), 'eliminazione con «Annulla»: le righe degli importi a favore se ne vanno con il corso' );
$ie_log = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT details FROM ' . Db::t( 'audit_log' ) . " WHERE action = 'activity.deleted' AND object_id = %d ORDER BY id DESC LIMIT 1", $ie_a ) ), true );
asem_ok( is_array( $ie_log ) && 2000 === (int) $ie_log['favor_cents'] && 1000 === (int) ( $ie_log['favor'][ $ie_p ] ?? 0 ), 'eliminazione con «Annulla»: il registro azioni riporta gli importi a favore restituiti, per persona' );

// ---------- «Restituisci»: stesso caso, stesso importo ----------
Db::$today_fake = '2031-05-02';
$ie_cn = 'Favore eliminato restituendo';
$ie_c  = $ie_course( $ie_cn );
$ie_q  = $ie_man();
$ie_acts->enroll( $ie_c, $ie_q, '2031-05', '2031-05-01' );
$ie_pay( $ie_c, $ie_q, '2031-05', 4000 );
LessonExceptions::cancel( $ie_c, '2031-05-27' );
Db::$today_fake = '2031-05-28';
$ie_b1  = $ie_bal();
$ie_rf  = ActivityReset::delete( $ie_c, ActivityReset::REFUND );
asem_ok( 1 === (int) $ie_rf['refunds'] && 1000 === $ie_back( $ie_cn, $ie_q ) && 4000 === $ie_kept( $ie_cn, $ie_q, '2031-05' ) && 3000 === (int) $ie_rf['kept_cents'] && $ie_bal() === $ie_b1 - 1000, 'eliminazione con «Restituisci»: come prima, si restituisce l\'importo a favore e maggio resta (' . wp_json_encode( $ie_rf ) . ')' );
// La lezione annullata è già un importo a favore: non si conta una seconda volta come «lezione non tenuta». Con la lezione del 20 ancora da tenere
// si restituiscono 20,00 (lezione del 20 + importo a favore del 27), non 30,00.
Db::$today_fake = '2031-05-02';
$ie_dn = 'Favore senza doppioni';
$ie_d  = $ie_course( $ie_dn );
$ie_dq = $ie_man();
$ie_acts->enroll( $ie_d, $ie_dq, '2031-05', '2031-05-01' );
$ie_pay( $ie_d, $ie_dq, '2031-05', 4000 );
LessonExceptions::cancel( $ie_d, '2031-05-27' );
Db::$today_fake = '2031-05-14';
$ie_dv = ActivityReset::delete( $ie_d, ActivityReset::VOID );
asem_ok( 2000 === $ie_back( $ie_dn, $ie_dq ) && 2000 === (int) $ie_dv['favor_cents'], 'eliminazione a metà mese: lezione non tenuta e importo a favore insieme una volta sola (20,00 e non 30,00: ' . $ie_back( $ie_dn, $ie_dq ) . ')' );
// Corso a mese (in proporzione): la lezione annullata non diventa importo a favore e non si conta tra quelle non tenute; si rende la lezione del 20
Db::$today_fake = '2031-05-02';
$ie_mn = 'Favore corso a mese';
$ie_m  = (int) $ie_acts->create( array( 'name' => $ie_mn, 'social_year' => $ie_lab, 'kind' => 'course', 'billing' => 'monthly', 'fee_cents' => 4000, 'starts_on' => '2031-05-01', 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 2, 'start' => '18:00', 'end' => '19:00' ) ) ) );
$ie_mq = $ie_man();
$ie_acts->enroll( $ie_m, $ie_mq, '2031-05', '2031-05-01' );
$ie_pay( $ie_m, $ie_mq, '2031-05', 4000 );
LessonExceptions::cancel( $ie_m, '2031-05-27' );
Db::$today_fake = '2031-05-14';
ActivityReset::delete( $ie_m, ActivityReset::VOID );
asem_ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d', $ie_m ) ) && (int) round( 4000 / 3 ) === $ie_back( $ie_mn, $ie_mq ), 'corso a mese eliminato a metà mese: si rende 1 lezione su 3 (la annullata non conta due volte: ' . $ie_back( $ie_mn, $ie_mq ) . ')' );
Db::$today_fake = '';

// ---------- Incasso senza importo (cassa per più persone dell'area soci) su un corso a lezioni: il dovuto del mese, non una lezione ----------
$ie_month = Settings::social_year()->clamp( substr( current_time( 'Y-m-d' ), 0, 7 ) ); // lo stesso mese che usa la cassa
$ie_k     = (int) $ie_acts->create( array( 'name' => 'Favore cassa senza importo', 'social_year' => Settings::social_year()->label(), 'kind' => 'course', 'billing' => 'lessons', 'fee_cents' => 1000, 'guest_fee_cents' => 1500, 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 2, 'start' => '18:00', 'end' => '19:00' ) ) ) );
$ie_ka    = $ie_acts->get( $ie_k );
$ie_kd    = \AssociazioneSemplice\CourseMonths::fix( $ie_ka, $ie_month, 'read' );
$ie_std   = \AssociazioneSemplice\Frontend\Actions::standard_cents( 'course', $ie_k, null );
$ie_rest  = count( array_filter( $ie_kd, function ( $d ) { return (string) $d >= Db::today(); } ) ); // chi entra oggi paga le lezioni del mese da oggi
asem_ok( count( $ie_kd ) >= 4 && 1500 * $ie_rest === $ie_std, 'cassa senza importo, nuovo ospite su un corso a lezioni: le lezioni del mese da oggi (' . $ie_std . ' per ' . $ie_rest . ' lezioni su ' . count( $ie_kd ) . '), non il prezzo di una lezione' );
$ie_kp = $ie_man();
$ie_acts->enroll( $ie_k, $ie_kp, $ie_month, $ie_month . '-01' );
$ie_full = \AssociazioneSemplice\Frontend\Actions::standard_cents( 'course', $ie_k, Plugin::people()->get( $ie_kp ) );
Db::$today_fake = $ie_month . '-01';
LessonExceptions::cancel( $ie_k, (string) end( $ie_kd ) ); // l'ultima lezione del mese è annullata: esce dal dovuto
Db::$today_fake = '';
$ie_net = \AssociazioneSemplice\Frontend\Actions::standard_cents( 'course', $ie_k, Plugin::people()->get( $ie_kp ) );
asem_ok( 1000 * count( $ie_kd ) === $ie_full && $ie_full - 1000 === $ie_net && $ie_net === (int) $ie_acts->enrollment_left( $ie_k, $ie_kp, $ie_month ), 'cassa senza importo, iscritto a un corso a lezioni: il dovuto del mese al netto della lezione annullata (' . $ie_full . ' → ' . $ie_net . ')' );
$ie_pay( $ie_k, $ie_kp, $ie_month, $ie_net );
asem_ok( 0 === \AssociazioneSemplice\Frontend\Actions::standard_cents( 'course', $ie_k, Plugin::people()->get( $ie_kp ) ), 'cassa senza importo: mese già pagato, non propone di pagarlo di nuovo' );
ActivityReset::delete( $ie_k, ActivityReset::REFUND );
