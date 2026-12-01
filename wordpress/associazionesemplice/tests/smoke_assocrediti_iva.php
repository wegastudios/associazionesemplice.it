<?php
/**
 * IVA dei pacchetti della moneta (decisione del titolare 1/12/2026): di partenza senza IVA, anche con la partita IVA; con la gestione dell'IVA
 * accesa l'associazione sceglie l'aliquota e la riga dell'acquisto la porta; gli acquisti già fatti non cambiano. Solo con le funzioni Pro.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\AssociazioneSemplice\Credits' ) || ! \AssociazioneSemplice\Edition::has( 'credits' ) || ! \AssociazioneSemplice\Edition::has( 'vat' ) ) {
	return;
}

use AssociazioneSemplice\Credits;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$ci_keep  = array( 'has_vat' => Settings::get( 'has_vat' ), 'vat_number' => Settings::get( 'vat_number' ), 'fiscal_regime' => Settings::get( 'fiscal_regime' ) );
$ci_packs = get_option( Credits::PACKS_OPTION, '' );
$ci_cash  = Plugin::ledger()->default_account_for( 'cash' );
$ci_p     = (int) Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Iva', 'last_name' => 'Pacchetti', 'email' => 'iva.pacchetti@example.com' ) );
Plugin::people()->set_membership( $ci_p, Settings::membership_year()->label(), true );
Credits::save_packs( '10 = 12,20' );
$ci_last = function () use ( $wpdb, $ci_p ): array {
	return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT id, vat_rate, vat_cents, amount_cents FROM ' . Db::t( 'transactions' ) . " WHERE person_id = %d AND type = 'income' ORDER BY id DESC LIMIT 1", $ci_p ), ARRAY_A );
};

Settings::update( array( 'has_vat' => 1, 'vat_number' => '12345678903', 'fiscal_regime' => 'ordinario' ) );
delete_option( Credits::VAT_OPTION );
asem_ok( null === Credits::vat_rate(), 'moneta IVA: di partenza i pacchetti sono senza IVA, anche con la partita IVA' );
Credits::sell_at_desk( $ci_p, 10, (int) $ci_cash['id'], 'cash' );
$ci_t0 = $ci_last();
asem_ok( null === $ci_t0['vat_rate'] && 0 === (int) $ci_t0['vat_cents'], 'moneta IVA: senza IVA la riga dell\'acquisto non ha aliquota' );
$ci_msg = \AssociazioneSemplice\Admin\CreditsActions::packs( array( 'packs' => '10 = 12,20', 'packs_vat' => '22' ) );
asem_ok( 22 === Credits::vat_rate() && false !== strpos( $ci_msg, 'IVA dei pacchetti salvata' ), 'moneta IVA: l\'amministratore sceglie l\'aliquota con il listino' );
Credits::sell_at_desk( $ci_p, 10, (int) $ci_cash['id'], 'cash' );
$ci_t1 = $ci_last();
asem_ok( 22 === (int) $ci_t1['vat_rate'] && 220 === (int) $ci_t1['vat_cents'] && 1220 === (int) $ci_t1['amount_cents'], 'moneta IVA: con IVA la riga dell\'acquisto porta aliquota e IVA contenuta (' . wp_json_encode( $ci_t1 ) . ')' );
asem_ok( null === $wpdb->get_var( $wpdb->prepare( 'SELECT vat_rate FROM ' . Db::t( 'transactions' ) . ' WHERE id = %d', (int) $ci_t0['id'] ) ), 'moneta IVA: l\'acquisto di prima non cambia' );
asem_ok( isset( Credits::line_vat()['vat_rate'] ) && 22 === Credits::line_vat()['vat_rate'], 'moneta IVA: la stessa aliquota vale per l\'acquisto online' );
Settings::update( array( 'has_vat' => 0 ) );
asem_ok( null === Credits::vat_rate(), 'moneta IVA: senza la gestione dell\'IVA accesa i pacchetti restano senza IVA' );

delete_option( Credits::VAT_OPTION );
update_option( Credits::PACKS_OPTION, $ci_packs, false );
Settings::update( $ci_keep );
