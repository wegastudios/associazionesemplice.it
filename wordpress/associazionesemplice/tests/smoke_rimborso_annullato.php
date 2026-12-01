<?php
/**
 * Rimborso ai volontari pagato, uscita annullata in prima nota: il rimborso torna «Approvato, da pagare» e si può pagare di nuovo; il registro
 * tiene il movimento annullato e la data del pagamento di prima (allineato al gestionale, 1/12/2026). Solo con le funzioni Pro.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\AssociazioneSemplice\Refunds' ) || ! \AssociazioneSemplice\Edition::has( 'refunds' ) ) {
	return;
}

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\RefundRules;
use AssociazioneSemplice\Refunds;

wp_set_current_user( 1 );
$ra_p    = (int) Plugin::people()->create( array( 'type' => 'volunteer', 'first_name' => 'Rita', 'last_name' => 'Rimborso', 'email' => 'rita.rimborso@example.com' ) );
$ra_cash = Plugin::ledger()->default_account_for( 'cash' );
$ra_id   = Refunds::request( $ra_p, array( 'kind' => RefundRules::SELFCERT, 'expense_date' => Db::today(), 'description' => 'Parcheggio prova', 'amount' => '5,00' ) );
Refunds::approve( $ra_id );
$ra_tx = Refunds::pay( $ra_id, (int) $ra_cash['id'], Db::today() );
asem_ok( RefundRules::PAID === Refunds::get( $ra_id )['status'] && $ra_tx > 0, 'rimborso annullato: prima è pagato' );
Plugin::ledger()->void( $ra_tx, 'uscita sbagliata' );
$ra_r = Refunds::get( $ra_id );
asem_ok( RefundRules::APPROVED === $ra_r['status'] && null === $ra_r['tx_id'] && null === $ra_r['paid_on'], 'rimborso annullato: l\'uscita annullata in prima nota lo riporta ad «Approvato, da pagare»' );
$ra_log = \AssociazioneSemplice\Audit::recent( 5, 'refund.payment_voided' );
$ra_d   = $ra_log ? json_decode( (string) $ra_log[0]['details'], true ) : array();
asem_ok( (int) ( $ra_d['tx'] ?? 0 ) === $ra_tx && Db::today() === ( $ra_d['paid_on'] ?? '' ), 'rimborso annullato: nel registro il movimento annullato e la data del pagamento di prima' );
$ra_tx2 = Refunds::pay( $ra_id, (int) $ra_cash['id'], Db::today() );
asem_ok( $ra_tx2 > 0 && $ra_tx2 !== $ra_tx && RefundRules::PAID === Refunds::get( $ra_id )['status'], 'rimborso annullato: si può pagare di nuovo' );
