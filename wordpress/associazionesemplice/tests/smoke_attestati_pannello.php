<?php
/**
 * Attestati di partecipazione (pannello della segreteria): invio per email con il PDF allegato (alla persona, ai genitori del minore, nessuno senza
 * indirizzo), «Manda a tutti» a tappe con l'esito, la pagina del pannello, i permessi per area e la classificazione delle azioni.
 * Si carica da smoke.php, dopo smoke_attestati_area.php.
 */

use AssociazioneSemplice\Admin\AttestatiPage;
use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\AttestatiMail;
use AssociazioneSemplice\Audit;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\EmployeeRules;
use AssociazioneSemplice\Employees;
use AssociazioneSemplice\Guardians;
use AssociazioneSemplice\LongJob;
use AssociazioneSemplice\MailBudget;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
MailBudget::reset();
$ps_peo  = Plugin::people();
$ps_acts = Plugin::activities();

// Le email non partono: si raccolgono destinatario, oggetto, testo e i primi byte degli allegati (che dopo l'invio non devono restare sul disco)
$ps_mail = array();
$ps_hook = function ( $null, $atts ) use ( &$ps_mail ) {
	$files = array();
	foreach ( (array) ( $atts['attachments'] ?? array() ) as $f ) {
		$files[] = array( 'path' => (string) $f, 'head' => is_readable( $f ) ? (string) file_get_contents( $f, false, null, 0, 4 ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
	$ps_mail[] = array( 'to' => implode( ',', (array) $atts['to'] ), 'subject' => (string) $atts['subject'], 'message' => (string) $atts['message'], 'files' => $files );
	return true;
};
add_filter( 'pre_wp_mail', $ps_hook, 10, 2 );

$ps_mk = function ( string $first, string $last, array $extra = array() ) use ( $ps_peo ): int {
	$id = (int) $ps_peo->create( $extra + array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => $last, 'email' => strtolower( $first . '.' . $last ) . '@example.com' ) );
	$ps_peo->set_membership( $id, Settings::membership_year()->label(), true );
	return $id;
};
$ps_ins  = $ps_mk( 'Ilio', 'Istruttorepannello', array( 'type' => 'volunteer' ) );
$ps_a    = $ps_mk( 'Anna', 'Pannellouno' );
$ps_g    = $ps_mk( 'Gaia', 'Genitorepannello', array( 'birth_date' => '1980-01-01' ) );
$ps_k    = (int) $ps_peo->create( array( 'type' => 'ordinary', 'first_name' => 'Kai', 'last_name' => 'Minorepannello', 'email' => '', 'birth_date' => gmdate( 'Y-m-d', strtotime( '-11 years' ) ) ) );
$ps_n    = $ps_mk( 'Nora', 'Senzaemailpannello', array( 'email' => '' ) );
$ps_d    = $ps_mk( 'Dino', 'Pocopresentepannello' );
Guardians::link( $ps_k, $ps_g );

$ps_sy    = Settings::social_year()->previous();
$ps_start = $ps_sy->start()->format( 'Y-m-d' );
$ps_slots = array();
for ( $d = 1; $d <= 7; $d++ ) {
	$ps_slots[] = array( 'type' => 'weekly', 'day' => $d, 'start' => '18:00', 'end' => '19:00' );
}
$ps_course = function ( string $name, array $who ) use ( $ps_acts, $ps_sy, $ps_slots, $ps_start, $ps_ins, $wpdb ): int {
	$c = (int) $ps_acts->create( array( 'name' => $name, 'social_year' => $ps_sy->label(), 'instructor_person_id' => $ps_ins, 'monthly_fee_cents' => 1000, 'lesson_slots' => $ps_slots ) );
	foreach ( array( 7, 8, 9, 10 ) as $i => $n ) {
		$day = gmdate( 'Y-m-d', strtotime( $ps_start . ' +' . $n . ' days' ) );
		foreach ( $who as $pid => $always ) {
			$wpdb->insert( Db::t( 'attendance' ), array( 'activity_id' => $c, 'lesson_date' => $day, 'person_id' => $pid, 'present' => $always || 0 === $i ? 1 : 0, 'marked_by' => 1, 'marked_at' => Db::now() ) );
		}
	}
	Attestati::set_settings( $c, array( 'enabled' => 1, 'signers' => 'staff', 'min_pct' => 75 ) );
	return $c;
};
$ps_c = $ps_course( 'Ceramica per il pannello', array( $ps_a => true, $ps_k => true, $ps_n => true, $ps_d => false ) );

// Una persona: PDF allegato, oggetto e testo, segnato come mandato, file tolto
$ps_r1 = AttestatiMail::send( $ps_c, $ps_a );
$ps_m  = end( $ps_mail );
asem_ok( 1 === $ps_r1['sent'] && 1 === count( $ps_mail ) && 'anna.pannellouno@example.com' === $ps_m['to'] && false !== strpos( $ps_m['subject'], 'Attestato di partecipazione: Ceramica per il pannello' ), 'attestati per email: parte alla persona, con l\'oggetto dell\'attività' );
asem_ok( 1 === count( $ps_m['files'] ) && '%PDF' === $ps_m['files'][0]['head'] && ! file_exists( $ps_m['files'][0]['path'] ) && 'attestato-' === substr( basename( $ps_m['files'][0]['path'] ), 0, 10 ), 'attestati per email: il PDF è allegato e dopo l\'invio non resta sul disco' );
asem_ok( false !== strpos( $ps_m['message'], 'Ciao Anna' ) && false !== strpos( $ps_m['message'], 'il tuo attestato' ) && false !== strpos( $ps_m['message'], Attestati::number_label( $ps_r1['record'] ) ), 'attestati per email: testo breve con il tu e il numero' );
asem_ok( ! empty( $ps_r1['record']['sent_at'] ) && false !== strpos( (string) wp_json_encode( Audit::recent( 1, 'attestato.sent' ) ), Attestati::number_label( $ps_r1['record'] ) ), 'attestati per email: segnato come mandato, nel registro delle azioni' );
// Il minore: va al genitore
$ps_r2 = AttestatiMail::send( $ps_c, $ps_k );
$ps_m  = end( $ps_mail );
asem_ok( 1 === $ps_r2['sent'] && 'gaia.genitorepannello@example.com' === $ps_m['to'] && false !== strpos( $ps_m['message'], 'di Kai Minorepannello' ), 'attestati per email: quello del minore va al genitore' );
// Senza indirizzo: nulla parte e nulla si rilascia
$ps_before = count( Attestati::issued_for_activity( $ps_c ) );
$ps_r3     = AttestatiMail::send( $ps_c, $ps_n );
asem_ok( 0 === $ps_r3['sent'] && null === $ps_r3['record'] && count( Attestati::issued_for_activity( $ps_c ) ) === $ps_before, 'attestati per email: senza indirizzo non parte nulla e non si rilascia nulla' );
// Sotto la soglia: il motivo
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ps_c, $ps_d ) { AttestatiMail::send( $ps_c, $ps_d ); } ), 'servono almeno' ), 'attestati per email: sotto la soglia non parte, con il motivo' );

