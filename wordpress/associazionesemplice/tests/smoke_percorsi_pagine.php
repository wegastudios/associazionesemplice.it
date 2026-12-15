<?php
/** Percorsi verso le pagine facoltative (Pro): anche spente si raggiungono, dal riquadro Adempimenti di Contabilità o dalla pagina Affiliazioni, dove si accendono. Si carica da smoke.php. */

use AssociazioneSemplice\Settings;

wp_set_current_user( 1 );
$pp_keys = array( 'mission_report_on', 'transparency_on', 'l398_on', 'vat_registers_on', 'sport_work_on', 'sport_flat_on' );
$pp_old  = array();
foreach ( $pp_keys as $pp_k ) {
	$pp_old[ $pp_k ] = Settings::get( $pp_k );
}
Settings::update( array_fill_keys( $pp_keys, 0 ) );
$pp_html = asem_render( array( \AssociazioneSemplice\Admin\AccountingPage::class, 'render' ), 'Adempimenti', array( 'page' => 'asem-accounting' ) );
foreach ( array( 'asem-mission', 'asem-transparency', 'asem-l398', 'asem-vat-registers' ) as $pp_page ) {
	asem_ok( false !== strpos( $pp_html, 'page=' . $pp_page ), 'percorsi: «' . $pp_page . '» si raggiunge da Contabilità anche spenta' );
}
asem_ok( false !== strpos( $pp_html, 'Spenta: si accende dalla sua pagina.' ), 'percorsi: le funzioni spente dicono dove si accendono' );
$pp_aff = asem_render( array( \AssociazioneSemplice\Admin\AffiliationsPage::class, 'render' ), 'Affiliazioni', array( 'page' => 'asem-affiliations' ) );
asem_ok( false !== strpos( $pp_aff, 'page=asem-sport-work' ) && false !== strpos( $pp_aff, 'page=asem-sport-flat' ), 'percorsi: lavoro sportivo e rimborsi forfettari si raggiungono da Affiliazioni' );
Settings::update( $pp_old );
