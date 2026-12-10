<?php
/**
 * Pulizia manuale (solo amministratori, parola ELIMINA): documenti scelti a mano e destinatari delle comunicazioni finite. Si carica da smoke.php.
 */

use AssociazioneSemplice\Admin\BlockBActions;
use AssociazioneSemplice\Admin\DocumentsPage;
use AssociazioneSemplice\Admin\MessagesPage;
use AssociazioneSemplice\Admin\ProActions;
use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\Audit;
use AssociazioneSemplice\Broadcasts;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Documents;
use AssociazioneSemplice\Sms;

global $wpdb;
wp_set_current_user( 1 );
$pm_error = function ( callable $f ): string {
	try {
		$f();
	} catch ( \InvalidArgumentException $e ) {
		return $e->getMessage();
	}
	return '';
};

// ---------- Documenti ----------
$pm_files = array();
$pm_doc   = function ( string $title, string $category, ?string $date, string $created ) use ( $wpdb, &$pm_files ): int {
	$stored = bin2hex( random_bytes( 16 ) );
	$path   = Attachments::dir() . '/' . AttachmentRules::stored_name( $stored );
	file_put_contents( $path, 'documento' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$wpdb->insert( Db::t( 'documents' ), array( 'title' => $title, 'category' => $category, 'doc_date' => $date, 'visibility' => 'staff', 'description' => '', 'file_name' => 'd.pdf', 'file_stored' => $stored, 'file_size' => 9, 'created_at' => $created, 'updated_at' => $created ) );
	$id              = (int) $wpdb->insert_id;
	$pm_files[ $id ] = $path;
	return $id;
};
$pm_a = $pm_doc( 'Locandina Pulizia', 'Altro', '2019-05-01', '2021-01-01 10:00:00' );
$pm_b = $pm_doc( 'Modulo Pulizia', 'Moduli', null, '2019-03-01 10:00:00' );
$pm_c = $pm_doc( 'Riunione Pulizia', 'Verbali firmati', '2019-06-01', '2019-06-01 10:00:00' );
$pm_d = $pm_doc( 'Modulo che resta', 'Moduli', '2020-06-01', '2020-06-01 10:00:00' );

$pm_2019 = array_map( 'intval', array_column( Documents::all( '', '', 2019 ), 'id' ) );
asem_ok( in_array( $pm_a, $pm_2019, true ) && in_array( $pm_b, $pm_2019, true ) && ! in_array( $pm_d, $pm_2019, true ) && in_array( 2019, Documents::years(), true ), 'pulizia documenti: il filtro per anno usa la data del documento o, se manca, quella di caricamento' );
$pm_html = asem_render( array( DocumentsPage::class, 'render' ), 'Elimina i documenti scelti', array( 'page' => 'asem-documents', 'year' => '2019' ) );
asem_ok( asem_has_tag( $pm_html, array( 'name' => 'ids[]', 'value' => (string) $pm_a ), 'input' ) && ! asem_has_tag( $pm_html, array( 'name' => 'ids[]', 'value' => (string) $pm_c ), 'input' ) && ! asem_has_tag( $pm_html, array( 'name' => 'ids[]', 'checked' => null ), 'input' ), 'pulizia documenti: caselle non spuntate, i verbali non si scelgono' );

$pm_post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
$pm_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification
$_POST      = array( 'ids' => array( (string) $pm_a, (string) $pm_b, (string) $pm_c ), '_wpnonce' => wp_create_nonce( 'asem_documents_clean' ) );
$_REQUEST   = $_POST;
$pm_html    = asem_render( array( DocumentsPage::class, 'render' ), 'Stai per eliminare 2 documenti', array( 'page' => 'asem-documents', 'clean' => '1' ) );
$_POST      = $pm_post;
$_REQUEST   = $pm_request;
asem_ok( false !== strpos( $pm_html, 'Locandina Pulizia' ) && false === strpos( $pm_html, 'Riunione Pulizia' ) && false !== strpos( $pm_html, 'ELIMINA' ) && false !== strpos( $pm_html, 'asem-backup' ) && false !== strpos( $pm_html, 'contengono ancora questi dati' ), 'pulizia documenti: elenco, numero, copia di sicurezza e avviso sulle copie già scaricate' );

$pm_ids = implode( ',', array( $pm_a, $pm_b, $pm_c ) );
asem_ok( '' !== $pm_error( function () use ( $pm_ids ) {
	BlockBActions::documents_clean( array( 'ids' => $pm_ids, 'typed' => 'elimina' ) );
} ) && null !== Documents::get( $pm_a ), 'pulizia documenti: senza la parola ELIMINA non si cancella nulla' );
wp_set_current_user( 0 );
asem_ok( '' !== $pm_error( function () use ( $pm_ids ) {
	BlockBActions::documents_clean( array( 'ids' => $pm_ids, 'typed' => 'ELIMINA' ) );
} ) && null !== Documents::get( $pm_a ), 'pulizia documenti: solo un amministratore' );
wp_set_current_user( 1 );
$pm_r = BlockBActions::documents_clean( array( 'ids' => $pm_ids, 'typed' => ' ELIMINA ' ) );
asem_ok( '2 documenti eliminati.' === $pm_r[1] && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'documents' ) . ' WHERE id IN (%d, %d)', $pm_a, $pm_b ) ) && ! is_file( $pm_files[ $pm_a ] ) && ! is_file( $pm_files[ $pm_b ] ), 'pulizia documenti: riga e file cancellati' );
asem_ok( null !== Documents::get( $pm_c ) && is_file( $pm_files[ $pm_c ] ) && null !== Documents::get( $pm_d ) && is_file( $pm_files[ $pm_d ] ), 'pulizia documenti: il verbale e i documenti non scelti restano' );
$pm_log = wp_json_encode( Audit::recent( 5, 'document.cleaned' ) );
asem_ok( false !== strpos( $pm_log, 'document.cleaned' ) && false === strpos( $pm_log, 'Locandina' ), 'pulizia documenti: nel registro azioni solo il numero' );
Documents::delete( $pm_c );
Documents::delete( $pm_d );

