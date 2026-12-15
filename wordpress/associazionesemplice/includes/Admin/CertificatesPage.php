<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\CertificateRetention;
use AssociazioneSemplice\CertificateRules;
use AssociazioneSemplice\Certificates;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\Employees;
use AssociazioneSemplice\ExpiryRules;
use AssociazioneSemplice\MemberQuery;
use AssociazioneSemplice\MemberType;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Certificati medici sportivi: elenco con filtri, scheda nella persona, riga «richiede il certificato» nelle attività e avviso in Bacheca. */
final class CertificatesPage {

	const CLASSES = array( ExpiryRules::VALID => 'asem-ok', ExpiryRules::EXPIRING => 'asem-warn', ExpiryRules::EXPIRED => 'asem-neg', ExpiryRules::NONE => 'asem-neg' );

	private static function badge( string $status ): string {
		return '<strong class="' . esc_attr( self::CLASSES[ $status ] ) . '">' . esc_html( ExpiryRules::labels()[ $status ] ) . '</strong>';
	}

	private static function date( ?string $ymd ): string {
		return $ymd ? esc_html( ExpiryRules::it_date( $ymd ) ) : '—';
	}

	public static function render(): void {
		if ( ! Certificates::can_manage() ) {
			wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
		}
		if ( '1' === Ui::get_str( 'clean' ) && self::can_clean() ) {
			self::render_clean();
			return;
		}
		$filter = Ui::get_str( 'filter' );
		$filter = in_array( $filter, array( ExpiryRules::VALID, ExpiryRules::EXPIRING, ExpiryRules::EXPIRED, ExpiryRules::NONE ), true ) ? $filter : '';
		$act    = Ui::get_int( 'activity' );
		$all    = '1' === Ui::get_str( 'all' );
		Ui::header( 'Certificati medici' );
		FileCryptPanel::alerts(); // libreria di cifratura mancante, chiave che non si apre, codici di sicurezza deboli
		echo wp_kses_post( FileCryptPanel::status_line() ); // «chiave valida» (blocco di prova)
		echo '<p class="description">Il certificato medico sportivo dei soci: tipo, date di rilascio e di scadenza, medico o struttura e il file. È un dato sanitario: lo vede solo la segreteria e il registro azioni ricorda soltanto che è stato aperto, mai cosa contiene. '
			. 'Per ogni attività si può indicare che richiede il certificato (nel modulo dell\'attività): qui compaiono i suoi iscritti, con chi ha il certificato scaduto, in scadenza o mancante.</p>';

		$counts = Certificates::counts();
		echo '<p>';
		foreach ( array( ExpiryRules::EXPIRED, ExpiryRules::EXPIRING, ExpiryRules::NONE, ExpiryRules::VALID ) as $s ) {
			echo '<a class="button" href="' . esc_url( Ui::url( 'asem-medical', array( 'filter' => $s ) ) ) . '">' . self::badge( $s ) . ' · ' . (int) $counts[ $s ] . '</a> '; // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
		}
		echo '</p>';
		if ( ! Certificates::limited() ) {
			self::retention_notice();
		}

		$activities = array();
		foreach ( Certificates::required_ids() as $id ) {
			$a = Plugin::activities()->get( $id );
			if ( $a ) {
				$activities[ $id ] = $a['name'] . ' (' . $a['social_year'] . ')';
			}
		}
		$limited = Certificates::limited(); // dipendente senza «Certificati medici»: solo gli iscritti alle attività che può gestire, senza esportazione né elenco di tutti i soci
		if ( $limited ) {
			$all        = false;
			$activities = array_intersect_key( $activities, array_flip( Certificates::scoped_activity_ids() ) );
			echo '<p class="description">' . esc_html( Texts::t( 'Vedi lo stato e apri il certificato solo di chi è iscritto alle tue attività. Ogni apertura del file resta scritta nel registro azioni.' ) ) . ' ' . esc_html( Texts::t( 'Chi ha l\'area Corsi o Eventi vede i certificati degli iscritti alle attività di cui è referente e a quelle senza referente.' ) ) . '</p>';
		}
		$args = array( 'filter' => $filter, 'activity' => $act, 'all' => $all ? 1 : '' );
		echo '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-medical">'
			. '<select name="filter">' . Ui::options( ExpiryRules::labels(), $filter, 'Tutti gli stati' ) . '</select> '
			. '<select name="activity">' . Ui::options( $activities, $act ?: null, 'Tutte le attività che lo richiedono' ) . '</select> '
			. ( $limited ? '' : '<label><input type="checkbox" name="all" value="1"' . checked( $all, true, false ) . '> tutti i soci attivi, anche senza attività che lo richiedono</label> ' )
			. '<button class="button">Filtra</button>' . ( $limited ? '' : ' <a class="button" href="' . esc_url( BlockCExports::url( 'asem_cert_csv', $args ) ) . '">Esporta (CSV)</a>' ) . '</form>'; // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto

		$rows = Certificates::rows( $filter, $act, $all );
		echo '<table class="widefat striped asem-rows"><thead><tr><th>Socio</th><th>Stato</th><th>Tipo</th><th>Scade il</th><th>Giorni</th><th>Attività che lo richiedono</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">' . ( $activities || $all ? 'Nessun socio con questi criteri.' : 'Nessuna attività richiede il certificato: attivalo nel modulo dell\'attività (riga «Certificato medico»), oppure scegli «tutti i soci attivi».' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$p = $r['person'];
			$c = $r['cert'];
			$card  = Employees::page_allowed( 'asem-person' ); // senza Anagrafica soci la scheda non si apre: resta il nome e, se c'è, il file
			$name  = esc_html( trim( $p['last_name'] . ' ' . $p['first_name'] ) );
			$last  = $card
				? '<a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => (int) $p['id'] ) ) ) . '#asem-medical">Apri la scheda</a>'
				: ( $c && ! empty( $c['file_stored'] ) ? '<a href="' . esc_url( Certificates::file_url( (int) $c['id'] ) ) . '">' . esc_html( Texts::t( 'Apri il certificato' ) ) . '</a>' : '—' );
			echo '<tr><td>' . ( $card ? '<a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => (int) $p['id'] ) ) ) . '">' . $name . '</a>' : $name ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
				. '<td>' . self::badge( $r['status'] ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
				. '<td data-label="Tipo">' . ( $c ? esc_html( CertificateRules::kinds()[ $c['kind'] ] ?? $c['kind'] ) : '—' ) . '</td>'
				. '<td data-label="Scade il">' . self::date( $c ? (string) $c['expires_on'] : null ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput
				. '<td data-label="Giorni">' . ( null === $r['days_left'] ? '—' : (int) $r['days_left'] ) . '</td>'
				. '<td data-label="Attività">' . esc_html( implode( ', ', $r['activities'] ) ) . '</td>'
				. '<td>' . $last . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
		}
		echo '</tbody></table>';

		if ( current_user_can( Plugin::CAP ) ) {
			self::settings_card();
		}
		Ui::footer();
	}

	/** Certificati che si cancellano entro 30 giorni (sostituiti o scaduti senza seguito), con «Tienilo ancora 12 mesi». */
	private static function retention_notice(): void {
		$list = CertificateRetention::candidates( Db::today(), CertificateRetention::NOTICE_DAYS );
		if ( ! $list ) {
			return;
		}
		$people = Plugin::people()->get_many( array_column( $list, 'person_id' ) );
		echo '<div class="notice notice-info inline"><p><strong>' . esc_html( sprintf( 1 === count( $list ) ? Texts::t( '%d certificato si cancella entro 30 giorni' ) : Texts::t( '%d certificati si cancellano entro 30 giorni' ), count( $list ) ) ) . '</strong></p>'
			. '<p>' . esc_html( sprintf( Texts::t( 'Un certificato si cancella da solo, con il suo file, %1$d giorni dopo che ne è iniziato uno più recente, oppure %2$d mesi dopo la scadenza se la persona non è più iscritta ad attività che lo chiedono. Se ti serve ancora, premi «Tienilo ancora 12 mesi».' ), CertificateRetention::replaced_days(), CertificateRetention::months() ) ) . '</p>'
			. '<p>' . esc_html( Texts::t( 'Se l\'anno fiscale in cui il certificato non è più servito non è ancora chiuso, si aspetta comunque la chiusura dell\'anno oppure 12 mesi.' ) ) . '</p>';
		echo '<table class="widefat striped asem-rows"><thead><tr><th>' . esc_html( Texts::t( 'Persona' ) ) . '</th><th>' . esc_html( Texts::t( 'Tipo' ) ) . '</th><th>' . esc_html( Texts::t( 'Scaduto il' ) ) . '</th><th>' . esc_html( Texts::t( 'Perché' ) ) . '</th><th>' . esc_html( Texts::t( 'Si cancella il' ) ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $list as $c ) {
			$p = $people[ $c['person_id'] ] ?? null;
			echo '<tr><td>' . esc_html( $p ? trim( $p['last_name'] . ' ' . $p['first_name'] ) : '—' ) . '</td>'
				. '<td data-label="' . esc_attr( Texts::t( 'Tipo' ) ) . '">' . esc_html( CertificateRules::kinds()[ $c['kind'] ] ?? $c['kind'] ) . '</td>'
				. '<td data-label="' . esc_attr( Texts::t( 'Scaduto il' ) ) . '">' . self::date( $c['expires_on'] ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
				. '<td data-label="' . esc_attr( Texts::t( 'Perché' ) ) . '">' . esc_html( CertificateRetention::REPLACED === $c['reason'] ? Texts::t( 'C\'è un certificato più recente' ) : Texts::t( 'Scaduto e non più richiesto' ) ) . '</td>'
				. '<td data-label="' . esc_attr( Texts::t( 'Si cancella il' ) ) . '">' . self::date( $c['due'] ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
			Ui::form_open( 'asem_cert_keep', Ui::url( 'asem-medical' ), false, 'asem-inline' );
			echo Ui::hidden( 'id', (int) $c['id'] ) . '<button class="button">' . esc_html( Texts::t( 'Tienilo ancora 12 mesi' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput -- campo nascosto di Ui, testo del pulsante protetto
			Ui::form_close();
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** Impostazioni (amministratore): promemoria, giorni di preavviso, scadenza visibile al socio. */
	private static function settings_card(): void {
		echo '<div class="asem-card"><h2>Impostazioni</h2>';
		Ui::form_open( 'asem_save_cert_settings', Ui::url( 'asem-medical' ) );
		echo '<table class="form-table"><tr><th>Preavviso</th><td><input type="number" name="cert_warn_days" min="1" max="365" style="width:80px" value="' . (int) Certificates::warn_days() . '"> giorni prima della scadenza il certificato risulta «In scadenza».</td></tr>'
			. '<tr><th>Promemoria automatici</th><td><label><input type="checkbox" name="cert_reminders" value="1"' . checked( ! empty( Settings::get( 'cert_reminders' ) ), true, false ) . '> manda un\'email al socio (o al suo tutore) quando il certificato sta per scadere o è scaduto da poco, e un\'unica email all\'indirizzo degli avvisi della segreteria con l\'elenco</label>'
			. '<p class="description">Una sola volta per ogni certificato e tipo di avviso. Partono una volta al giorno, solo per gli iscritti alle attività che richiedono il certificato.</p></td></tr>'
			. '<tr><th>Area soci</th><td><label><input type="checkbox" name="cert_show_member" value="1"' . checked( ! empty( Settings::get( 'cert_show_member' ) ), true, false ) . '> il socio vede nella sua area la scadenza del proprio certificato</label>'
			. '<p class="description">Mostra solo tipo e scadenza, mai il file né il medico.</p></td></tr>'
			. '<tr><th>Certificati scaduti</th><td><input type="number" name="cert_keep_months" min="1" max="120" style="width:80px" value="' . (int) CertificateRetention::months() . '"> mesi dopo la scadenza un certificato si cancella, con il suo file, se la persona non è più iscritta ad attività che lo chiedono.'
			. '<p class="description">Trenta giorni prima compaiono in cima a questa pagina, dove puoi tenerli ancora 12 mesi.</p></td></tr>'
			. '<tr><th>' . esc_html( Texts::t( 'Certificati sostituiti' ) ) . '</th><td><input type="number" name="cert_replaced_days" min="1" max="3650" style="width:80px" value="' . (int) CertificateRetention::replaced_days() . '"> ' . esc_html( Texts::t( 'giorni dopo l\'inizio di un certificato più recente, quello vecchio si cancella con il suo file.' ) )
			. '<p class="description">' . esc_html( Texts::t( 'Le durate di conservazione le decidono i professionisti che seguono la tua associazione; il programma ti dà gli strumenti.' ) ) . '</p></td></tr></table>'
			. '<p><button class="button button-primary">Salva</button></p>';
		Ui::form_close();
		if ( self::can_clean() ) {
			echo '<p><a class="button" href="' . esc_url( Ui::url( 'asem-medical', array( 'clean' => 1 ) ) ) . '">' . esc_html( Texts::t( 'Elimina certificati scaduti o sostituiti…' ) ) . '</a></p>';
		}
		echo '</div>';
	}

	/** Certificati mostrati insieme nella pulizia manuale: gli altri compaiono dopo aver eliminato i primi o cambiando la data. */
	const CLEAN_ROWS = 300;

	/** Pulizia manuale: solo amministratori (la conferma comune sta nel plugin di base: con una versione che non l'ha ancora, la funzione non compare). */
	private static function can_clean(): bool {
		return class_exists( CleanConfirm::class ) && CleanConfirm::allowed();
	}

	/** Pulizia manuale: prima l'elenco con le caselle (nessuna già spuntata), poi riepilogo e conferma scritta. */
	private static function render_clean(): void {
		$back   = Ui::url( 'asem-medical', array( 'clean' => 1 ) );
		$before = Ui::get_str( 'before' );
		$before = \AssociazioneSemplice\LoanRules::is_date( $before ) ? $before : '';
		$chosen = null;
		if ( isset( $_POST['ids'] ) ) {
			check_admin_referer( 'asem_certs_clean' );
			$chosen = array_flip( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) );
		}
		$list = CertificateRetention::cleanable( null === $chosen ? $before : '' );
		if ( null !== $chosen ) {
			$list = array_intersect_key( $list, $chosen );
		}
		$total = count( $list );
		Ui::header( Texts::t( 'Elimina certificati scaduti o sostituiti' ) );
		echo '<p><a href="' . esc_url( null === $chosen ? Ui::url( 'asem-medical' ) : $back ) . '">← ' . esc_html( null === $chosen ? Texts::t( 'Certificati medici' ) : Texts::t( 'Torna all\'elenco' ) ) . '</a></p>';
		if ( null === $chosen ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Qui compaiono i certificati che non servono più: subito se l\'anno fiscale in cui sono scaduti o sostituiti è chiuso, altrimenti 12 mesi dopo. Non ci sono quelli di chi è iscritto o prenotato ad attività che lo chiedono, se non ne ha uno più recente, né quelli che hai scelto di tenere ancora.' ) ) . '</p>'
				. '<p class="description">' . esc_html( Texts::t( 'La documentazione su infortuni, risarcimenti e simili la conserva l\'ente, sotto la responsabilità di chi lo rappresenta.' ) ) . '</p>'
				. '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-medical"><input type="hidden" name="clean" value="1"><label>' . esc_html( Texts::t( 'Con scadenza prima del' ) ) . ' <input type="date" name="before" value="' . esc_attr( $before ) . '"></label> <button class="button">Filtra</button></form>';
		}
		if ( ! $list ) {
			echo '<p>' . esc_html( Texts::t( 'Nessun certificato da eliminare.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		if ( null === $chosen ) {
			$list = array_slice( $list, 0, self::CLEAN_ROWS, true );
			if ( $total > count( $list ) ) {
				echo '<p>' . esc_html( Texts::t( 'Certificati trovati: {total}. Qui sotto i primi {n}.', array( 'total' => $total, 'n' => count( $list ) ) ) ) . '</p>';
			}
			echo '<form method="post" action="' . esc_url( $back ) . '">';
			wp_nonce_field( 'asem_certs_clean' );
		} else {
			echo '<p><strong>' . esc_html( Texts::n( $total, 'Stai per eliminare 1 certificato, con il suo file:', 'Stai per eliminare {n} certificati, con i loro file:' ) ) . '</strong></p>';
		}
		$people = Plugin::people()->get_many( array_column( $list, 'person_id' ) );
		echo '<table class="widefat striped asem-rows"><thead><tr>' . ( null === $chosen ? '<th style="width:28px"><input type="checkbox" data-asem-check-all="asem-cert-item" aria-label="' . esc_attr( Texts::t( 'Seleziona tutti i certificati dell\'elenco' ) ) . '"></th>' : '' ) . '<th>' . esc_html( Texts::t( 'Persona' ) ) . '</th><th>' . esc_html( Texts::t( 'Tipo' ) ) . '</th><th>' . esc_html( Texts::t( 'Scadenza' ) ) . '</th><th>' . esc_html( Texts::t( 'Perché' ) ) . '</th></tr></thead><tbody>';
		foreach ( $list as $c ) {
			$p    = $people[ $c['person_id'] ] ?? null;
			$name = $p ? trim( $p['last_name'] . ' ' . $p['first_name'] ) : '—';
			echo '<tr>' . ( null === $chosen ? '<td><input type="checkbox" class="asem-cert-item" name="ids[]" value="' . (int) $c['id'] . '" aria-label="' . esc_attr( $name ) . '"></td>' : '' ) . '<td>' . esc_html( $name ) . '</td>'
				. '<td data-label="' . esc_attr( Texts::t( 'Tipo' ) ) . '">' . esc_html( CertificateRules::kinds()[ $c['kind'] ] ?? $c['kind'] ) . '</td>'
				. '<td data-label="' . esc_attr( Texts::t( 'Scadenza' ) ) . '">' . esc_html( ExpiryRules::it_date( $c['expires_on'] ) ) . '</td>'
				. '<td data-label="' . esc_attr( Texts::t( 'Perché' ) ) . '">' . esc_html( CertificateRetention::REPLACED === $c['reason'] ? Texts::t( 'C\'è un certificato più recente' ) : Texts::t( 'Scaduto e non più richiesto' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( null === $chosen ) {
			echo '<p><button class="button">' . esc_html( Texts::t( 'Elimina i certificati scelti…' ) ) . '</button></p></form>';
		} else {
			Ui::form_open( 'asem_certs_clean', $back );
			echo '<input type="hidden" name="ids" value="' . esc_attr( implode( ',', array_keys( $list ) ) ) . '">';
			CleanConfirm::fields( Texts::n( $total, 'Elimina 1 certificato', 'Elimina {n} certificati' ), $back );
			Ui::form_close();
		}
		Ui::footer();
	}

	/** Scheda nella pagina di una persona: stato, certificati, nuovo certificato. */
	public static function person_panel( array $p ): void {
		if ( ! Edition::has( 'medical' ) || ! Certificates::can_manage() || ! MemberType::is_member( (string) $p['type'] ) || ! MemberQuery::find( (int) $p['id'] ) ) { // un socio sospeso o uscito non ha il modulo: il salvataggio lo rifiuterebbe
			return;
		}
		$id    = (int) $p['id'];
		if ( ! Certificates::person_in_scope( $id ) ) { // dipendente senza «Certificati medici»: la scheda di chi non è iscritto alle sue attività non mostra niente
			return;
		}
		$ro    = Certificates::limited(); // sola lettura: registrare ed eliminare certificati richiede «Certificati medici»
		$back  = Ui::url( 'asem-person', array( 'id' => $id ) );
		$st    = Certificates::status_of( $id );
		$certs = Certificates::for_person( $id );
		echo '<div class="asem-card" id="asem-medical"><h2>Certificato medico</h2>';
		echo '<p>Stato: ' . self::badge( $st['status'] ) . ( $st['cert'] ? ' · scade il ' . self::date( (string) $st['cert']['expires_on'] ) : '' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
		if ( $certs ) {
			echo '<table class="widefat striped"><thead><tr><th>Tipo</th><th>Rilasciato il</th><th>Scade il</th><th>Medico o struttura</th><th>File</th><th></th></tr></thead><tbody>';
			foreach ( $certs as $c ) {
				echo '<tr><td>' . esc_html( CertificateRules::kinds()[ $c['kind'] ] ?? $c['kind'] ) . '</td><td>' . self::date( (string) $c['issued_on'] ) . '</td><td>' . self::date( (string) $c['expires_on'] ) . '</td><td>' . esc_html( (string) $c['doctor'] ) . '</td><td>' // phpcs:ignore WordPress.Security.EscapeOutput
					. ( ! empty( $c['file_stored'] ) ? '<a href="' . esc_url( Certificates::file_url( (int) $c['id'] ) ) . '">Scarica</a>' : '—' ) . '</td><td>';
				if ( ! $ro ) {
					Ui::form_open( 'asem_cert_delete', $back, false, 'asem-inline' );
					echo Ui::hidden( 'id', $c['id'] ) . '<button class="button-link-delete" data-confirm="Eliminare questo certificato (e il file allegato)?">elimina</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
					Ui::form_close();
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $ro ) {
			echo '</div>';
			return;
		}
		Ui::form_open( 'asem_cert_add', $back, true );
		echo Ui::hidden( 'person_id', $id ) // phpcs:ignore WordPress.Security.EscapeOutput
			. '<h3>Registra un certificato</h3><p><select name="kind">' . Ui::options( CertificateRules::kinds(), CertificateRules::NON_AGONISTIC ) . '</select> '
			. 'rilasciato il <input type="date" name="issued_on" value="' . esc_attr( Db::today() ) . '" required> scade il <input type="date" name="expires_on" value="' . esc_attr( ExpiryRules::plus_year( Db::today() ) ) . '" required></p>'
			. '<p><input type="text" name="doctor" class="regular-text" maxlength="190" placeholder="Medico o struttura (facoltativo)"> <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png"></p>'
			. '<p class="description">Il file (PDF o foto) resta in una cartella privata e lo scarica solo la segreteria. La scadenza proposta è un anno dopo il rilascio: correggila con quella scritta sul certificato.</p>'
			. '<p><button class="button button-primary">Registra il certificato</button></p>';
		Ui::form_close();
		echo '</div>';
	}

	/** Riga del modulo di un'attività: richiede il certificato medico. */
	public static function activity_row( ?int $activity_id ): string {
		$on = $activity_id && Certificates::is_required( $activity_id );
		return '<tr><th>Certificato medico</th><td><input type="hidden" name="cert_required_present" value="1"><label><input type="checkbox" name="cert_required" value="1"' . checked( (bool) $on, true, false ) . '> richiede il certificato medico sportivo</label>'
			. '<p class="description">Gli iscritti compaiono nell\'elenco <em>Registri → Certificati medici</em>, con chi ha il certificato scaduto, in scadenza o mancante.</p></td></tr>';
	}

	/** Avviso in Bacheca per lo staff. */
	public static function alert(): void {
		if ( ! Edition::has( 'medical' ) || ! Certificates::can_manage() || ! \AssociazioneSemplice\Employees::can( \AssociazioneSemplice\EmployeeRules::HEALTH ) ) {
			return;
		}
		$n   = Certificates::counts();
		$bad = $n[ ExpiryRules::EXPIRED ] + $n[ ExpiryRules::NONE ];
		if ( $bad + $n[ ExpiryRules::EXPIRING ] > 0 ) {
			echo Dismiss::html( 'cert-' . $bad . '-' . $n[ ExpiryRules::EXPIRING ], 'warning', 'Certificati medici: ' . (int) $n[ ExpiryRules::EXPIRED ] . ' scaduti, ' . (int) $n[ ExpiryRules::NONE ] . ' mancanti e ' . (int) $n[ ExpiryRules::EXPIRING ] . ' in scadenza tra gli iscritti alle attività che li richiedono. <a href="' . esc_url( Ui::url( 'asem-medical' ) ) . '">Apri l\'elenco</a>.', 7 ); // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
		}
	}
}
