<?php
/**
 * Attestati di partecipazione (motore): schema Pro 21, impostazioni dell'attività, presenze e ore dal registro, soglia, numero che non si raddoppia,
 * testo, destinatari, firme cifrate (salvataggio, lettura, cancellazione, anonimizzazione, esportazione). Si carica da smoke.php.
 */

use AssociazioneSemplice\Admin\AttestatiPanels;
use AssociazioneSemplice\Admin\SignatureActions;
use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\AttestatoRules;
use AssociazioneSemplice\Audit;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\Guardians;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Privacy;
use AssociazioneSemplice\PrivateFiles;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\SignatureImage;
use AssociazioneSemplice\Signatures;

global $wpdb;
wp_set_current_user( 1 );
$ap_peo  = Plugin::people();
$ap_acts = Plugin::activities();

// Schema e funzione
asem_ok( Edition::has( 'attestati' ), 'attestati: la funzione c\'è con il Pro' );
$ap_tables = array_filter( array( 'attestato_activities', 'signatures', 'attestati' ), function ( $t ) use ( $wpdb ) {
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Db::t( $t ) ) );
} );
asem_ok( '21' === (string) get_option( 'asem_pro_db_version' ) && 3 === count( $ap_tables ), 'attestati: schema Pro 21 con le tre tabelle' );
asem_ok( in_array( 'signatures', array_column( PrivateFiles::sources(), 'key' ), true ), 'firme: tra i file riservati (cifratura, verifica, copie di sicurezza)' );

// Un corso dell'anno delle attività passato, con una lezione di un'ora ogni giorno: quattro incontri registrati
$ap_sy    = Settings::social_year()->previous();
$ap_start = $ap_sy->start()->format( 'Y-m-d' );
$ap_end   = $ap_sy->end()->format( 'Y-m-d' );
$ap_day   = function ( int $n ) use ( $ap_start ): string {
	return gmdate( 'Y-m-d', strtotime( $ap_start . ' +' . $n . ' days' ) );
};
$ap_mk = function ( string $first, string $last, array $extra = array() ) use ( $ap_peo ): int {
	return (int) $ap_peo->create( $extra + array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => $last, 'email' => strtolower( $first . '.' . $last ) . '@example.com' ) );
};
$ap_ins   = $ap_mk( 'Irma', 'Istruttriceattestati', array( 'type' => 'volunteer' ) ); // il referente è un volontario o un socio
$ap_a     = $ap_mk( 'Alba', 'Semprepresente' );
$ap_b     = $ap_mk( 'Bice', 'Pocopresente' );
$ap_slots = array();
for ( $d = 1; $d <= 7; $d++ ) {
	$ap_slots[] = array( 'type' => 'weekly', 'day' => $d, 'start' => '18:00', 'end' => '19:00' );
}
$ap_c     = (int) $ap_acts->create( array( 'name' => 'Corso con attestato', 'social_year' => $ap_sy->label(), 'instructor_person_id' => $ap_ins, 'monthly_fee_cents' => 1000, 'lesson_slots' => $ap_slots ) );
$ap_dates = array( $ap_day( 7 ), $ap_day( 8 ), $ap_day( 9 ), $ap_day( 10 ) );
foreach ( $ap_dates as $i => $d ) {
	foreach ( array( $ap_a => 1, $ap_b => $i < 2 ? 1 : 0 ) as $pid => $present ) {
		$wpdb->insert( Db::t( 'attendance' ), array( 'activity_id' => $ap_c, 'lesson_date' => $d, 'person_id' => $pid, 'present' => $present, 'marked_by' => 1, 'marked_at' => Db::now() ) );
	}
}

