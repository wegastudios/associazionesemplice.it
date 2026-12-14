<?php
use AssociazioneSemplice\MinuteSignRules;
use PHPUnit\Framework\TestCase;

/** Verbale firmato: lettura della firma PAdES, stato e tipi di file (la prova con i file veri è in tests/smoke_firma_verbali.php). */
final class MinuteSignRulesTest extends TestCase {

	private function signed_pdf( string $name, string $date = '20261214103000+01\'00\'' ): string {
		return "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n5 0 obj\n<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached /ByteRange [0 120 2000 300] /Contents <00> /Name ({$name}) /M (D:{$date}) >>\nendobj\n%%EOF\n";
	}

	public function test_reads_name_and_date_of_a_pades_signature(): void {
		$r = MinuteSignRules::pades( $this->signed_pdf( 'MARIO ROSSI' ) );
		$this->assertTrue( $r['signed'] );
		$this->assertSame( array( 'MARIO ROSSI' ), $r['names'] );
		$this->assertSame( array( '2026-12-14' ), $r['dates'] );
	}

	public function test_two_signers_and_escapes(): void {
		$pdf = $this->signed_pdf( 'Anna D\\(Amico\\)' ) . $this->signed_pdf( 'Luigi Bianchi', '20261215' );
		$r   = MinuteSignRules::pades( $pdf );
		$this->assertSame( array( 'Anna D(Amico)', 'Luigi Bianchi' ), $r['names'] );
		$this->assertSame( array( '2026-12-14', '2026-12-15' ), $r['dates'] );
	}

	public function test_utf16_names(): void {
		$this->assertSame( 'Nicolò', MinuteSignRules::pdf_string( "\xFE\xFF" . mb_convert_encoding( 'Nicolò', 'UTF-16BE', 'UTF-8' ) ) );
	}

	public function test_plain_pdf_is_not_signed(): void {
		$r = MinuteSignRules::pades( "%PDF-1.4\n1 0 obj << /Type /Catalog /Name (Non firma) >> endobj\n%%EOF" );
		$this->assertFalse( $r['signed'] );
		$this->assertSame( array(), $r['names'] );
	}

	public function test_kind_and_extensions(): void {
		$this->assertSame( MinuteSignRules::DIGITAL, MinuteSignRules::kind_for( 'pdf', true ) );
		$this->assertSame( MinuteSignRules::HAND, MinuteSignRules::kind_for( 'pdf', false ) );
		$this->assertSame( MinuteSignRules::HAND, MinuteSignRules::kind_for( 'jpg', false ) );
		$this->assertTrue( MinuteSignRules::extension_ok( 'PDF' ) );
		$this->assertFalse( MinuteSignRules::extension_ok( 'docx' ) );
		$this->assertSame( 'Da firmare', MinuteSignRules::label( null ) );
		$this->assertSame( 'Firmato digitalmente', MinuteSignRules::label( MinuteSignRules::DIGITAL ) );
	}
}
