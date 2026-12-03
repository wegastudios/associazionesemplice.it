<?php
/**
 * Fondi: sotto «Fondi per anno fiscale» il dettaglio fondo per fondo; sotto i fondi non documentati e i volontari in credito le spese che formano
 * i totali (richiesta del titolare, 3/12/2026).
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Admin\ReportsPage;
use AssociazioneSemplice\Admin\WatchPage;
use AssociazioneSemplice\Money;

$df_per   = array(
	7 => array( 2026 => array( 'accrued' => 4000, 'settled' => 4000, 'unsettled' => 0 ) ),
	8 => array(
		2025 => array( 'accrued' => 1000, 'settled' => 1000, 'unsettled' => 0 ),
		2026 => array( 'accrued' => 5000, 'settled' => 1000, 'unsettled' => 4000 ),
	),
	9 => array( 2026 => array( 'accrued' => 2500, 'settled' => 0, 'unsettled' => 2500 ) ),
);
$df_funds = array(
	array( 'id' => 7, 'name' => 'Rimborso Anna', 'closed_at' => '2026-10-01 10:00:00' ),
	array( 'id' => 8, 'name' => 'Rimborso Bruno', 'closed_at' => null ),
);
$df_rows  = ReportsPage::funds_year_rows( $df_per, $df_funds );
asem_ok(
	4 === count( $df_rows ) && 2025 === $df_rows[0]['year'] && 'Rimborso Bruno' === $df_rows[1]['name'] && 'Fondo eliminato' === $df_rows[2]['name'] && 'Rimborso Anna' === $df_rows[3]['name'] && $df_rows[3]['closed'],
	'fondi per anno: righe per anno, prima chi ha ancora da rimborsare; un fondo cancellato resta con il suo nome di ripiego'
);
$df_2026 = array( 'accrued' => 0, 'settled' => 0, 'unsettled' => 0 );
foreach ( $df_rows as $r ) {
	if ( 2026 === $r['year'] ) {
		foreach ( $df_2026 as $k => $v ) {
			$df_2026[ $k ] += $r[ $k ];
		}
	}
}
asem_ok( \AssociazioneSemplice\FundYears::totals( $df_per )[2026] === $df_2026, 'fondi per anno: le righe del dettaglio sommate danno il totale dell\'anno' );

$df_h = ReportsPage::funds_year_details( $df_rows );
asem_ok(
	false !== strpos( $df_h, 'Dettagli: fondo per fondo (4)' ) && false !== strpos( $df_h, 'Rimborso Bruno' ) && false !== strpos( $df_h, 'liquidato' ) && false !== strpos( $df_h, esc_html( Money::format( 4000 ) ) ) && false !== strpos( $df_h, '<th>Da rimborsare</th>' ),
	'fondi per anno: il dettaglio mostra fondo, stato e i tre importi'
);
asem_ok( '' === ReportsPage::funds_year_details( array() ), 'fondi per anno: senza accantonamenti nessun dettaglio' );

$df_groups = array(
	array( 'label' => 'Rimborso Bruno', 'rows' => array( array( 'tx_id' => 1, 'tx_date' => '2026-03-02', 'description' => 'Tappetini', 'cents' => 1200 ), array( 'tx_id' => 2, 'tx_date' => '2026-04-10', 'description' => 'Pesi', 'cents' => 800 ) ) ),
);
$df_e = WatchPage::expense_details( 'Dettagli: spese documentate per fondo', 'Fondo', $df_groups );
asem_ok(
	false !== strpos( $df_e, 'Dettagli: spese documentate per fondo (2)' ) && false !== strpos( $df_e, 'Tappetini' ) && false !== strpos( $df_e, '02/03/2026' ) && false !== strpos( $df_e, '<th>Fondo</th>' ) && false !== strpos( $df_e, esc_html( Money::format( 2000 ) ) ),
	'spese per fondo: il dettaglio elenca le spese con data e importo e il totale del fondo'
);
asem_ok( '' === WatchPage::expense_details( 'x', 'Fondo', array() ), 'spese per fondo: senza spese nessun dettaglio' );
$df_k = wp_kses( $df_h . $df_e, \AssociazioneSemplice\Html::allowed() );
asem_ok( 2 === substr_count( $df_k, '<details class="asem-detail' ) && 2 === substr_count( $df_k, '<summary>' ), 'fondi: i dettagli passano interi dal filtro dell\'HTML' );
