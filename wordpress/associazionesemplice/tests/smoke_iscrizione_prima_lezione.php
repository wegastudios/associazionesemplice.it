<?php
/**
 * Iscrizione non pagata nel termine: il mese di partenza conta come pagato solo se lo è davvero, anche quando la sua prima lezione non c'è
 * ancora stata (prima della correzione restava «pagato» e il posto rimaneva occupato). Con un «oggi» finto, indipendente dal giorno della prova.
 * Si carica da smoke.php.
 */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$ip_month = substr( current_time( 'Y-m-d' ), 0, 7 );
$ip_first = $ip_month . '-03';
$ip_day   = (int) ( new \DateTimeImmutable( $ip_first ) )->format( 'N' ); // la lezione cade il 3: il primo e il due del mese non c'è ancora stata
$ip_act   = (int) Plugin::activities()->create( array( 'name' => 'Corso prima lezione', 'social_year' => Settings::social_year()->label(), 'kind' => 'course', 'fee_cents' => 2000, 'lesson_weekday' => $ip_day, 'lesson_start' => '18:00', 'lesson_end' => '19:00' ) );
$ip_p     = (int) Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Ines', 'last_name' => 'Primalezione', 'email' => 'ines.primalezione@example.com' ) );
$wpdb->insert( Db::t( 'enrollments' ), array( 'activity_id' => $ip_act, 'person_id' => $ip_p, 'start_month' => $ip_month, 'created_at' => Db::now() ) );

Db::$today_fake = $ip_month . '-01';
asem_ok( null === Plugin::activities()->first_unpaid_month( $ip_act, $ip_p ) && false === Plugin::activities()->month_settled( $ip_act, $ip_p, $ip_month ), 'iscrizione: prima della prima lezione del mese il mese non pagato non conta come pagato' );
Db::$today_fake = $ip_first;
asem_ok( false === Plugin::activities()->month_settled( $ip_act, $ip_p, $ip_month ), 'iscrizione: dal giorno della prima lezione il mese è da pagare' );
Db::$today_fake = '';
$wpdb->update( Db::t( 'enrollments' ), array( 'end_month' => $ip_month ), array( 'activity_id' => $ip_act, 'person_id' => $ip_p ) );
