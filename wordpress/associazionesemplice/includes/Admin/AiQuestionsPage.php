<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\AiQuestions;
use AssociazioneSemplice\Html;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Secrets;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Domande sui dati con l'AI (Pro): domanda, risposta con i numeri del programma, cronologia; per gli amministratori la chiave dell'ente. */
final class AiQuestionsPage {

	public static function render(): void {
		Ui::header( Texts::t( 'Domande sui dati' ) );
		echo '<p class="description">' . esc_html( Texts::t( 'Chiedi in italiano, per esempio «Quanti soci avevamo negli ultimi tre anni?» o «Entrate del 2025 per voce». All\'AI va solo la domanda con l\'elenco dei dati che si possono calcolare, mai i dati: i numeri li calcola e li scrive il programma.' ) ) . '</p>';
		if ( AiQuestions::on() ) {
			Ui::form_open( 'asem_ai_ask', Ui::url( 'asem-ai' ) );
			echo '<p><input type="text" name="question" class="large-text" maxlength="' . (int) AiQuestions::MAX_LENGTH . '" required placeholder="' . esc_attr( Texts::t( 'Scrivi la domanda' ) ) . '"></p><p><button class="button button-primary">' . esc_html( Texts::t( 'Chiedi' ) ) . '</button></p>';
			Ui::form_close();
		} else {
			echo '<p><strong>' . esc_html( Texts::t( 'Le domande sui dati sono spente: un amministratore le accende con la chiave dell\'associazione.' ) ) . '</strong></p>';
		}
		$h = AiQuestions::history( get_current_user_id() );
		if ( $h ) {
			echo '<h2>' . esc_html( Texts::t( 'Le tue domande' ) ) . '</h2>';
			foreach ( $h as $e ) {
				echo '<div class="asem-card"><p><strong>' . esc_html( (string) $e['question'] ) . '</strong> <span class="description">' . esc_html( mysql2date( 'd/m/Y H:i', (string) $e['at'] ) ) . '</span></p>';
				if ( empty( $e['found'] ) ) {
					echo '<p>' . esc_html( (string) ( $e['reason'] ?? '' ) ) . '</p></div>';
					continue;
				}
				echo '<p>' . esc_html( (string) $e['title'] ) . '</p><table class="widefat striped" style="max-width:520px"><tbody>';
				foreach ( (array) $e['rows'] as $r ) {
					echo '<tr><td>' . esc_html( (string) $r[0] ) . '</td><td style="text-align:right">' . esc_html( (string) $r[1] ) . '</td></tr>';
				}
				echo '</tbody></table></div>';
			}
			echo wp_kses( Ui::confirm_button( 'asem_ai_clear', Ui::url( 'asem-ai' ), array(), Texts::t( 'Cancella la cronologia' ), Texts::t( 'Cancellare tutte le tue domande?' ) ), Html::allowed() );
			echo '<p class="description">' . esc_html( Texts::t( 'Le domande restano 90 giorni e le vedi solo tu.' ) ) . '</p>';
		}
		if ( current_user_can( Plugin::CAP ) ) {
			self::settings_card();
		}
		Ui::footer();
	}

	private static function settings_card(): void {
		$prov = array();
		foreach ( AiQuestions::PROVIDERS as $k => $p ) {
			$prov[ $k ] = $p[0];
		}
		$has   = Settings::has_secret( 'ai_key' );
		$plain = Settings::secret( 'ai_key' );
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Chiave dell\'associazione' ) ) . '</h2><p class="description">' . esc_html( Texts::t( 'Le domande usano la chiave del vostro account presso il fornitore di AI: i costi, se ci sono, li paga l\'associazione al fornitore. La chiave resta cifrata nel sito.' ) ) . ( empty( Settings::get( 'ai_on' ) ) ? ' ' . esc_html( Texts::t( 'Spente di partenza.' ) ) : '' ) . '</p>';
		Ui::form_open( 'asem_ai_settings', Ui::url( 'asem-ai' ) );
		echo wp_kses(
			'<table class="form-table"><tr><th>' . esc_html( Texts::t( 'Domande sui dati' ) ) . '</th><td><label><input type="checkbox" name="ai_on" value="1"' . checked( ! empty( Settings::get( 'ai_on' ) ), true, false ) . '> ' . esc_html( Texts::t( 'Accese' ) ) . '</label></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Fornitore' ) ) . '</th><td><select name="ai_provider">' . Ui::options( $prov, AiQuestions::provider() ) . '</select></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Modello' ) ) . '</th><td><input type="text" name="ai_model" value="' . esc_attr( (string) Settings::get( 'ai_model' ) ) . '" placeholder="' . esc_attr( AiQuestions::model() ) . '"> <span class="description">' . esc_html( Texts::t( 'Vuoto: quello consigliato.' ) ) . '</span></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Chiave' ) ) . '</th><td><input type="password" name="ai_key" autocomplete="off" placeholder="' . esc_attr( $has ? ( '' !== $plain ? Secrets::mask( $plain ) . ' ' . Texts::t( '(salvata)' ) : Texts::t( 'salvata ma non leggibile su questo sito' ) ) : '' ) . '"> <span class="description">' . esc_html( Texts::t( 'Lascia vuoto per non cambiarla.' ) ) . '</span></td></tr></table>'
			. '<p><button class="button button-primary">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>',
			Html::allowed()
		);
		Ui::form_close();
		if ( $has ) {
			echo wp_kses( Ui::confirm_button( 'asem_ai_settings', Ui::url( 'asem-ai' ), array( 'clear_key' => '1' ), Texts::t( 'Togli la chiave' ), Texts::t( 'Togliere la chiave? Le domande sui dati si spengono.' ) ), Html::allowed() );
		}
		echo '</div>';
	}
}
