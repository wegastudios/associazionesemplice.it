<?php
/** Lavoro sportivo (Pro): spento di partenza, soglie 5.000/15.000 € cumulate con gli altri incarichi, ritenuta solo sulla parte oltre, scadenza della comunicazione, cancellazione con la persona. Si carica da smoke.php. */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\SportWork;

wp_set_current_user( 1 );
asem_ok( ! SportWork::enabled() && 500000 === FiscalRules::int( FiscalRules::SPORT_CONTRIB ) && 1500000 === FiscalRules::int( FiscalRules::SPORT_TAX ) && 2000 === FiscalRules::int( FiscalRules::SPORT_WITHHOLDING ) && 30 === FiscalRules::int( FiscalRules::SPORT_RASD_DAY ), 'lavoro sportivo: spento di partenza, soglie e ritenuta di legge come nel gestionale' );
$sw_s = SportWork::split( 1400000, 300000, 500000, 1500000, 2000 );
asem_ok( 200000 === $sw_s['taxable'] && 100000 === $sw_s['exempt'] && 300000 === $sw_s['base'] && 40000 === $sw_s['withholding'] && 260000 === $sw_s['net'], 'lavoro sportivo: ritenuta solo sulla parte oltre i 15.000 €' );
$sw_s = SportWork::split( 400000, 200000, 500000, 1500000, 2000 );
asem_ok( 0 === $sw_s['taxable'] && 100000 === $sw_s['base'] && 200000 === $sw_s['net'], 'lavoro sportivo: base dei contributi solo oltre i 5.000 €' );
asem_ok( '2027-02-28' === SportWork::communication_due( '2027-01-15', 30 ) && '2027-04-30' === SportWork::communication_due( '2027-03-01', 30 ), 'lavoro sportivo: comunicazione entro il 30 del mese dopo (o l\'ultimo giorno)' );
asem_ok( SportWork::BAND_FREE === SportWork::band( 500000, 500000, 1500000 ) && SportWork::BAND_CONTRIBUTIONS === SportWork::band( 500001, 500000, 1500000 ) && SportWork::BAND_TAXABLE === SportWork::band( 1500001, 500000, 1500000 ), 'lavoro sportivo: fasce' );
asem_ok( '20' === FiscalRules::percent( 2000 ) && '20,5' === FiscalRules::percent( 2050 ) && '20%' === FiscalRules::show( FiscalRules::SPORT_WITHHOLDING, 2000 ), 'regole fiscali: percentuale come si scrive' );

Settings::update( array( 'sport_work_on' => 1 ) );
$sw_p = Plugin::people()->create( array( 'type' => 'volunteer', 'first_name' => 'Ugo', 'last_name' => 'Allenatore', 'email' => 'ugo.allenatore@example.com' ) );
$sw_y = (int) substr( Db::today(), 0, 4 );
asem_ok( null !== asem_throws( function () use ( $sw_p ) { SportWork::add_contract( $sw_p, array( 'kind' => 'nope', 'role' => 'coach', 'starts_on' => '2026-01-01' ) ); } ) && null !== asem_throws( function () use ( $sw_p ) { SportWork::add_contract( $sw_p, array( 'kind' => 'cococo', 'role' => 'coach', 'starts_on' => '2026-03-01', 'ends_on' => '2026-02-01' ) ); } ), 'lavoro sportivo: tipo e date del rapporto controllati' );
$sw_c = SportWork::add_contract( $sw_p, array( 'kind' => 'cococo', 'role' => 'coach', 'starts_on' => $sw_y . '-01-01', 'fee_note' => '1.000 € al mese' ) );
$sw_l = SportWork::contracts( $sw_y . '-03-01' );
asem_ok( 1 === count( $sw_l ) && $sw_y . '-02-28' <= $sw_l[0]['due_on'] && 'overdue' === $sw_l[0]['comm_status'], 'lavoro sportivo: comunicazione in ritardo segnalata' );
SportWork::mark_communicated( $sw_c, $sw_y . '-01-20' );
asem_ok( 'done' === SportWork::contracts()[0]['comm_status'], 'lavoro sportivo: comunicazione segnata' );
asem_ok( null !== asem_throws( function () use ( $sw_c, $sw_y ) { SportWork::add_payment( $sw_c, ( $sw_y - 1 ) . '-12-01', 1000, '' ); } ), 'lavoro sportivo: niente compensi prima dell\'inizio' );
SportWork::declare_other( $sw_p, $sw_y, 1300000, Db::today() );
SportWork::add_payment( $sw_c, $sw_y . '-01-31', 100000 );
SportWork::add_payment( $sw_c, $sw_y . '-02-28', 200000 );
$sw_pay = SportWork::payments( $sw_y );
asem_ok( 2 === count( $sw_pay ) && 0 === $sw_pay[0]['taxable'] && 1400000 === $sw_pay[1]['prior'] && 100000 === $sw_pay[1]['taxable'] && 20000 === $sw_pay[1]['withholding'], 'lavoro sportivo: gli altri incarichi dichiarati contano nella soglia' );
$sw_sum = SportWork::summary( $sw_y );
asem_ok( 1 === count( $sw_sum ) && 1600000 === $sw_sum[0]['cumulative'] && SportWork::BAND_TAXABLE === $sw_sum[0]['band'] && 20000 === $sw_sum[0]['withholding'], 'lavoro sportivo: riepilogo dell\'anno con fascia e ritenute' );
asem_ok( null !== asem_throws( function () use ( $sw_c ) { SportWork::delete_contract( $sw_c ); } ), 'lavoro sportivo: un rapporto con compensi non si elimina' );
asem_render( array( \AssociazioneSemplice\Admin\SportWorkPage::class, 'render' ), 'Allenatore Ugo', array( 'page' => 'asem-sport-work', 'year' => $sw_y ) );
SportWork::person_deleted( $sw_p );
asem_ok( array() === SportWork::contracts() && array() === SportWork::summary( $sw_y ), 'lavoro sportivo: con la persona eliminata si cancella tutto' );
Plugin::people()->delete( $sw_p );
Settings::update( array( 'sport_work_on' => 0 ) );
unset( $sw_s, $sw_p, $sw_y, $sw_c, $sw_l, $sw_pay, $sw_sum );
