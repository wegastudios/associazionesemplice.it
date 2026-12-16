<?php
use AssociazioneSemplice\AttestatoRules as R;
use PHPUnit\Framework\TestCase;

final class AttestatoRulesTest extends TestCase {

	public function test_defaults_and_clean(): void {
		$d = R::defaults();
		$this->assertSame( 0, $d['enabled'] );
		$this->assertSame( 'president', $d['signers'] );
		$this->assertSame( 75, $d['min_pct'] );
		$this->assertSame( '', $d['custom_text'] );
		$c = R::clean( array( 'enabled' => '1', 'signers' => 'altro', 'min_pct' => '140', 'signer_person_id' => '-3', 'custom_text' => " <b>Testo</b>\n con  spazi " ) );
		$this->assertSame( 1, $c['enabled'] );
		$this->assertSame( 'president', $c['signers'], 'una scelta sconosciuta torna al presidente' );
		$this->assertSame( 100, $c['min_pct'] );
		$this->assertSame( 0, $c['signer_person_id'] );
		$this->assertSame( 'Testo con spazi', $c['custom_text'] );
		$this->assertSame( 75, R::clean( array( 'min_pct' => 'x' ) )['min_pct'] );
		$this->assertSame( array( 'president', 'staff' ), R::signer_roles( 'both' ) );
		$this->assertSame( array( 'staff' ), R::signer_roles( 'staff' ) );
		$this->assertSame( array( 'president' ), R::signer_roles( '' ) );
	}

	public function test_minutes_between(): void {
		$this->assertSame( 90, R::minutes_between( '18:30', '20:00' ) );
		$this->assertSame( 60, R::minutes_between( '9:00', '10:00:00' ) );
		$this->assertNull( R::minutes_between( '20:00', '18:30' ) );
		$this->assertNull( R::minutes_between( '18:30', null ) );
		$this->assertNull( R::minutes_between( '', '' ) );
		$this->assertNull( R::minutes_between( '25:00', '26:00' ) );
	}

	public function test_course_minutes_with_slots_and_moved_lessons(): void {
		$lessons = array(
			array( 'type' => 'weekly', 'day' => 1, 'start' => '18:00', 'end' => '19:30', 'from' => null, 'until' => null ), // lunedì 90'
			array( 'type' => 'weekly', 'day' => 3, 'start' => '18:00', 'end' => '19:00', 'from' => '2026-01-01', 'until' => null ), // mercoledì 60' dal 2026
			array( 'type' => 'weekly', 'day' => 5, 'start' => null, 'end' => null, 'from' => null, 'until' => null ), // venerdì senza orario
			array( 'type' => 'single', 'date' => '2025-12-20', 'start' => '10:00', 'end' => '12:00' ),
		);
		$ex = array(
			array( 'action' => 'move', 'lesson_date' => '2025-11-03', 'new_date' => '2025-11-04', 'new_start' => '17:00', 'new_end' => '19:00' ),
			array( 'action' => 'move', 'lesson_date' => '2025-11-10', 'new_date' => '2025-11-12', 'new_start' => null, 'new_end' => null ),
		);
		$this->assertSame( 90, R::course_minutes( $lessons, $ex, '2025-11-17' ), 'lunedì: orario della lezione settimanale' );
		$this->assertNull( R::course_minutes( $lessons, $ex, '2025-11-19' ), 'mercoledì prima dell\'inizio di quella lezione: nessun orario' );
		$this->assertSame( 60, R::course_minutes( $lessons, $ex, '2026-01-07' ) );
		$this->assertNull( R::course_minutes( $lessons, $ex, '2025-11-21' ), 'venerdì senza orario' );
		$this->assertSame( 120, R::course_minutes( $lessons, $ex, '2025-12-20' ), 'data unica' );
		$this->assertSame( 120, R::course_minutes( $lessons, $ex, '2025-11-04' ), 'lezione spostata con il suo orario nuovo' );
		$this->assertSame( 90, R::course_minutes( $lessons, $ex, '2025-11-12' ), 'spostata senza orario: vale quello della lezione di partenza (lunedì)' );
	}

