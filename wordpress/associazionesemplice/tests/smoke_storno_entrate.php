<?php
/**
 * Restituzione = storno dell'entrata (decisione del titolare 1/12/2026): l'uscita sta sulla voce dell'incasso, nel rendiconto si sottrae
 * dall'entrata (incasso netto, nessun costo in più), in prima nota resta un'uscita con «storno»; aggiornamento una tantum delle restituzioni
 * già registrate su «Restituzione quote» negli anni aperti, con la voce di prima nel registro. Si carica da smoke.php.
 */

use AssociazioneSemplice\ActivityReset;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\ReportService;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$st_led  = Plugin::ledger();
$st_cash = $st_led->default_account_for( 'cash' );
$st_fee  = $st_led->category_id_of_kind( 'activity_fee' );
$st_cost = $st_led->category_id_of_kind( 'activity_cost' );
$st_day  = Db::today();
$st_act  = (int) Plugin::activities()->create( array( 'name' => 'Corso storni', 'social_year' => Settings::social_year()->label(), 'kind' => 'course', 'fee_cents' => 3000 ) );
$st_p    = (int) Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Sara', 'last_name' => 'Storno', 'email' => 'sara.storno@example.com' ) );
list( $st_from, $st_to ) = \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::current() );
$st_rep = function () use ( $st_from, $st_to ): array {
	$r = ( new ReportService() )->period( $st_from, $st_to );
	return array( 'in' => (int) $r['total_income'], 'out' => (int) $r['total_expense'], 'res' => (int) $r['result'] );
};

$st_led->record_receipt( array( 'date' => $st_day, 'account_id' => (int) $st_cash['id'], 'method' => 'cash', 'person_id' => $st_p, 'lines' => array( array( 'category_id' => $st_fee, 'amount_cents' => 3000, 'activity_id' => $st_act ) ) ) );
$st_r0 = $st_rep();
asem_ok( null !== asem_throws( function () use ( $st_led, $st_cash, $st_fee, $st_day ) { $st_led->record_expense( array( 'date' => $st_day, 'account_id' => (int) $st_cash['id'], 'method' => 'cash', 'category_id' => $st_fee, 'amount_cents' => 100 ) ); } ), 'storno: un\'uscita su una voce d\'entrata si registra solo come storno' );
$st_tx = $st_led->record_expense( ActivityReset::reversal_args( $st_act, $st_p ) + array( 'date' => $st_day, 'account_id' => (int) $st_cash['id'], 'method' => 'cash', 'amount_cents' => 1000, 'activity_id' => $st_act, 'person_id' => $st_p, 'description' => 'Storno: prova' ) );
$st_r1 = $st_rep();
asem_ok( $st_fee === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT category_id FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $st_tx ) ), 'storno: l\'uscita sta sulla voce dell\'incasso restituito' );
asem_ok( $st_r1['in'] === $st_r0['in'] - 1000 && $st_r1['out'] === $st_r0['out'] && $st_r1['res'] === $st_r0['res'] - 1000, 'storno: nel rendiconto l\'entrata è al netto, le uscite non cambiano (' . wp_json_encode( array( $st_r0, $st_r1 ) ) . ')' );
asem_ok( ! empty( \AssociazioneSemplice\Statement::live( \AssociazioneSemplice\FiscalYears::current() )['net_of_reversals'] ), 'storno: il rendiconto dice che le entrate sono al netto degli storni' );
$st_pos  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'transactions' ) . ' WHERE tx_date BETWEEN %s AND %s AND ( tx_date > %s OR ( tx_date = %s AND id > %d ) )', $st_from, $st_to, $st_day, $st_day, $st_tx ) ); // la pagina della prima nota con il movimento
$st_html = asem_render( array( \AssociazioneSemplice\Admin\LedgerPage::class, 'render' ), 'Storno: prova', array( 'paged' => (string) ( intdiv( $st_pos, \AssociazioneSemplice\Admin\LedgerPage::PER_PAGE ) + 1 ) ) );
asem_ok( false !== strpos( $st_html, '<span class="description">storno</span>' ), 'storno: in prima nota la riga dice «storno»' );
$st_one = $st_led->record_expense( ActivityReset::reversal_args( $st_act, $st_p + 99999 ) + array( 'date' => $st_day, 'account_id' => (int) $st_cash['id'], 'method' => 'cash', 'amount_cents' => 100 ) );
asem_ok( $st_fee === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT category_id FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $st_one ) ), 'storno: senza un incasso della persona si usa «Contributo attività / corso»' );

