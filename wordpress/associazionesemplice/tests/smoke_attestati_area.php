<?php
/**
 * Attestati di partecipazione (area soci e PDF): il PDF (con e senza firme, con due firmatari, testo accentato e nome lungo che vanno a capo),
 * lo scarico (rifiutato a un altro socio, permesso al genitore del minore, stesso numero la seconda volta), la sezione dell'area soci e
 * «La mia firma» dalla parte del socio (anteprima, conferma, eliminazione). Si carica da smoke.php, dopo smoke_attestati.php.
 */

use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\AttestatoDownload;
use AssociazioneSemplice\AttestatoPdf;
use AssociazioneSemplice\Audit;
use AssociazioneSemplice\Csrf;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Frontend\AttestatiFront;
use AssociazioneSemplice\Guardians;
use AssociazioneSemplice\Pdf;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\SignatureImage;
use AssociazioneSemplice\Signatures;

global $wpdb;
wp_set_current_user( 1 );
$aa_peo  = Plugin::people();
$aa_acts = Plugin::activities();

/** Un PNG RGBA a 8 bit fatto a mano (tratto scuro su fondo trasparente): serve anche dove il server non ha GD. */
$aa_png = function ( int $w = 240, int $h = 80 ): string {
	$raw = '';
	for ( $y = 0; $y < $h; $y++ ) {
		$raw .= "\0";
		for ( $x = 0; $x < $w; $x++ ) {
			$ink  = abs( $y - (int) ( $h / 2 + sin( $x / 12 ) * $h / 4 ) ) < 3;
			$raw .= $ink ? "\x14\x14\x28\xFF" : "\xFF\xFF\xFF\x00";
		}
	}
	$chunk = function ( string $t, string $d ): string {
		return pack( 'N', strlen( $d ) ) . $t . $d . pack( 'N', crc32( $t . $d ) & 0xFFFFFFFF );
	};
	return "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', $w, $h, 8, 6, 0, 0, 0 ) ) . $chunk( 'IDAT', (string) gzcompress( $raw, 9 ) ) . $chunk( 'IEND', '' );
};
/** Il testo delle pagine di un PDF (flussi compressi aperti), per cercarci le parole. */
$aa_text = function ( string $pdf ): string {
	$out = '';
	if ( preg_match_all( '/stream\n(.*?)endstream/s', $pdf, $m ) ) {
		foreach ( $m[1] as $s ) {
			$u    = @gzuncompress( rtrim( $s, "\n" ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- i flussi delle immagini non sono testo
			$out .= false === $u ? '' : $u;
		}
	}
	return $out;
};

// Persone: un istruttore, una socia sempre presente, un socio quasi mai, un genitore con il figlio minore
$aa_mk = function ( string $first, string $last, array $extra = array() ) use ( $aa_peo ): int {
	$id = (int) $aa_peo->create( $extra + array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => $last, 'email' => strtolower( $first . '.' . $last ) . '@example.com' ) );
	$aa_peo->set_membership( $id, Settings::membership_year()->label(), true );
	return $id;
};
$aa_ins = $aa_mk( 'Ivo', 'Firmatarioarea', array( 'type' => 'volunteer' ) );
$aa_m   = $aa_mk( 'Marta', 'Sociaattestato' );
$aa_o   = $aa_mk( 'Otto', 'Altrosocioarea' );
$aa_g   = $aa_mk( 'Gina', 'Genitorearea', array( 'birth_date' => '1980-01-01' ) );
$aa_k   = (int) $aa_peo->create( array( 'type' => 'ordinary', 'first_name' => 'Kim', 'last_name' => 'Minorearea', 'email' => 'kim.minorearea@example.com', 'birth_date' => gmdate( 'Y-m-d', strtotime( '-10 years' ) ) ) );
Guardians::link( $aa_k, $aa_g );
$aa_u = array();
foreach ( array( $aa_ins, $aa_m, $aa_o, $aa_g ) as $pid ) {
	$aa_u[ $pid ] = (int) $aa_peo->ensure_user( $pid );
}

// Un corso dell'anno delle attività passato, con un nome lungo e accentato, quattro incontri registrati
$aa_sy    = Settings::social_year()->previous();
$aa_start = $aa_sy->start()->format( 'Y-m-d' );
$aa_slots = array();
for ( $d = 1; $d <= 7; $d++ ) {
	$aa_slots[] = array( 'type' => 'weekly', 'day' => $d, 'start' => '17:30', 'end' => '19:00' );
}
$aa_name = 'Acquerello e tecniche miste: «Città d\'arte», paesaggi della Valle d\'Aosta e ritratti all\'aperto per principianti e più esperti';
$aa_c    = (int) $aa_acts->create( array( 'name' => $aa_name, 'social_year' => $aa_sy->label(), 'instructor_person_id' => $aa_ins, 'monthly_fee_cents' => 1000, 'lesson_slots' => $aa_slots ) );
foreach ( array( $aa_m, $aa_o, $aa_k ) as $pid ) {
	$wpdb->insert( Db::t( 'enrollments' ), array( 'activity_id' => $aa_c, 'person_id' => $pid, 'start_month' => substr( $aa_start, 0, 7 ), 'created_at' => Db::now() ) );
}
foreach ( array( 7, 8, 9, 10 ) as $i => $n ) {
	$d = gmdate( 'Y-m-d', strtotime( $aa_start . ' +' . $n . ' days' ) );
	foreach ( array( $aa_m => 1, $aa_k => 1, $aa_o => 0 === $i ? 1 : 0 ) as $pid => $present ) {
		$wpdb->insert( Db::t( 'attendance' ), array( 'activity_id' => $aa_c, 'lesson_date' => $d, 'person_id' => $pid, 'present' => $present, 'marked_by' => 1, 'marked_at' => Db::now() ) );
	}
}
Attestati::set_settings( $aa_c, array( 'enabled' => 1, 'signers' => 'staff', 'min_pct' => 75 ) );

// PDF
$aa_rec = Attestati::issue( $aa_c, $aa_m );
$aa_doc = Attestati::document( (int) $aa_rec['id'] );
$aa_p0  = AttestatoPdf::build( $aa_doc, array() );
$aa_t0  = $aa_text( $aa_p0 );
asem_ok( 0 === strpos( $aa_p0, '%PDF' ) && false === strpos( $aa_p0, '/SMask' ) && false !== strpos( $aa_t0, Pdf::encode( 'Attestato di partecipazione' ) ) && false !== strpos( $aa_t0, Pdf::encode( 'Ivo Firmatarioarea' ) ) && false !== strpos( $aa_t0, Pdf::encode( 'L\'istruttore' ) ), 'attestato PDF: senza firma caricata, titolo, nome e carica con la riga vuota' );
asem_ok( false !== strpos( $aa_t0, Pdf::encode( 'N. ' . Attestati::number_label( $aa_rec ) . ' — rilasciato il ' ) ) && false !== strpos( $aa_t0, "Citt\xE0" ) && false !== strpos( $aa_t0, "pi\xF9" ), 'attestato PDF: numero e data, accenti nel testo' );
$aa_lines = Pdf::wrap( $aa_doc['text'], Pdf::W - 2 * AttestatoPdf::MARGIN, 13 );
asem_ok( count( $aa_lines ) >= 3 && max( array_map( function ( $l ) { return Pdf::width( $l, 13 ); }, $aa_lines ) ) <= Pdf::W - 2 * AttestatoPdf::MARGIN && false !== strpos( $aa_t0, Pdf::encode( $aa_lines[1] ) ), 'attestato PDF: il testo con il nome lungo va a capo dentro i margini' );
$aa_sig = $aa_png();
$aa_p1  = AttestatoPdf::build( $aa_doc, array( $aa_ins => $aa_sig ) );
asem_ok( 0 === strpos( $aa_p1, '%PDF' ) && 1 === substr_count( $aa_p1, '/SMask' ), 'attestato PDF: con la firma dell\'istruttore (PNG trasparente)' );
$aa_two                      = $aa_doc;
$aa_two['signers']           = array(
	array( 'role' => 'president', 'person_id' => 999901, 'name' => 'Pia Presidenteprova', 'label' => 'Il presidente' ),
	array( 'role' => 'staff', 'person_id' => $aa_ins, 'name' => 'Ivo Firmatarioarea', 'label' => 'L\'istruttore' ),
);
$aa_two['association']       = 'Associazione culturale e sportiva dilettantistica «Amici dell\'arte e della montagna» di Saint-Vincent';
$aa_p2                       = AttestatoPdf::build( $aa_two, array( 999901 => $aa_sig, $aa_ins => $aa_sig ) );
$aa_t2                       = $aa_text( $aa_p2 );
asem_ok( 0 === strpos( $aa_p2, '%PDF' ) && 2 === substr_count( $aa_p2, '/SMask' ) && false !== strpos( $aa_t2, 'Pia Presidenteprova' ) && false !== strpos( $aa_t2, 'Il presidente' ), 'attestato PDF: due firmatari, due firme' );
asem_ok( 'attestato-' . $aa_rec['numero'] . '-' . $aa_rec['year'] . '.pdf' === AttestatoPdf::filename( $aa_doc ) && 0 === strpos( AttestatoPdf::for_record( (int) $aa_rec['id'] )['pdf'], '%PDF' ), 'attestato PDF: dal registro, con il nome del file' );
Settings::update( array( 'attestato_footer_on' => 0 ) );
asem_ok( false === strpos( $aa_text( AttestatoPdf::build( Attestati::document( (int) $aa_rec['id'] ), array() ) ), Pdf::encode( 'Non costituisce titolo' ) ) && false !== strpos( $aa_t0, Pdf::encode( 'Non costituisce titolo' ) ), 'attestato PDF: la riga in fondo c\'è, e si spegne' );
Settings::update( array( 'attestato_footer_on' => 1 ) );

// Scarico: indirizzo, permessi, freno, stesso numero
$aa_url = AttestatoDownload::url( $aa_c, $aa_m );
asem_ok( false !== strpos( $aa_url, 'action=asem_attestato' ) && false !== strpos( $aa_url, '_wpnonce=' ) && false === strpos( $aa_url, 'png' ), 'attestato: indirizzo di scarico con il codice di sicurezza' );
asem_ok( Plugin::load_for_action( AttestatoDownload::ACTION ) && has_action( 'admin_post_asem_attestato' ) && has_action( 'admin_post_nopriv_asem_attestato' ), 'attestato: il gestore dello scarico si registra quando lo si chiede' );
wp_set_current_user( $aa_u[ $aa_o ] );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $aa_c, $aa_m ) { AttestatoDownload::serve( $aa_c, $aa_m ); } ), 'permesso' ) && ! AttestatoDownload::can( $aa_k ), 'attestato: un altro socio non scarica quello di un altro' );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $aa_c, $aa_o ) { AttestatoDownload::serve( $aa_c, $aa_o ); } ), 'servono almeno 3 presenze' ), 'attestato: sotto la soglia non si scarica, con il motivo' );
wp_set_current_user( $aa_u[ $aa_m ] );
$aa_s1 = AttestatoDownload::serve( $aa_c, $aa_m );
asem_ok( 0 === strpos( $aa_s1['pdf'], '%PDF' ) && (int) $aa_s1['record']['id'] === (int) $aa_rec['id'], 'attestato: la socia scarica il suo, con lo stesso numero già rilasciato' );
wp_set_current_user( $aa_u[ $aa_g ] );
$aa_s2 = AttestatoDownload::serve( $aa_c, $aa_k );
$aa_s3 = AttestatoDownload::serve( $aa_c, $aa_k );
asem_ok( 0 === strpos( $aa_s2['pdf'], '%PDF' ) && Attestati::BY_MEMBER === $aa_s2['record']['issued_by'] && (int) $aa_s2['record']['id'] === (int) $aa_s3['record']['id'] && (int) $aa_s2['record']['person_id'] === $aa_k, 'attestato: il genitore scarica quello del figlio minore, la seconda volta stesso numero' );
asem_ok( false !== strpos( (string) wp_json_encode( Audit::recent( 1, 'attestato.issued' ) ), 'area soci' ), 'attestato: il rilascio dall\'area soci nel registro delle azioni' );