// Impostazioni dell'attività
$ap_s = Attestati::settings( $ap_c );
asem_ok( 0 === $ap_s['enabled'] && 'president' === $ap_s['signers'] && 75 === $ap_s['min_pct'], 'attestati: di partenza spento, firma del presidente, soglia 75%' );
asem_ok( null !== asem_throws( function () use ( $ap_c, $ap_a ) { Attestati::issue( $ap_c, $ap_a ); } ), 'attestati: un\'attività che non lo rilascia non dà l\'attestato' );
Attestati::set_settings( $ap_c, array( 'enabled' => 1, 'signers' => 'both', 'signer_person_id' => $ap_a, 'min_pct' => 75 ) );
$ap_s = Attestati::settings( $ap_c );
asem_ok( 1 === $ap_s['enabled'] && 'both' === $ap_s['signers'] && 0 === $ap_s['signer_person_id'], 'attestati: salvate; chi non è dell\'attività non firma (si torna all\'istruttore)' );
asem_ok( array( $ap_c => true ) === Attestati::enabled_among( array( $ap_c, 999999 ) ), 'attestati: attività con l\'attestato acceso' );

// Calcolo: periodo = anno delle attività, incontri = solo le date registrate, ore dagli orari
$ap_o = Attestati::overview( $ap_c );
$ap_p = array();
foreach ( $ap_o['people'] as $r ) {
	$ap_p[ $r['person_id'] ] = $r;
}
asem_ok( $ap_start === $ap_o['period']['from'] && $ap_end === $ap_o['period']['to'] && $ap_end === $ap_o['period']['last'], 'attestati: il periodo di un corso è l\'anno delle attività' );
asem_ok( isset( $ap_p[ $ap_a ], $ap_p[ $ap_b ] ) && 4 === $ap_p[ $ap_a ]['presenze'] && 4 === $ap_p[ $ap_a ]['totale'] && 240 === $ap_p[ $ap_a ]['minuti'] && $ap_p[ $ap_a ]['eligible'], 'attestati: 4 presenze su 4 incontri registrati, 4 ore, sopra la soglia' );
asem_ok( 2 === $ap_p[ $ap_b ]['presenze'] && 120 === $ap_p[ $ap_b ]['minuti'] && ! $ap_p[ $ap_b ]['eligible'] && 3 === $ap_p[ $ap_b ]['needed'], 'attestati: 2 su 4 è sotto la soglia del 75% (ne servono 3)' );
asem_ok( false !== strpos( Attestati::reason_not_eligible( $ap_p[ $ap_b ] ), 'servono almeno 3 presenze su 4' ), 'attestati: sotto la soglia si dice quante presenze servono' );
asem_ok( 90 === AttestatoRules::course_minutes( array( array( 'type' => 'weekly', 'day' => 1, 'start' => '18:00', 'end' => '19:30', 'from' => null, 'until' => null ) ), array(), '2026-11-30' ), 'attestati: le ore dagli orari delle lezioni' );

// Registro: numero progressivo per anno, stesso numero per la stessa attività, persona e periodo
$ap_r1 = Attestati::issue( $ap_c, $ap_a );
$ap_r2 = Attestati::issue( $ap_c, $ap_a, '', '', Attestati::BY_MEMBER );
asem_ok( (int) $ap_r1['id'] === (int) $ap_r2['id'] && (int) $ap_r1['numero'] === (int) $ap_r2['numero'] && (int) substr( Db::today(), 0, 4 ) === (int) $ap_r1['year'], 'attestati: rilasciato di nuovo, stesso numero (niente doppioni)' );
$ap_r3 = Attestati::issue( $ap_c, $ap_a, $ap_day( 0 ), $ap_day( 8 ) );
asem_ok( (int) $ap_r3['numero'] === (int) $ap_r1['numero'] + 1 && 2 === (int) $ap_r3['totale'] && 120 === (int) $ap_r3['minuti'], 'attestati: un periodo scelto dalla segreteria è un attestato nuovo, con il numero dopo' );
asem_ok( null !== asem_throws( function () use ( $ap_c, $ap_b ) { Attestati::issue( $ap_c, $ap_b ); } ) && null !== asem_throws( function () use ( $ap_c, $ap_a, $ap_day ) { Attestati::issue( $ap_c, $ap_a, $ap_day( 9 ), $ap_day( 1 ) ); } ), 'attestati: sotto la soglia o con un periodo rovesciato non si rilascia' );
$ap_au = Audit::recent( 10, 'attestato.issued' );
asem_ok( count( $ap_au ) >= 3 && false === strpos( wp_json_encode( $ap_au ), 'Semprepresente' ), 'attestati: ogni rilascio nel registro delle azioni, senza nomi' );
Attestati::mark_sent( (int) $ap_r1['id'] );
asem_ok( ! empty( Attestati::get( (int) $ap_r1['id'] )['sent_at'] ), 'attestati: l\'invio si ricorda' );

