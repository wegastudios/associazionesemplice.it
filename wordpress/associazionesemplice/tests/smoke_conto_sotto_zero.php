<?php
/**
 * Conto sotto zero: solo un avviso, mai un blocco (decisione del titolare, 1/12/2026, uguale al gestionale SaaS). L'uscita e l'annullamento che
 * lasciano un conto sotto zero si registrano; dopo il salvataggio un avviso una volta sola; in Bacheca una voce finché il conto resta sotto zero.
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Money;
use AssociazioneSemplice\Overdraft;
use AssociazioneSemplice\Plugin;

wp_set_current_user( 1 );
$oz_l   = Plugin::ledger();
$oz_acc = $oz_l->add_account( 'Cassa sotto zero', 'cash', 500 );
$oz_day = current_time( 'Y-m-d' );
$oz_bal = function () use ( $oz_l, $oz_acc ): ?int {
	foreach ( $oz_l->balances() as $b ) {
		if ( (int) $b['id'] === $oz_acc ) {
			return (int) $b['balance'];
		}
	}
	return null;
};
Overdraft::flush(); // si parte puliti: niente rimasto dalle prove prima
delete_transient( Overdraft::KEY . '1' );

$oz_err = '';
try {
	$oz_l->record_expense( array( 'date' => $oz_day, 'account_id' => $oz_acc, 'method' => 'cash', 'category_id' => $oz_l->category_id_of_kind( 'general_cost' ), 'amount_cents' => 600, 'description' => 'Spesa oltre il saldo' ) );
} catch ( \Throwable $e ) {
	$oz_err = $e->getMessage();
}
asem_ok( '' === $oz_err && -100 === $oz_bal(), 'conto sotto zero: l\'uscita si registra, nessun blocco (' . $oz_err . ' / ' . $oz_bal() . ')' );
Overdraft::flush();
$oz_msg = 'Il conto «Cassa sotto zero» (' . Money::format( -100 ) . ') è sotto zero: controlla se manca un incasso.';
$oz_n1  = Overdraft::notice_html();
$oz_n2  = Overdraft::notice_html();
asem_ok( false !== strpos( $oz_n1, esc_html( $oz_msg ) ) && false !== strpos( $oz_n1, 'notice-warning is-dismissible' ) && '' === $oz_n2, 'conto sotto zero: dopo il salvataggio un avviso giallo chiudibile, una volta sola (' . wp_strip_all_tags( $oz_n1 ) . ')' );
$oz_d = Overdraft::dashboard_html();
asem_ok( false !== strpos( $oz_d, esc_html( 'Il conto «Cassa sotto zero» (' . Money::format( -100 ) . ') è sotto zero' ) ) && false !== strpos( $oz_d, 'Controlla se manca un incasso' ), 'conto sotto zero: la voce resta in Bacheca' );
asem_ok( 'I conti «A» (' . Money::format( -100 ) . '), «B» (' . Money::format( -250 ) . ') sono sotto zero: controlla se manca un incasso.' === Overdraft::message( array( array( 'name' => 'A', 'balance' => -100 ), array( 'name' => 'B', 'balance' => -250 ) ) ), 'conto sotto zero: con più conti la frase al plurale' );

$oz_l->record_receipt( array( 'date' => $oz_day, 'account_id' => $oz_acc, 'method' => 'cash', 'lines' => array( array( 'category_id' => $oz_l->category_id_of_kind( 'other_income' ), 'amount_cents' => 100 ) ) ) );
Overdraft::flush();
asem_ok( 0 === $oz_bal() && false === strpos( Overdraft::dashboard_html(), 'Cassa sotto zero' ) && '' === Overdraft::notice_html(), 'conto sotto zero: tornato a zero, la voce sparisce e non ci sono avvisi' );

$oz_tx = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT MAX(id) FROM ' . \AssociazioneSemplice\Db::t( 'transactions' ) . " WHERE account_id = %d AND type = 'income' AND voided_at IS NULL", $oz_acc ) ); // l'incasso appena registrato
$oz_l->void( $oz_tx, 'Prova annullamento' );
Overdraft::flush();
asem_ok( -100 === $oz_bal() && false !== strpos( Overdraft::notice_html(), 'Cassa sotto zero' ), 'conto sotto zero: anche l\'annullamento di un incasso si registra e avvisa (' . $oz_tx . ' / ' . $oz_bal() . ')' );

$oz_l->record_receipt( array( 'date' => $oz_day, 'account_id' => $oz_acc, 'method' => 'cash', 'lines' => array( array( 'category_id' => $oz_l->category_id_of_kind( 'other_income' ), 'amount_cents' => 100 ) ) ) ); // si rimette a zero per le prove dopo
Overdraft::flush();
delete_transient( Overdraft::KEY . '1' );

// chi registra senza il permesso sui saldi: l'avviso dopo il salvataggio mostra comunque l'importo (titolare, 1/12/2026); la Bacheca no
$oz_emp = \AssociazioneSemplice\Employees::create( array( 'first_name' => 'Sara', 'last_name' => 'Sottozero', 'email' => 'sara.sottozero@example.test' ) );
\AssociazioneSemplice\Employees::set_denied( $oz_emp, array( \AssociazioneSemplice\EmployeeRules::FUNDS ) );
wp_set_current_user( $oz_emp );
$oz_l->record_expense( array( 'date' => $oz_day, 'account_id' => $oz_acc, 'method' => 'cash', 'category_id' => $oz_l->category_id_of_kind( 'general_cost' ), 'amount_cents' => 100, 'description' => 'Spesa della dipendente' ) );
Overdraft::flush();
$oz_ne = Overdraft::notice_html();
$oz_de = Overdraft::dashboard_html();
asem_ok( false !== strpos( $oz_ne, esc_html( $oz_msg ) ) && false === strpos( $oz_de, esc_html( Money::format( -100 ) ) ), 'conto sotto zero: chi registra senza il permesso sui saldi vede l\'importo nell\'avviso, non in Bacheca (' . wp_strip_all_tags( $oz_ne ) . ')' );
wp_set_current_user( 1 );
$oz_l->record_receipt( array( 'date' => $oz_day, 'account_id' => $oz_acc, 'method' => 'cash', 'lines' => array( array( 'category_id' => $oz_l->category_id_of_kind( 'other_income' ), 'amount_cents' => 100 ) ) ) );
Overdraft::flush();
delete_transient( Overdraft::KEY . $oz_emp );
