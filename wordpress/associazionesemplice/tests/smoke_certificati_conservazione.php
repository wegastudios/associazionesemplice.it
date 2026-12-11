<?php
/**
 * Conservazione dei certificati medici (regole del 1/12/2026): il sostituito si cancella 30 giorni dopo l'inizio del nuovo, lo scaduto senza
 * seguito N mesi dopo la scadenza (impostazione, di partenza 12) se la persona non è iscritta ad attività che lo chiedono; avviso 30 giorni
 * prima e «Tienilo ancora 12 mesi». Si carica da smoke.php.
 */

use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\CertificateRetention;
use AssociazioneSemplice\Certificates;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$cc_peo   = Plugin::people();
$cc_today = '2027-06-15';
$cc_mk    = function ( string $first ) use ( $cc_peo ): int {
	return (int) $cc_peo->create( array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => 'Conservazione', 'email' => strtolower( $first ) . '.conservazione@example.com' ) );
};
$cc_files = array();
$cc_cert  = function ( int $person_id, string $issued, string $expires ) use ( $wpdb, &$cc_files ): int {
	$stored = bin2hex( random_bytes( 16 ) );
	$path   = Attachments::dir() . '/' . AttachmentRules::stored_name( $stored );
	file_put_contents( $path, 'certificato' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$wpdb->insert( Db::t( 'medical_certs' ), array( 'person_id' => $person_id, 'kind' => 'other', 'issued_on' => $issued, 'expires_on' => $expires, 'file_name' => 'c.pdf', 'file_stored' => $stored, 'file_size' => 11, 'created_at' => Db::now() ) );
	$id              = (int) $wpdb->insert_id;
	$cc_files[ $id ] = $path;
	return $id;
};
$cc_exists = function ( int $id ) use ( $wpdb ): bool {
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'medical_certs' ) . ' WHERE id = %d', $id ) );
};

Settings::update( array( 'cert_keep_months' => 12 ) );
asem_ok( 12 === CertificateRetention::months(), 'conservazione: di partenza 12 mesi dopo la scadenza' );

$cc_a     = $cc_mk( 'Anna' ); // rinnovato: il vecchio è sostituito
$cc_a_old = $cc_cert( $cc_a, '2025-06-01', '2026-06-01' );
$cc_a_new = $cc_cert( $cc_a, '2026-05-01', '2028-02-01' );
$cc_b     = $cc_mk( 'Bea' ); // scaduto da più di 12 mesi, non iscritta a nulla
$cc_b_c   = $cc_cert( $cc_b, '2025-01-01', '2026-01-01' );
$cc_c     = $cc_mk( 'Ciro' ); // scaduto da più di 12 mesi ma iscritto a un corso che chiede il certificato
$cc_c_c   = $cc_cert( $cc_c, '2025-01-01', '2026-01-01' );
$cc_act   = (int) Plugin::activities()->create( array( 'name' => 'Corso con certificato', 'social_year' => Settings::social_year()->label(), 'kind' => 'course', 'fee_cents' => 1000 ) );
Certificates::set_required( $cc_act, true );
$wpdb->insert( Db::t( 'enrollments' ), array( 'activity_id' => $cc_act, 'person_id' => $cc_c, 'start_month' => gmdate( 'Y-m' ), 'created_at' => Db::now() ) ); // iscrizione aperta
$cc_e     = $cc_mk( 'Ennio' ); // scade il dodicesimo mese tra due settimane: nell'avviso, non ancora da cancellare
$cc_e_c   = $cc_cert( $cc_e, '2025-07-01', '2026-07-01' );

$cc_now  = CertificateRetention::candidates( $cc_today );
$cc_soon = CertificateRetention::candidates( $cc_today, CertificateRetention::NOTICE_DAYS );
asem_ok( isset( $cc_now[ $cc_a_old ] ) && CertificateRetention::REPLACED === $cc_now[ $cc_a_old ]['reason'] && '2027-05-01' === $cc_now[ $cc_a_old ]['due'] && ! isset( $cc_now[ $cc_a_new ] ) && ! isset( CertificateRetention::candidates( '2026-06-15' )[ $cc_a_old ] ), 'conservazione: il certificato sostituito in un anno non chiuso aspetta 12 mesi, non i 30 giorni impostati l\'inizio del nuovo, il nuovo resta' );
asem_ok( isset( $cc_now[ $cc_b_c ] ) && CertificateRetention::EXPIRED === $cc_now[ $cc_b_c ]['reason'] && '2027-01-01' === $cc_now[ $cc_b_c ]['due'], 'conservazione: lo scaduto senza seguito si cancella 12 mesi dopo la scadenza' );
asem_ok( ! isset( $cc_soon[ $cc_c_c ] ), 'conservazione: chi è iscritto a un\'attività che chiede il certificato lo tiene, anche scaduto' );
asem_ok( ! isset( $cc_now[ $cc_e_c ] ) && isset( $cc_soon[ $cc_e_c ] ) && '2027-07-01' === $cc_soon[ $cc_e_c ]['due'], 'conservazione: 30 giorni prima compare nell\'avviso' );

Settings::update( array( 'cert_keep_months' => 24 ) );
asem_ok( ! isset( CertificateRetention::candidates( $cc_today, 30 )[ $cc_e_c ] ) && ! isset( CertificateRetention::candidates( $cc_today )[ $cc_b_c ] ), 'conservazione: con 24 mesi impostati restano' );
Settings::update( array( 'cert_keep_months' => 12 ) );

$cc_until = CertificateRetention::keep( $cc_b_c, $cc_today );
asem_ok( '2028-06-15' === $cc_until && ! isset( CertificateRetention::candidates( $cc_today )[ $cc_b_c ] ), 'conservazione: «Tienilo ancora 12 mesi» lo toglie dall\'elenco fino alla nuova data' );
asem_ok( isset( CertificateRetention::candidates( '2028-06-16' )[ $cc_b_c ] ), 'conservazione: passati i 12 mesi torna da cancellare' );

$cc_n = CertificateRetention::purge( $cc_today );
asem_ok( $cc_n >= 1 && ! $cc_exists( $cc_a_old ) && ! is_file( $cc_files[ $cc_a_old ] ) && $cc_exists( $cc_a_new ) && $cc_exists( $cc_b_c ) && $cc_exists( $cc_c_c ) && $cc_exists( $cc_e_c ), 'conservazione: il lavoro giornaliero cancella riga e file solo di quelli arrivati al loro giorno' );
$cc_log = wp_json_encode( \AssociazioneSemplice\Audit::recent( 20, 'medical.' ) );
asem_ok( false !== strpos( $cc_log, 'medical.purged' ) && false !== strpos( $cc_log, 'replaced' ) && false === strpos( $cc_log, '2026-06-01' ), 'conservazione: nel registro solo numero e motivo, nessuna data del certificato' );
asem_ok( array( 'all' => array( \AssociazioneSemplice\EmployeeRules::HEALTH ) ) === \AssociazioneSemplice\EmployeeRules::action_need( 'asem_cert_keep' ), 'conservazione: «Tienilo» è dell\'area Certificati medici' );