// Testo, firmatari e destinatari
$ap_doc = Attestati::document( (int) $ap_r1['id'] );
asem_ok( false !== strpos( $ap_doc['text'], 'Si attesta che Alba Semprepresente ha partecipato a «Corso con attestato»' ) && false !== strpos( $ap_doc['text'], 'con 4 presenze su 4 incontri, per un totale di 4 ore.' ) && AttestatoRules::DEFAULT_FOOTER === $ap_doc['footer'], 'attestati: testo dal modello generale e riga in fondo di partenza' );
Settings::update( array( 'attestato_footer_on' => 0 ) );
asem_ok( '' === Attestati::footer(), 'attestati: la riga in fondo si spegne' );
Settings::update( array( 'attestato_footer_on' => 1 ) );
Attestati::set_settings( $ap_c, array( 'enabled' => 1, 'signers' => 'both', 'min_pct' => 75, 'custom_text' => '{nome} {cognome}: {presenze}/{totale}, {ore} ore.' ) );
asem_ok( 'Alba Semprepresente: 4/4, 4 ore.' === Attestati::document( (int) $ap_r1['id'] )['text'], 'attestati: il testo proprio dell\'attività' );
$ap_sig   = Attestati::signers( $ap_c );
$ap_roles = array_column( $ap_sig, 'role' );
$ap_pres  = Attestati::president();
asem_ok( in_array( 'staff', $ap_roles, true ) && $ap_ins === (int) $ap_sig[ array_search( 'staff', $ap_roles, true ) ]['person_id'] && 'L\'istruttore' === $ap_sig[ array_search( 'staff', $ap_roles, true ) ]['label'], 'attestati: firma l\'istruttore del corso' );
asem_ok( ( null !== $ap_pres ) === in_array( 'president', $ap_roles, true ), 'attestati: firma il presidente, se è indicato in anagrafica' );
asem_ok( false !== strpos( implode( ' ', Attestati::warnings( $ap_c ) ), 'Irma Istruttriceattestati non ha ancora caricato la firma' ), 'attestati: avviso se manca la firma di chi firma' );
$ap_rc = Attestati::recipients( $ap_a );
asem_ok( 1 === count( $ap_rc ) && 'alba.semprepresente@example.com' === $ap_rc[0]['email'], 'attestati: l\'attestato va alla persona' );
$ap_mum = $ap_mk( 'Mara', 'Genitoreattestato', array( 'birth_date' => '1980-01-01' ) );
$ap_kid = (int) $ap_peo->create( array( 'type' => 'ordinary', 'first_name' => 'Nico', 'last_name' => 'Minoreattestato', 'email' => 'nico.minoreattestato@example.com', 'birth_date' => gmdate( 'Y-m-d', strtotime( '-11 years' ) ) ) );
Guardians::link( $ap_kid, $ap_mum );
$ap_rk = Attestati::recipients( $ap_kid );
asem_ok( 1 === count( $ap_rk ) && 'mara.genitoreattestato@example.com' === $ap_rk[0]['email'] && '' !== $ap_rk[0]['about'], 'attestati: quello di un minore va al genitore' );

