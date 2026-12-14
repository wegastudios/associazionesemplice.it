<?php
/** Sospensione automatica dei soci (spenta di partenza): accesa, il lavoro notturno sospende chi ha la tessera scaduta da più dei mesi impostati. Si carica da smoke.php. */

use AssociazioneSemplice\AutoSuspend;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
$su_old_limits = Settings::get( 'limits' );
$su_id         = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Sospeso', 'last_name' => 'Automatico' ) );
$su_to         = gmdate( 'Y-m-d', strtotime( Db::today() . ' -62 months' ) );
$wpdb->insert( Db::t( 'memberships' ), array( 'person_id' => $su_id, 'social_year' => substr( $su_to, 0, 4 ), 'valid_from' => gmdate( 'Y-m-d', strtotime( $su_to . ' -1 year +1 day' ) ), 'valid_to' => $su_to, 'source' => 'manual', 'created_at' => Db::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$su_before = array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . Db::t( 'people' ) . ' WHERE suspended_at IS NOT NULL' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

asem_ok( ! AutoSuspend::on() && 0 === AutoSuspend::run() && empty( Plugin::people()->get( $su_id )['suspended_at'] ), 'sospensione automatica: spenta di partenza, non sospende nessuno' );
asem_ok( isset( Plugin::jobs()['asem_auto_suspend'] ) && 'daily' === Plugin::jobs()['asem_auto_suspend'][0], 'sospensione automatica: è tra i lavori notturni' );

Settings::update( array( 'limits' => array_merge( (array) $su_old_limits, array( AutoSuspend::LIMIT => 1, 'suspend_after_months' => 60 ) ) ) );
$su_n = AutoSuspend::run();
asem_ok( AutoSuspend::on() && $su_n >= 1 && ! empty( Plugin::people()->get( $su_id )['suspended_at'] ), 'sospensione automatica: accesa, sospende chi ha la tessera scaduta da più dei mesi impostati' );
asem_ok( 0 === AutoSuspend::run(), 'sospensione automatica: chi è già sospeso non si conta due volte' );

// si rimettono le cose come prima: le altre prove non devono trovare soci sospesi da questa
foreach ( array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . Db::t( 'people' ) . ' WHERE suspended_at IS NOT NULL' ) ) as $su_p ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	if ( ! in_array( $su_p, $su_before, true ) ) {
		$wpdb->update( Db::t( 'people' ), array( 'suspended_at' => null ), array( 'id' => $su_p ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
Settings::update( array( 'limits' => is_array( $su_old_limits ) ? $su_old_limits : array() ) );
unset( $su_old_limits, $su_id, $su_to, $su_before, $su_n, $su_p );
