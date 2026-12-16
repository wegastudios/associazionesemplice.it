<?php
/** Difetti trovati nella prova generale della 1.5.0: anno della tessera nelle quote da incassare, voce di menu, link riservati, codice fiscale, titolo del corso, anni della prima nota. Si carica da smoke.php. */

use AssociazioneSemplice\Admin\Actions;
use AssociazioneSemplice\Admin\Admin;
use AssociazioneSemplice\Admin\Ui;
use AssociazioneSemplice\DoubleEntryBook;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\Settings;

wp_set_current_user( 1 );

// Le attività partono in un mese diverso da quello fiscale: la quota da incassare resta quella della tessera dell'anno.
$pg_old  = array( 'social_year_start_month' => Settings::get( 'social_year_start_month' ), 'social_year_legacy_month' => Settings::get( 'social_year_legacy_month' ) );
$pg_year = FiscalYears::current();
$pg_end  = FiscalYears::range( $pg_year )[1];
$pg_tess = Settings::membership_year( FiscalYears::range( $pg_year )[0] )->label();
foreach ( array( 1, (int) substr( $pg_end, 5, 2 ), 9 ) as $pg_month ) {
	Settings::update( array( 'social_year_start_month' => $pg_month ) );
	asem_ok( $pg_tess === DoubleEntryBook::dues_label( $pg_year ), 'prova generale: quote da incassare con la tessera dell\'anno fiscale, attività dal mese ' . $pg_month );
}
Settings::update( $pg_old );

// Voce di menu evidenziata.
foreach ( array( 'asem-double-entry', 'asem-vat-registers', 'asem-l398', 'asem-mission', 'asem-transparency', 'asem-receipt-check' ) as $pg_page ) {
	asem_ok( 'asem-accounting' === Admin::menu_item_of( $pg_page ), 'prova generale: «' . $pg_page . '» evidenzia Contabilità' );
}
asem_ok( 'asem-book' === Admin::menu_item_of( 'asem-sport-work' ) && 'asem-book' === Admin::menu_item_of( 'asem-sport-flat' ), 'prova generale: lavoro sportivo e rimborsi forfettari evidenziano Registri' );

// Prima nota: le frecce hanno il nome dell'anno fiscale.
$pg_html = asem_render( array( \AssociazioneSemplice\Admin\LedgerPage::class, 'render' ), '‹ ' . FiscalYears::label( $pg_year - 1 ), array( 'page' => 'asem-ledger' ) );
asem_ok( false !== strpos( $pg_html, FiscalYears::label( $pg_year + 1 ) . ' ›' ), 'prova generale: la prima nota dice l\'anno successivo per intero' );

// Codice fiscale scritto male: avviso, non blocco.
asem_ok( '' !== Actions::tax_code_note( array( 'tax_code' => 'AAAA' ) ), 'prova generale: codice fiscale sbagliato, avviso' );
asem_ok( '' === Actions::tax_code_note( array( 'tax_code' => 'RSSMRA85T10A562S' ) ) && '' === Actions::tax_code_note( array( 'tax_code' => null ) ) && '' === Actions::tax_code_note( array( 'tax_code' => '12345678901' ) ) && '' === Actions::tax_code_note( array( 'tax_code' => 'AAAA', 'subject_kind' => 'entity' ) ), 'prova generale: codice giusto, vuoto, provvisorio o di un ente, nessun avviso' );

// Titolo della scheda del browser quando si elimina un corso.
global $wpdb;
$pg_course = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM ' . \AssociazioneSemplice\Db::t( 'activities' ) . ' WHERE kind = %s AND deleted_at IS NULL', \AssociazioneSemplice\ActivityKind::COURSE ) ); // phpcs:ignore WordPress.DB
if ( $pg_course ) {
	$pg_prop = new ReflectionProperty( Admin::class, 'titles' );
	$pg_prop->setAccessible( true );
	$pg_titles = $pg_prop->getValue();
	$pg_prop->setValue( null, array( 'asem-activity-delete' => 'Elimina l\'evento' ) );
	$GLOBALS['plugin_page'] = 'asem-activity-delete'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	$_GET['id'] = $pg_course;
	asem_ok( 0 === strpos( Admin::browser_title( ' &lsaquo; Demo', '' ), 'Elimina il corso &lsaquo; ' ), 'prova generale: la scheda del browser dice «Elimina il corso»' );
	unset( $_GET['id'], $GLOBALS['plugin_page'] );
	$pg_prop->setValue( null, $pg_titles );
}

// La segreteria non vede link a pagine che non può aprire.
asem_ok( Ui::can_open( 'asem-years' ) && false !== strpos( Ui::page_link( 'asem-entity', 'Dati' ), 'page=asem-entity' ), 'prova generale: l\'amministratore ha i link' );
$pg_sec = wp_insert_user( array( 'user_login' => 'pg_segreteria', 'user_pass' => wp_generate_password(), 'user_email' => 'pg-seg@example.test', 'role' => \AssociazioneSemplice\Plugin::ROLE_SECRETARY ) );
wp_set_current_user( $pg_sec );
asem_ok( ! Ui::can_open( 'asem-years' ) && 'Dati' === Ui::page_link( 'asem-entity', 'Dati' ) && Ui::can_open( 'asem-people' ), 'prova generale: la segreteria vede il nome della pagina riservata, senza link' );
$pg_acc = asem_render( array( \AssociazioneSemplice\Admin\AccountingPage::class, 'render' ), 'Prima nota', array( 'page' => 'asem-accounting' ) );
asem_ok( false === strpos( $pg_acc, 'page=asem-years' ), 'prova generale: in Contabilità la segreteria non ha il link agli anni fiscali' );
wp_set_current_user( 1 );
wp_delete_user( $pg_sec );
