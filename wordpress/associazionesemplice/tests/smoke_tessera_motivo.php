<?php
/** Tessera attivata a mano dalla scheda: senza motivo no, con il motivo sì e il motivo va nel registro delle azioni (come nel gestionale). Si carica da smoke.php. */

use AssociazioneSemplice\Admin;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

$tm_id   = Plugin::people()->create( array( 'first_name' => 'Tessera', 'last_name' => 'Motivo', 'type' => 'ordinary' ) );
$tm_year = Settings::membership_year()->label();
$tm_act  = new ReflectionMethod( Admin\Actions::class, 'set_membership' );
$tm_act->setAccessible( true );
asem_ok( null !== asem_throws( function () use ( $tm_act, $tm_id, $tm_year ) { $tm_act->invoke( null, array( 'id' => $tm_id, 'social_year' => $tm_year, 'enabled' => '1', 'reason' => '  ' ) ); } ) && ! Plugin::people()->has_membership( $tm_id, $tm_year ), 'tessera a mano: senza motivo non si attiva' );
$tm_act->invoke( null, array( 'id' => $tm_id, 'social_year' => $tm_year, 'enabled' => '1', 'reason' => 'Socio onorario' ) );
global $wpdb;
$tm_log = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT details FROM ' . Db::t( 'audit_log' ) . ' WHERE action = %s AND object_id = %d ORDER BY id DESC LIMIT 1', 'membership.set', $tm_id ) );
asem_ok( Plugin::people()->has_membership( $tm_id, $tm_year ) && false !== strpos( $tm_log, 'Socio onorario' ), 'tessera a mano: con il motivo si attiva e il motivo è nel registro delle azioni' );
$tm_act->invoke( null, array( 'id' => $tm_id, 'social_year' => $tm_year, 'enabled' => '0' ) );
asem_ok( ! Plugin::people()->has_membership( $tm_id, $tm_year ), 'tessera a mano: per toglierla il motivo non serve' );
$tm_html = asem_render( array( Admin\PeoplePage::class, 'render_edit' ), 'name="reason"', array( 'page' => 'asem-person', 'id' => (string) $tm_id ) );
asem_ok( false !== strpos( $tm_html, 'il motivo è obbligatorio' ), 'tessera a mano: la scheda chiede il motivo' );
unset( $tm_id, $tm_year, $tm_act, $tm_log, $tm_html );