// Firme
if ( SignatureImage::gd_available() ) {
	$ap_img = function (): string {
		$im = imagecreatetruecolor( 900, 600 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 240, 240, 236 ) );
		$c = imagecolorallocate( $im, 20, 20, 25 );
		imagesetthickness( $im, 4 );
		for ( $k = 0; $k < 6; $k++ ) {
			imagearc( $im, 220 + $k * 50, 280, 60, 50, 180, 360, $c );
			imagearc( $im, 245 + $k * 50, 280, 60, 50, 0, 180, $c );
		}
		imageline( $im, 210, 320, 540, 310, $c );
		ob_start();
		imagejpeg( $im, null, 90 );
		imagedestroy( $im );
		return (string) ob_get_clean();
	};
	$ap_png = Signatures::process( $ap_img() )['png'];
	Signatures::save_png( $ap_ins, $ap_png );
	$ap_row  = Signatures::get( $ap_ins );
	$ap_path = Attachments::dir() . '/' . AttachmentRules::stored_name( (string) $ap_row['file_stored'] );
	asem_ok( Signatures::has( $ap_ins ) && 1 === (int) $ap_row['enc_ver'] && is_file( $ap_path ) && false === strpos( (string) file_get_contents( $ap_path ), 'IHDR' ), 'firme: salvata cifrata nella cartella riservata' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	asem_ok( $ap_png === Signatures::bytes( $ap_ins ) && is_array( \AssociazioneSemplice\Pdf::load_image( Signatures::bytes( $ap_ins ) ) ), 'firme: si rilegge uguale e il PDF la sa usare' );
	asem_ok( false === strpos( implode( ' ', Attestati::warnings( $ap_c ) ), 'Irma Istruttriceattestati' ) && in_array( true, array_column( Attestati::signers( $ap_c ), 'has_signature' ), true ), 'firme: caricata, l\'avviso sparisce' );
	$ap_exp = Privacy::export( $ap_ins );
	asem_ok( 0 === strpos( (string) ( $ap_exp['firma_attestati'] ?? '' ), 'data:image/png;base64,' ), 'firme: nell\'esportazione dei dati come immagine leggibile' );
	asem_ok( 2 <= count( Privacy::export( $ap_a )['attestati_di_partecipazione'] ?? array() ), 'attestati: nell\'esportazione dei dati della persona' );
	Signatures::save_png( $ap_ins, $ap_png ); // sostituita: la vecchia non resta sul disco
	asem_ok( ! is_file( $ap_path ) && Signatures::has( $ap_ins ), 'firme: sostituita, il file di prima è cancellato' );
	$ap_path = Attachments::dir() . '/' . AttachmentRules::stored_name( (string) Signatures::get( $ap_ins )['file_stored'] );
	asem_ok( Signatures::delete( $ap_ins ) && ! Signatures::has( $ap_ins ) && ! is_file( $ap_path ) && '' === Signatures::bytes( $ap_ins ), 'firme: tolta, riga e file cancellati' );
	$ap_x = $ap_mk( 'Ugo', 'Firmaanonima' );
	Signatures::save_png( $ap_x, $ap_png );
	$ap_path = Attachments::dir() . '/' . AttachmentRules::stored_name( (string) Signatures::get( $ap_x )['file_stored'] );
	Privacy::anonymize( asem_ready_to_delete( $ap_x ) );
	asem_ok( ! Signatures::has( $ap_x ) && ! is_file( $ap_path ), 'firme: l\'anonimizzazione cancella la firma' );
	asem_ok( '' !== (string) asem_throws( function () { Signatures::process( str_repeat( "\xFF", 10 ) ); } ) && '' !== (string) asem_throws( function () use ( $ap_a ) { Signatures::save_png( $ap_a, 'non un png' ); } ), 'firme: un file che non è un\'immagine non si salva' );
} else {
	asem_ok( true, 'firme: GD non disponibile sul server di prova, sistemazione non provata qui' );
}

