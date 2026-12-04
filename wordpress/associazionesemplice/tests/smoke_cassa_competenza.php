<?php
/**
 * Due viste dalla stessa prima nota (decisione del titolare, 4/12/2026): rendiconto per competenza (la gestione) e rendiconto per cassa pura
 * (fac simile del Mod. D per il commercialista), con la riga di quadratura; opzione «gestione per cassa pura».
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

$cc_rep   = Plugin::reports();
$cc_funds = Plugin::funds();
$cc_today = Db::today();
list( $cc_from, $cc_to ) = \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::current() );
Settings::update( array( 'cash_basis' => 0 ) );

// un fondo con 500 accantonati oggi e 200 pagati: per competenza conta l'accantonamento, per cassa il pagamento
$cc_fund = $cc_funds->create( 'Fondo cassa e competenza', 500, null, $cc_today );
$cc_cash = Plugin::ledger()->default_account_for( 'cash' );
$cc_comp = $cc_rep->period( $cc_from, $cc_to );
$cc_pure = $cc_rep->period( $cc_from, $cc_to, true );
asem_ok( 'competenza' === $cc_comp['basis'] && 'cassa' === $cc_pure['basis'], 'due viste: di partenza per competenza, a richiesta per cassa' );
asem_ok( ! in_array( 'Accantonamenti per rimborsi (fondi)', array_column( $cc_pure['expenses'], 'name' ), true ) && in_array( 'Accantonamenti per rimborsi (fondi)', array_column( $cc_comp['expenses'], 'name' ), true ), 'per cassa niente accantonamenti, per competenza sì' );
asem_ok( 0 === $cc_pure['fund_accrued'] && $cc_comp['fund_accrued'] >= 500, 'per cassa gli accantonamenti valgono zero' );

// quadratura: cassa − competenza = accantonato − liberato + parte in più − rimborsi già accantonati pagati nel periodo
$cc_paid = 0;
foreach ( $cc_funds->payout_transactions() as $cc_tx => $cc_c ) {
	$cc_d = (string) Db::db()->get_var( Db::db()->prepare( 'SELECT tx_date FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d AND voided_at IS NULL', $cc_tx ) );
	if ( '' !== $cc_d && $cc_d >= $cc_from && $cc_d <= $cc_to ) {
		$cc_paid += (int) Db::db()->get_var( Db::db()->prepare( 'SELECT amount_cents FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', $cc_tx ) );
	}
}
$cc_var = $cc_funds->accrued_in( $cc_from, $cc_to ) - $cc_funds->released_in( $cc_from, $cc_to ) + $cc_funds->payout_excess_in( $cc_from, $cc_to ) - $cc_paid + $cc_rep->adjust_cents( $cc_from, $cc_to, $cc_rep->competence_adjust( $cc_from, $cc_to ) ); // più i rimborsi spese approvati per competenza (Pro)
asem_ok( $cc_comp['cash_result'] === $cc_pure['result'] && $cc_comp['difference'] === $cc_pure['result'] - $cc_comp['result'] && $cc_comp['difference'] === $cc_var, 'quadratura: la differenza tra cassa e competenza è la variazione dei fondi (' . $cc_comp['difference'] . ' = ' . $cc_var . ')' );
asem_ok( $cc_rep->period_result( $cc_from, $cc_to, true ) === $cc_pure['result'] && $cc_rep->period_result( $cc_from, $cc_to ) === $cc_comp['result'], 'risultato veloce: uguale al rendiconto nelle due viste' );
$cc_rc = $cc_rep->reconciliation( $cc_from, $cc_to );
asem_ok( $cc_rc['cash'] === $cc_pure['result'] && $cc_rc['accrual'] === $cc_comp['result'] && $cc_rc['cash'] + array_sum( array_column( $cc_rc['lines'], 'cents' ) ) === $cc_rc['accrual'], 'raccordo: dal risultato per cassa, riga per riga, si arriva a quello per competenza' );
$cc_tx2 = $cc_funds->settle( $cc_fund, (int) $cc_cash['id'], 'cash', $cc_today );
$cc_pure2 = $cc_rep->period( $cc_from, $cc_to, true );
$cc_comp2 = $cc_rep->period( $cc_from, $cc_to );
asem_ok( $cc_tx2 > 0 && $cc_pure2['total_expense'] === $cc_pure['total_expense'] + 500 && $cc_comp2['total_expense'] === $cc_comp['total_expense'], 'pagato il rimborso: per cassa è un\'uscita, per competenza era già contato' );

// fac simile del Mod. D: per cassa
if ( class_exists( '\AssociazioneSemplice\Statement' ) ) {
	$cc_st = \AssociazioneSemplice\Statement::live( \AssociazioneSemplice\FiscalYears::current() );
	asem_ok( $cc_st['total_expense']['cur'] === $cc_pure2['total_expense'] && $cc_st['result']['cur'] === $cc_pure2['result'], 'Mod. D: è il rendiconto per cassa pura' );
}

if ( class_exists( '\AssociazioneSemplice\ProBoot' ) ) { // QA-5 (4/12/2026): la scelta cassa/competenza è della contabilità avanzata, Pro Contabile
	asem_ok( in_array( 'asem-acct', \AssociazioneSemplice\ProBoot::PAGES['reports'], true ) && ! in_array( 'asem-acct', \AssociazioneSemplice\ProBoot::PAGES['fiscal'], true ), 'Opzioni contabili: nel Pro Contabile, non solo nel Pro Fiscale' );
}
if ( class_exists( '\AssociazioneSemplice\Statement' ) && class_exists( '\AssociazioneSemplice\Admin\ProRegisters' ) && 0 !== $cc_pure2['funds_total'] ) { // QA-4: Mod. D con «di cui vincolato nei fondi»
	asem_ok( (int) \AssociazioneSemplice\Statement::live( \AssociazioneSemplice\FiscalYears::current() )['funds_total'] === $cc_pure2['funds_total'], 'Mod. D: a fine anno la parte vincolata nei fondi' );
}

// opzione «gestione per cassa pura»: la vista per competenza coincide con quella per cassa
Settings::update( array( 'cash_basis' => 1 ) );
if ( ! \AssociazioneSemplice\Edition::has( 'reports' ) ) { // base: i fondi sono sempre per competenza, l'opzione è della contabilità avanzata
	asem_ok( ! \AssociazioneSemplice\ReportService::cash_only() && 'competenza' === $cc_rep->period( $cc_from, $cc_to )['basis'], 'base: senza la contabilità avanzata i fondi restano per competenza anche con l\'opzione' );
	Settings::update( array( 'cash_basis' => 0 ) );
	return;
}
$cc_opt = $cc_rep->period( $cc_from, $cc_to );
asem_ok( \AssociazioneSemplice\ReportService::cash_only() && 'cassa' === $cc_opt['basis'] && $cc_opt['result'] === $cc_pure2['result'] && $cc_rep->period_result( $cc_from, $cc_to ) === $cc_pure2['result'], 'gestione per cassa pura: il rendiconto è per cassa anche senza chiederlo' );
if ( class_exists( '\AssociazioneSemplice\BalanceWatch' ) ) {
	asem_ok( \AssociazioneSemplice\BalanceWatch::totals( $cc_from, $cc_to )['result'] === $cc_pure2['result'], 'gestione per cassa pura: anche la vigilanza di bilancio conta per cassa' );
}
\AssociazioneSemplice\Admin\TechActions::save_acct( array( 'reports_enabled' => '1' ) );
asem_ok( \AssociazioneSemplice\ReportService::cash_only(), 'opzioni contabili: un modulo senza la casella non spegne la gestione per cassa pura' );
\AssociazioneSemplice\Admin\TechActions::save_acct( array( 'reports_enabled' => '1', 'cash_basis_shown' => '1' ) );
asem_ok( ! \AssociazioneSemplice\ReportService::cash_only(), 'opzioni contabili: tolta la spunta si torna alla competenza' );