	public function test_sum_minutes_and_hours(): void {
		$mins = array( '2025-11-03' => 90, '2025-11-10' => 90, '2025-11-17' => null );
		$this->assertSame( 180, R::sum_minutes( array( '2025-11-03' => 1, '2025-11-10' => 1, '2025-11-17' => 0 ), $mins ), 'solo le date in cui c\'era' );
		$this->assertNull( R::sum_minutes( array( '2025-11-03' => 1, '2025-11-17' => 1 ), $mins ), 'una data presente senza orario: le ore non si scrivono' );
		$this->assertNull( R::sum_minutes( array( '2025-11-03' => 0 ), $mins ), 'mai presente: nessuna ora' );
		$this->assertSame( '1,5', R::hours_label( 90 ) );
		$this->assertSame( '10', R::hours_label( 600 ) );
		$this->assertSame( '1,67', R::hours_label( 100 ) );
		$this->assertSame( '0,25', R::hours_label( 15 ) );
	}

	public function test_threshold(): void {
		$this->assertTrue( R::reaches( 3, 4, 75 ), '3 su 4 è il 75%' );
		$this->assertFalse( R::reaches( 2, 3, 75 ), '2 su 3 è il 66%' );
		$this->assertTrue( R::reaches( 7, 9, 75 ) );
		$this->assertFalse( R::reaches( 6, 9, 75 ) );
		$this->assertFalse( R::reaches( 0, 0, 0 ), 'senza incontri nessun attestato' );
		$this->assertFalse( R::reaches( 0, 5, 0 ), 'con soglia 0 serve comunque una presenza' );
		$this->assertSame( 7, R::needed( 9, 75 ) );
		$this->assertSame( 3, R::needed( 4, 75 ) );
		$this->assertSame( 66, R::pct( 2, 3 ) );
		$this->assertSame( 0, R::pct( 0, 0 ) );
	}

	public function test_outcome_waits_for_the_last_date(): void {
		$o = R::outcome( 8, 10, 75, '2026-06-15', '2026-06-15' );
		$this->assertTrue( $o['reaches'] );
		$this->assertFalse( $o['eligible'], 'il giorno dell\'ultimo incontro non ancora' );
		$this->assertSame( '2026-06-16', $o['available_from'] );
		$this->assertTrue( R::outcome( 8, 10, 75, '2026-06-15', '2026-06-16' )['eligible'] );
		$low = R::outcome( 5, 10, 75, '2026-06-15', '2026-07-01' );
		$this->assertFalse( $low['eligible'] );
		$this->assertSame( 8, $low['needed'] );
		$this->assertSame( 50, $low['pct'] );
		$this->assertFalse( R::outcome( 8, 10, 75, '', '2026-07-01' )['eligible'], 'senza date nel periodo nessun attestato' );
	}

	public function test_periods(): void {
		$this->assertSame( array( '2025-09-01', '2026-08-31' ), R::course_period( '2025-09-01', '2026-08-31' ) );
		$this->assertSame( array( '2025-10-06', '2026-05-31' ), R::course_period( '2025-09-01', '2026-08-31', '2025-10-06', '2026-05-31' ), 'stretto alle date del corso' );
		$this->assertSame( array( '2025-09-01', '2026-08-31' ), R::course_period( '2025-09-01', '2026-08-31', '2024-01-01', '2027-01-01' ), 'mai fuori dall\'anno delle attività' );
		$this->assertSame( array( '2026-01-10', '2026-03-31' ), R::custom_period( '2026-01-10', '2026-03-31' ) );
		$this->expectException( \InvalidArgumentException::class );
		R::custom_period( '2026-03-31', '2026-01-10' );
	}

	public function test_custom_period_needs_two_dates(): void {
		$this->expectException( \InvalidArgumentException::class );
		R::custom_period( '2026-02-30', '2026-03-31' );
	}

