<?php
/**
 * Collegamenti interni (richiesta del titolare, 4/12/2026): in prima nota la persona, chi ha pagato e l'evento o il corso
 * aprono la loro scheda; dalla scheda della persona e da quella dell'attività si arriva ai loro movimenti in prima nota.
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Admin;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

$cl_ledger = Plugin::ledger();
$cl_today  = Db::today();
$cl_cash   = $cl_ledger->default_account_for( 'cash' );
$cl_p      = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Lia', 'last_name' => 'Collegata', 'email' => 'lia.collegata@example.com' ) );
Plugin::people()->set_membership( $cl_p, Settings::membership_year()->label(), true );
$cl_o      = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => 'Oto', 'last_name' => 'Estraneo', 'email' => 'oto.estraneo@example.com' ) );
$cl_ev     = Plugin::activities()->create( array( 'name' => 'Serata collegata', 'social_year' => Settings::social_year()->label(), 'kind' => 'event', 'fee_cents' => 700, 'session' => array( 'session_date' => $cl_today ) ) );
$cl_s      = (int) Plugin::activities()->sessions( $cl_ev )[0]['id'];
Plugin::activities()->book( $cl_s, $cl_p );
$cl_base   = array( 'date' => $cl_today, 'account_id' => (int) $cl_cash['id'], 'method' => 'cash' );
$cl_ledger->record_receipt( $cl_base + array( 'person_id' => $cl_p, 'lines' => array( array( 'category_id' => $cl_ledger->category_id_of_kind( 'activity_fee' ), 'amount_cents' => 700, 'activity_id' => $cl_ev, 'session_id' => $cl_s ) ) ) );
$cl_ledger->record_receipt( $cl_base + array( 'person_id' => $cl_o, 'lines' => array( array( 'category_id' => $cl_ledger->category_id_of_kind( 'other_income' ), 'amount_cents' => 1300 ) ) ) );

// prima nota intera: persona ed evento sono collegamenti
$cl_html = asem_render( array( Admin\LedgerPage::class, 'render' ), 'Prima nota', array( 'year' => \AssociazioneSemplice\FiscalYears::current() ) );
$cl_dec = html_entity_decode( str_replace( '&#038;', '&amp;', $cl_html ), ENT_QUOTES ); // WordPress 7.2 scrive la e commerciale degli indirizzi in un altro modo
asem_ok( false !== strpos( $cl_dec, 'page=asem-person&id=' . $cl_p ),'collegamenti: in prima nota il nome della persona apre la sua scheda' );
asem_ok( false !== strpos( $cl_dec, 'page=asem-activity&id=' . $cl_ev ),'collegamenti: in prima nota l\'evento della scrittura apre la sua scheda' );

// filtro per persona e per attività, di tutti gli anni
$cl_tot = $cl_ledger->totals( '1900-01-01', '2999-12-31', null, array( 'person' => $cl_p ) );
asem_ok( 1 === $cl_tot['count'] && 700 === $cl_tot['income'], 'collegamenti: i movimenti di una persona sono solo i suoi' );
$cl_rows = $cl_ledger->rows( '1900-01-01', '2999-12-31', null, false, 0, 0, null, array( 'activity' => $cl_ev ) );
asem_ok( 1 === count( $cl_rows ) && $cl_ev === (int) $cl_rows[0]['activity_id'], 'collegamenti: i movimenti di un\'attività sono solo i suoi' );
$cl_hp = asem_render( array( Admin\LedgerPage::class, 'render' ), 'tutti gli anni', array( 'year' => 0, 'person' => $cl_p ) );
asem_ok( false !== strpos( $cl_hp, 'Lia Collegata' ) && false === strpos( $cl_hp, 'Oto Estraneo' ) && false !== strpos( $cl_hp, 'mostra tutta la prima nota' ), 'collegamenti: la prima nota filtrata per persona mostra solo i suoi movimenti e torna a quella intera' );
$cl_ha = asem_render( array( Admin\LedgerPage::class, 'render' ), 'Serata collegata', array( 'year' => 0, 'activity' => $cl_ev ) );
asem_ok( false === strpos( $cl_ha, 'Oto Estraneo' ), 'collegamenti: la prima nota filtrata per attività non mostra altri movimenti' );

// viceversa: dalle schede alla prima nota
$cl_url = Admin\LedgerPage::url_for( array( 'person' => $cl_p ) );
asem_ok( false !== strpos( $cl_url, 'person=' . $cl_p ) && false !== strpos( $cl_url, 'year=0' ), 'collegamenti: il collegamento ai movimenti di una persona vale per tutti gli anni' );
$cl_he = asem_render( array( Admin\PeoplePage::class, 'render_edit' ), 'Tutti i suoi movimenti in prima nota', array( 'id' => $cl_p ) );
$cl_hd = asem_render( array( Admin\ActivitiesPage::class, 'render_detail' ), 'Movimenti in prima nota', array( 'id' => $cl_ev ) );
asem_ok( false !== strpos( $cl_hd, 'activity=' . $cl_ev ), 'collegamenti: dalla scheda dell\'evento si arriva ai suoi movimenti' );
