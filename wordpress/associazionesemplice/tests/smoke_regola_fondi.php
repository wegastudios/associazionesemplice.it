<?php
/**
 * Fondi, regola del titolare (3/12/2026):
 *  1A rimborso annullato in prima nota → il fondo si riapre (anche i casi passati, una volta sola);
 *  2A evento eliminato → gli accantonamenti restano, il residuo si libera, il fondo si chiude a zero;
 *  2B rimborso pagato oltre l'accantonato → la parte in più è un'uscita dell'anno della quota venuta meno; «Porta a zero» a mano;
 *  un fondo sotto zero non aumenta la disponibilità reale.
 * Gestione per competenza (4/12/2026): eccedenza, «Porta a zero» e residuo liberato vanno all'anno degli accantonamenti; se quell'anno
 * è chiuso, nel primo anno aperto come «Rettifiche di anni precedenti».
 */

defined( 'ABSPATH' ) || exit;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

$rf_funds  = Plugin::funds();
$rf_ledger = Plugin::ledger();
$rf_acts   = Plugin::activities();
$rf_today  = Db::today();
$rf_cash   = $rf_ledger->default_account_for( 'cash' );
$rf_base   = array( 'date' => $rf_today, 'account_id' => (int) $rf_cash['id'], 'method' => 'cash' );
$rf_vol    = Plugin::people()->create( array( 'type' => 'volunteer', 'first_name' => 'Rita', 'last_name' => 'Regola', 'email' => 'rita.regola@example.com' ) );
$rf_get    = function ( int $id ) use ( $rf_funds ) {
	return $rf_funds->get( $id );
};

// 1A: l'annullo in prima nota del rimborso riapre il fondo
$rf_f1  = $rf_funds->create( 'Fondo regola uno', 300, $rf_vol, $rf_today );
$rf_tx1 = $rf_funds->settle( $rf_f1, (int) $rf_cash['id'], 'cash', $rf_today );
asem_ok( $rf_tx1 > 0 && null !== $rf_get( $rf_f1 )['closed_at'] && 0 === (int) $rf_get( $rf_f1 )['balance'], 'regola fondi: rimborso pagato, fondo chiuso a zero' );
$rf_ledger->void( $rf_tx1, 'Prova regola fondi' );
asem_ok( null === $rf_get( $rf_f1 )['closed_at'] && 300 === (int) $rf_get( $rf_f1 )['balance'], '1A: annullando l\'uscita del rimborso in prima nota il fondo si riapre con la somma da rimborsare' );
$rf_tx1b = $rf_funds->settle( $rf_f1, (int) $rf_cash['id'], 'cash', $rf_today );
asem_ok( $rf_tx1b > 0 && null !== $rf_get( $rf_f1 )['closed_at'] && ! isset( $rf_funds->payout_excess()[ $rf_tx1b ] ), '1A: dalla scheda riaperta il rimborso si paga di nuovo, una volta sola' );

// 1A, casi passati: un fondo chiuso con il rimborso annullato prima della regola si riapre una volta sola
$rf_f2  = $rf_funds->create( 'Fondo regola passato', 400, $rf_vol, $rf_today );
$rf_tx2 = $rf_funds->settle( $rf_f2, (int) $rf_cash['id'], 'cash', $rf_today );
Db::db()->update( Db::t( 'transactions' ), array( 'voided_at' => Db::now(), 'void_reason' => 'Annullato prima della regola' ), array( 'id' => $rf_tx2 ) ); // senza passare dall'annullo: com'era prima
asem_ok( null !== $rf_get( $rf_f2 )['closed_at'] && 400 === (int) $rf_get( $rf_f2 )['balance'], '1A passato: com\'era prima, fondo chiuso con 400 da rimborsare' );
delete_option( \AssociazioneSemplice\FundService::REOPEN_DONE );
\AssociazioneSemplice\FundService::maybe_reopen_voided_payouts();
asem_ok( null === $rf_get( $rf_f2 )['closed_at'] && get_option( \AssociazioneSemplice\FundService::REOPEN_DONE ) && false !== strpos( implode( ' ', array_column( \AssociazioneSemplice\Audit::recent( 30 ), 'action' ) ), 'fund.reopened_payout_voided_past' ), '1A passato: riaperto all\'aggiornamento, con la riga nel registro' );
$rf_funds->release( $rf_f2, 400, $rf_today, 'Pulizia prova' );

