<?php
/** Rimborsi forfettari ai volontari sportivi (Pro): spento di partenza, controlli, totale del mese contro il tetto, avviso senza blocco, cancellazione con la persona. Si carica da smoke.php. */

use AssociazioneSemplice\Backup;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\SportFlatRefunds;

wp_set_current_user( 1 );
asem_ok( ! SportFlatRefunds::enabled() && 40000 === FiscalRules::int( FiscalRules::SPORT_FLAT ), 'rimborsi forfettari: spento di partenza, tetto di 400 € al mese' );
Settings::update( array( 'sport_flat_on' => 1 ) );
$sf_p = Plugin::people()->create( array( 'type' => 'volunteer', 'first_name' => 'Vale', 'last_name' => 'Rimborsi', 'email' => 'vale.rimborsi@example.com' ) );
$sf_y = (int) substr( Db::today(), 0, 4 );
asem_ok( null !== asem_throws( function () { SportFlatRefunds::add( 999999, Db::today(), 'Gara', '', 1000, '' ); } ) && null !== asem_throws( function () use ( $sf_p ) { SportFlatRefunds::add( $sf_p, Db::today(), '', '', 1000, '' ); } ) && null !== asem_throws( function () use ( $sf_p ) { SportFlatRefunds::add( $sf_p, Db::today(), 'Gara', '', 0, '' ); } ), 'rimborsi forfettari: persona, evento e importo controllati' );
SportFlatRefunds::add( $sf_p, $sf_y . '-01-10', 'Torneo', 'Consiglio del 5/1', 25000, '' );
SportFlatRefunds::add( $sf_p, $sf_y . '-01-20', 'Gara', '', 20000, 'trasferta' );
SportFlatRefunds::add( $sf_p, $sf_y . '-02-03', 'Gara', '', 10000, '' );
$sf_r = SportFlatRefunds::rows( $sf_y );
asem_ok( 3 === count( $sf_r ) && 45000 === $sf_r[0]['month_cents'] && $sf_r[1]['over_cap'] && ! $sf_r[2]['over_cap'] && 'Rimborsi Vale' === $sf_r[0]['person'], 'rimborsi forfettari: totale del mese per persona, oltre il tetto solo un avviso' );
asem_ok( in_array( SportFlatRefunds::OPTION, Backup::OPT_NAMES, true ), 'rimborsi forfettari: nella copia di sicurezza' );
asem_render( array( \AssociazioneSemplice\Admin\SportFlatRefundsPage::class, 'render' ), 'oltre il tetto', array( 'page' => 'asem-sport-flat', 'year' => $sf_y ) );
SportFlatRefunds::delete( $sf_r[2]['id'] );
asem_ok( 2 === count( SportFlatRefunds::rows( $sf_y ) ), 'rimborsi forfettari: una riga si elimina' );
SportFlatRefunds::person_deleted( $sf_p );
asem_ok( array() === SportFlatRefunds::rows( $sf_y ), 'rimborsi forfettari: con la persona eliminata si cancellano' );
Plugin::people()->delete( $sf_p );
delete_option( SportFlatRefunds::OPTION );
Settings::update( array( 'sport_flat_on' => 0 ) );
unset( $sf_p, $sf_y, $sf_r );