// Area soci: la sezione degli attestati
wp_set_current_user( $aa_u[ $aa_g ] );
$aa_sec = AttestatiFront::section( $aa_peo->get( $aa_g ) );
asem_ok( false !== strpos( $aa_sec, 'Kim Minorearea' ) && false !== strpos( $aa_sec, 'action=asem_attestato' ) && false !== strpos( $aa_sec, 'Scarica l&#039;attestato' ), 'area soci: il genitore vede l\'attestato del figlio con «Scarica l\'attestato»' );
wp_set_current_user( $aa_u[ $aa_o ] );
$aa_sec = AttestatiFront::section( $aa_peo->get( $aa_o ) );
asem_ok( false !== strpos( $aa_sec, 'servono almeno 3 presenze' ) && false === strpos( $aa_sec, 'action=asem_attestato' ), 'area soci: sotto la soglia il motivo, senza pulsante' );
asem_ok( '' === AttestatiFront::section( $aa_peo->get( $aa_ins ) ), 'area soci: chi non ha attività con l\'attestato non vede la sezione' );
$aa_order = AttestatiFront::my_sections( array( 'tessera', 'attivita', 'profilo' ) );
asem_ok( array( 'tessera', 'attivita', 'attestati', 'profilo', 'firma' ) === $aa_order, 'area soci: attestati dopo le attività, la firma dopo il profilo' );
wp_set_current_user( $aa_u[ $aa_m ] );
$aa_area = do_shortcode( '[associazionesemplice_area_soci]' );
asem_ok( false !== strpos( $aa_area, 'id="asemf-attestati"' ) && false !== strpos( html_entity_decode( $aa_area, ENT_QUOTES ), 'Scarica l\'attestato' ), 'area soci: la sezione compare nell\'area della socia' );

