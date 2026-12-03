<?php
/**
 * Riepilogo di corsi ed eventi: sotto «Ancora da incassare» il dettaglio di chi deve ancora pagare, per cosa e quanto (richiesta del titolare, 2/12/2026).
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Admin\ActivitiesPage;
use AssociazioneSemplice\Money;

$di_st = array(
	array( 'enrollment' => array( 'person_id' => 11, 'first_name' => 'Zeno', 'last_name' => 'Verdi' ), 'summary' => array( 'balance' => -3000, 'unpaid_months' => array( array( 'month' => '2031-05' ), array( 'month' => '2031-06' ) ) ) ),
	array( 'enrollment' => array( 'person_id' => 12, 'first_name' => 'Anna', 'last_name' => 'Bianchi' ), 'summary' => array( 'balance' => -2500, 'unpaid_months' => array( array( 'month' => '2031-06' ) ) ) ),
	array( 'enrollment' => array( 'person_id' => 13, 'first_name' => 'Ugo', 'last_name' => 'Rossi' ), 'summary' => array( 'balance' => 0, 'unpaid_months' => array() ) ),
	array( 'enrollment' => array( 'person_id' => 14, 'first_name' => 'Ida', 'last_name' => 'Neri' ), 'summary' => array( 'balance' => 1000, 'unpaid_months' => array() ) ),
);
$di_d = ActivitiesPage::course_debtors( $di_st );
asem_ok( 2 === count( $di_d ) && 'Bianchi Anna' === $di_d[0]['name'] && 2500 === $di_d[0]['cents'] && 'Verdi Zeno' === $di_d[1]['name'] && 5500 === array_sum( array_column( $di_d, 'cents' ) ), 'da incassare: nel dettaglio solo chi deve, in ordine di cognome, e la somma è quella del riepilogo' );

$di_h = ActivitiesPage::to_collect_details( $di_d, 'Mesi' );
asem_ok(
	false !== strpos( $di_h, 'Dettagli: da chi (2)' ) && false !== strpos( $di_h, 'Verdi Zeno' ) && false !== strpos( $di_h, esc_html( Money::format( 3000 ) ) )
	&& false !== strpos( $di_h, 'page=asem-person' ) && false !== strpos( $di_h, '<th>Mesi</th>' ) && false === strpos( $di_h, 'Rossi' ) && false === strpos( $di_h, 'Neri' ),
	'da incassare: il dettaglio mostra persona con il link alla scheda, mesi e importo; chi è in regola o a credito non compare'
);
asem_ok( false !== strpos( $di_h, \AssociazioneSemplice\Admin\Ui::month( '2031-05' ) . ', ' . \AssociazioneSemplice\Admin\Ui::month( '2031-06' ) ), 'da incassare: i mesi non saldati in chiaro' );
asem_ok( '' === ActivitiesPage::to_collect_details( array(), 'Date' ), 'da incassare: senza debiti nessun dettaglio' );
$di_k = wp_kses( $di_h, \AssociazioneSemplice\Html::allowed() );
asem_ok( false !== strpos( $di_k, '<details class="asem-detail asem-to-collect"' ) && false !== strpos( $di_k, '<summary>' ) && false !== strpos( $di_k, '<table class="widefat striped">' ) && false !== strpos( $di_k, 'page=asem-person' ),'da incassare: il dettaglio passa intero dal filtro dell\'HTML della pagina' );
