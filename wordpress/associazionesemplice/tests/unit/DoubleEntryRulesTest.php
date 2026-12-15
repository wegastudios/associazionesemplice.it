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
