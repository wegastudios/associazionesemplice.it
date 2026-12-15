<?php
/** Titoli: le pagine fuori menu hanno il titolo nella scheda del browser; la scheda di un corso dice «corso», non «evento». Si carica da smoke.php. */

wp_set_current_user( 1 );
$tp_prop = new ReflectionProperty( \AssociazioneSemplice\Admin\Admin::class, 'titles' );
$tp_prop->setAccessible( true );
$tp_old = $tp_prop->getValue();
$tp_prop->setValue( null, array( 'asem-vat-registers' => 'Registri IVA' ) );
$GLOBALS['plugin_page'] = 'asem-vat-registers'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
$tp_t = \AssociazioneSemplice\Admin\Admin::browser_title( ' &lsaquo; Demo &#8212; WordPress', '' );
asem_ok( 0 === strpos( $tp_t, 'Registri IVA &lsaquo; ' ), 'titoli: una pagina fuori menu ha il suo titolo nella scheda del browser' );
asem_ok( 'X &lsaquo; Demo' === \AssociazioneSemplice\Admin\Admin::browser_title( 'X &lsaquo; Demo', 'X' ), 'titoli: il titolo che WordPress conosce resta com\'è' );
$tp_prop->setValue( null, $tp_old );
unset( $GLOBALS['plugin_page'] );

$tp_card = new ReflectionMethod( \AssociazioneSemplice\Admin\ActivitiesPage::class, 'delete_card' );
$tp_card->setAccessible( true );
ob_start();
$tp_card->invoke( null, array( 'id' => 1, 'kind' => \AssociazioneSemplice\ActivityKind::COURSE ) );
$tp_html = (string) ob_get_clean();
asem_ok( false !== strpos( $tp_html, 'Elimina il corso' ) && false === strpos( $tp_html, 'evento' ), 'titoli: la scheda di un corso dice «Elimina il corso»' );
ob_start();
$tp_card->invoke( null, array( 'id' => 1, 'kind' => \AssociazioneSemplice\ActivityKind::EVENT ) );
asem_ok( false !== strpos( html_entity_decode( (string) ob_get_clean(), ENT_QUOTES ), 'Elimina l\'evento' ), 'titoli: la scheda di un evento dice «Elimina l\'evento»' );
