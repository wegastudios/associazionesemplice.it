<?php
/**
 * Prima della prima lezione del mese (mese pagato non ancora cominciato): se l'importo a favore di una lezione annullata è già uscito (restituito
 * in denaro), cancellando l'iscrizione o eliminando il corso si restituisce solo il resto dell'incasso, mai la lezione due volte. Con «Annulla gli
 * incassi» l'incasso in parte già restituito non si annulla: si restituisce il resto. Segnalato dal giro del gestionale, 1/12/2026.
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
$rp_acts = Plugin::activities();
$rp_n    = 0;
$rp_man  = function () use ( &$rp_n ): int {
	$rp_n++;
	return (int) Plugin::people()->create( array( 'type' => 'ordinary', 'card_number' => '9841' . $rp_n, 'first_name' => 'Prima', 'last_name' => 'Lezione ' . $rp_n, 'birth_date' => '1985-01-01' ) );
};
$rp_lab    = Settings::social_year( '2031-05-13' )->label();
$rp_cash   = Plugin::ledger()->default_account_for( 'cash' );
$rp_course = function ( string $name ) use ( $rp_acts, $rp_lab ): int { // martedì: a maggio 2031 il 6, 13, 20 e 27
	return (int) $rp_acts->create( array( 'name' => $name, 'social_year' => $rp_lab, 'kind' => 'course', 'billing' => 'lessons', 'fee_cents' => 1000, 'starts_on' => '2031-05-01', 'lesson_slots' => array( array( 'type' => 'weekly', 'day' => 2, 'start' => '18:00', 'end' => '19:00' ) ) ) );
};
$rp_pay = function ( int $aid, int $pid ) use ( $rp_cash ) {
	Plugin::ledger()->record_receipt( array( 'date' => current_time( 'Y-m-d' ), 'account_id' => (int) $rp_cash['id'], 'method' => 'cash', 'person_id' => $pid, 'check_due' => true, 'lines' => array( array( 'category_id' => Plugin::ledger()->category_id_of_kind( 'activity_fee' ), 'amount_cents' => 4000, 'activity_id' => $aid, 'competence_month' => '2031-05' ) ) ) );
};
$rp_out = function ( int $pid ) use ( $wpdb ): int { // uscite (restituzioni) della persona, non annullate
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount_cents),0) FROM ' . Db::t( 'transactions' ) . " WHERE type = 'expense' AND voided_at IS NULL AND person_id = %d", $pid ) );
};
$rp_in = function ( int $pid ) use ( $wpdb ): int { // incassi della persona ancora validi
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount_cents),0) FROM ' . Db::t( 'transactions' ) . " WHERE type = 'income' AND voided_at IS NULL AND person_id = %d", $pid ) );
};
$rp_credit = function ( int $aid, int $pid ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'course_credits' ) . ' WHERE activity_id = %d AND person_id = %d', $aid, $pid ), ARRAY_A );
};

Db::$today_fake = '2031-05-02'; // prima della prima lezione di maggio (il 6): il mese pagato non è cominciato
$rp_a = $rp_course( 'Prima lezione, restituzione' );
$rp_p = $rp_man(); // «Restituisci»
$rp_q = $rp_man(); // «Annulla gli incassi»
foreach ( array( $rp_p, $rp_q ) as $rp_x ) {
	$rp_acts->enroll( $rp_a, $rp_x, '2031-05', '2031-05-01' );
	$rp_pay( $rp_a, $rp_x );
}
LessonExceptions::cancel( $rp_a, '2031-05-27' );
foreach ( array( $rp_p, $rp_q ) as $rp_x ) {
	CourseCredits::refund( (int) $rp_credit( $rp_a, $rp_x )['id'], $rp_a, (int) $rp_cash['id'], 'cash', current_time( 'Y-m-d' ) ); // la lezione annullata è già stata restituita (10,00)
}
asem_ok( 1000 === $rp_out( $rp_p ) && 1000 === $rp_out( $rp_q ), 'prima della prima lezione: la lezione annullata è già restituita' );
ActivityReset::delete_registration( $rp_a, $rp_p, 0, ActivityReset::REFUND );
asem_ok( 4000 === $rp_out( $rp_p ) && 4000 === $rp_in( $rp_p ), 'prima della prima lezione, «Restituisci»: si restituisce il resto (30,00), la lezione annullata non due volte (' . $rp_out( $rp_p ) . ')' );
ActivityReset::delete_registration( $rp_a, $rp_q, 0, ActivityReset::VOID );
asem_ok( 4000 === $rp_out( $rp_q ) && 4000 === $rp_in( $rp_q ), 'prima della prima lezione, «Annulla gli incassi»: l\'incasso in parte restituito resta e si restituisce il resto (' . $rp_in( $rp_q ) . ' / ' . $rp_out( $rp_q ) . ')' );

// lezione annullata ancora a favore (non restituita): si restituisce l'intero pagato e l'importo a favore si chiude con l'iscrizione
$rp_c = $rp_course( 'Prima lezione, favore aperto' );
$rp_o = $rp_man();
$rp_acts->enroll( $rp_c, $rp_o, '2031-05', '2031-05-01' );
$rp_pay( $rp_c, $rp_o );
LessonExceptions::cancel( $rp_c, '2031-05-27' );
$rp_oc = $rp_credit( $rp_c, $rp_o );
asem_ok( $rp_oc && 1000 === CourseCredits::available( (array) $rp_oc ) && 0 === $rp_out( $rp_o ), 'prima della prima lezione: la lezione annullata è a favore, non ancora restituita' );
ActivityReset::delete_registration( $rp_c, $rp_o, 0, ActivityReset::REFUND );
asem_ok( 4000 === $rp_out( $rp_o ) && null === $rp_credit( $rp_c, $rp_o ), 'prima della prima lezione, importo a favore aperto: restituito tutto il pagato (40,00), niente resta a favore (' . $rp_out( $rp_o ) . ')' );

// corso eliminato prima della prima lezione: stessa regola
$rp_b = $rp_course( 'Prima lezione, corso eliminato' );
$rp_r = $rp_man();
$rp_acts->enroll( $rp_b, $rp_r, '2031-05', '2031-05-01' );
$rp_pay( $rp_b, $rp_r );
LessonExceptions::cancel( $rp_b, '2031-05-27' );
CourseCredits::refund( (int) $rp_credit( $rp_b, $rp_r )['id'], $rp_b, (int) $rp_cash['id'], 'cash', current_time( 'Y-m-d' ) );
$rp_pre = ActivityReset::preview( $rp_b );
ActivityReset::delete( $rp_b, ActivityReset::REFUND );
asem_ok( 3000 === (int) $rp_pre['income_open']['cents'] && 4000 === $rp_out( $rp_r ), 'prima della prima lezione, corso eliminato: anteprima e restituzione al netto della lezione già restituita (' . (int) $rp_pre['income_open']['cents'] . ' / ' . $rp_out( $rp_r ) . ')' );
Db::$today_fake = '';