// Chi resta da mandare: solo chi è sopra la soglia e non l'ha ancora ricevuto
$ps_o = Attestati::overview( $ps_c );
asem_ok( array( $ps_n ) === AttestatiMail::pending( $ps_c, $ps_o ), 'manda a tutti: restano solo quelli sopra la soglia non ancora mandati' );

// Manda a tutti su un altro corso: due con l'email, una senza
$ps_b    = $ps_mk( 'Bea', 'Pannellodue' );
$ps_c2   = $ps_course( 'Tessitura per il pannello', array( $ps_a => true, $ps_b => true, $ps_n => true, $ps_d => false ) );
$ps_sent = count( $ps_mail );
asem_ok( null !== LongJob::definition( AttestatiMail::JOB ) && 'courses' === EmployeeRules::blocked_by( array( 'courses', 'events' ), LongJob::need( AttestatiMail::JOB ) ), 'manda a tutti: lavoro a tappe dichiarato, con le aree di corsi ed eventi' );
AttestatiMail::start_bulk( $ps_c2 );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ps_c2 ) { AttestatiMail::start_bulk( $ps_c2 ); } ), 'già in corso' ), 'manda a tutti: un secondo invio insieme non parte' );
$ps_st = LongJob::run( AttestatiMail::JOB, INF );
asem_ok( $ps_st && 'finished' === $ps_st['status'] && 2 === $ps_st['result']['sent'] && 1 === $ps_st['result']['noaddr'] && 0 === $ps_st['result']['failed'] && $ps_sent + 2 === count( $ps_mail ), 'manda a tutti: due mandati, uno senza indirizzo' );
$ps_msg = AttestatiMail::result_message( $ps_st['result'] );
asem_ok( false !== strpos( $ps_msg, 'Attestati mandati: 2.' ) && false !== strpos( $ps_msg, '1 senza indirizzo email.' ), 'manda a tutti: l\'esito dice quanti e quanti senza indirizzo' );
asem_ok( array( $ps_n ) === AttestatiMail::pending( $ps_c2, Attestati::overview( $ps_c2 ) ), 'manda a tutti: dopo l\'invio resta solo chi non ha indirizzo' );
LongJob::forget( AttestatiMail::JOB );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ps_c ) { AttestatiMail::start_bulk( $ps_c, '2020-05-01', '2020-04-01' ); } ), 'finisce prima di iniziare' ), 'manda a tutti: periodo sbagliato, con il messaggio di sempre' );
// Tetto orario raggiunto: ci si ferma, gli altri aspettano
$ps_c3 = $ps_course( 'Intaglio per il pannello', array( $ps_a => true, $ps_b => true ) );
$ps_cap = function () {
	return 20;
};
add_filter( 'asem_mail_per_hour', $ps_cap, 99 );
MailBudget::reset();
MailBudget::count( 15 ); // con tetto 20 e 5 riservate alle email singole non resta posto per gli invii a tutti
AttestatiMail::start_bulk( $ps_c3 );
$ps_st = LongJob::run( AttestatiMail::JOB, INF );
asem_ok( $ps_st && 'finished' === $ps_st['status'] && 0 === $ps_st['result']['sent'] && 2 === $ps_st['result']['waiting'] && false !== strpos( AttestatiMail::result_message( $ps_st['result'] ), 'tetto orario' ), 'manda a tutti: con il tetto orario raggiunto si ferma e lo dice' );
LongJob::forget( AttestatiMail::JOB );
remove_filter( 'asem_mail_per_hour', $ps_cap, 99 );
MailBudget::reset();

