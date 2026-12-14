<?php
/**
 * Verbale firmato e ricaricato dall'ente: scansione (a mano), PDF con firma digitale (nome e data letti), sostituzione con il file vecchio cancellato,
 * ritiro, file non ammessi, pagina del verbale e file tra quelli riservati. Si carica da smoke.php.
 */

use AssociazioneSemplice\Admin\RegistersPage;
use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Minutes;
use AssociazioneSemplice\MinuteSignatures;
use AssociazioneSemplice\MinuteSignRules;
use AssociazioneSemplice\PrivateFiles;

$fv_file = function ( string $name, string $body ): array {
	$tmp = wp_tempnam( 'fv' );
	file_put_contents( $tmp, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	return array( 'name' => $name, 'tmp_name' => $tmp, 'size' => strlen( $body ) );
};
$fv_plain  = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$fv_signed = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n5 0 obj\n<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached /ByteRange [0 120 2000 300] /Contents <00> /Name (MARIO ROSSI) /M (D:20261214103000+01'00') >>\nendobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

$fv_id = Minutes::save( 0, array( 'kind' => Minutes::ASSEMBLY, 'meeting_date' => Db::today(), 'title' => 'Assemblea per la prova della firma', 'body' => 'Deliberazioni di prova.' ), get_current_user_id() );
$fv_m  = Minutes::get( $fv_id );
asem_ok( '' === (string) ( $fv_m['signed_kind'] ?? '' ) && 'Da firmare' === MinuteSignRules::label( $fv_m['signed_kind'] ), 'firma verbali: un verbale nuovo è da firmare' );

// scansione in PDF senza firma digitale: firmato a mano
$fv_kind = MinuteSignatures::attach( $fv_id, MinuteSignatures::check_file( $fv_file( 'verbale-scansione.pdf', $fv_plain ) ), get_current_user_id() );
$fv_m    = Minutes::get( $fv_id );
$fv_old  = Attachments::dir() . '/' . AttachmentRules::stored_name( (string) $fv_m['signed_stored'] );
asem_ok( MinuteSignRules::HAND === $fv_kind && MinuteSignRules::HAND === $fv_m['signed_kind'] && 64 === strlen( (string) $fv_m['signed_sha256'] ) && is_file( $fv_old ), 'firma verbali: la scansione si salva come firmata a mano, con impronta e file sul disco' );

// PDF firmato digitalmente: sostituisce il primo, che sparisce dal disco
$fv_kind = MinuteSignatures::attach( $fv_id, MinuteSignatures::check_file( $fv_file( 'verbale-firmato.pdf', $fv_signed ) ), get_current_user_id() );
$fv_m    = Minutes::get( $fv_id );
asem_ok( MinuteSignRules::DIGITAL === $fv_kind && false !== strpos( (string) $fv_m['signed_info'], 'MARIO ROSSI' ) && false !== strpos( (string) $fv_m['signed_info'], '2026-12-14' ) && ! is_file( $fv_old ), 'firma verbali: il PDF con firma digitale mostra nome e data, il file di prima si cancella' );
asem_ok( hash( 'sha256', $fv_signed ) === (string) $fv_m['signed_sha256'], 'firma verbali: l\'impronta è quella del file caricato' );

// pagina del verbale ed elenco
$fv_html = asem_render( array( RegistersPage::class, 'render_minutes' ), 'Verbale firmato', array( 'page' => 'asem-minutes', 'view' => (string) $fv_id ) );
asem_ok( false !== strpos( $fv_html, 'Firmato digitalmente' ) && false !== strpos( $fv_html, 'MARIO ROSSI' ) && false !== strpos( $fv_html, 'asem_minute_signed' ) && false !== strpos( $fv_html, 'Togli il file firmato' ), 'firma verbali: la pagina mostra stato, firma, apertura e ritiro' );
$fv_list = asem_render( array( RegistersPage::class, 'render_minutes' ), 'Firmato digitalmente', array( 'page' => 'asem-minutes' ) );
asem_ok( false !== strpos( $fv_list, '<th>Firma</th>' ), 'firma verbali: l\'elenco ha la colonna della firma' );

// file non ammessi
asem_ok( null !== asem_throws( function () use ( $fv_file ) { MinuteSignatures::check_file( $fv_file( 'verbale.txt', 'testo' ) ); } ) && null !== asem_throws( function () use ( $fv_file ) { MinuteSignatures::check_file( $fv_file( 'verbale.pdf', 'non sono un pdf' ) ); } ), 'firma verbali: solo PDF e foto veri' );

// ritiro: torna da firmare, file cancellato
$fv_path = Attachments::dir() . '/' . AttachmentRules::stored_name( (string) $fv_m['signed_stored'] );
MinuteSignatures::remove( $fv_id );
$fv_m = Minutes::get( $fv_id );
asem_ok( null === $fv_m['signed_kind'] && null === $fv_m['signed_stored'] && ! is_file( $fv_path ), 'firma verbali: togliendo il file il verbale torna da firmare e il file sparisce' );
asem_ok( null !== asem_throws( function () use ( $fv_id ) { MinuteSignatures::remove( $fv_id ); } ), 'firma verbali: niente da togliere senza file' );

// tra i file riservati (cifratura, verifica, copie di sicurezza)
asem_ok( in_array( 'minutes', array_column( PrivateFiles::sources(), 'key' ), true ), 'firma verbali: i verbali firmati sono tra i file riservati' );
asem_ok( '' !== MinuteSignatures::url( $fv_id ) && false !== strpos( MinuteSignatures::url( $fv_id ), '_wpnonce=' ), 'firma verbali: il link al file ha il nonce' );

Minutes::delete( $fv_id );
unset( $fv_file, $fv_plain, $fv_signed, $fv_id, $fv_m, $fv_kind, $fv_old, $fv_html, $fv_list, $fv_path );
