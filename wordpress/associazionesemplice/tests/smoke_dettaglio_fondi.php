<?php
/**
 * Fondi: sotto «Fondi per anno fiscale» il dettaglio fondo per fondo e la quadratura con i fondi aperti; sotto i fondi non documentati e i
 * volontari in credito le spese che formano i totali (richiesta del titolare, 3/12/2026).
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Admin\ReportsPage;
use AssociazioneSemplice\Admin\WatchPage;
use AssociazioneSemplice\Money;

$df_per   = array(
	7  => array( 2026 => array( 'accrued' => 4000, 'settled' => 4000, 'unsettled' => 0 ) ),
	8  => array(
		2025 => array( 'accrued' => 1000, 'settled' => 1000, 'unsettled' => 0 ),
		2026 => array( 'accrued' => 5000, 'settled' => 1000, 'unsettled' => 4000 ),
	),
	9  => array( 2026 => array( 'accrued' => 2500, 'settled' => 0, 'unsettled' => 2500 ) ),   // fondo eliminato
	10 => array( 2026 => array( 'accrued' => 500, 'settled' => 500, 'unsettled' => 0 ) ),     // aperto sotto zero
	11 => array( 2026 => array( 'accrued' => 2000, 'settled' => 0, 'unsettled' => 2000 ) ),   // liquidato, rimborso annullato
);
$df_funds = array(
	array( 'id' => 7, 'name' => 'Rimborso Anna', 'closed_at' => '2026-10-01 10:00:00', 'balance' => 0 ),
	array( 'id' => 8, 'name' => 'Rimborso Bruno', 'closed_at' => null, 'balance' => 4000 ),
	array( 'id' => 10, 'name' => 'Rimborso Carla', 'closed_at' => null, 'balance' => -1500 ),
	array( 'id' => 11, 'name' => 'Rimborso Dario', 'closed_at' => '2026-11-01 10:00:00', 'balance' => 2000 ),
);
$df_rows  = ReportsPage::funds_year_rows( $df_per, $df_funds, array( 11 => 2000 ) );
asem_ok(
	6 === count( $df_rows ) && 2025 === $df_rows[0]['year'] && 'Rimborso Bruno' === $df_rows[1]['name'] && 'Fondo eliminato' === $df_rows[2]['name'] && $df_rows[2]['deleted']
	&& 'Rimborso Dario' === $df_rows[3]['name'] && 2000 === $df_rows[3]['voided_payout'] && 'Rimborso Anna' === $df_rows[4]['name'] && $df_rows[4]['closed'] && 'Rimborso Carla' === $df_rows[5]['name'],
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

$df_q = ReportsPage::funds_reconcile( $df_rows, $df_funds );
asem_ok(
	array( 'total' => 8500, 'open' => 2500, 'closed' => 4500, 'below_zero' => 1500 ) === $df_q && $df_q['total'] === $df_q['open'] + $df_q['closed'] + $df_q['below_zero'],
	'fondi per anno: quadratura, il da rimborsare è fondi aperti + fondi chiusi o eliminati + fondi aperti sotto zero'
);
$df_n = ReportsPage::funds_reconcile_note( $df_q );
asem_ok( false !== strpos( $df_n, esc_html( Money::format( 4500 ) ) . ' sono di fondi chiusi o eliminati' ) && false !== strpos( $df_n, 'sotto zero' ) && false !== strpos( $df_n, esc_html( Money::format( 8500 ) ) ), 'fondi per anno: la riga di quadratura spiega la differenza' );
asem_ok( '' === ReportsPage::funds_reconcile_note( array( 'total' => 4000, 'open' => 4000, 'closed' => 0, 'below_zero' => 0 ) ), 'fondi per anno: se i fondi aperti tornano col totale, nessuna riga di quadratura' );

$df_h = ReportsPage::funds_year_details( $df_rows );
asem_ok(
	false !== strpos( $df_h, 'Dettagli: fondo per fondo (6)' ) && false !== strpos( $df_h, 'Rimborso Bruno' ) && false !== strpos( $df_h, esc_html( Money::format( 4000 ) ) ) && false !== strpos( $df_h, '<th>Da rimborsare</th>' )
	&& false !== strpos( $df_h, 'eliminato' ) && false !== strpos( $df_h, 'annullato in prima nota' ) && false !== strpos( $df_h, 'aperto, sotto zero' ),
	'fondi per anno: il dettaglio mostra fondo, stato con il motivo e i tre importi'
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
$df_k = wp_kses( $df_h . $df_e . $df_n, \AssociazioneSemplice\Html::allowed() );
asem_ok( 2 === substr_count( $df_k, '<details class="asem-detail' ) && 2 === substr_count( $df_k, '<summary>' ) && false !== strpos( $df_k, '<p class="asem-warn">' ), 'fondi: dettagli e quadratura passano interi dal filtro dell\'HTML' );

// sul database vero: saldi dei fondi, rimborsi annullati e da rimborsare tornano sempre
$df_live = \AssociazioneSemplice\Plugin::funds()->yearly();
$df_all  = \AssociazioneSemplice\Plugin::funds()->all( true );
$df_lq   = ReportsPage::funds_reconcile( ReportsPage::funds_year_rows( $df_live['per_fund'], $df_all, \AssociazioneSemplice\Plugin::funds()->voided_payouts() ), $df_all );
asem_ok( $df_lq['total'] === $df_lq['open'] + $df_lq['closed'] + $df_lq['below_zero'] && $df_lq['total'] === (int) array_sum( array_column( $df_live['totals'], 'unsettled' ) ), 'fondi: sul sito di prova la quadratura torna con il totale da rimborsare' );