	public function test_number_is_progressive_per_year_and_reused(): void {
		$issued = array(
			array( 'activity_id' => 5, 'person_id' => 1, 'period_from' => '2025-09-01', 'period_to' => '2026-08-31', 'year' => 2026, 'numero' => 1 ),
			array( 'activity_id' => 5, 'person_id' => 2, 'period_from' => '2025-09-01', 'period_to' => '2026-08-31', 'year' => 2026, 'numero' => 2 ),
			array( 'activity_id' => 9, 'person_id' => 1, 'period_from' => '2024-09-01', 'period_to' => '2025-08-31', 'year' => 2025, 'numero' => 7 ),
		);
		$this->assertSame( array( 'year' => 2026, 'numero' => 2, 'reused' => true ), R::pick_number( $issued, 5, 2, '2025-09-01', '2026-08-31', 2027 ), 'stessa attività, persona e periodo: stesso numero, anche l\'anno dopo' );
		$this->assertSame( array( 'year' => 2026, 'numero' => 3, 'reused' => false ), R::pick_number( $issued, 5, 3, '2025-09-01', '2026-08-31', 2026 ) );
		$this->assertSame( array( 'year' => 2026, 'numero' => 3, 'reused' => false ), R::pick_number( $issued, 5, 1, '2026-01-01', '2026-03-31', 2026 ), 'un periodo diverso è un attestato nuovo' );
		$this->assertSame( array( 'year' => 2027, 'numero' => 1, 'reused' => false ), R::pick_number( $issued, 5, 3, '2026-09-01', '2027-08-31', 2027 ), 'anno nuovo: si riparte da 1' );
		$this->assertSame( 1, R::next_number( null ) );
		$this->assertSame( 8, R::next_number( 7 ) );
	}

	public function test_render_singular_with_one(): void {
		$v = array( 'nome' => 'Anna', 'cognome' => 'Rossi', 'attivita' => 'Yoga', 'dal' => '2025-09-01', 'al' => '2026-06-30', 'presenze' => 1, 'totale' => 1, 'minuti' => 60, 'associazione' => 'ASD Prova' );
		$this->assertSame( 'Si attesta che Anna Rossi ha partecipato a «Yoga» dal 01/09/2025 al 30/06/2026, con 1 presenza su 1 incontro, per un totale di 1 ora.', R::render( R::DEFAULT_TEXT, $v ) );
		$v['minuti'] = 90;
		$this->assertStringContainsString( 'per un totale di 1,5 ore.', R::render( R::DEFAULT_TEXT, $v ) );
	}

	public function test_render_with_and_without_hours(): void {
		$v = array( 'nome' => 'Anna', 'cognome' => 'Rossi', 'attivita' => 'Yoga', 'dal' => '2025-09-01', 'al' => '2026-06-30', 'presenze' => 20, 'totale' => 25, 'minuti' => 1800, 'associazione' => 'ASD Prova' );
		$this->assertSame( 'Si attesta che Anna Rossi ha partecipato a «Yoga» dal 01/09/2025 al 30/06/2026, con 20 presenze su 25 incontri, per un totale di 30 ore.', R::render( R::DEFAULT_TEXT, $v ) );
		$this->assertSame( R::DEFAULT_TEXT_NO_HOURS, R::without_hours( R::DEFAULT_TEXT ), 'senza orari il modello di partenza perde la parte con le ore' );
		$v['minuti'] = null;
		$this->assertSame( 'Si attesta che Anna Rossi ha partecipato a «Yoga» dal 01/09/2025 al 30/06/2026, con 20 presenze su 25 incontri.', R::render( R::DEFAULT_TEXT, $v ) );
		$this->assertSame( 'Anna ha fatto 20 incontri con ASD Prova.', R::render( '{nome} ha fatto {presenze} incontri con {associazione}; in tutto {ore} ore.', $v ), 'anche un testo proprio perde la parte con le ore' );
		$this->assertSame( R::render( R::DEFAULT_TEXT, $v ), R::render( '  ', $v ), 'testo vuoto = modello di partenza' );
	}

	public function test_render_is_single_pass(): void {
		$v = array( 'nome' => '{cognome}', 'cognome' => 'Rossi', 'attivita' => 'Corso {ore}', 'dal' => '2026-01-01', 'al' => '2026-01-31', 'presenze' => 1, 'totale' => 1, 'minuti' => 60, 'associazione' => '' );
		$this->assertSame( '{cognome} Rossi · Corso {ore} · 1', R::render( '{nome} {cognome} · {attivita} · {ore}', $v ), 'i valori non si sostituiscono di nuovo' );
	}

	public function test_footer_default(): void {
		$this->assertSame( 'Attestato di partecipazione rilasciato dall\'associazione. Non costituisce titolo formativo riconosciuto.', R::DEFAULT_FOOTER );
		$this->assertSame( 300, strlen( R::clean_text( str_repeat( 'a', 400 ), R::MAX_FOOTER ) ) );
	}
}
