<?php
use AssociazioneSemplice\ChartOfAccounts;
use AssociazioneSemplice\DoubleEntryRules;
use AssociazioneSemplice\FinancialStatements;
use PHPUnit\Framework\TestCase;

/** Partita doppia: modelli di scrittura, ammortamenti e prospetti, senza database (il resto è in tests/smoke_partita_doppia.php). */
final class DoubleEntryRulesTest extends TestCase {

	public function test_every_template_uses_existing_accounts_and_balances(): void {
		foreach ( DoubleEntryRules::TEMPLATES as $key => $t ) {
			$this->assertTrue( ChartOfAccounts::exists( $t[2] ), $key );
			$lines = DoubleEntryRules::template_lines( $key, 'RG.A.C2', 500 );
			$this->assertSame( 500, array_sum( array_column( $lines, 'debit' ) ), $key );
			$this->assertSame( 500, array_sum( array_column( $lines, 'credit' ) ), $key );
		}
	}

	public function test_fixed_accounts_exist(): void {
		foreach ( array( DoubleEntryRules::MEMBER_RECEIVABLE, DoubleEntryRules::CONTINGENT_LOSS, DoubleEntryRules::CONTINGENT_GAIN, DoubleEntryRules::REFUND_DEBT, DoubleEntryRules::DEPRECIATION, DoubleEntryRules::DISPOSAL_LOSS, DoubleEntryRules::DONATION_REVENUE, DoubleEntryRules::TANGIBLE, DoubleEntryRules::INTANGIBLE, DoubleEntryRules::fund_for( DoubleEntryRules::TANGIBLE ), DoubleEntryRules::fund_for( DoubleEntryRules::INTANGIBLE ) ) as $code ) {
			$this->assertTrue( ChartOfAccounts::exists( $code ), $code );
		}
	}

	public function test_straight_line_with_half_first_year_never_exceeds_the_cost(): void {
		$s = DoubleEntryRules::schedule( 100000, 0, 2000, true, 2026, null, 2026, 2035 );
		$this->assertSame( array( 10000, 20000, 20000, 20000, 20000, 10000, 0 ), array_slice( array_values( $s ), 0, 7 ) );
		$this->assertSame( 100000, array_sum( $s ) );
	}

	public function test_declining_and_prior_depreciation(): void {
		$this->assertSame( array( 2026 => 50000, 2027 => 25000, 2028 => 12500 ), DoubleEntryRules::schedule( 100000, 0, 5000, false, 2026, null, 2026, 2028, DoubleEntryRules::DECLINING ) );
		$this->assertSame( array( 2026 => 5000, 2027 => 0 ), DoubleEntryRules::schedule( 100000, 95000, 2000, true, 2020, null, 2026, 2027 ) );
	}

	public function test_disposal_year(): void {
		$this->assertSame( array( 2026 => 20000 ), DoubleEntryRules::schedule( 100000, 0, 2000, false, 2026, 2027, 2026, 2030 ) );
		$this->assertSame( array( 2026 => 20000, 2027 => 10000 ), DoubleEntryRules::schedule( 100000, 0, 2000, false, 2026, 2027, 2026, 2030, DoubleEntryRules::STRAIGHT, 5000 ) );
		$this->assertSame( 10000, DoubleEntryRules::part_of_year( '2026-01-01', '2026-12-31', '2026-12-31' ) );
		$this->assertSame( 27, DoubleEntryRules::part_of_year( '2026-01-01', '2026-12-31', '2026-01-01' ) );
	}

	/** Gli stessi numeri della prova del gestionale (FundRuleTest, D23). */
	public function test_fund_counterpart_follows_the_choices_without_changing_the_total(): void {
		foreach ( DoubleEntryRules::FUND_ACCOUNTS as $code ) {
			$this->assertTrue( ChartOfAccounts::exists( $code ), $code );
		}
		$rows = array(
			array( 'fund' => 1, 'release' => true, 'code' => '', 'ever' => 900, 'year' => 900 ),
			array( 'fund' => 1, 'release' => false, 'code' => '', 'ever' => 300, 'year' => 300 ),
			array( 'fund' => 1, 'release' => false, 'code' => 'RG.A.R4', 'ever' => 1200, 'year' => 1200 ),
			array( 'fund' => 1, 'release' => false, 'code' => 'RG.A.R10', 'ever' => 600, 'year' => 600 ),
		);
		$this->assertSame( array( 'RG.A.C6' => 1200 ), DoubleEntryRules::fund_counterpart( $rows, false, false, 0 ) );
		$this->assertSame( array( 'RG.A.C6' => 2100, 'RG.A.R10' => -900 ), DoubleEntryRules::fund_counterpart( $rows, false, true, 0 ) );
		$this->assertSame( array( 'RG.A.C6' => 300, 'RG.A.R10' => -300, 'RG.A.R4' => 1200 ), DoubleEntryRules::fund_counterpart( $rows, true, true, 0 ) );
		$this->assertSame( array( 'RG.A.R10' => 400, 'RG.A.R4' => 800 ), DoubleEntryRules::fund_counterpart( $rows, true, false, 0 ) );
		$this->assertSame( 1250, array_sum( DoubleEntryRules::fund_counterpart( $rows, true, false, 50 ) ) );
	}

	public function test_dates(): void {
		$this->assertTrue( DoubleEntryRules::is_date( '2028-02-29' ) );
		$this->assertFalse( DoubleEntryRules::is_date( '2027-02-29' ) );
		$this->assertFalse( DoubleEntryRules::is_date( '' ) );
	}

	public function test_statements_add_up(): void {
		$op = FinancialStatements::operating( array( 'RG.A.R1' => -10000, 'RG.A.C2' => 4000, 'RG.I' => 500 ), null );
		$this->assertSame( 6000, $op['before_taxes'][0] );
		$this->assertSame( 5500, $op['result'][0] );
		$this->assertFalse( $op['previous'] );
		$sheet = FinancialStatements::sheet( FinancialStatements::by_base( array( 'SP.C.IV.3' => 5000, 'SP.C.IV.3.1' => 500, ChartOfAccounts::RESULT => -5500 ) ), array() );
		$this->assertSame( 5500, $sheet['total_assets'][0] );
		$this->assertSame( 5500, $sheet['total_liabilities'][0] );
		$this->assertTrue( $sheet['previous'] );
	}
}
