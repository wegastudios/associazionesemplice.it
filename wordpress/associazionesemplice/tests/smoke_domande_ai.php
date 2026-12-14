<?php
/** Domande sui dati con l'AI (Pro): spente di partenza, all'AI solo domanda e catalogo, scelta controllata, numeri scritti dal plugin, cronologia. Si carica da smoke.php. */

use AssociazioneSemplice\AiQuestions;
use AssociazioneSemplice\Settings;

wp_set_current_user( 1 );
asem_ok( ! AiQuestions::on() && 0 === (int) Settings::get( 'ai_on' ), 'domande AI: spente di partenza' );
asem_ok( null !== asem_throws( function () { AiQuestions::ask( 'Quanti soci abbiamo?' ); } ), 'domande AI: spente, non si chiede niente' );

Settings::update( array( 'ai_on' => 1, 'ai_provider' => 'anthropic', 'ai_key' => 'sk-prova-1234567890' ) );
asem_ok( AiQuestions::on() && 'sk-prova-1234567890' === Settings::secret( 'ai_key' ) && 'sk-prova-1234567890' !== (string) Settings::get( 'ai_key' ), 'domande AI: la chiave resta cifrata nelle impostazioni' );

$ai_cat = AiQuestions::catalog();
$ai_cur = AiQuestions::current_year();
asem_ok( isset( $ai_cat['members.active'], $ai_cat['income.total'] ), 'domande AI: l\'amministratore vede tutte le metriche' );
$ai_v = AiQuestions::validate( array( 'metric' => 'members.active', 'years' => array( $ai_cur + 5, $ai_cur, $ai_cur - 1, 'x' ) ), $ai_cat );
asem_ok( 'members.active' === $ai_v['metric'] && array( $ai_cur - 1, $ai_cur ) === $ai_v['years'], 'domande AI: anni futuri e valori strani si scartano' );
asem_ok( null === AiQuestions::validate( array( 'metric' => 'DROP TABLE', 'reason' => 'non lo so' ), $ai_cat )['metric'], 'domande AI: una metrica che non c\'è non si esegue' );

$ai_sent = '';
$ai_mock = function ( $pre, $args, $url ) use ( &$ai_sent ) {
	if ( false === strpos( (string) $url, 'api.anthropic.com' ) ) {
		return $pre;
	}
	$ai_sent = (string) $args['body'];
	return array( 'headers' => array(), 'body' => wp_json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => '{"metric":"income.total","years":[' . AiQuestions::current_year() . ']}' ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $ai_mock, 10, 3 );
$ai_e = AiQuestions::ask( 'Quanto abbiamo incassato quest\'anno?' );
remove_filter( 'pre_http_request', $ai_mock, 10 );
asem_ok( ! empty( $ai_e['found'] ) && 'Entrate' === $ai_e['title'] && 1 === count( $ai_e['rows'] ) && false !== strpos( (string) $ai_e['rows'][0][1], '€' ), 'domande AI: la risposta ha i numeri calcolati dal programma' );
asem_ok( false !== strpos( $ai_sent, 'income.total' ) && false === strpos( $ai_sent, 'Rossi' ) && false === strpos( $ai_sent, 'amount_cents' ), 'domande AI: all\'AI vanno la domanda e il catalogo, non i dati' );
asem_ok( 1 === count( AiQuestions::history( 1 ) ), 'domande AI: la domanda è nella cronologia dell\'utente' );
$ai_html = asem_render( array( \AssociazioneSemplice\Admin\AiQuestionsPage::class, 'render' ), 'Domande sui dati', array( 'page' => 'asem-ai' ) );
asem_ok( false !== strpos( $ai_html, 'Quanto abbiamo incassato' ) && false === strpos( $ai_html, 'sk-prova-1234567890' ), 'domande AI: la pagina mostra la cronologia e mai la chiave in chiaro' );
AiQuestions::clear( 1 );
asem_ok( array() === AiQuestions::history( 1 ), 'domande AI: la cronologia si cancella' );
Settings::clear_secret( 'ai_key' );
Settings::update( array( 'ai_on' => 0 ) );
unset( $ai_cat, $ai_cur, $ai_v, $ai_sent, $ai_mock, $ai_e, $ai_html );
