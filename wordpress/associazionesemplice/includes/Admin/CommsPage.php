<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Privacy;
use AssociazioneSemplice\Reminders;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Html;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Impostazioni → Promemoria, privacy e regolamento. */
final class CommsPage {

	public static function render(): void {
		if ( '1' === Ui::get_str( 'clean' ) && CleanConfirm::allowed() ) {
			self::review();
			return;
		}
		$s = Settings::all();
		Ui::header( (string) apply_filters( 'asem_comms_page_title', 'Promemoria, privacy e regolamento' ) );
		Ui::form_open( 'asem_save_comms', Ui::url( 'asem-comms' ) );
		echo '<h2>Promemoria per email</h2><p class="description">Ogni giorno il sito invia i promemoria ai soci. Sono disattivati finché non li attivi. Chi non ha un indirizzo email (un ospite) riceve il messaggio tramite il socio che lo ospita; ogni promemoria viene inviato una sola volta.</p>';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th>Promemoria attivi</th><td><label><input type="checkbox" name="reminders_enabled" value="1"' . checked( ! empty( $s['reminders_enabled'] ), true, false ) . '> Invia i promemoria ogni giorno</label></td></tr>';
		echo '<tr><th>Tessera</th><td><label><input type="checkbox" name="reminders_membership" value="1"' . checked( ! empty( $s['reminders_membership'] ), true, false ) . '> Tessera in scadenza e scaduta da poco</label> '
			. '— avvisa <input type="number" min="1" max="120" name="reminders_membership_days" value="' . (int) $s['reminders_membership_days'] . '" style="width:70px"> giorni prima</td></tr>';
		echo '<tr><th>Mensilità dei corsi</th><td><label><input type="checkbox" name="reminders_dues" value="1"' . checked( ! empty( $s['reminders_dues'] ), true, false ) . '> Rinnovo dei corsi mensili</label> <span class="description">Dopo l\'ultima lezione del mese si ricorda a chi non ha ancora pagato il mese dopo (i corsi si rinnovano a inizio mese). Senza orari di lezione, dal 25 del mese. Un messaggio per persona, corso e mese.</span></td></tr>';
		echo '<tr><th>Eventi</th><td><label><input type="checkbox" name="reminders_events" value="1"' . checked( ! empty( $s['reminders_events'] ), true, false ) . '> Promemoria il giorno prima a chi è prenotato</label></td></tr>';
		echo '<tr><th>Votazioni</th><td><label><input type="checkbox" name="reminders_polls" value="1"' . checked( ! empty( $s['reminders_polls'] ), true, false ) . '> Avviso di apertura e promemoria prima della chiusura</label> <span class="description">Solo per le votazioni con «Avvisa i soci per email» e solo a chi non ha ancora votato.</span></td></tr>';
		echo '<tr><th>Prestiti</th><td><label><input type="checkbox" name="reminders_loans" value="1"' . checked( ! empty( $s['reminders_loans'] ), true, false ) . '> Rientro scaduto di un bene in prestito</label></td></tr>';
		echo '</tbody></table>';

		echo '<h2>Privacy</h2><table class="form-table"><tbody>';
		echo '<tr><th>Pagina dell\'informativa</th><td><input type="url" name="privacy_url" value="' . esc_attr( (string) $s['privacy_url'] ) . '" class="regular-text" placeholder="https://…/privacy">'
			. '<p class="description">Se la indichi, chi attiva il proprio accesso deve accettarla e il consenso viene registrato. Per gli altri soci registri il consenso dalla loro scheda (modulo cartaceo, a voce…).</p></td></tr>';
		echo '<tr><th>Altri cookie del sito</th><td><textarea name="privacy_extra_cookies" rows="4" class="large-text" placeholder="_ga — statistiche anonime di Google Analytics">' . esc_textarea( (string) $s['privacy_extra_cookies'] ) . '</textarea>'
			. '<p class="description">Il plugin dichiara da solo i suoi cookie. Se il sito ne usa altri (statistiche, mappe, video, negozio…), scrivili qui, uno per riga, con il nome e a cosa servono: compariranno nell\'informativa. Per sapere quali cookie usa davvero il tuo sito puoi servirti di uno scanner esterno. I cookie non tecnici richiedono il consenso dei visitatori.</p></td></tr>';
		echo '<tr><th>Email per la privacy</th><td><input type="email" name="privacy_email" value="' . esc_attr( (string) $s['privacy_email'] ) . '" class="regular-text" placeholder="privacy@…">'
			. '<p class="description">L\'indirizzo a cui scrivere per esercitare i diritti: compare nell\'informativa. Se lo lasci vuoto si usa l\'email della segreteria, poi la PEC dell\'ente.</p></td></tr>';
		echo '<tr><th>Ex soci da anonimizzare</th><td>dopo <input type="number" min="1" max="30" name="privacy_retention_years" value="' . (int) $s['privacy_retention_years'] . '" style="width:70px"> anni di inattività<p class="description">Passato questo tempo, qui sotto ti viene proposto di togliere i dati personali di chi non partecipa più. Decidi tu chi: i movimenti contabili restano. ' . esc_html( Texts::t( 'Le durate di conservazione le decidono i professionisti che seguono la tua associazione; il programma ti dà gli strumenti.' ) ) . '</p></td></tr>';
		echo '</tbody></table>';

		echo '<h2>Regolamento</h2><p class="description">Facoltativo: se lo attivi, chi si iscrive online deve accettarlo (e chi è già socio lo trova in cima alla propria area). Per chi si iscrive di persona registri l\'accettazione dalla scheda del socio.</p><table class="form-table"><tbody>';
		echo '<tr><th>Regolamento attivo</th><td><label><input type="checkbox" name="rules_enabled" value="1"' . checked( ! empty( $s['rules_enabled'] ), true, false ) . '> Richiedi l\'accettazione ai soci</label></td></tr>';
		echo '<tr><th>Titolo</th><td><input type="text" name="rules_title" value="' . esc_attr( (string) $s['rules_title'] ) . '" class="regular-text" placeholder="Regolamento"></td></tr>';
		echo '<tr><th>Testo</th><td><textarea name="rules_text" rows="8" class="large-text">' . esc_textarea( (string) $s['rules_text'] ) . '</textarea><p class="description">Si mostra in un riquadro scorrevole. In alternativa (o in aggiunta) indica qui sotto la pagina del sito che lo contiene.</p></td></tr>';
		echo '<tr><th>Pagina del regolamento</th><td><input type="url" name="rules_url" value="' . esc_attr( (string) $s['rules_url'] ) . '" class="regular-text" placeholder="https://…/regolamento"></td></tr>';
		echo '<tr><th>Versione</th><td><input type="text" name="rules_version" value="' . esc_attr( (string) $s['rules_version'] ) . '" maxlength="20" style="width:120px"><p class="description">Quando modifichi il regolamento cambia la versione (ad esempio 2): tutti i soci dovranno accettarlo di nuovo.</p></td></tr>';
		echo '<tr><th>Prenotazioni</th><td><label><input type="checkbox" name="rules_block_booking" value="1"' . checked( ! empty( $s['rules_block_booking'] ), true, false ) . '> Senza accettazione il socio non può prenotare</label></td></tr>';
		echo '</tbody></table>';
		do_action( 'asem_comms_sections', $s ); // le estensioni aggiungono qui le loro sezioni
		submit_button( 'Salva' );
		Ui::form_close();

		// Informativa privacy compilata con i dati dell'ente
		$pn_missing = \AssociazioneSemplice\PrivacyNotice::missing();
		$pn_resp    = \AssociazioneSemplice\PrivacyNotice::responsible();
		echo '<h2>Informativa privacy</h2><p class="description">Il modello dell\'informativa (artt. 13 e 14 GDPR) si compila da solo con i dati dell\'ente e con le funzioni che usi: il testo completo è nell\'anteprima qui sotto. Titolare del trattamento è l\'associazione, nella persona del presidente (in mancanza, di chi ha il ruolo di segreteria). È un modello: fallo leggere al tuo consulente prima di pubblicarlo.</p>';
		echo '<p><strong>Titolare del trattamento (legale rappresentante):</strong> ' . esc_html( $pn_resp['name'] ) . ( $pn_resp['found'] ? ' (' . esc_html( $pn_resp['role'] ) . ')' : '' ) . '</p>';
		if ( $pn_missing ) {
			echo '<div class="notice notice-warning inline"><p>Da completare per avere un\'informativa precisa: <strong>' . esc_html( implode( ', ', $pn_missing ) ) . '</strong>. Si inseriscono nei <a href="' . esc_url( Ui::url( 'asem-entity' ) ) . '">dati dell\'ente</a> (e il presidente dalla scheda del socio, riquadro «Consiglio direttivo»).</p></div>';
		}
		echo '<p><a class="button button-primary" href="' . esc_url( \AssociazioneSemplice\Docs::url( 'privacy' ) ) . '" target="_blank" rel="noopener">Scarica il PDF (con la firma di presa visione)</a> ';
		Ui::form_open( 'asem_create_privacy_page', Ui::url( 'asem-comms' ), false, 'asem-inline' );
		echo '<button class="button">Crea la pagina «Informativa privacy» sul sito</button>';
		Ui::form_close();
		echo wp_kses( '</p><details><summary><strong>Anteprima dell\'informativa</strong></summary><div style="max-width:820px;background:#fff;padding:12px 20px;border:1px solid #c3c4c7">' . \AssociazioneSemplice\PrivacyNotice::html() . '</div></details>', Html::allowed() );

		// Promemoria: anteprima e invio manuale
		echo '<h2>Promemoria di oggi</h2>';
		$prev = Reminders::run( null, false );
		echo '<p>Da mandare adesso: <strong>' . (int) $prev['membership'] . '</strong> per la tessera · <strong>' . (int) $prev['dues'] . '</strong> per le mensilità · <strong>' . (int) $prev['events'] . '</strong> per gli eventi di domani · <strong>' . (int) $prev['polls'] . '</strong> per le votazioni · <strong>' . (int) $prev['loans'] . '</strong> per i prestiti scaduti. ';
		$last = Reminders::last_run();
		echo $last ? '<span class="description">Ultimo invio: ' . esc_html( mysql2date( 'd/m/Y H:i', $last['at'] ) ) . '.</span>' : '<span class="description">Nessun invio finora.</span>';
		echo '</p>';
		Ui::form_open( 'asem_reminders_run', Ui::url( 'asem-comms' ), false, 'asem-inline' );
		echo '<button class="button"' . ( Reminders::enabled() ? '' : ' disabled' ) . ' data-confirm="Mandare ora i promemoria?">Invia ora</button>';
		Ui::form_close();
		if ( ! Reminders::enabled() ) {
			echo ' <span class="description">Attiva i promemoria e salva per poterli inviare.</span>';
		}

		// Privacy: consensi e anonimizzazione
		$n_nc = Plugin::people()->count_people( array( 'status' => 'noconsent' ) ); // basta il conteggio, fatto dal database
		echo '<h2>Consenso privacy</h2><p>Persone senza consenso registrato: <strong>' . (int) $n_nc . '</strong> '
			. '<a href="' . esc_url( Ui::url( 'asem-people', array( 'status' => 'noconsent' ) ) ) . '">vedi l\'elenco</a></p>';
		$cands = Privacy::retention_candidates();
		echo '<h2>Ex soci da anonimizzare (' . count( $cands ) . ')</h2>';
		if ( ! $cands ) {
			echo '<p class="description">Nessuno: non ci sono persone inattive da più di ' . (int) $s['privacy_retention_years'] . ' anni (o hanno ancora prenotazioni, iscrizioni o ospiti).</p>';
		} else {
			echo '<p class="description">Persone senza attività da oltre ' . (int) $s['privacy_retention_years'] . ' anni. «Anonimizza» toglie nome, contatti, codice fiscale, tessera e note; i movimenti contabili restano. Non si può annullare.</p><ul>';
			foreach ( $cands as $c ) {
				echo '<li>' . ( $c['bulk'] ? '<input type="checkbox" class="asem-anon-item" name="ids[]" value="' . (int) $c['id'] . '" form="asem-anon-bulk" aria-label="' . esc_attr( $c['name'] ) . '"> ' : '' ) . '<a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $c['id'] ) ) ) . '">' . esc_html( $c['name'] ) . '</a> <span class="description">ultima attività ' . esc_html( Ui::date( $c['last_seen'] ) ) . ( '' !== $c['why'] ? ' · ' . esc_html( Texts::t( 'solo dalla scheda: {why}', array( 'why' => Texts::t( $c['why'] ) ) ) ) : '' ) . '</span> ';
				Ui::form_open( 'asem_privacy_anonymize', Ui::url( 'asem-comms' ), false, 'asem-inline' );
				echo wp_kses( Ui::hidden( 'id', $c['id'] ) . '<button class="button button-small" data-confirm="Anonimizzare ' . esc_attr( $c['name'] ) . '? I suoi dati personali vengono tolti e non si possono recuperare.">Anonimizza</button>', Html::allowed() );
				Ui::form_close();
				echo '</li>';
			}
			echo '</ul>';
			if ( CleanConfirm::allowed() && in_array( true, array_column( $cands, 'bulk' ), true ) ) { // caselle mai già spuntate; il modulo sta fuori dall'elenco, che ha un modulo per persona
				echo '<form method="post" id="asem-anon-bulk" action="' . esc_url( Ui::url( 'asem-comms', array( 'clean' => 1 ) ) ) . '">';
				wp_nonce_field( 'asem_privacy_anonymize_many' );
				echo '<p><label><input type="checkbox" data-asem-check-all="asem-anon-item"> ' . esc_html( Texts::t( 'Seleziona tutte le persone dell\'elenco' ) ) . '</label></p><p><button class="button">' . esc_html( Texts::t( 'Anonimizza le persone scelte…' ) ) . '</button></p></form>';
			}
		}
		Ui::footer();
	}