// La mia firma, dalla parte del socio
asem_ok( AttestatiFront::is_signer( $aa_ins ) && ! AttestatiFront::is_signer( $aa_o ), 'la mia firma: solo per chi firma gli attestati di un\'attività' );
wp_set_current_user( $aa_u[ $aa_o ] );
asem_ok( '' === AttestatiFront::section_signature( $aa_peo->get( $aa_o ) ) && false !== strpos( (string) asem_throws( function () { AttestatiFront::do_signature_save( array() ); } ), 'serve solo' ), 'la mia firma: chi non firma non la vede e non la carica' );
wp_set_current_user( $aa_u[ $aa_ins ] );
$aa_fs = AttestatiFront::section_signature( $aa_peo->get( $aa_ins ) );
asem_ok( false !== strpos( $aa_fs, 'La mia firma' ) && false !== strpos( $aa_fs, 'name="asem_signature"' ) && false !== strpos( $aa_fs, 'multipart/form-data' ) && false !== strpos( $aa_fs, 'foglio bianco' ) && false === strpos( $aa_fs, 'data:image/png' ), 'la mia firma: modulo di caricamento con la spiegazione' );
// Primo passo con il codice sbagliato e senza file: messaggio chiaro, nulla di salvato
$aa_reset = function () {
	$r = new \ReflectionProperty( AttestatiFront::class, 'preview' );
	$r->setAccessible( true );
	$r->setValue( null, null );
};
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST                     = array( 'asem_sig_step' => '1', '_wpnonce' => 'sbagliato' );
$aa_reset();
asem_ok( false !== strpos( AttestatiFront::section_signature( $aa_peo->get( $aa_ins ) ), 'è scaduto' ), 'la mia firma: anteprima con il codice scaduto rifiutata' );
$_POST = array( 'asem_sig_step' => '1', '_wpnonce' => Csrf::create( AttestatiFront::PREVIEW ) );
$aa_reset();
asem_ok( false !== strpos( AttestatiFront::section_signature( $aa_peo->get( $aa_ins ) ), 'Scegli l&#039;immagine della firma' ) && ! Signatures::has( $aa_ins ), 'la mia firma: anteprima senza file, nulla di salvato' );
$_POST                     = array();
$_SERVER['REQUEST_METHOD'] = 'GET';
$aa_reset();
// Conferma: senza anteprima (scaduta) non si salva nulla
asem_ok( false !== strpos( (string) asem_throws( function () { AttestatiFront::do_signature_save( array() ); } ), 'anteprima è scaduta' ) && ! Signatures::has( $aa_ins ), 'la mia firma: senza anteprima la conferma non salva nulla' );
// Le immagini vanno al browser solo per chi è collegato, dall'indirizzo con il codice (mai la firma nell'indirizzo)
$aa_iu = AttestatiFront::image_url( 'preview' );
asem_ok( false !== strpos( $aa_iu, 'action=asem_front_signature_image' ) && false !== strpos( $aa_iu, '_wpnonce=' ) && false === strpos( $aa_iu, 'base64' ) && '' === AttestatiFront::image_bytes( 'preview' ) && '' === AttestatiFront::image_bytes( 'saved' ), 'la mia firma: indirizzo dell\'immagine senza la firma; senza anteprima né firma non manda nulla' );
if ( SignatureImage::gd_available() ) {
	$aa_jpg = function (): string {
		$im = imagecreatetruecolor( 900, 600 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 238, 238, 232 ) );
		$c = imagecolorallocate( $im, 15, 15, 30 );
		imagesetthickness( $im, 5 );
		for ( $k = 0; $k < 6; $k++ ) {
			imagearc( $im, 220 + $k * 50, 280, 60, 50, 180, 360, $c );
			imagearc( $im, 245 + $k * 50, 280, 60, 50, 0, 180, $c );
		}
		imageline( $im, 210, 320, 540, 305, $c );
		ob_start();
		imagejpeg( $im, null, 90 );
		imagedestroy( $im );
		return (string) ob_get_clean();
	};
	$aa_prev = Signatures::process( $aa_jpg() )['png']; // quello che il primo passo tiene da parte
	$aa_tok  = AttestatiFront::preview_store( $aa_ins, $aa_prev );
	$aa_tr   = (string) maybe_serialize( get_transient( 'asem_sig_preview_' . $aa_ins ) );
	asem_ok( '' !== $aa_tr && false === strpos( $aa_tr, base64_encode( substr( $aa_prev, 0, 24 ) ) ) && false === strpos( $aa_tr, $aa_tok ) && $aa_prev === AttestatiFront::preview_bytes( $aa_ins, $aa_tok ) && $aa_prev === AttestatiFront::image_bytes( 'preview', $aa_tok ) && ! Signatures::has( $aa_ins ), 'la mia firma: l\'anteprima si tiene cifrata (con il solo hash del codice), la firma vera non cambia' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	asem_ok( '' === AttestatiFront::preview_bytes( $aa_ins, 'codice-sbagliato' ) && '' === AttestatiFront::image_bytes( 'preview' ) && false !== strpos( AttestatiFront::image_url( 'preview', $aa_tok ), 'k=' . $aa_tok ), 'la mia firma: senza il codice dell\'anteprima non si vede nulla' );
	wp_set_current_user( $aa_u[ $aa_m ] );
	asem_ok( '' === AttestatiFront::image_bytes( 'preview', $aa_tok ) && '' === AttestatiFront::image_bytes( 'saved' ), 'la mia firma: un altro socio, anche con il codice, non riceve nulla' );
	wp_set_current_user( $aa_u[ $aa_ins ] );
	$aa_v          = get_transient( 'asem_sig_preview_' . $aa_ins );
	$aa_v['until'] = time() - 1;
	set_transient( 'asem_sig_preview_' . $aa_ins, $aa_v, 60 );
	asem_ok( '' === AttestatiFront::preview_bytes( $aa_ins, $aa_tok ), 'la mia firma: dopo 15 minuti l\'anteprima non si apre più' );
	$aa_tok = AttestatiFront::preview_store( $aa_ins, $aa_prev );
	asem_ok( null !== asem_throws( function () { AttestatiFront::do_signature_save( array( 'k' => 'codice-sbagliato' ) ); } ) && ! Signatures::has( $aa_ins ), 'la mia firma: la conferma con un altro codice non salva' );
	$aa_msg = AttestatiFront::do_signature_save( array( 'k' => $aa_tok ) );
	asem_ok( false !== strpos( $aa_msg, 'Firma salvata' ) && Signatures::has( $aa_ins ) && 'socio' === Signatures::get( $aa_ins )['uploaded_by'] && ! AttestatiFront::preview_pending( $aa_ins ) && false === get_transient( 'asem_sig_preview_' . $aa_ins ), 'la mia firma: confermata, salvata cifrata come caricata dal socio; dopo la conferma l\'anteprima non c\'è più' );
	$aa_tok = AttestatiFront::preview_store( $aa_ins, $aa_prev );
	$aa_sha = (string) Signatures::get( $aa_ins )['file_sha256'];
	asem_ok( false !== strpos( AttestatiFront::do_signature_cancel( array( 'k' => $aa_tok ) ), 'annullata' ) && ! AttestatiFront::preview_pending( $aa_ins ) && false === get_transient( 'asem_sig_preview_' . $aa_ins ) && $aa_sha === (string) Signatures::get( $aa_ins )['file_sha256'], 'la mia firma: dopo «Annulla» l\'anteprima non c\'è più e la firma resta com\'era' );
	$aa_fs = AttestatiFront::section_signature( $aa_peo->get( $aa_ins ) );
	asem_ok( 2 === substr_count( $aa_fs, 'action=asem_front_signature_image' ) && false === strpos( $aa_fs, 'data:image' ) && false !== strpos( $aa_fs, 'asem_front_signature_delete' ) && false !== strpos( $aa_fs, 'data-confirm=' ) && '' !== AttestatiFront::image_bytes( 'saved' ), 'la mia firma: su fondo bianco e trasparente, «Elimina» con la conferma' );
	asem_ok( 1 === substr_count( AttestatoPdf::for_record( (int) $aa_rec['id'] )['pdf'], '/SMask' ), 'la mia firma: compare sull\'attestato' );
	// Stessa regola della scheda della persona: il presidente (in carica) cambia la propria firma da «La mia firma»
	wp_set_current_user( 1 );
	$aa_old = Attestati::president();
	if ( $aa_old ) {
		$aa_peo->set_board_role( (int) $aa_old['id'], null );
	}
	$aa_pr = $aa_mk( 'Pia', 'Presidentearea' );
	$aa_peo->set_board_role( $aa_pr, 'president' );
	$aa_upr = (int) $aa_peo->ensure_user( $aa_pr );
	Attestati::set_settings( $aa_c, array( 'enabled' => 1, 'signers' => 'both', 'min_pct' => 75 ) );
	wp_set_current_user( $aa_upr );
	$aa_tok = AttestatiFront::preview_store( $aa_pr, $aa_prev );
	asem_ok( AttestatiFront::is_signer( $aa_pr ) && \AssociazioneSemplice\Admin\SignatureActions::can_change( $aa_pr ) && false !== strpos( AttestatiFront::do_signature_save( array( 'k' => $aa_tok ) ), 'Firma salvata' ) && Signatures::has( $aa_pr ), 'la mia firma: il presidente cambia la propria firma, d\'accordo con la regola della scheda' );
	wp_set_current_user( 1 );
	Signatures::delete( $aa_pr );
	$aa_peo->set_board_role( $aa_pr, null );
	if ( $aa_old ) { // il presidente delle prove di prima torna com'era, senza passare dai controlli della carica
		$wpdb->update( Db::t( 'people' ), array( 'board_role' => 'president' ), array( 'id' => (int) $aa_old['id'] ) );
	}
	Attestati::set_settings( $aa_c, array( 'enabled' => 1, 'signers' => 'staff', 'min_pct' => 75 ) );
	wp_set_current_user( $aa_u[ $aa_ins ] );
	asem_ok( false !== strpos( AttestatiFront::do_signature_delete( array() ), 'Firma eliminata' ) && ! Signatures::has( $aa_ins ) && null !== asem_throws( function () { AttestatiFront::do_signature_delete( array() ); } ), 'la mia firma: eliminata (e non due volte)' );
	asem_ok( in_array( 'signature.deleted', array_column( Audit::recent( 5 ), 'action' ), true ), 'la mia firma: caricamento ed eliminazione nel registro delle azioni' );
} else {
	asem_ok( true, 'la mia firma: GD non disponibile sul server di prova, conferma non provata qui' );
}
wp_set_current_user( 1 );
