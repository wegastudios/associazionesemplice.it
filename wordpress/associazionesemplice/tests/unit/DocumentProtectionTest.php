<?php
use AssociazioneSemplice\DocumentRules;
use PHPUnit\Framework\TestCase;

/** Cosa la pulizia in blocco dei documenti non tocca mai. */
final class DocumentProtectionTest extends TestCase {

	public function test_minutes_accounts_and_receipts_are_protected(): void {
		foreach ( array( array( 'Verbali firmati', 'Maggio' ), array( 'Altro', 'VERBALE del direttivo' ), array( 'Assemblee', 'x' ), array( '', 'Rendiconto 2025' ), array( 'Bilanci', 'x' ), array( 'Altro', 'Libro soci 2024' ), array( 'Altro', 'Libri sociali' ), array( 'Ricevute', 'x' ), array( 'Altro', 'Fattura luce' ), array( 'Altro', "rotto \xFF" ) ) as $d ) {
			$this->assertTrue( DocumentRules::is_protected( $d[0], $d[1] ), $d[0] . ' / ' . $d[1] );
		}
	}

	public function test_other_documents_can_be_chosen(): void {
		foreach ( array( array( 'Moduli', 'Domanda di iscrizione' ), array( 'Regolamenti', 'Regolamento palestra' ), array( 'Altro', 'Locandina festa' ), array( '', 'Libretto dei canti' ) ) as $d ) {
			$this->assertFalse( DocumentRules::is_protected( $d[0], $d[1] ), $d[0] . ' / ' . $d[1] );
		}
	}
}
