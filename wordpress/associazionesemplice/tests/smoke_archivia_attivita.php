<?php
/** Corso o evento archiviato: resta consultabile, non accetta iscrizioni né prenotazioni, va in fondo all'elenco, si riporta attivo (come nel gestionale). Si carica da smoke.php. */

use AssociazioneSemplice\Admin;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

$aa_acts  = Plugin::activities();
$aa_sy    = Settings::social_year()->label();
$aa_month = substr( Db::today(), 0, 7 );
$aa_p1    = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Archivio', 'last_name' => 'Uno' ) );
$aa_p2    = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Archivio', 'last_name' => 'Due' ) );
$aa_c     = $aa_acts->create( array( 'name' => 'AAA Corso da archiviare', 'social_year' => $aa_sy, 'monthly_fee_cents' => 1000 ) );
$aa_e     = $aa_acts->create( array( 'name' => 'AAA Evento da archiviare', 'social_year' => $aa_sy, 'kind' => 'event', 'session' => array( 'session_date' => gmdate( 'Y-m-d', strtotime( Db::today() . ' +12 days' ) ), 'start_time' => '20:00', 'capacity' => 10 ) ) );
$aa_sid   = (int) $aa_acts->sessions( $aa_e )[0]['id'];
$aa_acts->enroll( $aa_c, $aa_p1, $aa_month );

$aa_act = new ReflectionMethod( Admin\Actions::class, 'archive_activity' );
$aa_act->setAccessible( true );
$aa_act->invoke( null, array( 'id' => $aa_c, 'archived' => '1' ) );
$aa_act->invoke( null, array( 'id' => $aa_e, 'archived' => '1' ) );
asem_ok( \AssociazioneSemplice\ActivityService::is_archived( $aa_acts->get( $aa_c ) ) && null !== $aa_acts->enrollment_row( $aa_c, $aa_p1 ), 'archivia: il corso è archiviato e l\'iscrizione di prima resta' );
asem_ok( null !== asem_throws( function () use ( $aa_acts, $aa_c, $aa_p2, $aa_month ) { $aa_acts->enroll( $aa_c, $aa_p2, $aa_month ); } ), 'archivia: un corso archiviato non accetta iscrizioni' );
asem_ok( null !== asem_throws( function () use ( $aa_acts, $aa_sid, $aa_p2 ) { $aa_acts->book( $aa_sid, $aa_p2 ); } ), 'archivia: un evento archiviato non accetta prenotazioni' );
$aa_threw = false;
try {
	$aa_acts->book_many( $aa_sid, array( $aa_p1, $aa_p2 ), $aa_p1 );
} catch ( \Throwable $e ) {
	$aa_threw = true;
}
asem_ok( $aa_threw, 'archivia: nemmeno la prenotazione di gruppo' );
$aa_names = array_column( $aa_acts->for_year( $aa_sy ), 'name' );
asem_ok( array( 'AAA Corso da archiviare', 'AAA Evento da archiviare' ) === array_slice( $aa_names, -2 ), 'archivia: le archiviate vanno in fondo all\'elenco' );
$aa_html = asem_render( array( Admin\ActivitiesPage::class, 'render_detail' ), 'Riporta attiva', array( 'page' => 'asem-activity', 'id' => (string) $aa_c ) );
asem_ok( false !== strpos( $aa_html, 'asem_archive_activity' ), 'archivia: la scheda ha il pulsante per riportarla attiva' );

$aa_act->invoke( null, array( 'id' => $aa_c, 'archived' => '0' ) );
$aa_acts->enroll( $aa_c, $aa_p2, $aa_month );
asem_ok( ! \AssociazioneSemplice\ActivityService::is_archived( $aa_acts->get( $aa_c ) ) && null !== $aa_acts->enrollment_row( $aa_c, $aa_p2 ), 'archivia: riportato attivo, il corso accetta di nuovo iscrizioni' );
unset( $aa_acts, $aa_sy, $aa_month, $aa_p1, $aa_p2, $aa_c, $aa_e, $aa_sid, $aa_act, $aa_threw, $aa_names, $aa_html );
