<?php
/** Trasparenza dei contributi pubblici (Pro): spenta di partenza, voci scelte, totale dell'anno solare, soglia e scadenza dalle regole fiscali, promemoria e pubblicazione. Si carica da smoke.php. */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Transparency;

wp_set_current_user( 1 );
asem_ok( '2027-06-30' === Transparency::due( 2026, 6, 30 ) && '2027-02-28' === Transparency::due( 2026, 2, 31 ), 'trasparenza: scadenza nell\'anno dopo, giorno oltre la fine del mese = ultimo' );
asem_ok( Transparency::must_publish( 1000000, 1000000 ) && ! Transparency::must_publish( 999999, 1000000 ) && Transparency::must_publish( 1, 0 ) && ! Transparency::must_publish( 0, 0 ), 'trasparenza: obbligo da 10.000 € compresi; con soglia zero ogni contributo' );
asem_ok( 1000000 === FiscalRules::int( FiscalRules::TRANSP_THRESHOLD ) && 6 === FiscalRules::int( FiscalRules::TRANSP_MONTH ) && 30 === FiscalRules::int( FiscalRules::TRANSP_DAY ), 'trasparenza: valori di legge di partenza' );
asem_ok( ! Transparency::enabled() && null === Transparency::alert(), 'trasparenza: spenta di partenza, nessun promemoria' );

global $wpdb;
$tp_y     = (int) substr( Db::today(), 0, 4 ) - 1;
$wpdb->insert( Db::t( 'categories' ), array( 'name' => 'Contributo Comune (prova trasparenza)', 'kind' => 'other_income' ) );
$tp_cat   = (int) $wpdb->insert_id;
$tp_acc   = (int) $wpdb->get_var( 'SELECT id FROM ' . Db::t( 'accounts' ) . ' WHERE closed_at IS NULL ORDER BY id LIMIT 1' );
$tp_ids   = array();
foreach ( array( array( $tp_y . '-03-10', 'income', 800000 ), array( $tp_y . '-09-01', 'income', 300000 ), array( ( $tp_y + 1 ) . '-01-05', 'income', 50000 ) ) as $tp_r ) {
	$wpdb->insert( Db::t( 'transactions' ), array( 'tx_date' => $tp_r[0], 'type' => $tp_r[1], 'amount_cents' => $tp_r[2], 'account_id' => $tp_acc, 'category_id' => $tp_cat, 'method' => 'bank', 'description' => 'Contributo prova', 'created_at' => Db::now() ) );
	$tp_ids[] = (int) $wpdb->insert_id;
}
asem_ok( null !== asem_throws( function () { Transparency::save_categories( array( 999999 ) ); } ), 'trasparenza: una voce che non c\'è si rifiuta' );
Transparency::save_categories( array( $tp_cat ) );
Settings::update( array( 'transparency_on' => 1 ) );
$tp = Transparency::year( $tp_y );
asem_ok( 1100000 === $tp['total'] && 2 === count( $tp['rows'] ) && $tp['must_publish'] && ( $tp_y + 1 ) . '-06-30' === $tp['due'], 'trasparenza: somma dell\'anno solare sopra la soglia, da pubblicare entro il 30 giugno' );
asem_ok( null !== Transparency::alert( ( $tp_y + 1 ) . '-06-01' ) && null === Transparency::alert( ( $tp_y + 1 ) . '-03-01' ) && Transparency::alert( ( $tp_y + 1 ) . '-07-02' )['late'], 'trasparenza: promemoria 60 giorni prima, in rosso dopo la scadenza' );
asem_ok( null !== asem_throws( function () use ( $tp_y ) { Transparency::published( $tp_y, '2099-01-01' ); } ), 'trasparenza: la data della pubblicazione non è futura' );
Transparency::published( $tp_y, Db::today() );
asem_ok( Db::today() === Transparency::year( $tp_y )['published_on'] && null === Transparency::alert( ( $tp_y + 1 ) . '-06-20' ), 'trasparenza: segnata la pubblicazione, il promemoria sparisce' );
asem_render( array( \AssociazioneSemplice\Admin\TransparencyPage::class, 'render' ), 'Contributo prova', array( 'page' => 'asem-transparency', 'year' => $tp_y ) );
Transparency::published( $tp_y, '' );
asem_ok( null === Transparency::year( $tp_y )['published_on'], 'trasparenza: la pubblicazione si toglie' );

foreach ( $tp_ids as $tp_id ) {
	$wpdb->delete( Db::t( 'transactions' ), array( 'id' => $tp_id ) );
}
$wpdb->delete( Db::t( 'categories' ), array( 'id' => $tp_cat ) );
Settings::update( array( 'transparency_on' => 0, 'transparency_categories' => array(), 'transparency_published' => array() ) );
unset( $tp_y, $tp_cat, $tp_acc, $tp_ids, $tp_r, $tp, $tp_id );
