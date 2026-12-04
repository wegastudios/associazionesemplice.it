<?php
/**
 * Rimborsi spese dei volontari per competenza (sì del titolare, 4/12/2026): approvato, il rimborso è un'uscita dell'anno della spesa, sotto la
 * sua voce; il pagamento dopo non si conta di nuovo. Per cassa conta solo il pagamento. Solo con le funzioni Pro.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\AssociazioneSemplice\Refunds' ) || ! \AssociazioneSemplice\Edition::has( 'refunds' ) || ! method_exists( '\AssociazioneSemplice\Refunds', 'competence_adjust' ) ) {
	return;
}
if ( ! \AssociazioneSemplice\Edition::has( 'fiscal' ) ) { // base e Pro Contabile: i rimborsi spese contano al pagamento, per competenza solo nel Pro Fiscale
	asem_ok( \AssociazioneSemplice\ReportService::NO_ADJUST === \AssociazioneSemplice\Refunds::competence_adjust( \AssociazioneSemplice\ReportService::NO_ADJUST, '2000-01-01', '2099-12-31' ), 'base: nessuna rettifica di competenza per i rimborsi spese' );
	return;
}

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\RefundRules;
use AssociazioneSemplice\Refunds;

wp_set_current_user( 1 );
$rc_rep  = Plugin::reports();
$rc_day  = \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::current() )[0]; // primo giorno dell'anno fiscale in corso
$rc_tod  = Db::today();
$rc_cat  = (string) Db::db()->get_var( "SELECT name FROM " . Db::t( 'categories' ) . " WHERE kind = 'member_reimbursement' AND deleted_at IS NULL ORDER BY id LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- tabella interna
$rc_line = function ( array $rep ) use ( $rc_cat ) {
	foreach ( $rep['expenses'] as $l ) {
		if ( $l['name'] === $rc_cat ) {
			return (int) $l['cents'];
		}
	}
	return 0;
};
$rc_p    = (int) Plugin::people()->create( array( 'type' => 'volunteer', 'first_name' => 'Rocco', 'last_name' => 'Competenza', 'email' => 'rocco.competenza@example.com' ) );
$rc_cash = Plugin::ledger()->default_account_for( 'cash' );

$rc_c0 = $rc_line( $rc_rep->period( $rc_day, $rc_day ) );
$rc_k0 = $rc_line( $rc_rep->period( $rc_day, $rc_day, true ) );
$rc_id = Refunds::request( $rc_p, array( 'kind' => RefundRules::SELFCERT, 'expense_date' => $rc_day, 'description' => 'Parcheggio per competenza', 'amount' => '7,00' ) );
asem_ok( $rc_line( $rc_rep->period( $rc_day, $rc_day ) ) === $rc_c0, 'rimborso solo richiesto: non è ancora un\'uscita' );
Refunds::approve( $rc_id );
asem_ok( $rc_line( $rc_rep->period( $rc_day, $rc_day ) ) === $rc_c0 + 700 && $rc_line( $rc_rep->period( $rc_day, $rc_day, true ) ) === $rc_k0, 'approvato: per competenza è un\'uscita del giorno della spesa, sotto la sua voce; per cassa ancora no' );
list( $rc_from, $rc_to ) = \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::current() );
$rc_comp = $rc_rep->period( $rc_from, $rc_to );
$rc_cash0 = $rc_rep->period( $rc_from, $rc_to, true );
$rc_tx   = Refunds::pay( $rc_id, (int) $rc_cash['id'], $rc_tod );
$rc_comp2 = $rc_rep->period( $rc_from, $rc_to );
$rc_cash2 = $rc_rep->period( $rc_from, $rc_to, true );
asem_ok( $rc_tx > 0 && $rc_comp2['total_expense'] === $rc_comp['total_expense'] && $rc_cash2['total_expense'] === $rc_cash0['total_expense'] + 700, 'pagato: per competenza non si conta di nuovo, per cassa è un\'uscita del giorno del pagamento' );
if ( $rc_day !== $rc_tod ) {
	asem_ok( $rc_line( $rc_rep->period( $rc_day, $rc_day ) ) === $rc_c0 + 700 && $rc_line( $rc_rep->period( $rc_tod, $rc_tod, true ) ) >= 700, 'pagato dopo: per competenza resta nel giorno della spesa, per cassa nel giorno del pagamento' );
}
asem_ok( $rc_rep->period_result( $rc_from, $rc_to ) === $rc_comp2['result'], 'risultato veloce: comprende i rimborsi per competenza' );
if ( class_exists( '\AssociazioneSemplice\BalanceWatch' ) ) {
	asem_ok( \AssociazioneSemplice\BalanceWatch::totals( $rc_from, $rc_to )['result'] === $rc_comp2['result'], 'vigilanza di bilancio: conta i rimborsi per competenza come il rendiconto' );
}
if ( method_exists( $rc_rep, 'reconciliation' ) ) { // raccordo in due righe, come chiesto dal Fiscale (4/12/2026)
	$rc_sum = function ( array $rc ) {
		return $rc['cash'] + array_sum( array_column( $rc['lines'], 'cents' ) );
	};
	$rc_rc = $rc_rep->reconciliation( $rc_from, $rc_to );
	asem_ok( $rc_sum( $rc_rc ) === $rc_rc['accrual'], 'raccordo dell\'anno: dalla cassa, riga per riga, si arriva al risultato per competenza' );
	if ( $rc_day !== $rc_tod ) {
		$rc_rt  = $rc_rep->reconciliation( $rc_tod, $rc_tod );
		$rc_lab = array_column( $rc_rt['lines'], 'cents', 'label' );
		asem_ok( ( $rc_lab['più i rimborsi spese pagati nell\'anno ma di competenza di anni precedenti'] ?? 0 ) >= 700 && $rc_sum( $rc_rt ) === $rc_rt['accrual'], 'raccordo del giorno del pagamento: il rimborso di competenza di prima ha la sua riga e i conti tornano' );
	}
}
Plugin::ledger()->void( $rc_tx, 'prova competenza' );
asem_ok( RefundRules::APPROVED === Refunds::get( $rc_id )['status'] && $rc_rep->period( $rc_from, $rc_to )['total_expense'] === $rc_comp['total_expense'], 'pagamento annullato: torna da pagare e per competenza resta l\'uscita dell\'anno della spesa' );
