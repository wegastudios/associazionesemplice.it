<?php
/**
 * Attestati di partecipazione (motore): schema Pro 21, impostazioni dell'attività, presenze e ore dal registro, soglia, numero che non si raddoppia,
 * testo, destinatari, firme cifrate (salvataggio, lettura, cancellazione, anonimizzazione, esportazione). Si carica da smoke.php.
 */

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
	Privacy::anonymize( $ap_x );
	asem_ok( ! Signatures::has( $ap_x ) && ! is_file( $ap_path ), 'firme: l\'anonimizzazione cancella la firma' );
	asem_ok( '' !== (string) asem_throws( function () { Signatures::process( str_repeat( "\xFF", 10 ) ); } ) && '' !== (string) asem_throws( function () use ( $ap_a ) { Signatures::save_png( $ap_a, 'non un png' ); } ), 'firme: un file che non è un\'immagine non si salva' );
} else {
	asem_ok( true, 'firme: GD non disponibile sul server di prova, sistemazione non provata qui' );
}

// Eliminata l'attività: le impostazioni vanno via, il registro resta
do_action( 'asem_activity_deleted', $ap_c );
asem_ok( 0 === Attestati::settings( $ap_c )['enabled'] && null !== Attestati::get( (int) $ap_r1['id'] ), 'attestati: eliminata l\'attività restano gli attestati rilasciati' );