// aggiornamento una tantum: le restituzioni già su «Restituzione quote» negli anni aperti
$st_oldcat = ActivityReset::refund_category_id();
$st_old1   = $st_led->record_expense( array( 'date' => $st_day, 'account_id' => (int) $st_cash['id'], 'method' => 'cash', 'category_id' => $st_oldcat, 'amount_cents' => 500, 'activity_id' => $st_act, 'person_id' => $st_p, 'description' => '[Evento eliminato: Corso storni] Restituzione di un incasso del ' . $st_day ) );
$st_old2   = $st_led->record_expense( array( 'date' => $st_day, 'account_id' => (int) $st_cash['id'], 'method' => 'cash', 'category_id' => $st_oldcat, 'amount_cents' => 200, 'description' => 'Restituzione senza attività' ) );
$st_before = $wpdb->get_row( $wpdb->prepare( 'SELECT amount_cents, tx_date, account_id, vat_rate FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $st_old1 ), ARRAY_A );
delete_option( ActivityReset::REVERSAL_MIGRATED );
delete_option( ActivityReset::REVERSAL_MIGRATED . '_cursor' );
for ( $st_i = 0; $st_i < 50 && ! get_option( ActivityReset::REVERSAL_MIGRATED ); $st_i++ ) {
	ActivityReset::migrate_refunds();
}
$st_m1 = $wpdb->get_row( $wpdb->prepare( 'SELECT category_id, description, amount_cents, tx_date, account_id, vat_rate FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $st_old1 ), ARRAY_A );
$st_m2 = $wpdb->get_row( $wpdb->prepare( 'SELECT category_id, description FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $st_old2 ), ARRAY_A );
asem_ok( $st_fee === (int) $st_m1['category_id'] && 0 === strpos( (string) $st_m1['description'], 'Storno: [Evento eliminato' ) && $st_before === array_intersect_key( $st_m1, $st_before ), 'storno: la restituzione già registrata passa alla voce dell\'incasso, con «Storno:»; importo, data, conto e IVA non cambiano' );
asem_ok( $st_fee === (int) $st_m2['category_id'] && 0 === strpos( (string) $st_m2['description'], 'Storno: ' ), 'storno: senza attività e persona, nel dubbio «Contributo attività / corso»' );
$st_rows = \AssociazioneSemplice\Audit::recent( 20, 'ledger.refund_to_reversal' );
$st_log  = wp_json_encode( $st_rows );
$st_has  = false;
foreach ( $st_rows as $st_r ) {
	$st_d   = isset( $st_r['details'] ) ? ( is_array( $st_r['details'] ) ? $st_r['details'] : json_decode( (string) $st_r['details'], true ) ) : null;
	$st_has = $st_has || ( is_array( $st_d ) && $st_oldcat === (int) ( $st_d['from_category'] ?? 0 ) && $st_fee === (int) ( $st_d['to_category'] ?? 0 ) );
}
asem_ok( $st_has && false === strpos( $st_log, 'Sara' ), 'storno: il registro tiene la voce di prima di ogni movimento, senza dati personali' );
asem_ok( 0 === ActivityReset::migrate_refunds() && isset( Plugin::jobs()['asem_migrate_refunds'] ), 'storno: l\'aggiornamento una tantum non riparte' );
unset( $st_cost );