// ---------- Destinatari delle comunicazioni ----------
$pm_bc = function ( string $subject, string $status, string $ended, array $sms = array() ) use ( $wpdb ): int {
	$wpdb->insert( Db::t( 'broadcasts' ), array( 'subject' => $subject, 'body' => 'Testo che resta', 'audience' => 'members_all', 'status' => $status, 'total' => 2, 'sent' => 1, 'failed' => 1, 'created_at' => $ended, 'finished_at' => 'done' === $status ? $ended : null ) );
	$id = (int) $wpdb->insert_id;
	foreach ( array( 'sent', 'failed' ) as $s ) {
		$wpdb->insert( Db::t( 'broadcast_rcpt' ), array( 'broadcast_id' => $id, 'person_id' => 1, 'email' => 'manuale@example.com', 'name' => 'Nome Manuale', 'status' => $s ) );
	}
	foreach ( $sms as $s ) {
		$wpdb->insert( Db::t( 'sms_queue' ), array( 'broadcast_id' => $id, 'person_id' => 1, 'kind' => 'broadcast', 'phone' => '+393331234567', 'name' => 'Nome Manuale', 'body' => 'Ciao Nome', 'status' => $s, 'created_at' => $ended ) );
	}
	return $id;
};
$pm_old  = $pm_bc( 'Vecchia manuale', 'done', '2010-03-01 10:00:00', array( 'sent', 'failed' ) );
$pm_day  = $pm_bc( 'Del giorno scelto', 'done', '2010-06-01 00:00:00' );
$pm_send = $pm_bc( 'Ancora in invio', 'sending', '2010-02-01 10:00:00' );
$pm_wait = $pm_bc( 'SMS in coda', 'done', '2010-02-01 10:00:00', array( 'queued' ) );
$pm_n    = function ( int $id ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'broadcast_rcpt' ) . ' WHERE broadcast_id = %d', $id ) );
};
$pm_plan = Broadcasts::clean_plan( '2010-06-01' );
asem_ok( array( $pm_old ) === array_map( 'intval', array_column( $pm_plan, 'id' ) ) && 2 === (int) $pm_plan[0]['emails'] && 2 === (int) $pm_plan[0]['sms'], 'pulizia destinatari: solo comunicazioni finite prima del giorno scelto, senza invii in coda' );
asem_ok( '' !== $pm_error( function () {
	Broadcasts::clean_plan( gmdate( 'Y-m-d', strtotime( Db::today() . ' +1 day' ) ) );
} ) && '' !== $pm_error( function () {
	Broadcasts::clean_plan( 'ieri' );
} ), 'pulizia destinatari: data futura o non valida rifiutata' );
asem_render( array( MessagesPage::class, 'render' ), 'Cancella i destinatari delle comunicazioni finite', array( 'page' => 'asem-messages' ) );
$pm_html = asem_render( array( MessagesPage::class, 'render' ), 'Destinatari da cancellare: 4.', array( 'page' => 'asem-messages', 'clean' => '1', 'before' => '2010-06-01' ) );
asem_ok( false !== strpos( $pm_html, 'Vecchia manuale' ) && false === strpos( $pm_html, 'Del giorno scelto' ) && false !== strpos( $pm_html, 'ELIMINA' ), 'pulizia destinatari: elenco e conferma scritta' );
asem_ok( '' !== $pm_error( function () {
	ProActions::broadcast_clean( array( 'before' => '2010-06-01', 'typed' => '' ) );
} ) && 2 === $pm_n( $pm_old ), 'pulizia destinatari: senza la parola ELIMINA non si cancella nulla' );
wp_set_current_user( 0 );
asem_ok( '' !== $pm_error( function () {
	ProActions::broadcast_clean( array( 'before' => '2010-06-01', 'typed' => 'ELIMINA' ) );
} ) && 2 === $pm_n( $pm_old ), 'pulizia destinatari: solo un amministratore' );
wp_set_current_user( 1 );
$pm_r = ProActions::broadcast_clean( array( 'before' => '2010-06-01', 'typed' => 'ELIMINA' ) );
$pm_b = Broadcasts::get( $pm_old );
asem_ok( false !== strpos( $pm_r[1], 'Destinatari cancellati: 4.' ) && 0 === $pm_n( $pm_old ) && 2 === $pm_n( $pm_day ) && 2 === $pm_n( $pm_send ) && 2 === $pm_n( $pm_wait ), 'pulizia destinatari: cancellati solo quelli dell\'elenco' );
asem_ok( 'Testo che resta' === $pm_b['body'] && 2 === (int) $pm_b['total'] && 1 === (int) $pm_b['sent'] && 1 === (int) $pm_b['failed'], 'pulizia destinatari: testo e totali restano' );
$pm_sms = wp_json_encode( Sms::recent( 10, $pm_old ) );
asem_ok( false === strpos( $pm_sms, 'Nome' ) && false === strpos( $pm_sms, '3331234567' ) && 1 === Sms::counts( $pm_old )['sent'] && 1 === Sms::counts( $pm_old )['failed'] && 0 === Sms::retry_failed( $pm_old ), 'pulizia destinatari: dagli SMS spariscono nomi, numeri e testi, i conteggi restano e non si riprovano' );
asem_render( array( MessagesPage::class, 'render' ), 'Nomi e numeri sono stati cancellati', array( 'page' => 'asem-messages', 'view' => (string) $pm_old ) );
$pm_log = wp_json_encode( Audit::recent( 5, 'broadcast.recipients_cleaned' ) );
asem_ok( false !== strpos( $pm_log, 'recipients_cleaned' ) && false === strpos( $pm_log, 'Manuale' ) && false === strpos( $pm_log, 'example.com' ), 'pulizia destinatari: nel registro azioni solo il numero' );
foreach ( array( $pm_old, $pm_day, $pm_send, $pm_wait ) as $pm_id ) {
	$wpdb->delete( Db::t( 'broadcast_rcpt' ), array( 'broadcast_id' => $pm_id ) );
	$wpdb->delete( Db::t( 'sms_queue' ), array( 'broadcast_id' => $pm_id ) );
	$wpdb->delete( Db::t( 'broadcasts' ), array( 'id' => $pm_id ) );
}
