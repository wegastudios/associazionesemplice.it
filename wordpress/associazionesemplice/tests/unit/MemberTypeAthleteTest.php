<?php
use AssociazioneSemplice\MemberType;
use PHPUnit\Framework\TestCase;

final class MemberTypeAthleteTest extends TestCase {

	public function test_athlete_has_a_card_but_is_not_a_member(): void {
		$this->assertTrue( MemberType::is_valid( MemberType::ATHLETE ) );
		$this->assertTrue( MemberType::has_card( MemberType::ATHLETE ) );
		$this->assertTrue( MemberType::pays_fee( MemberType::ATHLETE ) );
		$this->assertTrue( MemberType::can_login( MemberType::ATHLETE ) );
		$this->assertFalse( MemberType::is_member( MemberType::ATHLETE ) );
		$this->assertFalse( MemberType::can_teach( MemberType::ATHLETE ) );
		$this->assertNotContains( MemberType::ATHLETE, MemberType::member_types() );
	}

	public function test_only_members_and_athletes_have_a_card(): void {
		$this->assertFalse( MemberType::has_card( MemberType::GUEST ) );
		$this->assertFalse( MemberType::has_card( MemberType::GUARDIAN ) );
		$this->assertTrue( MemberType::has_card( MemberType::FOUNDER ) );
		$this->assertFalse( MemberType::pays_fee( MemberType::FOUNDER ) );
	}

	public function test_import_words(): void {
		foreach ( array( 'tesserato', 'Tesserata', 'Tesserato sportivo', 'atleta' ) as $w ) {
			$this->assertSame( MemberType::ATHLETE, MemberType::from_text( $w ), $w );
		}
	}
}
