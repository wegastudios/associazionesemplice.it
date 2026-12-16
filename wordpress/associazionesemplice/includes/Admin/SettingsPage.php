<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\CancelPolicy;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\PaymentConfig;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Secrets;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Html;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	/** Interruttori delle funzioni: chiave delle impostazioni => etichetta. */
	const FEATURES = array(
		'card_enabled'          => 'Tessera digitale nell\'area soci',
		'card_qr_enabled'       => 'QR sulla tessera (verifica all\'ingresso)',
		'ticket_qr_enabled'     => 'Biglietti QR delle prenotazioni',
		'ical_enabled'          => 'Calendario pubblicato (Google Calendar e simili)',
		'rules_enabled'         => 'Regolamento da accettare',
		'reminders_enabled'     => 'Promemoria automatici per email',
	);

	/** Tutti gli interruttori, comprese le funzioni aggiunte da un'estensione (filtro `asem_feature_switches`). */
	public static function all_features(): array {
		return (array) apply_filters( 'asem_feature_switches', self::FEATURES, false );
	}

	/** Interruttori che si mostrano: quelli di un'estensione solo se la funzione è disponibile. */
	public static function visible_features(): array {
		return (array) apply_filters( 'asem_feature_switches', self::FEATURES, true );
	}

	/** Caselle delle funzioni, lette e salvate dal modulo «Generale». */
	private static function feature_boxes( array $s ): string {
		$html = '<input type="hidden" name="features_present" value="1">';
		foreach ( self::visible_features() as $k => $label ) {
			$html .= '<label><input type="checkbox" name="' . esc_attr( $k ) . '" value="1"' . checked( ! empty( $s[ $k ] ), true, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		return $html;
	}


	/** Apre una sezione richiudibile (un solo modulo, un solo «Salva»): i campi nelle sezioni chiuse si inviano comunque. */
	private static function section_open( string $title, string $hint, bool $open = false ): void {
		echo wp_kses( '<details class="asem-section asem-card"' . ( $open ? ' open' : '' ) . ' data-asem-section="' . esc_attr( sanitize_title( $title ) ) . '"><summary><strong>' . esc_html( $title ) . '</strong> <span class="description">' . esc_html( $hint ) . '</span></summary>', Html::allowed() );
	}

	private static function section_close(): void {
		echo '</details>';
	}

	public static function render(): void {
		$s = Settings::all();
		Ui::header( 'Soci e quote' );
		Ui::form_open( 'asem_save_settings', Ui::url( 'asem-settings' ) );
		self::section_open( 'Soci e quote', 'Quota, funzioni attive, accesso dei soci, ospiti, consiglio direttivo', true );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th>Quota associativa proposta</th><td><input type="text" name="membership_fee" value="' . esc_attr( Money::plain( (int) $s['membership_fee_cents'] ) ) . '" inputmode="decimal"> €</td></tr>';
		$months = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$months[ $i ] = wp_date( 'F', mktime( 12, 0, 0, $i, 15, 2026 ) );
		}
		echo wp_kses( '<tr><th>Tesserati sportivi (non soci)</th><td><label>Quota di tesseramento <input type="text" name="athlete_fee" value="' . esc_attr( Money::plain( (int) $s['athlete_fee_cents'] ) ) . '" inputmode="decimal"> €</label><br>'
			. '<label>La stagione sportiva inizia a <select name="athlete_season_month">' . Ui::options( $months, (string) (int) $s['athlete_season_month'] ) . '</select></label>'
			. '<p class="description">Il tesserato sportivo partecipa alle attività ma non è socio: non entra nel libro soci, non vota, non ha cariche. La sua tessera vale una stagione (12 mesi) e poi va rinnovata. La quota si registra in una voce di entrata separata, «' . esc_html( \AssociazioneSemplice\Athletes::CATEGORY_NAME ) . '»: chiedi al tuo consulente dove collocarla nel rendiconto. Cambiando il mese, le tessere già emesse mantengono la loro scadenza.</p></td></tr>', Html::allowed() );
		echo wp_kses( '<tr><th>Funzioni attive</th><td>' . self::feature_boxes( $s ) . '<p class="description">Le funzioni facoltative partono spente: accendi solo quelle che ti servono. Ciò che è spento non lo vedono né i soci né la segreteria. I dettagli tecnici si trovano nelle pagine «Tessera e QR» e «Integrazioni».</p></td></tr>', Html::allowed() );
		$draft = get_transient( 'asem_red_draft_' . get_current_user_id() ); // scritto male: resta nel modulo, da correggere
		$pat   = is_array( $draft ) ? (string) $draft['patron_day'] : ( '' !== (string) $s['patron_day'] ? substr( (string) $s['patron_day'], 3, 2 ) . '/' . substr( (string) $s['patron_day'], 0, 2 ) : '' );
		$clo   = is_array( $draft ) ? (string) $draft['closures'] : (string) $s['closures'];
		echo '<tr><th>Giorni senza lezioni</th><td><label>Festa del patrono <input type="text" name="patron_day" size="6" placeholder="29/06" value="' . esc_attr( $pat ) . '"></label><br><label>Chiusure dell\'associazione<br><textarea name="closures" rows="4" cols="50" placeholder="24/12/2026 - 06/01/2027 Vacanze di Natale">' . esc_textarea( $clo ) . '</textarea></label><p class="description">Una chiusura per riga. Con le festività nazionali valgono solo per i corsi che scelgono «Nessuna lezione nei giorni festivi e di chiusura». Un cambiamento vale da oggi: le lezioni già passate non cambiano.</p></td></tr>';
		echo '<tr><th>Sconto nucleo familiare</th><td><input type="number" min="0" max="100" name="family_discount_pct" value="' . (int) $s['family_discount_pct'] . '"> %<p class="description">I familiari di un capofamiglia (si sceglie nella scheda del socio) pagano la quota ridotta di questa percentuale; il capofamiglia paga la quota piena. 0 = nessuno sconto.</p></td></tr>';
		echo wp_kses( '<tr><th>Accesso dei soci</th><td>' . MemberAccessChoice::html() . '</td></tr>', Html::allowed() );
		echo '<tr><th>Ospiti</th><td><input type="hidden" name="guests_present" value="1"><label><input type="checkbox" name="guests_enabled" value="1"' . checked( ! empty( $s['guests_enabled'] ), true, false ) . '> L\'ente accetta ospiti (persone che partecipano senza essere soci)</label><p class="description">Se lo spegni non si possono registrare nuovi ospiti e la sezione «I miei ospiti» sparisce dall\'area soci; gli ospiti già registrati restano.</p></td></tr>';
		$vote_note = \AssociazioneSemplice\Edition::has( 'levels' )
			? 'Il diritto di voto si decide <strong>per ogni livello di socio</strong>, nella sezione «Livelli di socio» qui sotto: ogni livello vota «sì» o «no».'
			: 'Hanno diritto di voto <strong>tutti i soci maggiorenni</strong>, di ogni tipo.';
		echo wp_kses( '<tr><th>Diritto di voto</th><td>' . $vote_note . '<p class="description">Conta nelle votazioni di tutti i soci, nel numero legale delle assemblee e nei «Dati per il RUNTS». I <strong>minorenni non votano mai</strong>, qualunque sia il livello.</p></td></tr>', Html::allowed() );
		echo '<tr><th>Eliminazione del plugin</th><td><input type="hidden" name="uninstall_present" value="1"><label><input type="checkbox" name="delete_on_uninstall" value="1"' . checked( ! empty( $s['delete_on_uninstall'] ), true, false ) . '> Cancella tutti i dati se il plugin viene eliminato da WordPress</label><p class="description">Spento (consigliato): se elimini il plugin, soci, prima nota, allegati e impostazioni restano e li ritrovi quando lo reinstalli. Acceso: vengono cancellati per sempre, ruoli compresi; fai prima una copia di sicurezza.</p></td></tr>';
		echo '<tr><th>Durata tessera socio fondatore</th><td><input type="number" min="1" name="founder_years" value="' . (int) $s['founder_years'] . '"> anni<p class="description">Il socio fondatore ha la tessera sempre rinnovata: la scadenza viene fissata a questo numero di anni dall\'ingresso.</p></td></tr>';
		echo '<tr><th>Ospiti: soglia di segnalazione</th><td><input type="number" min="0" max="20" name="guest_max_events" value="' . (int) $s['guest_max_events'] . '"> partecipazioni<p class="description">Dopo quante partecipazioni a corsi ed eventi un ospite viene segnalato come «da invitare ad associarsi». Di solito 1 o 2: oltre, anche per ragioni assicurative, dovrebbe iscriversi. <strong>Non blocca nulla</strong>: l\'ospite viene evidenziato negli elenchi, nella scheda e all\'ingresso. Le partecipazioni di chi si registra più volte (stesso cellulare, email o nome) si sommano. 0 = nessuna segnalazione.</p></td></tr>';
		echo '<tr><th>Consiglio direttivo</th><td><input type="number" min="0" max="30" name="board_councillors" value="' . (int) $s['board_councillors'] . '"> consiglieri<p class="description">Le cariche sono 1 presidente, 1 vicepresidente e questo numero di consiglieri. Le assegni dalla scheda del socio fondatore o ordinario in regola.</p></td></tr>';
		echo wp_kses( '<tr><th>Pagina area soci</th><td>' . wp_dropdown_pages(
			array( 'name' => 'member_area_page_id', 'selected' => (int) $s['member_area_page_id'], 'show_option_none' => '— home del sito —', 'option_none_value' => '0', 'echo' => 0 )
		) . '<p class="description">La pagina del sito dove soci e volontari accedono alla propria area (si crea dalla sezione «Pagine del sito e shortcode» qui sotto). Chi ha solo il ruolo «Socio» viene portato qui invece che nella bacheca di WordPress.</p></td></tr>', Html::allowed() );
		echo '</tbody></table>'; self::section_close(); self::section_open( 'Eventi: annullamento delle prenotazioni', 'Termine predefinito per annullare' ); echo '<table class="form-table"><tbody>';
		echo wp_kses( '<tr><th>Termine predefinito per annullare</th><td><select name="cancel_policy_default">' . Ui::options( CancelPolicy::labels(), $s['cancel_policy_default'] ) . '</select>'
			. '<p class="description">Vale per gli eventi creati con «Si può annullare anche se a pagamento» senza un termine proprio. Gli eventi gratuiti si annullano sempre; quelli a pagamento mai, ma si può cedere il posto a un\'altra persona.</p></td></tr>', Html::allowed() );

		echo '</tbody></table>'; self::section_close(); self::section_open( 'Domanda di adesione online', 'Chi può chiedere di iscriversi, quota, avvisi alla segreteria' ); echo '<table class="form-table"><tbody>';
		$pay_on = Plugin::payments()->enabled() && Plugin::payments()->application_online();
		echo '<tr><th>Chi non è ancora socio</th><td><input type="hidden" name="apply_present" value="1"><label><input type="checkbox" name="apply_enabled" value="1"' . checked( ! empty( $s['apply_enabled'] ), true, false ) . '> Si può chiedere di iscriversi dal sito</label>'
			. '<p class="description">Aggiungi la pagina «Diventa socio» (shortcode <code>[associazionesemplice_adesione]</code>, si crea dalla sezione «Pagine del sito» qui sotto). Ogni domanda arriva nella Bacheca e nel riquadro «Da fare»: tu scegli <em>Approva</em> (assegni la tessera e al richiedente arriva il link per scegliere la password) o <em>Rifiuta</em>. Chi risulta minorenne dalla data di nascita deve indicare anche il genitore.</p></td></tr>';
		echo '<tr><th>Tipi di socio richiedibili</th><td><label><input type="checkbox" checked disabled> Socio ordinario</label><br><label><input type="checkbox" name="apply_volunteer" value="1"' . checked( ! empty( $s['apply_volunteer'] ), true, false ) . '> Socio e volontario</label><br><label><input type="checkbox" name="apply_athlete" value="1"' . checked( ! empty( $s['apply_athlete'] ), true, false ) . '> Tesserato sportivo (non socio)</label></td></tr>';
		echo '<tr><th>Quota con la domanda</th><td><label><input type="checkbox" name="apply_pay_online" value="1"' . checked( ! empty( $s['apply_pay_online'] ), true, false ) . ( $pay_on ? '' : ' disabled' ) . '> Chi chiede di iscriversi può pagare subito la quota online</label>'
			. '<p class="description">' . ( $pay_on ? 'Se la domanda viene rifiutata il pagamento resta segnato «da rimborsare» nei Pagamenti online.' : 'Non c\'è nessun metodo di pagamento online attivo: la domanda dice di pagare la quota in sede.' ) . '</p></td></tr>';
		echo '<tr><th>Nuove domande</th><td><p class="description">Le nuove domande di adesione arrivano all\'email della segreteria (<a href="' . esc_url( Ui::url( 'asem-entity' ) . '#asem-contacts' ) . '">Dati dell\'ente</a>).</p>' . ( '' !== trim( (string) $s['apply_email'] ) ? '<p><label>Eccezione: avviso a un altro indirizzo<br><input type="email" name="apply_email" value="' . esc_attr( (string) $s['apply_email'] ) . '" class="regular-text"></label><br><span class="description">Se lo svuoti, le domande tornano all\'email della segreteria.</span></p>' : '' ) . '</td></tr>';
		echo '<tr><th>Pulsante WhatsApp</th><td><label><input type="checkbox" name="whatsapp_button" value="1"' . checked( ! empty( $s['whatsapp_button'] ), true, false ) . '> Mostra sul sito il pulsante fisso «Scrivici su WhatsApp»</label><p class="description">Usa il telefono della segreteria (<a href="' . esc_url( Ui::url( 'asem-entity' ) . '#asem-contacts' ) . '">Dati dell\'ente</a>): accendilo solo se è un cellulare su cui la segreteria usa WhatsApp. Compare anche sulle pagine degli eventi accanto ai contatti.</p></td></tr>';
		echo '</tbody></table>'; self::section_close(); self::section_open( 'Aspetto e messaggi del sito', 'Logo, colori, invito al pagamento, contenuti riservati' ); echo '<table class="form-table"><tbody>';
		echo '<tr><th>Logo e colori</th><td><a href="' . esc_url( Ui::url( 'asem-look' ) ) . '">Aspetto →</a><p class="description">Logo, colore principale e secondario di tessera e pulsanti: all\'inizio quelli del sito, personalizzabili.</p></td></tr>';
		echo '<tr><th>Invito al pagamento</th><td><textarea name="payment_hint" rows="2" class="large-text">' . esc_textarea( Settings::payment_hint() ) . '</textarea>'
			. '<p class="description">Mostrato ai soci che hanno importi da pagare (finché i pagamenti online non sono attivi).</p></td></tr>';
		echo '<tr><th>Messaggio sui contenuti riservati</th><td><input type="text" name="gate_message" value="' . esc_attr( (string) $s['gate_message'] ) . '" class="large-text" placeholder="Automatico: «Contenuto riservato ai soci.»">'
			. '<p class="description">Se lo compili sostituisce il messaggio automatico mostrato a chi non può vedere un contenuto riservato.</p></td></tr>';
		echo '</tbody></table>'; self::section_close();
		submit_button( 'Salva' );
		Ui::form_close();
		do_action( 'asem_settings_page_end' ); // le estensioni aggiungono qui le loro sezioni
		echo '<h2>Pagine del sito e shortcode</h2><p>Soci e volontari usano le pagine del sito, non la bacheca di WordPress. Le parti del plugin si inseriscono con Gutenberg (blocchi <em>Associazione Semplice</em> e <em>Contenuto riservato</em>), con Elementor (widget <em>Associazione Semplice</em> e <em>Contenuto riservato</em>) oppure con questi shortcode, che funzionano anche con qualunque altro costruttore di pagine (Divi, Bricks, Beaver Builder…) nel suo blocco «Shortcode». Blocchi e widget portano solo i contenuti (prossimi eventi, calendario, schede, parti della pagina evento): l\'impaginazione la decidi tu nel costruttore. Testi come titolo, messaggio senza eventi e pulsante si cambiano con gli attributi <code>titolo</code>, <code>vuoto</code>, <code>pulsante</code>.</p>';
		Ui::form_open( 'asem_create_pages', Ui::url( 'asem-settings' ) );
		echo '<p><button class="button">Crea le pagine standard</button> <span class="description">Area soci, Area volontari (visibile solo ai volontari) e Attività ed eventi, con gli shortcode già inseriti. Puoi poi personalizzarne l\'impaginazione.</span></p>';
		Ui::form_close();
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Shortcode</th><th>Cosa mostra</th></tr></thead><tbody>';
		foreach ( \AssociazioneSemplice\Areas::groups() as $g ) { // per area: soci, segreteria, tesoriere, eventi, pubblico
			echo '<tr><td colspan="2"><strong>' . esc_html( $g[0] ) . '</strong></td></tr>';
			foreach ( $g[1] as $slug ) {
				echo '<tr><td><code>[associazionesemplice_' . esc_html( $slug ) . ']</code></td><td>' . esc_html( \AssociazioneSemplice\Frontend\Shortcodes::views()[ $slug ] ?? '' ) . '</td></tr>';
			}
		}
		echo '<tr><td><code>[associazionesemplice_spese]</code></td><td>Nome precedente di «Area tesoriere»: continua a funzionare</td></tr>';
		echo '<tr><td><code>[associazionesemplice_attivita tipo="evento" anno="2025/2026" date="5"]</code></td><td>Filtri: tipo = corso / evento / ricorrente, anno delle attività, date da mostrare</td></tr>';
		echo '<tr><td><code>[associazionesemplice_riservato accesso="soci"]…[/associazionesemplice_riservato]</code></td><td>Parte di pagina visibile solo ai soci (accesso = soci / volontari / attivita, con attivita="12,13")</td></tr>';
		echo '</tbody></table><p class="description">Per riservare una <strong>pagina o un articolo intero</strong> usa il riquadro «Accesso (Associazione Semplice)» nell\'editor: puoi renderlo visibile ai soli soci, ai volontari o agli iscritti a una o più attività (es. il programma della prima lezione).</p>';
		echo '<h2>Informazioni</h2><p>Le impostazioni sono riservate agli amministratori del sito; la segreteria lavora su soci, attività e cassa. '
			. 'I soci sono utenti WordPress con il ruolo «Socio» e non entrano nell\'amministrazione del sito: soci e volontari usano l\'area soci.</p>';
		Ui::footer();
	}

	/** Riga di impostazione non segreta di un gateway. */
	public static function gateway_row( string $key, string $label, array $s, string $type, array $options, string $row_class, string $placeholder = '' ): string {
		$head = '<tr class="' . esc_attr( $row_class ) . '"><th>' . esc_html( $label ) . '</th><td>';
		if ( 'select' === $type ) {
			return $head . '<select name="' . esc_attr( $key ) . '">' . Ui::options( $options, $s[ $key ] ) . '</select></td></tr>';
		}
		return $head . '<input type="text" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $s[ $key ] ) . '" class="regular-text" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off"></td></tr>';
	}

	/** Riga di una chiave segreta: non si mostra mai il valore, solo una maschera; vuoto = non cambiare. */
	public static function secret_row( string $key, string $label, string $row_class, string $hint ): string {
		$head = '<tr class="' . esc_attr( $row_class ) . '"><th>' . esc_html( $label ) . '</th><td>';
		$has   = Settings::has_secret( $key );
		$plain = Settings::secret( $key );
		$ph    = $has ? ( '' !== $plain ? Secrets::mask( $plain ) . ' (salvata)' : 'salvata ma non leggibile su questo sito (succede se il sito è stato copiato): reinseriscila' ) : '';
		return $head . '<input type="password" name="' . esc_attr( $key ) . '" value="" placeholder="' . esc_attr( $ph ) . '" autocomplete="new-password" class="regular-text"> '
			. ( $has ? '<label><input type="checkbox" name="clear_' . esc_attr( $key ) . '" value="1"> rimuovi</label>' : '' )
			. '<p class="description">Lascia vuoto per non cambiarla.' . ( '' !== $hint ? ' ' . esc_html( $hint ) : '' ) . '</p></td></tr>';
	}
}
