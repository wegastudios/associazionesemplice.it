<?php
/**
 * Persona eliminata: certificati medici (righe e file) e firma per gli attestati si cancellano subito (azione `asem_person_deleted`), la persona
 * esce dai firmatari delle attività; la spazzata giornaliera pulisce le eliminate senza l'azione (gratuito vecchio, domande respinte) e lascia
 * le eliminate prima dell'aggiornamento finché l'interruttore resta spento. Si carica da smoke.php.
 */

use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\ProData;
use AssociazioneSemplice\Signatures;

global $wpdb;
wp_set_current_user( 1 );
$pe_peo = Plugin::people();
$pe_mk  = function ( string $first ) use ( $pe_peo ): int {
	return (int) $pe_peo->create( array( 'type' => 'volunteer', 'first_name' => $first, 'last_name' => 'Eliminataprova', 'email' => strtolower( $first ) . '.eliminataprova@example.com' ) );
};
$pe_cert = function ( int $person_id ) use ( $wpdb ): string { // certificato con un file nella cartella riservata
	$stored = bin2hex( random_bytes( 16 ) );
	$path   = Attachments::dir() . '/' . AttachmentRules::stored_name( $stored );
	file_put_contents( $path, 'certificato di prova' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$wpdb->insert( Db::t( 'medical_certs' ), array( 'person_id' => $person_id, 'kind' => 'other', 'issued_on' => '2026-01-01', 'expires_on' => '2027-01-01', 'file_name' => 'cert.pdf', 'file_stored' => $stored, 'file_size' => 20, 'created_at' => Db::now() ) );
	return $path;
};
$pe_certs = function ( int $person_id ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'medical_certs' ) . ' WHERE person_id = %d', $person_id ) );
};
$pe_png = '';
if ( function_exists( 'imagecreatetruecolor' ) ) {
	$pe_im = imagecreatetruecolor( 600, 200 );
	imagefill( $pe_im, 0, 0, imagecolorallocate( $pe_im, 255, 255, 255 ) );
	imageline( $pe_im, 20, 150, 580, 40, imagecolorallocate( $pe_im, 0, 0, 0 ) );
	ob_start();
	imagejpeg( $pe_im, null, 90 );
	imagedestroy( $pe_im );
	$pe_png = (string) ( Signatures::process( (string) ob_get_clean() )['png'] ?? '' );
}

asem_ok( '' !== (string) get_option( ProData::PURGE_FROM ) && ! get_option( ProData::PURGE_PAST ), 'persona eliminata: data di partenza della pulizia impostata, pregresso spento' );

// 1. Eliminazione dal pannello: certificati, file, firma e firmatario se ne vanno subito
$pe_a    = $pe_mk( 'Ada' );
$pe_path = $pe_cert( $pe_a );
if ( '' !== $pe_png ) {
	Signatures::save_png( $pe_a, $pe_png );
}
$pe_spath = '' !== $pe_png ? Attachments::dir() . '/' . AttachmentRules::stored_name( (string) Signatures::get( $pe_a )['file_stored'] ) : '';
$wpdb->insert( Db::t( Attestati::TABLE_ACTIVITIES ), array( 'activity_id' => 999001, 'enabled' => 1, 'signers' => 'staff', 'signer_person_id' => $pe_a, 'min_pct' => 75 ) );
asem_ok( 1 === $pe_certs( $pe_a ) && is_file( $pe_path ), 'persona eliminata: prima ha il certificato con il file' );
$pe_peo->delete( $pe_a );
asem_ok( 0 === $pe_certs( $pe_a ) && ! is_file( $pe_path ), 'persona eliminata: certificato e file cancellati davvero' );
asem_ok( ! Signatures::has( $pe_a ) && ( '' === $pe_spath || ! is_file( $pe_spath ) ), 'persona eliminata: firma e file cancellati' );
asem_ok( null === $wpdb->get_var( $wpdb->prepare( 'SELECT signer_person_id FROM ' . Db::t( Attestati::TABLE_ACTIVITIES ) . ' WHERE activity_id = %d', 999001 ) ), 'persona eliminata: non firma più gli attestati dell\'attività' );
$pe_note = (string) apply_filters( 'asem_person_deleted_note', '', $pe_a );
asem_ok( false !== strpos( $pe_note, 'Certificati medici' ) && false !== strpos( wp_json_encode( \AssociazioneSemplice\Audit::recent( 10, 'person.' ) ), 'person.deleted_sensitive' ), 'persona eliminata: messaggio alla segreteria e registro (solo conteggi)' );
asem_ok( '' === (string) apply_filters( 'asem_person_deleted_note', '', $pe_mk( 'Nulla' ) ), 'persona eliminata: senza dati sanitari il messaggio non cambia' );
$wpdb->delete( Db::t( Attestati::TABLE_ACTIVITIES ), array( 'activity_id' => 999001 ) );

// 2. Eliminata senza l'azione (gratuito vecchio, domanda respinta): la spazzata giornaliera la pulisce
$pe_b     = $pe_mk( 'Bruna' );
$pe_bpath = $pe_cert( $pe_b );
$wpdb->update( Db::t( 'people' ), array( 'deleted_at' => Db::now() ), array( 'id' => $pe_b ) );
asem_ok( in_array( $pe_b, ProData::deleted_with_data(), true ), 'persona eliminata: la spazzata la trova' );
ProData::purge_deleted_job();
asem_ok( 0 === $pe_certs( $pe_b ) && ! is_file( $pe_bpath ), 'persona eliminata: la spazzata cancella certificato e file' );

// 3. Eliminata prima dell'aggiornamento: resta finché l'interruttore è spento
$pe_c     = $pe_mk( 'Carla' );
$pe_cpath = $pe_cert( $pe_c );
$wpdb->update( Db::t( 'people' ), array( 'deleted_at' => '2001-01-01 10:00:00' ), array( 'id' => $pe_c ) );
ProData::purge_deleted_job();
asem_ok( 1 === $pe_certs( $pe_c ) && is_file( $pe_cpath ) && ProData::past_count() >= 1, 'persona eliminata: il pregresso resta con l\'interruttore spento, ma si conta' );
update_option( ProData::PURGE_PAST, 1 );
ProData::purge_deleted_job();
asem_ok( 0 === $pe_certs( $pe_c ) && ! is_file( $pe_cpath ) && 0 === ProData::past_count(), 'persona eliminata: con l\'interruttore acceso si pulisce anche il pregresso' );
delete_option( ProData::PURGE_PAST );