// Pannello (2/4): riquadro nella scheda dell'attività, impostazioni, firma nella scheda della persona
$ap_row_html = AttestatiPanels::activity_row( $ap_c );
asem_ok( false !== strpos( $ap_row_html, 'Attestato di partecipazione' ) && false !== strpos( $ap_row_html, 'name="attestato_present"' ) && false !== strpos( $ap_row_html, 'Rilascia l&#039;attestato' ) && false !== strpos( $ap_row_html, 'name="attestato_signers" value="both"' ) && false !== strpos( $ap_row_html, 'name="attestato_min_pct"' ) && false !== strpos( $ap_row_html, 'name="attestato_text"' ) && false !== strpos( $ap_row_html, '{presenze}' ) && false !== strpos( $ap_row_html, 'modello generale' ) && false !== strpos( $ap_row_html, 'notice-warning' ), 'attestati: riquadro nella scheda del corso, con i segnaposto e gli avvisi' );
asem_ok( 1 === count( array_filter( apply_filters( 'asem_activity_form_rows', array(), $ap_c ), function ( $r ) {
	return false !== strpos( (string) $r, 'attestato_present' );
} ) ) && false !== strpos( AttestatiPanels::activity_row( null ), 'dopo averla salvata', 0 ), 'attestati: il riquadro compare nel modulo dell\'attività (anche in quello nuovo)' );
apply_filters( 'asem_activity_saved', array(), $ap_c, array( 'attestato_present' => 1, 'attestato_on' => 1, 'attestato_signers' => 'staff', 'attestato_signer_person_id' => (string) $ap_ins, 'attestato_min_pct' => '60', 'attestato_text' => 'Prova {nome}' ) );
$ap_s = Attestati::settings( $ap_c );
asem_ok( 1 === $ap_s['enabled'] && 'staff' === $ap_s['signers'] && $ap_ins === $ap_s['signer_person_id'] && 60 === $ap_s['min_pct'] && 'Prova {nome}' === $ap_s['custom_text'], 'attestati: il modulo dell\'attività salva casella, firmatari, responsabile, soglia e testo' );
apply_filters( 'asem_activity_saved', array(), $ap_c, array( 'attestato_present' => 1, 'attestato_signers' => 'president' ) );
asem_ok( 0 === Attestati::settings( $ap_c )['enabled'], 'attestati: casella tolta = non rilascia più' );
apply_filters( 'asem_activity_saved', array(), $ap_c, array( 'name' => 'senza riquadro' ) );
asem_ok( 'president' === Attestati::settings( $ap_c )['signers'], 'attestati: un modulo senza il riquadro non tocca le impostazioni' );
$ap_new = (int) $ap_acts->create( array( 'name' => 'Corso senza attestato', 'social_year' => $ap_sy->label() ) );
apply_filters( 'asem_activity_saved', array(), $ap_new, array( 'attestato_present' => 1 ) );
asem_ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'attestato_activities' ) . ' WHERE activity_id = %d', $ap_new ) ), 'attestati: un\'attività che non lo vuole non lascia righe' );
$ap_cs = apply_filters( 'asem_comms_settings', array(), array( 'attestato_text' => 'Attesto che {nome}', 'attestato_footer' => 'Riga mia' ) );
asem_ok( 0 === $ap_cs['attestato_footer_on'] && 'Attesto che {nome}' === $ap_cs['attestato_text'] && 'Riga mia' === $ap_cs['attestato_footer'], 'attestati: le impostazioni generali (testo, riga in fondo spenta se la casella manca)' );
Settings::update( $ap_cs );
asem_ok( 'Attesto che {nome}' === Attestati::template() && '' === Attestati::footer(), 'attestati: modello e riga in fondo salvati nelle impostazioni' );
Settings::update( array( 'attestato_text' => '', 'attestato_footer_on' => 1, 'attestato_footer' => '' ) );
ob_start();
do_action( 'asem_comms_sections', Settings::all() );
$ap_set = (string) ob_get_clean();
asem_ok( false !== strpos( $ap_set, 'name="attestato_text"' ) && false !== strpos( $ap_set, 'name="attestato_footer_on"' ) && false !== strpos( $ap_set, 'Firma del presidente' ), 'attestati: modello, riga in fondo e firma del presidente nelle impostazioni' );
ob_start();
AttestatiPanels::person_panel( $ap_peo->get( $ap_ins ) );
$ap_pan = (string) ob_get_clean();
ob_start();
AttestatiPanels::person_panel( $ap_peo->get( $ap_a ) );
$ap_pan2 = (string) ob_get_clean();
asem_ok( false !== strpos( $ap_pan, 'Firma per gli attestati' ) && false !== strpos( $ap_pan, 'asem_signature_preview' ) && false !== strpos( $ap_pan, 'enctype="multipart/form-data"' ) && false !== strpos( $ap_pan, 'ben illuminata' ) && '' === $ap_pan2, 'attestati: la scheda di un volontario ha il riquadro della firma, quella di un socio qualunque no' );
$ap_need = \AssociazioneSemplice\EmployeeRules::action_need( 'asem_signature_save' );
asem_ok( array( 'all' => array( \AssociazioneSemplice\EmployeeRules::PEOPLE ) ) === $ap_need && array( 'all' => array( \AssociazioneSemplice\EmployeeRules::PEOPLE ) ) === \AssociazioneSemplice\EmployeeRules::action_need( 'asem_signature_preview' ) && array( 'all' => array( \AssociazioneSemplice\EmployeeRules::PEOPLE ) ) === \AssociazioneSemplice\EmployeeRules::action_need( 'asem_signature_delete' ), 'firme: le tre azioni sono dell\'area Anagrafica' );
asem_ok( null !== \AssociazioneSemplice\EmployeeRules::blocked_by( array( \AssociazioneSemplice\EmployeeRules::PEOPLE ), $ap_need ) && null === \AssociazioneSemplice\EmployeeRules::blocked_by( array( \AssociazioneSemplice\EmployeeRules::COLLECT ), $ap_need ), 'firme: un dipendente senza Anagrafica è rifiutato, uno senza altri permessi no' );
// Firma di presidente e vicepresidente: solo amministratori e cariche; le altre a chi ha l'area Anagrafica
$ap_boss = $ap_mk( 'Paola', 'Presidenteattestato' );
$wpdb->update( Db::t( 'people' ), array( 'board_role' => 'president' ), array( 'id' => $ap_boss ) );
$ap_emp = (int) wp_insert_user( array( 'user_login' => 'ap.dipendente', 'user_email' => 'ap.dipendente@example.com', 'user_pass' => wp_generate_password( 20 ), 'role' => Plugin::ROLE_EMPLOYEE ) );
wp_set_current_user( $ap_emp );
$ap_msg = asem_throws( function () use ( $ap_boss ) { SignatureActions::delete( array( 'person_id' => $ap_boss ) ); } );
$ap_msg2 = asem_throws( function () use ( $ap_boss ) { SignatureActions::save( array( 'person_id' => $ap_boss, 'png' => 'AAAA' ) ); } );
ob_start();
AttestatiPanels::signature_inputs( $ap_boss );
$ap_ui = (string) ob_get_clean();
asem_ok( SignatureActions::OFFICERS_NOTE === $ap_msg && SignatureActions::OFFICERS_NOTE === $ap_msg2 && ! SignatureActions::can_change( $ap_boss ) && false !== strpos( $ap_ui, 'solo gli amministratori' ) && false === strpos( $ap_ui, 'type="file"' ), 'firme: un dipendente con Anagrafica è rifiutato sul presidente (server e pulsanti nascosti con la nota)' );
asem_ok( SignatureActions::can_change( $ap_ins ) && SignatureActions::OFFICERS_NOTE !== (string) asem_throws( function () use ( $ap_ins ) { SignatureActions::delete( array( 'person_id' => $ap_ins ) ); } ), 'firme: lo stesso dipendente può cambiare quella di un volontario' );
wp_set_current_user( 1 );
asem_ok( SignatureActions::can_change( $ap_boss ) && SignatureActions::can_change( $ap_ins ) && false !== strpos( (string) ( function () use ( $ap_boss ) { ob_start(); AttestatiPanels::signature_inputs( $ap_boss ); return ob_get_clean(); } )(), 'type="file"' ), 'firme: l\'amministratore può cambiarle entrambe' );
if ( SignatureImage::gd_available() && isset( $ap_png ) ) {
	SignatureActions::save( array( 'person_id' => $ap_boss, 'png' => base64_encode( $ap_png ) ) );
	$ap_aud = Audit::recent( 5, 'signature.saved' );
	asem_ok( Signatures::has( $ap_boss ) && 1 === (int) $ap_aud[0]['user_id'], 'firme: il salvataggio scrive nel registro chi l\'ha fatto' );
	SignatureActions::delete( array( 'person_id' => $ap_boss ) );
	$ap_aud = Audit::recent( 5, 'signature.deleted' );
	asem_ok( ! Signatures::has( $ap_boss ) && 1 === (int) $ap_aud[0]['user_id'], 'firme: la cancellazione scrive nel registro chi l\'ha fatta' );
}
if ( SignatureImage::gd_available() && isset( $ap_png ) ) {
	$ap_back = admin_url( 'admin.php?page=asem-person&id=' . $ap_ins );
	$ap_html = SignatureActions::preview_html( $ap_ins, $ap_png, $ap_back );
	asem_ok( false !== strpos( $ap_html, 'data:image/png;base64,' ) && 2 === substr_count( $ap_html, '<img ' ) && false !== strpos( $ap_html, 'background-image:linear-gradient' ) && false !== strpos( $ap_html, 'value="asem_signature_save"' ) && false !== strpos( $ap_html, 'name="png"' ) && false !== strpos( $ap_html, 'Conferma' ), 'firme: anteprima su fondo bianco e a scacchi, con «Conferma» che rimanda l\'immagine' );
	asem_ok( 0 === strpos( (string) wp_parse_url( $ap_back, PHP_URL_QUERY ), 'page=' ) && false === strpos( $ap_back, 'base64' ), 'firme: nessuna firma né percorso in un indirizzo' );
	$ap_res = SignatureActions::save( array( 'person_id' => $ap_ins, 'png' => base64_encode( $ap_png ), '_back' => $ap_back ) );
	asem_ok( $ap_back === $ap_res[0] && 'Firma salvata.' === $ap_res[1] && Signatures::has( $ap_ins ) && '' !== Signatures::bytes( $ap_ins ), 'firme: la conferma ricontrolla e salva (cifrata)' );
	$ap_enc = Signatures::get( $ap_ins );
	asem_ok( 1 === (int) $ap_enc['enc_ver'], 'firme: salvata dalla conferma, sempre cifrata' );
	ob_start();
	AttestatiPanels::person_panel( $ap_peo->get( $ap_ins ) );
	$ap_pan = (string) ob_get_clean();
	asem_ok( false !== strpos( $ap_pan, 'data:image/png;base64,' ) && false !== strpos( $ap_pan, 'Elimina la firma' ) && false !== strpos( $ap_pan, 'data-confirm=' ), 'firme: la scheda mostra la firma e «Elimina» con la conferma' );
	asem_ok( null !== asem_throws( function () use ( $ap_ins ) { SignatureActions::save( array( 'person_id' => $ap_ins, 'png' => '' ) ); } ) && null !== asem_throws( function () use ( $ap_ins ) { SignatureActions::save( array( 'person_id' => $ap_ins, 'png' => '!!non base64!!' ) ); } ) && null !== asem_throws( function () use ( $ap_ins ) { SignatureActions::save( array( 'person_id' => $ap_ins, 'png' => base64_encode( 'non è un\'immagine' ) ) ); } ) && null !== asem_throws( function () use ( $ap_png ) { SignatureActions::save( array( 'person_id' => 999999, 'png' => base64_encode( $ap_png ) ) ); } ), 'firme: la conferma rifiuta dati vuoti, rovinati, non immagini e persone che non ci sono' );
	$ap_res = SignatureActions::delete( array( 'person_id' => $ap_ins, '_back' => $ap_back ) );
	asem_ok( 'Firma eliminata.' === $ap_res[1] && ! Signatures::has( $ap_ins ), 'firme: «Elimina» toglie la firma' );
	asem_ok( count( Audit::recent( 10, 'signature.saved' ) ) >= 1 && count( Audit::recent( 10, 'signature.deleted' ) ) >= 1, 'firme: caricamento e cancellazione nel registro delle azioni' );
}

// Eliminata l'attività: le impostazioni vanno via, il registro resta
do_action( 'asem_activity_deleted', $ap_c );
asem_ok( 0 === Attestati::settings( $ap_c )['enabled'] && null !== Attestati::get( (int) $ap_r1['id'] ), 'attestati: eliminata l\'attività restano gli attestati rilasciati' );
