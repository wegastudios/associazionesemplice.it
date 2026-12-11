<?php
/**
 * Eliminare vuol dire anonimizzare (decisione del titolare 1/12/2026): «Elimina persona» cancella i dati personali con gli stessi blocchi
 * dell'anonimizzazione; le persone eliminate prima restano anonimizzabili e il lavoro notturno le anonimizza a lotti (non le domande respinte,
 * che hanno la loro pulizia). Si carica da smoke.php.
 */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Privacy;

global $wpdb;
wp_set_current_user( 1 );
$ea_peo = Plugin::people();
$ea_raw = function ( int $id ) use ( $wpdb ): array {
	return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'people' ) . ' WHERE id = %d', $id ), ARRAY_A );
};
$ea_mk = function ( string $first ) use ( $ea_peo ): int {
	return (int) $ea_peo->create( array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => 'Cancellanda', 'email' => strtolower( $first ) . '.cancellanda@example.com', 'phone' => '333 5550001', 'notes' => 'nota personale' ) );
};

// 1. Elimina = anonimizza
$ea_a = $ea_mk( 'Elsa' );
$ea_peo->delete( asem_ready_to_delete( $ea_a ) );
$ea_r = $ea_raw( $ea_a );
asem_ok( ! empty( $ea_r['deleted_at'] ) && ! empty( $ea_r['anonymized_at'] ) && 'Persona' === $ea_r['first_name'] && null === $ea_r['email'] && null === $ea_r['phone'] && null === $ea_r['notes'], 'elimina: nome, contatti e note cancellati, la scheda esce dagli elenchi' );
asem_ok( null === $ea_peo->get( $ea_a ) && 'È già stata resa anonima.' === Privacy::blocker( $ea_a ), 'elimina: la persona eliminata si vede ancora dall\'anonimizzazione (già anonima)' );

// 2. Stessi blocchi dell'anonimizzazione: con una carica nel direttivo non si elimina
$ea_b = $ea_mk( 'Bruno' );
$ea_peo->set_membership( $ea_b, \AssociazioneSemplice\Settings::membership_year()->label(), true ); // una carica vuole la tessera valida
$ea_peo->set_board_role( $ea_b, 'councillor' );
asem_ok( false !== strpos( (string) asem_throws( function () use ( $ea_peo, $ea_b ) { $ea_peo->delete( asem_ready_to_delete( $ea_b ) ); } ), 'carica' ) && null !== $ea_peo->get( $ea_b ) && 'Bruno' === $ea_raw( $ea_b )['first_name'], 'elimina: con una carica si ferma e dice perché, nulla cambia' );
$ea_peo->set_board_role( $ea_b, null );
$ea_peo->delete( asem_ready_to_delete( $ea_b ) );

// 3. Eliminata prima di questa versione (dati ancora presenti): si anonimizza, anche dal lavoro notturno
$ea_c = $ea_mk( 'Carlo' );
$ea_d = $ea_mk( 'Dora' );
$wpdb->update( Db::t( 'people' ), array( 'deleted_at' => '2020-05-05 10:00:00' ), array( 'id' => $ea_c ) );
$wpdb->update( Db::t( 'people' ), array( 'deleted_at' => '2020-05-05 10:00:00' ), array( 'id' => $ea_d ) );
asem_ok( '' === Privacy::blocker( $ea_c ), 'elimina: una persona eliminata in passato non dà più «Persona non trovata»' );
$ea_e = $ea_mk( 'Ezio' ); // domanda di adesione respinta: ha la sua pulizia, il lavoro notturno non la tocca
$wpdb->update( Db::t( 'people' ), array( 'deleted_at' => Db::now(), 'application_status' => 'rejected' ), array( 'id' => $ea_e ) );
for ( $ea_i = 0; $ea_i < 20 && $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'people' ) . ' WHERE id IN (%d, %d) AND anonymized_at IS NULL', $ea_c, $ea_d ) ) > 0; $ea_i++ ) {
	Privacy::anonymize_deleted_job();
}
asem_ok( 'Persona' === $ea_raw( $ea_c )['first_name'] && null === $ea_raw( $ea_d )['email'] && ! empty( $ea_raw( $ea_d )['deleted_at'] ), 'elimina: il lavoro notturno anonimizza le persone eliminate in passato' );
asem_ok( 'Ezio' === $ea_raw( $ea_e )['first_name'] && empty( $ea_raw( $ea_e )['anonymized_at'] ), 'elimina: le domande respinte restano alla loro pulizia' );
asem_ok( isset( Plugin::jobs()['asem_anonymize_deleted'] ) && 'daily' === Plugin::jobs()['asem_anonymize_deleted'][0], 'elimina: il lavoro notturno è programmato ogni giorno' );

// 4. Il nome nei movimenti di un'altra persona e scritto «Cognome Nome»: nell'anno aperto si toglie
$ea_f    = $ea_mk( 'Fabio' );
$ea_g    = $ea_mk( 'Gina' );
$ea_led  = Plugin::ledger();
$ea_cash = $ea_led->default_account_for( 'cash' );
$ea_led->record_receipt( array( 'date' => Db::today(), 'account_id' => (int) $ea_cash['id'], 'method' => 'cash', 'person_id' => $ea_g, 'lines' => array( array( 'category_id' => $ea_led->category_id_of_kind( 'other_income' ), 'amount_cents' => 700, 'description' => '[Iscrizione cancellata: Fabio Cancellanda] prova' ), array( 'category_id' => $ea_led->category_id_of_kind( 'other_income' ), 'amount_cents' => 300, 'description' => 'Quota Cancellanda Fabio' ) ) ) );
$ea_peo->delete( asem_ready_to_delete( $ea_f ) );
$ea_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'transactions' ) . ' WHERE person_id = %d AND ( description LIKE %s OR description LIKE %s )', $ea_g, '%Fabio Cancellanda%', '%Cancellanda Fabio%' ) );
$ea_anon = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'transactions' ) . ' WHERE person_id = %d AND description LIKE %s', $ea_g, '%[anonimizzato]%' ) );
asem_ok( 0 === $ea_left && 2 === $ea_anon, 'elimina: il nome si toglie anche dai movimenti di un\'altra persona e scritto «Cognome Nome» (anno aperto)' );