// 2A: evento eliminato con «Restituisci»: gli accantonamenti restano, il residuo si libera, il fondo si chiude
$rf_sy  = Settings::social_year()->label();
$rf_mk  = function ( string $first ) {
	$id = Plugin::people()->create( array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => 'Fondi', 'email' => strtolower( $first ) . '.fondi@example.com' ) );
	Plugin::people()->set_membership( $id, Settings::membership_year()->label(), true );
	return $id;
};
$rf_ev  = $rf_acts->create( array( 'name' => 'Serata regola fondi', 'social_year' => $rf_sy, 'kind' => 'event', 'fee_cents' => 1000, 'instructor_person_id' => $rf_vol, 'fund_mode' => 'percent', 'fund_value' => 2500, 'session' => array( 'session_date' => $rf_today ) ) );
$rf_s   = (int) $rf_acts->sessions( $rf_ev )[0]['id'];
$rf_p   = $rf_mk( 'Ugo' );
$rf_acts->book( $rf_s, $rf_p );
$rf_ledger->record_receipt( $rf_base + array( 'person_id' => $rf_p, 'lines' => array( array( 'category_id' => $rf_ledger->category_id_of_kind( 'activity_fee' ), 'amount_cents' => 1000, 'activity_id' => $rf_ev, 'session_id' => $rf_s ) ) ) );
$rf_fe  = $rf_funds->instructor_fund_id( $rf_ev );
asem_ok( $rf_fe > 0 && 250 === (int) $rf_get( $rf_fe )['balance'], '2A: l\'incasso dell\'evento accantona 250 nel fondo del referente' );
$rf_funds->release( $rf_fe, 50, $rf_today, 'Parte liberata prima' );
$rf_pre = \AssociazioneSemplice\ActivityReset::preview( $rf_ev );
asem_ok( 200 === (int) $rf_pre['fund_cents'], '2A: l\'anteprima dice quanto resta nel fondo e si libererà' );
$rf_res = \AssociazioneSemplice\ActivityReset::delete( $rf_ev, 'refund' );
$rf_sh  = (int) Db::db()->get_var( Db::db()->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'fund_entries' ) . " WHERE fund_id = %d AND kind = 'share'", $rf_fe ) );
asem_ok( 1 === $rf_sh && 200 === (int) $rf_res['fund_released'] && 0 === (int) $rf_get( $rf_fe )['balance'] && null !== $rf_get( $rf_fe )['closed_at'], '2A: eliminando l\'evento l\'accantonamento resta, i 200 rimasti si liberano e il fondo si chiude a zero' );

// 2B: rimborso pagato, poi evento eliminato annullando gli incassi: il rimborso non sparisce dal rendiconto
$rf_ev2 = $rf_acts->create( array( 'name' => 'Serata regola fondi due', 'social_year' => $rf_sy, 'kind' => 'event', 'fee_cents' => 1000, 'instructor_person_id' => $rf_vol, 'fund_mode' => 'percent', 'fund_value' => 2500, 'session' => array( 'session_date' => $rf_today ) ) );
$rf_s2  = (int) $rf_acts->sessions( $rf_ev2 )[0]['id'];
$rf_p2  = $rf_mk( 'Ada' );
$rf_acts->book( $rf_s2, $rf_p2 );
$rf_ledger->record_receipt( $rf_base + array( 'person_id' => $rf_p2, 'lines' => array( array( 'category_id' => $rf_ledger->category_id_of_kind( 'activity_fee' ), 'amount_cents' => 1000, 'activity_id' => $rf_ev2, 'session_id' => $rf_s2 ) ) ) );
$rf_fe2   = $rf_funds->instructor_fund_id( $rf_ev2 );
$rf_pay2  = $rf_funds->settle( $rf_fe2, (int) $rf_cash['id'], 'cash', $rf_today );
$rf_res2  = (int) Plugin::reports()->period_result( $rf_today, $rf_today );
\AssociazioneSemplice\ActivityReset::delete( $rf_ev2, 'void' );
$rf_ex    = $rf_funds->payout_excess();
asem_ok( -250 === (int) $rf_get( $rf_fe2 )['balance'] && isset( $rf_ex[ $rf_pay2 ] ) && 250 === $rf_ex[ $rf_pay2 ]['cents'], '2B: incasso annullato dopo il rimborso, il fondo è a −250 e il rimborso pagato oltre l\'accantonato vale 250' );
asem_ok( $rf_funds->payout_excess_in( $rf_today, $rf_today ) >= 250, '2B: la parte in più è un\'uscita del periodo della quota venuta meno (qui lo stesso giorno)' );
$rf_neg = 0;
foreach ( $rf_funds->all( true ) as $rf_x ) {
	$rf_neg += min( 0, (int) $rf_x['balance'] );
}
$rf_pos = 0;
foreach ( $rf_funds->all( true ) as $rf_x ) {
	$rf_pos += max( 0, (int) $rf_x['balance'] );
}
asem_ok( $rf_neg < 0 && $rf_funds->total() === $rf_pos, 'fondo sotto zero: il totale dei fondi somma solo i saldi positivi' );
$rf_rep = Plugin::reports()->period( $rf_today, $rf_today );
asem_ok( in_array( 'Rimborsi pagati oltre l\'accantonato (fondi)', array_column( $rf_rep['expenses'], 'name' ), true ), '2B: nel rendiconto compare la riga dei rimborsi pagati oltre l\'accantonato' );
if ( class_exists( '\AssociazioneSemplice\Discrepancies' ) ) {
	$rf_dy = (int) \AssociazioneSemplice\BalanceWatch::status()['year'];
	$rf_dk = array_filter(
		\AssociazioneSemplice\Discrepancies::all( $rf_dy ),
		function ( $i ) use ( $rf_fe2 ) {
			return 'fund_below_zero' === $i['kind'] && (string) $rf_fe2 === $i['ref'];
		}
	);
	asem_ok( 1 === count( $rf_dk ) && 250 === (int) array_values( $rf_dk )[0]['cents'], '2B: il fondo sotto zero compare tra le discrepanze da verificare' );
}

