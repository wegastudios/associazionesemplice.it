<?php
/** Relazione di missione (Mod. C, Pro): spenta di partenza, testi per punto e per anno, vuoto toglie il punto, anno chiuso immodificabile, nella copia di sicurezza. Si carica da smoke.php. */

use AssociazioneSemplice\Backup;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\MissionReport;
use AssociazioneSemplice\Settings;

wp_set_current_user( 1 );
asem_ok( 24 === count( MissionReport::SECTIONS ) && ! MissionReport::enabled(), 'relazione di missione: 24 punti del Mod. C, spenta di partenza' );
Settings::update( array( 'mission_report_on' => 1 ) );
$mr_y = FiscalYears::current();
MissionReport::save( $mr_y, array( 'generali' => '  Promozione dello sport dilettantistico.  ', 'associati' => 'Duecento soci.', 'inventato' => 'x' ) );
$mr_t = MissionReport::texts( $mr_y );
asem_ok( 'Promozione dello sport dilettantistico.' === $mr_t['generali'] && 'Duecento soci.' === $mr_t['associati'] && ! isset( $mr_t['inventato'] ) && '' === $mr_t['avanzo'], 'relazione di missione: i testi si salvano per punto, i punti inventati no' );
MissionReport::save( $mr_y, array( 'associati' => '' ) );
asem_ok( '' === MissionReport::texts( $mr_y )['associati'] && '' !== MissionReport::texts( $mr_y )['generali'], 'relazione di missione: un testo vuoto toglie il punto' );
asem_ok( null !== asem_throws( function () use ( $mr_y ) { MissionReport::save( $mr_y, array( 'generali' => str_repeat( 'a', MissionReport::MAX_LENGTH + 1 ) ) ); } ), 'relazione di missione: testo troppo lungo rifiutato' );
asem_ok( in_array( MissionReport::OPTION, Backup::OPT_NAMES, true ), 'relazione di missione: nella copia di sicurezza' );
asem_render( array( \AssociazioneSemplice\Admin\MissionReportPage::class, 'render' ), 'Promozione dello sport dilettantistico', array( 'page' => 'asem-mission', 'year' => $mr_y ) );
$mr_closed = FiscalYears::last_closed();
if ( null !== $mr_closed ) {
	asem_ok( null !== asem_throws( function () use ( $mr_closed ) { MissionReport::save( $mr_closed, array( 'generali' => 'tardi' ) ); } ), 'relazione di missione: l\'anno chiuso non si cambia' );
}
delete_option( MissionReport::OPTION );
Settings::update( array( 'mission_report_on' => 0 ) );
unset( $mr_y, $mr_t, $mr_closed );
