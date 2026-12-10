<?php
/**
 * Pulizia manuale, seconda parte: certificati medici scaduti o sostituiti (con la durata dei sostituiti impostabile) e anonimizzazione in blocco
 * degli ex soci. Si carica da smoke.php.
 */

use AssociazioneSemplice\Admin\Actions;
use AssociazioneSemplice\Admin\BlockCActions;
use AssociazioneSemplice\Admin\CertificatesPage;
use AssociazioneSemplice\Admin\CommsPage;
use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\Audit;
use AssociazioneSemplice\CertificateRetention;
use AssociazioneSemplice\Certificates;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Privacy;
use AssociazioneSemplice\Settings;

global $wpdb;
wp_set_current_user( 1 );
$pp_error = function ( callable $f ): string {
	try {
		$f();
	} catch ( \InvalidArgumentException $e ) {
		return $e->getMessage();
	}
	return '';
};
$pp_post = function ( string $nonce, array $ids, callable $f ) {
	$post     = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
	$request  = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification
	$_POST    = array( 'ids' => array_map( 'strval', $ids ), '_wpnonce' => wp_create_nonce( $nonce ) );
	$_REQUEST = $_POST;
	$html     = $f();
	$_POST    = $post;
	$_REQUEST = $request;
	return $html;
};
$pp_day    = function ( string $diff ): string {
	return gmdate( 'Y-m-d', strtotime( Db::today() . ' ' . $diff ) );
};
$pp_person = function ( string $first, string $type = 'ordinary' ): int {
	return (int) Plugin::people()->create( array( 'type' => $type, 'first_name' => $first, 'last_name' => 'Pulizia', 'email' => strtolower( $first ) . '.pulizia@example.com' ) );
};