// «Porta a zero» a mano
asem_ok( 250 === $rf_funds->bring_to_zero( $rf_fe2 ) && 0 === (int) $rf_get( $rf_fe2 )['balance'] && ! isset( $rf_funds->payout_excess()[ $rf_pay2 ] ), '«Porta a zero»: registra la differenza come accantonamento alla data della quota venuta meno e il rimborso non è più oltre l\'accantonato' );
asem_ok( null !== asem_throws( function () use ( $rf_funds, $rf_fe2 ) { $rf_funds->bring_to_zero( $rf_fe2 ); } ), '«Porta a zero»: su un fondo non sotto zero non si fa' );
asem_ok( (int) Plugin::reports()->period_result( $rf_today, $rf_today ) === $rf_res2 - 1000 + 0, 'rendiconto: dopo l\'incasso annullato e «Porta a zero» il risultato scende solo dell\'incasso annullato (il rimborso resta contato una volta)' );

// Competenza (4/12/2026): la parte in più va alla data della quota venuta meno, non a quella del pagamento
$rf_dv = \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::current() )[0]; // primo giorno dell'anno fiscale in corso (aperto)
$rf_fx = $rf_funds->create( 'Fondo regola competenza', 100, $rf_vol, $rf_today );
Db::db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $rf_fx, 'kind' => 'share', 'cents' => 200, 'coins' => 0, 'tx_id' => $rf_tx1, 'entry_date' => $rf_dv, 'note' => 'Quota di un incasso poi annullato', 'created_at' => Db::now() ) ); // $rf_tx1 è un movimento annullato
Db::db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $rf_fx, 'kind' => 'payout', 'cents' => 300, 'coins' => 0, 'tx_id' => $rf_tx1b, 'entry_date' => $rf_today, 'note' => 'Rimborso pagato', 'created_at' => Db::now() ) );
$rf_xx = $rf_funds->payout_excess()[ $rf_tx1b ] ?? array( 'cents' => 0, 'pieces' => array() );
asem_ok( 200 === $rf_xx['cents'] && 1 === count( $rf_xx['pieces'] ) && $rf_dv === $rf_xx['pieces'][0]['date'], 'competenza: i 200 pagati oltre l\'accantonato prendono la data della quota annullata, non quella del pagamento' );
if ( $rf_dv !== $rf_today ) {
	$rf_l = $rf_funds->payout_excess_lines( $rf_dv, $rf_dv );
	asem_ok( 200 === $rf_l['current'] && ! $rf_l['rettifiche'], 'competenza: la parte in più conta nel giorno (e nell\'anno) della quota venuta meno' );
}
$rf_funds->bring_to_zero( $rf_fx );
$rf_bz = Db::db()->get_row( Db::db()->prepare( 'SELECT entry_date, cents FROM ' . Db::t( 'fund_entries' ) . " WHERE fund_id = %d AND kind = 'share' AND note LIKE %s", $rf_fx, 'Portato a zero%' ), ARRAY_A );
asem_ok( $rf_bz && $rf_dv === $rf_bz['entry_date'] && 200 === (int) $rf_bz['cents'] && 0 === (int) $rf_get( $rf_fx )['balance'], '«Porta a zero»: l\'accantonamento va alla data della quota venuta meno (pulizia, l\'anno non cambia)' );

