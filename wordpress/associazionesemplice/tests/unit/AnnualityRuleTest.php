<?php
use AssociazioneSemplice\CertificateRetention;
use AssociazioneSemplice\Privacy;
use PHPUnit\Framework\TestCase;

/** Regola dell'annualità (10/12/2026): certificati e soci restano finché il loro anno fiscale non è chiuso. */
final class AnnualityRuleTest extends TestCase {

	public function test_certificate_closed_year_now_open_year_after_twelve_months(): void {
		$this->assertTrue( CertificateRetention::manual_allowed( '2026-11-30', '2026-12-10', true ) );
		$this->assertFalse( CertificateRetention::manual_allowed( '2026-11-30', '2026-12-10', false ) );
		$this->assertFalse( CertificateRetention::manual_allowed( '2025-12-11', '2026-12-10', false ) );
		$this->assertTrue( CertificateRetention::manual_allowed( '2025-12-10', '2026-12-10', false ) );
	}

	public function test_member_in_open_year_is_not_yet_a_former_member(): void {
		$this->assertFalse( Privacy::bulk_rule( true, false )['bulk'] );
		$this->assertFalse( Privacy::bulk_rule( false, true )['bulk'] );
		$this->assertTrue( Privacy::bulk_rule( false, false )['bulk'] );
		$this->assertSame( '', Privacy::bulk_rule( false, false )['why'] );
	}
}