// ---------- Certificati medici ----------
$pp_files = array();
$pp_cert  = function ( int $person_id, string $issued, string $expires ) use ( $wpdb, &$pp_files ): int {
	$stored = bin2hex( random_bytes( 16 ) );
	$path   = Attachments::dir() . '/' . AttachmentRules::stored_name( $stored );
	file_put_contents( $path, 'certificato' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$wpdb->insert( Db::t( 'medical_certs' ), array( 'person_id' => $person_id, 'kind' => 'other', 'issued_on' => $issued, 'expires_on' => $expires, 'file_name' => 'c.pdf', 'file_stored' => $stored, 'file_size' => 11, 'created_at' => Db::now() ) );
	$id              = (int) $wpdb->insert_id;
	$pp_files[ $id ] = $path;
	return $id;
};
$pp_r     = $pp_person( 'Recente' ); // sostituito da poco
$pp_r_old = $pp_cert( $pp_r, $pp_day( '-370 days' ), $pp_day( '-5 days' ) );
$pp_r_new = $pp_cert( $pp_r, $pp_day( '-10 days' ), $pp_day( '+355 days' ) );
$pp_a     = $pp_person( 'Rinnovata' ); // sostituito da più di 12 mesi
$pp_a_old = $pp_cert( $pp_a, $pp_day( '-800 days' ), $pp_day( '-380 days' ) );
$pp_a_new = $pp_cert( $pp_a, $pp_day( '-390 days' ), $pp_day( '+340 days' ) );
$pp_b     = $pp_person( 'Scaduta' ); // scaduto da più di 12 mesi
$pp_b_c   = $pp_cert( $pp_b, $pp_day( '-800 days' ), $pp_day( '-400 days' ) );
$pp_d     = $pp_person( 'Dapoco' ); // scaduto da poco, anno non chiuso
$pp_d_c   = $pp_cert( $pp_d, $pp_day( '-400 days' ), $pp_day( '-35 days' ) );
$pp_c     = $pp_person( 'Iscritta' ); // scaduto, ma iscritta a un corso che lo chiede
$pp_c_c   = $pp_cert( $pp_c, $pp_day( '-800 days' ), $pp_day( '-400 days' ) );
$pp_act   = (int) Plugin::activities()->create( array( 'name' => 'Corso pulizia', 'social_year' => Settings::social_year()->label(), 'kind' => 'course', 'fee_cents' => 1000 ) );
Certificates::set_required( $pp_act, true );
$wpdb->insert( Db::t( 'enrollments' ), array( 'activity_id' => $pp_act, 'person_id' => $pp_c, 'start_month' => gmdate( 'Y-m' ), 'created_at' => Db::now() ) );
$pp_k     = $pp_person( 'Tenuta' );
$pp_k_c   = $pp_cert( $pp_k, $pp_day( '-800 days' ), $pp_day( '-400 days' ) );
CertificateRetention::keep( $pp_k_c );

asem_ok( 30 === CertificateRetention::replaced_days() && ! isset( CertificateRetention::candidates( Db::today() )[ $pp_r_old ] ) && isset( CertificateRetention::candidates( Db::today() )[ $pp_a_old ] ), 'certificati: di partenza il sostituito da più di 12 mesi si cancella, quello recente no' );
Settings::update( array( 'cert_replaced_days' => 7 ) );
asem_ok( ! isset( CertificateRetention::candidates( Db::today() )[ $pp_r_old ] ) || \AssociazioneSemplice\YearLock::is_closed_date( $pp_day( '-10 days' ) ), 'certificati: anche con 7 giorni impostati, in un anno non chiuso si aspettano 12 mesi' );
Settings::update( array( 'cert_replaced_days' => 400 ) );
asem_ok( ! isset( CertificateRetention::candidates( Db::today() )[ $pp_a_old ] ) && isset( CertificateRetention::candidates( $pp_day( '+20 days' ) )[ $pp_a_old ] ), 'certificati: una durata impostata più lunga di 12 mesi vale' );
Settings::update( array( 'cert_replaced_days' => 30 ) );

$pp_list = CertificateRetention::cleanable();
asem_ok( isset( $pp_list[ $pp_a_old ], $pp_list[ $pp_b_c ] ) && ! isset( $pp_list[ $pp_a_new ] ) && ! isset( $pp_list[ $pp_c_c ] ) && ! isset( $pp_list[ $pp_k_c ] ), 'pulizia certificati: scaduti e sostituiti da 12 mesi sì; valido, ancora richiesto e «tienilo» no' );
asem_ok( ! isset( $pp_list[ $pp_r_old ] ) && ! isset( $pp_list[ $pp_d_c ] ), 'pulizia certificati: in un anno non chiuso, prima dei 12 mesi no' );
asem_ok( isset( CertificateRetention::cleanable( $pp_day( '-390 days' ) )[ $pp_b_c ] ) && ! isset( CertificateRetention::cleanable( $pp_day( '-390 days' ) )[ $pp_a_old ] ), 'pulizia certificati: filtro per data di scadenza' );
$pp_html = asem_render( array( CertificatesPage::class, 'render' ), 'Elimina i certificati scelti', array( 'page' => 'asem-medical', 'clean' => '1', 'before' => $pp_day( '-390 days' ) ) );
asem_ok( asem_has_tag( $pp_html, array( 'name' => 'ids[]', 'value' => (string) $pp_b_c ), 'input' ) && ! asem_has_tag( $pp_html, array( 'name' => 'ids[]', 'checked' => null ), 'input' ), 'pulizia certificati: caselle non spuntate' );
$pp_html = $pp_post( 'asem_certs_clean', array( $pp_a_old, $pp_b_c, $pp_c_c ), function () {
	return asem_render( array( CertificatesPage::class, 'render' ), 'Stai per eliminare 2 certificati', array( 'page' => 'asem-medical', 'clean' => '1' ) );
} );
asem_ok( false !== strpos( $pp_html, 'Pulizia Scaduta' ) && false === strpos( $pp_html, 'Pulizia Iscritta' ) && false !== strpos( $pp_html, 'ELIMINA' ) && false !== strpos( $pp_html, 'le decidono i professionisti' ), 'pulizia certificati: elenco, numero, conferma scritta e chi decide le durate' );
$pp_ids = implode( ',', array( $pp_a_old, $pp_a_new, $pp_b_c, $pp_c_c, $pp_k_c ) );
asem_ok( '' !== $pp_error( function () use ( $pp_ids ) {
	BlockCActions::certs_clean( array( 'ids' => $pp_ids, 'typed' => 'sì' ) );
} ) && is_file( $pp_files[ $pp_b_c ] ), 'pulizia certificati: senza la parola ELIMINA non si cancella nulla' );
$pp_r = BlockCActions::certs_clean( array( 'ids' => $pp_ids, 'typed' => 'ELIMINA' ) );
asem_ok( '2 certificati eliminati.' === $pp_r[1] && null === Certificates::get( $pp_a_old ) && null === Certificates::get( $pp_b_c ) && ! is_file( $pp_files[ $pp_a_old ] ) && ! is_file( $pp_files[ $pp_b_c ] ), 'pulizia certificati: riga e file cancellati' );
asem_ok( null !== Certificates::get( $pp_a_new ) && null !== Certificates::get( $pp_c_c ) && null !== Certificates::get( $pp_k_c ), 'pulizia certificati: gli altri restano anche se chiesti' );
$pp_log = Audit::recent( 1, 'medical.' );
asem_ok( 'medical.cleaned' === $pp_log[0]['action'] && empty( $pp_log[0]['object_id'] ), 'pulizia certificati: nel registro azioni una riga sola con il numero' );
foreach ( array( $pp_a_new, $pp_c_c, $pp_k_c, $pp_r_old, $pp_r_new, $pp_d_c ) as $pp_id ) {
	Certificates::delete( $pp_id );
}
$wpdb->delete( Db::t( 'enrollments' ), array( 'activity_id' => $pp_act ) );

// ---------- Ex soci ----------
$pp_x = $pp_person( 'Exuno' );
$pp_y = $pp_person( 'Exdue' );
$pp_z = $pp_person( 'Exresta' );
$pp_f = $pp_person( 'Fondatrice', 'founder' );
$pp_n = $pp_person( 'Attuale' );
$pp_fy = \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::year_of( Db::today() ) );
$wpdb->delete( Db::t( 'memberships' ), array( 'person_id' => $pp_n ) );
$wpdb->insert( Db::t( 'memberships' ), array( 'person_id' => $pp_n, 'social_year' => 'P' . $pp_n, 'valid_from' => $pp_fy[0], 'valid_to' => $pp_fy[1], 'source' => 'manual', 'created_at' => Db::now() ) ); // socio quest'anno
$pp_o = $pp_person( 'Annoprima' ); // socio nel 2001, prima del primo anno fiscale del programma: conta come anno chiuso
foreach ( array( $pp_x, $pp_y, $pp_z, $pp_f ) as $pp_id ) { // inattive dal 2001: in testa all'elenco
	$wpdb->delete( Db::t( 'memberships' ), array( 'person_id' => $pp_id ) );
	$wpdb->update( Db::t( 'people' ), array( 'created_at' => '2001-01-01 10:00:00', 'joined_on' => '2001-01-01' ), array( 'id' => $pp_id ) );
}
$wpdb->delete( Db::t( 'memberships' ), array( 'person_id' => $pp_o ) );
$wpdb->update( Db::t( 'people' ), array( 'created_at' => '2001-01-01 10:00:00', 'joined_on' => '2001-01-01' ), array( 'id' => $pp_o ) );
$wpdb->insert( Db::t( 'memberships' ), array( 'person_id' => $pp_o, 'social_year' => '2001', 'valid_from' => '2001-01-01', 'valid_to' => '2001-12-31', 'source' => 'manual', 'created_at' => '2001-01-01 10:00:00' ) );
$pp_all  = array( $pp_x, $pp_y, $pp_z, $pp_f, $pp_n, $pp_o );
asem_ok( false !== strpos( Privacy::blocker( $pp_n ), 'anno fiscale non ancora chiuso' ) && null !== asem_throws( function () use ( $pp_n ) { Privacy::anonymize( $pp_n ); } ) && \AssociazioneSemplice\PeopleService::deactivates( $pp_n ), 'anonimizza: chi è socio in un anno non chiuso non si anonimizza' );
$pp_uid = wp_insert_user( array( 'user_login' => 'pulizia.attuale', 'user_email' => 'attuale.pulizia@example.com', 'user_pass' => wp_generate_password(), 'role' => Plugin::ROLE_MEMBER ) );
$wpdb->update( Db::t( 'people' ), array( 'wp_user_id' => $pp_uid ), array( 'id' => $pp_n ) );
Plugin::people()->delete( $pp_n );
$pp_nr = Plugin::people()->get( $pp_n );
asem_ok( 'Attuale' === $pp_nr['first_name'] && 'attuale.pulizia@example.com' === $pp_nr['email'] && empty( $pp_nr['anonymized_at'] ) && empty( $pp_nr['deleted_at'] ) && ! empty( $pp_nr['left_on'] ) && ! empty( $pp_nr['suspended_at'] ) && empty( $pp_nr['wp_user_id'] ), 'elimina persona: socio di un anno non chiuso disattivato, nome e dati restano' );
asem_ok( false === get_userdata( $pp_uid ) && false !== strpos( (string) wp_json_encode( Audit::recent( 5, 'person.' ) ), 'person.deactivated' ), 'elimina persona: utente del sito cancellato e azione registrata' );
$pp_bulk = array_column( Privacy::bulk_candidates( $pp_all ), 'id' );
sort( $pp_bulk );
asem_ok( array( $pp_x, $pp_y, $pp_z, $pp_o ) === $pp_bulk && in_array( $pp_f, array_column( Privacy::retention_candidates(), 'id' ), true ), 'anonimizza in blocco: solo chi è inattivo; chi si rinnova da solo o è socio in un anno non chiuso resta uno per uno' );
$pp_html = asem_render( array( CommsPage::class, 'render' ), 'Anonimizza le persone scelte', array( 'page' => 'asem-comms' ) );
asem_ok( asem_has_tag( $pp_html, array( 'name' => 'ids[]', 'value' => (string) $pp_x, 'form' => 'asem-anon-bulk' ), 'input' ) && ! asem_has_tag( $pp_html, array( 'name' => 'ids[]', 'value' => (string) $pp_f ), 'input' ) && ! asem_has_tag( $pp_html, array( 'name' => 'ids[]', 'checked' => null ), 'input' ), 'anonimizza in blocco: caselle non spuntate' );
$pp_html = $pp_post( 'asem_privacy_anonymize_many', array( $pp_x, $pp_y, $pp_n ), function () {
	return asem_render( array( CommsPage::class, 'render' ), 'Stai per rendere anonime 2 persone', array( 'page' => 'asem-comms', 'clean' => '1' ) );
} );
asem_ok( false !== strpos( $pp_html, 'Exuno Pulizia' ) && false === strpos( $pp_html, 'Attuale Pulizia' ) && false !== strpos( $pp_html, 'anni fiscali già chiusi' ) && false !== strpos( $pp_html, 'ELIMINA' ), 'anonimizza in blocco: elenco, numero, libro soci spiegato e conferma scritta' );
$pp_do = function ( string $typed ) use ( $pp_x, $pp_y, $pp_n ) {
	$m = new ReflectionMethod( Actions::class, 'privacy_anonymize_many' );
	$m->setAccessible( true );
	return $m->invoke( null, array( 'ids' => implode( ',', array( $pp_x, $pp_y, $pp_n ) ), 'typed' => $typed ) );
};
$pp_row = function ( int $id ) use ( $wpdb ): array {
	return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE id = %d', $id ), ARRAY_A );
};
asem_ok( '' !== $pp_error( function () use ( $pp_do ) {
	$pp_do( '' );
} ) && 'Exuno' === $pp_row( $pp_x )['first_name'], 'anonimizza in blocco: senza la parola ELIMINA non cambia nulla' );
asem_ok( Plugin::CAP === Actions::required_cap( 'asem_privacy_anonymize_many' ) && Plugin::CAP === Actions::required_cap( 'asem_certs_clean' ), 'pulizia: le azioni sono riservate agli amministratori' );
$pp_r = $pp_do( 'ELIMINA' );
asem_ok( false !== strpos( $pp_r[1], 'Persone rese anonime: 2.' ) && ! empty( $pp_row( $pp_x )['anonymized_at'] ) && null === $pp_row( $pp_y )['email'], 'anonimizza in blocco: dati tolti alle persone scelte' );
asem_ok( 'Exresta' === $pp_row( $pp_z )['first_name'] && 'Attuale' === $pp_row( $pp_n )['first_name'], 'anonimizza in blocco: chi non è scelto o è attivo resta' );
$pp_log = wp_json_encode( Audit::recent( 5, 'person.anonymized' ) );
asem_ok( false !== strpos( $pp_log, 'person.anonymized_many' ) && false === strpos( $pp_log, 'Exuno' ), 'anonimizza in blocco: nel registro azioni nessun nome' );
Privacy::anonymize( asem_ready_to_delete( $pp_z ) );
Privacy::anonymize( asem_ready_to_delete( $pp_f ) );
Privacy::anonymize( asem_ready_to_delete( $pp_o ) );