// Residuo liberato alla data degli accantonamenti che restano
$rf_fy = $rf_funds->create( 'Fondo regola residuo', 150, $rf_vol, $rf_dv );
asem_ok( 150 === $rf_funds->release_rest_at_competence( $rf_fy, 'Prova residuo' ) && 0 === (int) $rf_get( $rf_fy )['balance'] && $rf_dv === (string) Db::db()->get_var( Db::db()->prepare( 'SELECT entry_date FROM ' . Db::t( 'fund_entries' ) . " WHERE fund_id = %d AND kind = 'release'", $rf_fy ) ), 'residuo: si libera alla data dell\'accantonamento, non a oggi' );

// Anno chiuso: rettifica nel primo anno aperto, con l'anno di competenza
$rf_made = ! \AssociazioneSemplice\FiscalYears::get( 2018 );
if ( $rf_made ) {
	\AssociazioneSemplice\FiscalYears::create( 2018 );
}
$rf_st = (string) \AssociazioneSemplice\FiscalYears::get( 2018 )['status'];
Db::db()->update( Db::t( 'fiscal_years' ), array( 'status' => 'closed' ), array( 'year' => 2018 ) );
$rf_cd = \AssociazioneSemplice\FundService::competence_date( \AssociazioneSemplice\FiscalYears::range( 2018 )[0] );
asem_ok( 2018 === $rf_cd['year'] && $rf_cd['date'] > \AssociazioneSemplice\FiscalYears::range( 2018 )[1] && ! \AssociazioneSemplice\YearLock::is_closed_date( $rf_cd['date'] ), 'anno chiuso: l\'importo va al primo giorno del primo anno aperto dopo, come rettifica dell\'anno chiuso' );
$rf_co = \AssociazioneSemplice\FundService::competence_date( $rf_today );
asem_ok( $rf_today === $rf_co['date'] && null === $rf_co['year'], 'anno aperto: l\'importo resta alla sua data' );
if ( $rf_made ) {
	Db::db()->delete( Db::t( 'fiscal_years' ), array( 'year' => 2018 ) );
} else {
	Db::db()->update( Db::t( 'fiscal_years' ), array( 'status' => $rf_st ), array( 'year' => 2018 ) );
}

// Rettifiche registrate: il rendiconto le mostra a parte, con l'anno
$rf_fz = $rf_funds->create( 'Fondo regola rettifica', 0, $rf_vol, $rf_today );
Db::db()->insert( Db::t( 'fund_entries' ), array( 'fund_id' => $rf_fz, 'kind' => 'share', 'cents' => 70, 'coins' => 0, 'entry_date' => $rf_today, 'note' => \AssociazioneSemplice\FundService::RETTIFICA . '2018): prova', 'created_at' => Db::now() ) );
$rf_rt = $rf_funds->stored_rettifiche_in( $rf_today, $rf_today );
$rf_rp = Plugin::reports()->period( $rf_today, $rf_today );
asem_ok( 70 === ( $rf_rt[2018] ?? 0 ) && in_array( \AssociazioneSemplice\Texts::t( 'Rettifiche di anni precedenti (anno {anno})', array( 'anno' => \AssociazioneSemplice\FiscalYears::label( 2018 ) ) ), array_column( $rf_rp['expenses'], 'name' ), true ), 'rettifica: nel rendiconto una riga «Rettifiche di anni precedenti (anno 2018)»' );
asem_ok( (int) $rf_rp['result'] === Plugin::reports()->period_result( $rf_today, $rf_today ), 'rettifica: il risultato del rendiconto e quello veloce coincidono' );

// pulizia: i fondi di prova non restano
foreach ( array( $rf_fx, $rf_fy, $rf_fz ) as $rf_id ) {
	Db::db()->delete( Db::t( 'fund_entries' ), array( 'fund_id' => $rf_id ) );
	Db::db()->delete( Db::t( 'funds' ), array( 'id' => $rf_id ) );
}
