<?php
/**
 * Regole fiscali impostabili dall'ente: valore di legge di partenza, scelte con «valido dal», limiti dei rimborsi in autocertificazione e mesi del
 * rendiconto del 5 per mille, pagina e azione del solo amministratore. Si carica da smoke.php.
 */

use AssociazioneSemplice\Admin\FiscalRulesPage;
use AssociazioneSemplice\Admin\ProActions;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\FivePerMille;
use AssociazioneSemplice\RefundRules;
use AssociazioneSemplice\Settings;

$fr_today = Db::today();
$fr_tomorrow = gmdate( 'Y-m-d', strtotime( $fr_today . ' +1 day' ) );
$fr_next = gmdate( 'Y-m-d', strtotime( $fr_today . ' +40 days' ) );
Settings::update( array( 'fiscal_rules' => array() ) );

// di partenza: i valori di legge
asem_ok( 1000 === FiscalRules::int( FiscalRules::REFUND_DAY ) && 15000 === FiscalRules::int( FiscalRules::REFUND_MONTH ) && 12 === FiscalRules::int( FiscalRules::FPM_MONTHS ), 'regole fiscali: di partenza 10 €, 150 € e 12 mesi' );
asem_ok( array( 1000, 15000 ) === RefundRules::limits(), 'regole fiscali: i rimborsi leggono i limiti di legge' );
asem_ok( '2026-01-10' === FivePerMille::due_date( array( 'received_on' => '2025-01-10' ) ), 'regole fiscali: rendiconto del 5 per mille 12 mesi dopo l\'accredito' );

// un cambio dal giorno dopo: oggi resta il valore di legge, da domani vale il nuovo
FiscalRules::set( FiscalRules::REFUND_DAY, '12,50', $fr_tomorrow );
asem_ok( 1000 === FiscalRules::int( FiscalRules::REFUND_DAY ) && 1250 === FiscalRules::int( FiscalRules::REFUND_DAY, $fr_tomorrow ), 'regole fiscali: il nuovo valore vale dal giorno scelto, prima resta quello di legge' );
asem_ok( array( 1250, 15000 ) === RefundRules::limits( $fr_tomorrow ), 'regole fiscali: i rimborsi di domani usano 12,50 €' );
asem_ok( '' === RefundRules::amount_refusal( RefundRules::SELFCERT, 1200, 0, 0, RefundRules::limits( $fr_tomorrow ) ) && '' !== RefundRules::amount_refusal( RefundRules::SELFCERT, 1200, 0, 0, RefundRules::limits( $fr_today ) ), 'regole fiscali: 12 € passano domani, oggi no' );
asem_ok( false !== strpos( RefundRules::amount_refusal( RefundRules::SELFCERT, 1300, 0, 0, RefundRules::limits( $fr_tomorrow ) ), '12,50 €' ), 'regole fiscali: il messaggio di rifiuto dice il limite scelto' );

// un cambio più recente vince; «torna al valore di legge» è un cambio come gli altri
FiscalRules::set( FiscalRules::REFUND_DAY, '1000', $fr_next );
asem_ok( 1250 === FiscalRules::int( FiscalRules::REFUND_DAY, $fr_tomorrow ) && 100000 === FiscalRules::int( FiscalRules::REFUND_DAY, $fr_next ), 'regole fiscali: vale la scelta con «valido dal» più recente' );
FiscalRules::set( FiscalRules::REFUND_DAY, '10', $fr_next );
asem_ok( 1000 === FiscalRules::int( FiscalRules::REFUND_DAY, $fr_next ) && 3 === count( FiscalRules::history( FiscalRules::REFUND_DAY ) ), 'regole fiscali: a parità di giorno vale l\'ultima salvata, e lo storico resta' );

// 5 per mille: i mesi del rendiconto
FiscalRules::set( FiscalRules::FPM_MONTHS, '18', $fr_tomorrow );
$fr_due = function ( string $from, int $months ) { return ( new \DateTimeImmutable( $from ) )->modify( '+' . $months . ' months' )->format( 'Y-m-d' ); };
asem_ok( $fr_due( $fr_tomorrow, 18 ) === FivePerMille::due_date( array( 'received_on' => $fr_tomorrow ) ) && $fr_due( $fr_today, 12 ) === FivePerMille::due_date( array( 'received_on' => $fr_today ) ), 'regole fiscali: 18 mesi per gli accrediti dal giorno scelto, 12 per quelli di prima' );

// valori fuori misura e giorni non validi si rifiutano
asem_ok( null !== asem_throws( function () use ( $fr_tomorrow ) { FiscalRules::set( FiscalRules::FPM_MONTHS, '0', $fr_tomorrow ); } ) && null !== asem_throws( function () use ( $fr_tomorrow ) { FiscalRules::set( FiscalRules::FPM_MONTHS, '37', $fr_tomorrow ); } ) && null !== asem_throws( function () use ( $fr_tomorrow ) { FiscalRules::set( FiscalRules::REFUND_DAY, 'dieci', $fr_tomorrow ); } ), 'regole fiscali: valori fuori misura o non numerici rifiutati' );
asem_ok( null !== asem_throws( function () { FiscalRules::set( FiscalRules::REFUND_DAY, '10', 'ieri' ); } ) && null !== asem_throws( function () use ( $fr_tomorrow ) { FiscalRules::set( 'regola.inventata', '10', $fr_tomorrow ); } ), 'regole fiscali: giorno non valido o regola sconosciuta rifiutati' );
Settings::update( array( 'fiscal_rules' => array( FiscalRules::REFUND_DAY => array( array( 'from' => 'x', 'value' => 5 ), array( 'from' => '2025-01-01', 'value' => -3 ) ), 'altro' => array( array( 'from' => '2025-01-01', 'value' => 1 ) ) ) ) );
asem_ok( array() === Settings::get( 'fiscal_rules' ), 'regole fiscali: la pulizia toglie scelte e regole non valide' );

// registro delle azioni, pagina e azione del solo amministratore
FiscalRules::set( FiscalRules::REFUND_MONTH, '200', $fr_today );
global $wpdb;
asem_ok( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::t( 'audit_log' ) . " WHERE action = 'fiscal_rule.changed'" ) >= 1, 'regole fiscali: il cambio va nel registro delle azioni' );
$fr_html = asem_render( array( FiscalRulesPage::class, 'render' ), 'Autocertificazione: massimo al mese per volontario', array( 'page' => 'asem-fiscal-rules' ) );
asem_ok( false !== strpos( $fr_html, 'D.Lgs. 117/2017' ) && false !== strpos( $fr_html, 'D.P.C.M. 23/7/2020' ) && false !== strpos( $fr_html, 'da far controllare al commercialista' ) && false !== strpos( $fr_html, 'Torna al valore di legge da oggi' ), 'regole fiscali: la pagina mostra fonti, avviso e ritorno al valore di legge' );
asem_ok( in_array( 'asem-fiscal-rules', \AssociazioneSemplice\Admin\ProMenu::ADMIN_ONLY, true ), 'regole fiscali: pagina solo per gli amministratori' );
$fr_res = ProActions::fiscal_rule_save( array( 'key' => FiscalRules::REFUND_MONTH, 'value' => '150', 'from' => $fr_today ) );
asem_ok( 15000 === FiscalRules::int( FiscalRules::REFUND_MONTH ) && false !== strpos( (string) $fr_res[1], 'salvata' ), 'regole fiscali: l\'azione salva il nuovo valore' );

Settings::update( array( 'fiscal_rules' => array() ) );
unset( $fr_due, $fr_today, $fr_tomorrow, $fr_next, $fr_html, $fr_res );
