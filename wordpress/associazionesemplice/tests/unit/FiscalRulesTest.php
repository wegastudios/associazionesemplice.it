<?php
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\RefundRules;
use PHPUnit\Framework\TestCase;

/** Regole fiscali: scelta del valore per data, catalogo allineato al gestionale, limiti dei rimborsi (la prova sul database è in tests/smoke_regole_fiscali.php). */
final class FiscalRulesTest extends TestCase {

	public function test_without_changes_the_legal_value_applies(): void {
		$this->assertSame( 1000, FiscalRules::pick( array(), '2026-12-12', 1000 ) );
	}

	public function test_latest_valid_from_not_after_the_date_wins(): void {
		$h = array( array( 'from' => '2026-01-01', 'value' => 1200 ), array( 'from' => '2027-01-01', 'value' => 1500 ), array( 'from' => '2026-06-01', 'value' => 1300 ) );
		$this->assertSame( 1000, FiscalRules::pick( $h, '2025-12-31', 1000 ) );
		$this->assertSame( 1200, FiscalRules::pick( $h, '2026-03-01', 1000 ) );
		$this->assertSame( 1300, FiscalRules::pick( $h, '2026-06-01', 1000 ) );
		$this->assertSame( 1500, FiscalRules::pick( $h, '2027-02-01', 1000 ) );
	}

	public function test_same_day_last_saved_wins(): void {
		$h = array( array( 'from' => '2026-01-01', 'value' => 1200 ), array( 'from' => '2026-01-01', 'value' => 1000 ) );
		$this->assertSame( 1000, FiscalRules::pick( $h, '2026-05-01', 9 ) );
	}

	public function test_catalog_matches_the_saas_keys_and_legal_values(): void {
		$c = FiscalRules::catalog();
		$this->assertSame( array( 'rimborsi.autocertificazione_giorno', 'rimborsi.autocertificazione_mese', 'cinque_per_mille.rendiconto_mesi', 'trasparenza.soglia', 'trasparenza.scadenza_mese', 'trasparenza.scadenza_giorno', 'sport.volunteer_flat_cents', 'sport.contribution_threshold_cents', 'sport.tax_threshold_cents', 'sport.withholding_bp', 'sport.rasd_day', 'legge_398.limite', 'legge_398.avviso', 'legge_398.avviso_fisso', 'fondi.conto', 'fondi.costo', 'fondi.liberato' ), array_keys( $c ) );
		$this->assertSame( 1000000, $c[ FiscalRules::TRANSP_THRESHOLD ]['default'] );
		$this->assertSame( array( 6, 30 ), array( $c[ FiscalRules::TRANSP_MONTH ]['default'], $c[ FiscalRules::TRANSP_DAY ]['default'] ) );
		$this->assertSame( 40000, $c[ FiscalRules::SPORT_FLAT ]['default'] );
		$this->assertSame( array( 40000000, 30000000, 38000000 ), array( $c[ FiscalRules::L398_CAP ]['default'], $c[ FiscalRules::L398_WARN ]['default'], $c[ FiscalRules::L398_FIXED ]['default'] ) );
		$this->assertSame( RefundRules::DAY_LIMIT_CENTS, $c[ FiscalRules::REFUND_DAY ]['default'] );
		$this->assertSame( RefundRules::MONTH_LIMIT_CENTS, $c[ FiscalRules::REFUND_MONTH ]['default'] );
		$this->assertSame( 12, $c[ FiscalRules::FPM_MONTHS ]['default'] );
		$this->assertSame( array( 'fondo', 'debito', 'risconto' ), array_keys( $c[ FiscalRules::FUND_ACCOUNT ]['choices'] ) );
		$this->assertSame( array( 'accantonamento', 'proventi' ), array_keys( $c[ FiscalRules::FUND_COST ]['choices'] ) );
		$this->assertSame( array( 'riduzione', 'ricavi' ), array_keys( $c[ FiscalRules::FUND_RELEASE ]['choices'] ) );
		$this->assertSame( 'D.P.C.M. 23/7/2020 art. 16 c. 1', $c[ FiscalRules::FPM_MONTHS ]['source'] );
	}

	public function test_refund_limits_follow_the_given_values(): void {
		$this->assertSame( '', RefundRules::amount_refusal( RefundRules::SELFCERT, 1200, 0, 0, array( 1250, 15000 ) ) );
		$this->assertNotSame( '', RefundRules::amount_refusal( RefundRules::SELFCERT, 1300, 0, 0, array( 1250, 15000 ) ) );
		$this->assertNotSame( '', RefundRules::amount_refusal( RefundRules::SELFCERT, 500, 0, 9800, array( 1250, 10000 ) ) );
		$this->assertSame( '10 €', RefundRules::euro( 1000 ) );
		$this->assertSame( '12,50 €', RefundRules::euro( 1250 ) );
		$this->assertSame( '1.500 €', RefundRules::euro( 150000 ) );
	}
}