	/** Anonimizzazione in blocco, secondo passaggio: elenco e numero delle persone scelte, poi la conferma scritta. */
	private static function review(): void {
		$back = Ui::url( 'asem-comms' );
		$ids  = array();
		if ( isset( $_POST['ids'] ) ) {
			check_admin_referer( 'asem_privacy_anonymize_many' );
			$ids = array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) );
		}
		$list = Privacy::bulk_candidates( $ids );
		Ui::header( Texts::t( 'Anonimizza le persone scelte' ), '<a class="page-title-action" href="' . esc_url( $back ) . '">← ' . esc_html( Texts::t( 'Torna all\'elenco' ) ) . '</a>' );
		if ( ! $list ) {
			echo '<p>' . esc_html( Texts::t( 'Nessuna persona scelta.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		$n = count( $list );
		echo '<p><strong>' . esc_html( Texts::n( $n, 'Stai per rendere anonima 1 persona:', 'Stai per rendere anonime {n} persone:' ) ) . '</strong></p><ul style="list-style:disc;margin-left:20px;max-height:400px;overflow:auto">';
		foreach ( $list as $c ) {
			echo '<li>' . esc_html( $c['name'] . ' · ' . Texts::t( 'ultima attività {date}', array( 'date' => mysql2date( 'd/m/Y', $c['last_seen'] ) ) ) ) . '</li>';
		}
		echo '</ul><p>' . esc_html( Texts::t( 'Si tolgono nome, contatti, codice fiscale, tessera e note. I movimenti contabili e le ricevute restano.' ) ) . '</p>'
			. '<p>' . esc_html( Texts::t( 'Libro soci: queste persone sono state socie solo in anni fiscali già chiusi, e in quei libri il nome resta.' ) ) . '</p>';
		Ui::form_open( 'asem_privacy_anonymize_many', $back );
		echo '<input type="hidden" name="ids" value="' . esc_attr( implode( ',', array_column( $list, 'id' ) ) ) . '">';
		CleanConfirm::fields( Texts::n( $n, 'Anonimizza 1 persona', 'Anonimizza {n} persone' ), $back );
		Ui::form_close();
		Ui::footer();
	}
}