// La pagina del pannello
$_GET = array( 'page' => AttestatiPage::PAGE, 'activity_id' => (string) $ps_c );
ob_start();
AttestatiPage::render();
$ps_html = (string) ob_get_clean();
asem_ok( false !== strpos( $ps_html, 'Pannellouno Anna' ) && false !== strpos( $ps_html, '4/4' ) && false !== strpos( $ps_html, 'Raggiunge la soglia' ) && false !== strpos( $ps_html, 'action=asem_attestato_pdf' ) && false !== strpos( $ps_html, 'value="asem_attestato_email"' ), 'pannello: partecipanti con presenze, soglia, «Scarica» e «Manda per email»' );
asem_ok( false !== strpos( $ps_html, 'n. ' . Attestati::number_label( $ps_r1['record'] ) ) && false !== strpos( $ps_html, 'mandato il' ) && false !== strpos( $ps_html, 'servono 3 presenze' ), 'pannello: numero già rilasciato, invio fatto, chi non raggiunge la soglia' );
asem_ok( false !== strpos( $ps_html, 'Manda a tutti quelli sopra la soglia' ) && false !== strpos( $ps_html, 'a 1 persona sopra la soglia' ), 'pannello: «Manda a tutti» con la conferma che dice quanti' );
$_GET = array( 'page' => AttestatiPage::PAGE, 'activity_id' => (string) $ps_c, 'from' => '2020-05-01', 'to' => '2020-04-01' );
ob_start();
AttestatiPage::render();
$ps_html = (string) ob_get_clean();
asem_ok( false !== strpos( $ps_html, 'Il periodo finisce prima di iniziare' ) && false !== strpos( $ps_html, 'Pannellouno Anna' ), 'pannello: periodo sbagliato, il messaggio e il periodo di partenza' );
$_GET = array();

// «Scarica» e «Manda per email»: azioni dell'area del tipo dell'attività, come le presenze
foreach ( array( 'asem_attestato_pdf', 'asem_attestato_email', 'asem_attestati_send' ) as $ps_act ) {
	asem_ok( in_array( $ps_act, EmployeeRules::activity_actions(), true ) && array( 'all' => array( EmployeeRules::COURSES ) ) === Employees::activities_need( array( 'activity_id' => $ps_c ), $ps_act ), "pannello: $ps_act chiede l'area Corsi per un corso" );
}
asem_ok( 'courses' === EmployeeRules::blocked_by( array( 'courses', 'events' ), EmployeeRules::page_need( AttestatiPage::PAGE ) ) && null === EmployeeRules::blocked_by( array( 'courses' ), EmployeeRules::page_need( AttestatiPage::PAGE ) ), 'pannello: la pagina si chiude solo a chi non ha né corsi né eventi (poi conta il tipo dell\'attività)' );
$ps_email = AttestatiPage::email( array( 'activity_id' => $ps_c, 'person_id' => $ps_a ) );
asem_ok( false !== strpos( $ps_email[1], 'mandato per email' ) && false !== strpos( (string) asem_throws( function () use ( $ps_c, $ps_n ) { AttestatiPage::email( array( 'activity_id' => $ps_c, 'person_id' => $ps_n ) ); } ), 'indirizzo email' ), 'pannello: «Manda per email» manda, oppure dice che manca l\'indirizzo' );
$ps_all = AttestatiPage::send_all( array( 'activity_id' => $ps_c ) );
asem_ok( false !== strpos( $ps_all[1], '1 senza indirizzo email.' ) && null === LongJob::status( AttestatiMail::JOB ), 'pannello: «Manda a tutti» finisce nella prima tappa e l\'esito arriva nell\'avviso' );

remove_filter( 'pre_wp_mail', $ps_hook, 10 );
