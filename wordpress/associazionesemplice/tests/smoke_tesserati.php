<?php
/**
 * Tesserato sportivo: non è socio, ha una tessera di stagione e una quota propria; i passaggi da e verso socio lasciano traccia nel libro soci.
 */

use AssociazioneSemplice\Athletes;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\MemberBook;
use AssociazioneSemplice\MemberType;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

wp_set_current_user( 1 );
$at_people = Plugin::people();
$at_ledger = Plugin::ledger();
$at_today  = Db::today();
$at_old    = Settings::all();
Settings::update( array( 'membership_fee_cents' => 1000, 'athlete_fee_cents' => 2500, 'athlete_season_month' => 9 ) );
$at_cash = null;
foreach ( $at_ledger->accounts() as $at_a ) {
	if ( 'cash' === $at_a['type'] ) {
		$at_cash = $at_a;
		break;
	}
}
$at_pay = function ( int $pid, int $cents ) use ( $at_ledger, $at_today, &$at_cash ) {
	$at_ledger->record_receipt( array( 'date' => $at_today, 'account_id' => (int) $at_cash['id'], 'method' => 'cash', 'person_id' => $pid, 'lines' => array( array( 'category_id' => $at_ledger->category_id_of_kind( 'membership' ), 'amount_cents' => $cents ) ) ) );
};
$at_book = function ( int $pid ) {
	foreach ( MemberBook::rows() as $r ) {
		if ( (int) $r['id'] === $pid ) {
			return $r;
		}
	}
	return null;
};
$at_cat_of = function ( int $pid ) use ( $wpdb ) {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT category_id FROM ' . Db::t( 'transactions' ) . ' WHERE person_id = %d ORDER BY id DESC LIMIT 1', $pid ) );
};

// Un tesserato nuovo: fuori dal libro soci, senza matricola, con la sua quota e la sua stagione.
$at_id = $at_people->create( array( 'type' => 'athlete', 'first_name' => 'Tessa', 'last_name' => 'Sportiva' ) );
$at_p  = $at_people->get( $at_id );
asem_ok( null === $at_p['matricola'] && null === $at_book( $at_id ), 'tesserato: niente matricola e niente libro soci' );
asem_ok( 2500 === \AssociazioneSemplice\Levels::fee_for( $at_p ), 'tesserato: quota propria' );
asem_ok( ! $at_people->is_active_member( $at_id ), 'tesserato: senza quota la tessera non è valida' );
$at_members_cat = $at_ledger->category_id_of_kind( 'membership' );
$at_pay( $at_id, 2500 );
asem_ok( $at_people->is_active_member( $at_id ), 'tesserato: con la quota la tessera è valida' );
$at_until = (string) $at_people->active_until( $at_id );
asem_ok( '08-31' === substr( $at_until, 5 ) && $at_until >= $at_today, 'tesserato: la tessera finisce con la stagione (31 agosto)' );
asem_ok( Athletes::category_id() > 0 && Athletes::category_id() === $at_cat_of( $at_id ) && $at_members_cat !== Athletes::category_id(), 'tesserato: quota in una voce separata' );
asem_ok( $at_members_cat === $at_ledger->category_id_of_kind( 'membership' ), 'tesserato: la voce delle quote associative resta quella di prima' );
asem_ok( 'RG.A.R7' === \AssociazioneSemplice\ChartOfAccounts::default_for_category( Athletes::category_id(), 'membership', true ) && 'RG.A.R1' === \AssociazioneSemplice\ChartOfAccounts::default_for_category( $at_members_cat, 'membership', true ), 'tesserato: conto di partenza separato' );
asem_ok( Athletes::count_active() >= 1, 'tesserato: si contano quelli in regola' );
asem_ok( null !== asem_throws( function () use ( $at_people, $at_id ) { $at_people->set_board_role( $at_id, 'councillor' ); } ), 'tesserato: niente cariche' );
$at_user = array( 'logged_in' => true, 'member_area_allowed' => true, 'active_member' => MemberType::is_member( 'athlete' ), 'person_type' => 'athlete' );
asem_ok( ! \AssociazioneSemplice\Visibility::decide( 'members', $at_user ), 'tesserato: i contenuti «solo soci» restano dei soci' );

// Socio che diventa tesserato: nel libro soci resta con l'uscita.
$at_m = $at_people->create( array( 'type' => 'ordinary', 'first_name' => 'Primo', 'last_name' => 'Passaggio' ) );
$at_pay( $at_m, 1000 );
asem_ok( $at_members_cat === $at_cat_of( $at_m ), 'tesserato: la quota di un socio resta fra le quote associative' );
$at_matr = $at_people->get( $at_m )['matricola'];
$at_people->update( $at_m, array( 'type' => 'athlete' ) );
$at_row = $at_book( $at_m );
asem_ok( $at_row && $at_today === $at_row['left_on'] && false !== strpos( $at_row['left_reason'], 'tesserato' ), 'tesserato: chi era socio resta nel libro soci con l\'uscita' );
asem_ok( empty( $at_people->get( $at_m )['left_on'] ) && $at_people->is_active_member( $at_m ), 'tesserato: la tessera già pagata vale fino alla scadenza' );
$at_people->update( $at_m, array( 'type' => 'ordinary' ) );
$at_row = $at_book( $at_m );
asem_ok( $at_row && empty( $at_row['left_on'] ) && $at_matr === $at_people->get( $at_m )['matricola'], 'tesserato: tornato socio, stessa matricola e nessuna uscita' );

// Registrato come socio per errore: esce dal libro soci.
$at_e = $at_people->create( array( 'type' => 'ordinary', 'first_name' => 'Per', 'last_name' => 'Errore' ) );
$at_people->update( $at_e, array( 'type' => 'athlete', 'ex_member' => 'error' ) );
asem_ok( null === $at_book( $at_e ), 'tesserato: registrato per errore, la riga esce dal libro soci' );

// Tesserato che diventa socio: la tessera di stagione non vale come quota associativa.
$at_people->update( $at_id, array( 'type' => 'ordinary' ) );
asem_ok( null !== $at_people->get( $at_id )['matricola'] && ! $at_people->is_active_member( $at_id ), 'tesserato: diventato socio ha la matricola e deve la quota associativa' );
$at_plan = $at_people->membership_plan( $at_id, $at_today );
asem_ok( 0 === $at_people->membership_paid( $at_id, $at_plan['year'] ), 'tesserato: il tesseramento pagato non conta come quota associativa' );

// Pagine.
asem_render( array( \AssociazioneSemplice\Admin\PeoplePage::class, 'render_edit' ), 'Finora era socio', array( 'page' => 'asem-person', 'id' => $at_id ) );
asem_render( array( \AssociazioneSemplice\Admin\SettingsPage::class, 'render' ), 'Quota di tesseramento', array( 'page' => 'asem-settings' ) );
asem_ok( ! isset( \AssociazioneSemplice\Applications::types()['athlete'] ), 'tesserato: nella domanda online è spento di partenza' );
Settings::update( array( 'apply_athlete' => 1 ) );
asem_ok( isset( \AssociazioneSemplice\Applications::types()['athlete'] ), 'tesserato: nella domanda online si può accendere' );
Settings::update( $at_old );
