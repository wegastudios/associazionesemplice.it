<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\EmployeeRules;
use AssociazioneSemplice\Employees;
use AssociazioneSemplice\MemberType;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Html;

defined( 'ABSPATH' ) || exit;

final class DashboardPage {

	public static function render(): void {
		$balances = Plugin::ledger()->balances();
		$funds    = Plugin::funds()->all();
		$avail    = Plugin::funds()->available();
		$year     = Settings::social_year();
		$r        = Plugin::reports()->social_year( $year );
		$fiscal   = Plugin::reports()->fiscal_totals(); // le entrate e le uscite seguono l'anno fiscale
		$members  = Plugin::people()->count_by_type_for_year( Settings::membership_year() ); // la tessera segue l'anno fiscale
		$name     = (string) Settings::get( 'association_name' );

		Ui::header( 'Associazione Semplice' . ( $name ? ' — ' . $name : '' ) );
		echo '<img class="asem-logo" src="' . esc_url( ASEM_URL . 'assets/brand/logo-orizzontale.png' ) . '" width="150" height="55" alt="Associazione Semplice">';
		echo '<p>'
			. ( Employees::page_allowed( 'asem-income' ) ? '<a class="button button-primary" href="' . esc_url( Ui::url( 'asem-income' ) ) . '">Nuovo incasso</a> ' : '' )
			. ( \AssociazioneSemplice\Edition::has( 'funds' ) && Employees::page_allowed( 'asem-group' ) ? '<a class="button" href="' . esc_url( Ui::url( 'asem-group' ) ) . '">Cassa per più persone</a> ' : '' )
			. ( Employees::page_allowed( 'asem-expense' ) ? '<a class="button" href="' . esc_url( Ui::url( 'asem-expense' ) ) . '">Nuova spesa</a> ' : '' )
			. ( Employees::page_allowed( 'asem-person' ) ? '<a class="button" href="' . esc_url( Ui::url( 'asem-person', array( 'type' => 'ordinary' ) ) ) . '">Nuovo socio</a>' : '' ) . ( \AssociazioneSemplice\Modules::on( 'activities' ) && Employees::page_allowed( 'asem-calendar' ) ? ' <a class="button" href="' . esc_url( Ui::url( 'asem-calendar' ) ) . '">Calendario</a>' : '' ) . '</p>';
		echo '<p class="description">Il tuo account su associazionesemplice.it: <a href="' . esc_url( (string) apply_filters( 'asem_portal_account_url', 'https://associazionesemplice.it/account' ) ) . '" target="_blank" rel="noopener">Area riservata</a> (licenza, dominio, pagamenti, download) · <a href="' . esc_url( (string) apply_filters( 'asem_portal_support_url', 'https://associazionesemplice.it/supporto/accedi' ) ) . '" target="_blank" rel="noopener">Supporto</a></p>';

		ob_start(); // le cose da fare vengono prima dei numeri
		echo '<div class="asem-grid">';
		if ( Employees::can( EmployeeRules::FUNDS ) ) { // saldi di conti, casse e fondi: non li vede un dipendente a cui è stato tolto il permesso
			echo '<div class="asem-card"><h2>Disponibilità reale</h2>';
			echo wp_kses( '<p class="asem-big">' . Ui::money( $avail['available'] ) . '</p><p class="description">Saldi dei conti meno i fondi accantonati per i rimborsi.</p><table class="asem-kv">', Html::allowed() );
			foreach ( $balances as $b ) {
				echo wp_kses( '<tr><td>' . esc_html( $b['name'] ) . '</td><td>' . Ui::money( $b['balance'] ) . '</td></tr>', Html::allowed() );
			}
			echo wp_kses( '<tr><td><strong>Totale saldi</strong></td><td><strong>' . Ui::money( $avail['accounts'] ) . '</strong></td></tr>', Html::allowed() );
			foreach ( $funds as $f ) {
				echo wp_kses( '<tr><td>− ' . esc_html( $f['name'] ) . '</td><td>' . Ui::money( $f['balance'] ) . '</td></tr>', Html::allowed() );
			}
			echo wp_kses( '</table>' . ( \AssociazioneSemplice\Edition::has( 'funds' ) ? '<p><a href="' . esc_url( Ui::url( 'asem-accounts' ) ) . '">Conti, fondi e verifica saldi →</a></p>' : '' ) . '</div>', Html::allowed() );
		}

		echo '<div class="asem-card"><h2>Anno fiscale ' . esc_html( $fiscal['label'] ) . '</h2><table class="asem-kv">';
		foreach ( MemberType::member_types() as $t ) {
			echo '<tr><td>' . esc_html( MemberType::label( $t ) ) . '</td><td>' . (int) ( $members[ $t ] ?? 0 ) . '</td></tr>';
		}
		$athletes = \AssociazioneSemplice\Athletes::count_active(); // seguono la stagione sportiva, non l'anno fiscale: si contano quelli in regola oggi
		if ( $athletes > 0 ) {
			echo '<tr><td>Tesserati sportivi (non soci), oggi</td><td>' . (int) $athletes . '</td></tr>';
		}
		if ( Employees::can( EmployeeRules::FUNDS ) ) { // entrate e uscite dell'anno: come i saldi
			echo wp_kses( '<tr><td>Entrate</td><td>' . Ui::money( $fiscal['income'] ) . '</td></tr><tr><td>Uscite</td><td>' . Ui::money( $fiscal['expense'] ) . '</td></tr>'
				. '<tr><td><strong>Resta all\'associazione</strong></td><td><strong>' . Ui::money( $fiscal['result'] ) . '</strong></td></tr>', Html::allowed() );
		}
		echo '</table></div></div>';

		$figures = (string) ob_get_clean();
		ob_start(); // gli avvisi si raccolgono: in Bacheca vengono dopo «Da fare», raggruppati
		$ra_notice = (array) get_option( \AssociazioneSemplice\Install::NOTICE_OPTION, array() ); // dopo un riallineamento delle tessere all'anno fiscale
		if ( current_user_can( \AssociazioneSemplice\Plugin::CAP ) && ! empty( $ra_notice['at'] ) && time() - (int) $ra_notice['at'] < 30 * DAY_IN_SECONDS && ( (int) ( $ra_notice['changed'] ?? 0 ) + (int) ( $ra_notice['replaced'] ?? 0 ) ) > 0 ) {
			echo wp_kses( '<div class="notice notice-info inline"><p><strong>' . esc_html( \AssociazioneSemplice\Texts::t( 'Le tessere seguono l\'anno fiscale' ) ) . '</strong> ' . esc_html( sprintf( \AssociazioneSemplice\Texts::t( 'Tessere riallineate: %1$d. Tessere sostituite: %2$d (restano registrate, i pagamenti non cambiano).' ), (int) $ra_notice['changed'], (int) $ra_notice['replaced'] ) ) . ' <a href="' . esc_url( Ui::url( 'asem-audit' ) ) . '">' . esc_html( \AssociazioneSemplice\Texts::t( 'Vedi il registro azioni' ) ) . '</a></p></div>', Html::allowed() );
		}
		if ( current_user_can( \AssociazioneSemplice\Plugin::CAP ) ) { // promemoria della copia di sicurezza (solo amministratori)
			$bk = \AssociazioneSemplice\Backup::last();
			if ( ! $bk || time() - $bk > 30 * DAY_IN_SECONDS ) {
				echo wp_kses( Dismiss::html( 'backup', 'warning', ( $bk ? 'L\'ultima copia di sicurezza dei dati risale a più di 30 giorni fa.' : 'Non hai ancora scaricato una copia di sicurezza dei dati.' ) . ' <a href="' . esc_url( Ui::url( 'asem-backup' ) ) . '">Scaricala ora</a>.', 14 ), Html::allowed() );
			}
		}
		echo wp_kses( \AssociazioneSemplice\Overdraft::dashboard_html(), Html::allowed() ); // conti sotto zero: restano finché non tornano a zero o sopra
		PrivateFolderPanel::alerts(); // cartella dei file riservati: percorso non utilizzabile o raggiungibile da internet (solo amministratori)
		echo wp_kses( \AssociazioneSemplice\DbEngine::alerts_html(), Html::allowed() ); // tabelle senza transazioni (non InnoDB): solo amministratori, legge l'esito ricordato
		FileCryptPanel::cert_alerts(); // cifratura automatica dei certificati medici già caricati: partita, in corso, finita o ferma (solo amministratori)
		$mail_fail = current_user_can( \AssociazioneSemplice\Plugin::CAP ) ? \AssociazioneSemplice\MailLog::failures() : 0;
		if ( $mail_fail > 0 ) {
			echo wp_kses( Dismiss::html( 'mail-fail-' . $mail_fail, 'warning', '<strong>Alcune email non sono partite</strong> negli ultimi giorni (' . (int) $mail_fail . '). <a href="' . esc_url( Ui::url( 'asem-tech' ) ) . '">Vedi perché e prova l\'invio</a>.', 3 ), Html::allowed() );
		}
		$evq = current_user_can( \AssociazioneSemplice\Plugin::CAP ) ? \AssociazioneSemplice\EventRequests::queue_alert() : '';
		if ( '' !== $evq ) {
			echo wp_kses( Dismiss::html( 'evq-full', 'warning', $evq, 1 ), Html::allowed() );
		}
		if ( current_user_can( \AssociazioneSemplice\Plugin::CAP ) && '' === trim( (string) \AssociazioneSemplice\Settings::get( 'association_name' ) ) ) {
			echo wp_kses( Dismiss::html( 'entity-name', 'info', '<strong>Manca il nome dell\'associazione.</strong> Compare su ricevute, tessere e messaggi ai soci: scrivilo nei <a href="' . esc_url( Ui::url( 'asem-entity' ) ) . '">dati dell\'ente</a>.', 7 ), Html::allowed() );
		}
		if ( current_user_can( \AssociazioneSemplice\Plugin::CAP ) && \AssociazioneSemplice\Wizard::pending() ) {
			echo wp_kses( Dismiss::html( 'wizard', 'info', '<strong>Benvenuto.</strong> Configura il plugin in pochi minuti: ente, quote, pagamenti e pagine del sito. <a class="button button-primary" href="' . esc_url( Ui::url( 'asem-wizard' ) ) . '">Avvia la configurazione guidata</a>', 3 ), Html::allowed() );
		}
		if ( \AssociazioneSemplice\Guide::show_banner( get_current_user_id() ) ) {
			$gp = \AssociazioneSemplice\Guide::progress();
			echo wp_kses( Dismiss::html( 'guide', 'info', 'Configurazione iniziale: ' . (int) $gp['done'] . ' passi su ' . (int) $gp['total'] . '. <a href="' . esc_url( Ui::url( 'asem-guide' ) ) . '">Apri la guida</a>.', 7 ), Html::allowed() );
		}
		if ( Employees::areas_review_pending( get_current_user_id() ) ) { // fisso, non si chiude: sparisce quando si apre la pagina dei dipendenti
			echo '<div class="notice notice-info inline"><p>' . esc_html( \AssociazioneSemplice\Texts::t( 'Rivedi i permessi dei dipendenti: ora si danno per area.' ) ) . ' <a href="' . esc_url( Ui::url( 'asem-employees' ) ) . '">' . esc_html( \AssociazioneSemplice\Texts::t( 'Apri i dipendenti' ) ) . '</a></p></div>';
		}
		$legacy_users = Employees::legacy_role_users( get_current_user_id() );
		if ( $legacy_users ) { // fisso, non si chiude: sparisce quando un amministratore apre la pagina dei dipendenti
			echo '<div class="notice notice-warning inline"><p>' . esc_html( \AssociazioneSemplice\Texts::t( 'Alcuni utenti entravano nel pannello con un ruolo di WordPress (per esempio Editore): ora non entrano più. Se servono, dagli il ruolo Segreteria o Dipendente.' ) ) . '</p><ul style="list-style:disc;margin-left:20px">';
			foreach ( $legacy_users as $lu ) {
				echo '<li>' . esc_html( $lu['name'] ) . ' <span class="description">(' . esc_html( $lu['role'] ) . ')</span></li>';
			}
			echo '</ul><p><a href="' . esc_url( Ui::url( 'asem-employees' ) ) . '">' . esc_html( \AssociazioneSemplice\Texts::t( 'Apri i dipendenti' ) ) . '</a></p></div>';
		}
		do_action( 'asem_dashboard_alerts' ); // le estensioni aggiungono i loro avvisi
		$alerts = trim( (string) ob_get_clean() );
		ob_start();
		self::payments_due();
		self::trials_pending();
		self::credits_expired();
		$see_people = Employees::can( EmployeeRules::PEOPLE ); // nomi, contatti e domande dei soci: solo con l'area «Anagrafica soci»
		if ( $see_people ) {
			self::renewals();
			self::expected_guests();
			self::applications();
			self::invite_notices();
			self::adults_to_invite();
			self::incomplete_cards();
		}
		if ( Employees::can( EmployeeRules::INVENTORY ) ) { // i prestiti scaduti e le convenzioni in scadenza li vede solo chi ha quelle aree
			self::overdue_loans();
		}
		if ( Employees::can( EmployeeRules::CONVENTIONS ) ) {
			ConventionsPage::dashboard_card();
		}
		do_action( 'asem_dashboard_cards' ); // le estensioni aggiungono qui le loro schede

		$requests = $see_people ? \AssociazioneSemplice\AccessRequests::pending() : array();
		if ( $requests ) {
			echo '<div class="asem-card"><h2>Richieste di accesso (' . count( $requests ) . ')</h2><p class="description">Dal "Primo accesso" del sito: chi non è stato riconosciuto, chi chiede di cambiare email e chi si è attivato col solo cellulare.</p><ul>';
			foreach ( $requests as $rq ) {
				$wa     = \AssociazioneSemplice\Phone::whatsapp( (string) $rq['phone'] );
				$who    = $rq['person'] ? $rq['person']['first_name'] . ' ' . $rq['person']['last_name'] : (string) $rq['name'];
				$label  = array( 'unknown' => 'non riconosciuto', 'change' => 'chiede di cambiare email', 'review' => 'attivato col cellulare: controlla' );
				if ( 'change' === $rq['kind'] && $rq['person'] && empty( $rq['person']['wp_user_id'] ) ) {
					$label['change'] = 'chiede l\'accesso col cellulare: verifica la persona prima di approvare';
				}
				echo '<li>' . ( $rq['person'] ? '<a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $rq['person']['id'] ) ) ) . '">' . esc_html( $who ) . '</a>' : '<strong>' . esc_html( $who ) . '</strong>' )
					. ' <span class="description">' . esc_html( $label[ $rq['kind'] ] ) . ' · ' . esc_html( (string) $rq['email'] ) . ' · ' . esc_html( (string) $rq['phone'] ) . ' · ' . esc_html( mysql2date( 'd/m H:i', gmdate( 'Y-m-d H:i:s', (int) $rq['at'] ) ) ) . '</span> ';
				if ( 'unknown' === $rq['kind'] && '' !== $wa ) {
					$text = 'Ciao ' . $who . ', abbiamo ricevuto la tua richiesta di primo accesso. Per attivare l\'accesso confermaci nome, cognome ed email che hai dato all\'associazione.';
					echo '<a class="button button-small" target="_blank" rel="noopener" href="' . esc_url( 'https://wa.me/' . $wa . '?text=' . rawurlencode( $text ) ) . '">💬 Scrivi su WhatsApp</a> ';
				}
				if ( 'change' === $rq['kind'] ) {
					Ui::form_open( 'asem_access_approve', Ui::url( 'asem' ), false, 'asem-inline' );
					echo wp_kses( Ui::hidden( 'id', $rq['id'] ) . '<button class="button button-small">Approva e manda il link</button>', Html::allowed() );
					Ui::form_close();
					echo ' ';
				}
				Ui::form_open( 'asem_access_done', Ui::url( 'asem' ), false, 'asem-inline' );
				echo wp_kses( Ui::hidden( 'id', $rq['id'] ) . '<button class="button-link">' . ( 'change' === $rq['kind'] ? 'rifiuta' : 'fatto' ) . '</button>', Html::allowed() );
				Ui::form_close();
				echo '</li>';
			}
			echo '</ul></div>';
		}

		$at_limit = $see_people ? \AssociazioneSemplice\Plugin::people()->guests_to_invite() : array();
		if ( $at_limit ) {
			echo '<div class="asem-card"><h2>Ospiti da invitare a diventare soci (' . count( $at_limit ) . ')</h2><p class="description">Hanno raggiunto il numero massimo di partecipazioni come ospiti e hanno una prenotazione in arrivo (contando insieme le schede con lo stesso cellulare, email o nome). Non vengono bloccati: decidi tu.</p><ul>';
			foreach ( array_slice( $at_limit, 0, 10 ) as $g ) {
				$ov = $g['overview'];
				echo '<li><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $g['id'] ) ) ) . '">' . esc_html( $g['first_name'] . ' ' . $g['last_name'] ) . '</a> <span class="description">ospite di ' . esc_html( (string) $g['host_name'] ) . ' · ' . (int) $ov['total'] . ' partecipazioni'
					. ( $ov['twins'] ? ' (registrato più volte)' : '' ) . '</span></li>';
			}
			echo '</ul><p><a href="' . esc_url( Ui::url( 'asem-people', array( 'type' => 'guest', 'at_limit' => 1 ) ) ) . '">Vedi tutti →</a></p></div>';
		}

		// prima le cose da fare, poi gli strumenti rapidi e i numeri
		$todo = trim( (string) ob_get_clean() );
		echo '<h2 class="asem-section-title">Da fare</h2>';
		echo '' !== $todo
			? '<div class="asem-todo">' . wp_kses( $todo, Html::allowed() ) . '</div>'
			: '<div class="asem-empty"><p><strong>Tutto in ordine</strong></p><p class="description">Non c\'è niente da fare adesso.' . ( Ui::can_open( 'asem-income' ) && Ui::can_open( 'asem-person' ) ? ' Registra un incasso o aggiungi un socio quando ti serve.' : '' ) . '</p></div>';
		echo wp_kses( self::group_alerts( $alerts ), Html::allowed() ); // dopo «Da fare»: un avviso da solo resta com'è, più avvisi stanno in un solo riquadro
		self::quick_cash();
		self::quick_enroll();
		echo wp_kses( $figures, Html::allowed() );

		$shown = array_filter( (array) ( $r['activities'] ?? array() ), function ( $a ) { // solo i tipi (corsi, eventi) che il dipendente può vedere
			return (bool) Employees::only_allowed_kinds( array( $a['activity'] ) );
		} );
		if ( $shown ) {
			echo '<h2>Attività</h2><div class="asem-grid">';
			foreach ( $shown as $a ) {
				echo wp_kses( '<div class="asem-card"><h3><a href="' . esc_url( Ui::url( 'asem-activity', array( 'id' => $a['activity']['id'] ) ) ) . '">' . esc_html( $a['activity']['name'] ) . '</a></h3>'
					. '<p>' . (int) $a['participants'] . ( 1 === (int) $a['participants'] ? ' iscritto · resta ' : ' iscritti · resta ' ) . Ui::money( $a['margin'] ) . '</p></div>', Html::allowed() );
			}
			echo '</div>';
		}
		Ui::footer();
	}

	/**
	 * Avvisi della Bacheca: uno solo si mostra com'è; due o più si raccolgono in «N cose da sistemare» (aperto sul computer, chiuso sul telefono: lo decide admin.js).
	 * Nessun avviso si perde: sono tutti nel riquadro, e chiuderne uno con la X vale come prima.
	 */
	public static function group_alerts( string $html ): string {
		$html = trim( $html );
		$n    = preg_match_all( '/<div class="notice /', $html );
		if ( '' === $html || $n < 2 ) {
			return $html;
		}
		return '<details class="asem-alerts" open><summary><strong>' . (int) $n . ' cose da sistemare</strong> <span class="description">tocca per aprire o chiudere</span></summary>' . $html . '</details>';
	}

	/** Domande di adesione dal sito: Approva (si assegna la tessera, si propone la successiva) o Rifiuta. */
	private static function applications(): void {
		$apps = \AssociazioneSemplice\Applications::pending();
		if ( ! $apps ) {
			return;
		}
		echo '<div class="asem-card" id="asem-applications"><h2>Domande di adesione (' . count( $apps ) . ')</h2><p class="description">Dal modulo «Diventa socio» del sito. Approvando assegni il numero di tessera: il nuovo socio riceve il link per scegliere la password (per un minore, il genitore). Rifiutando, la domanda viene cancellata; una quota pagata online resta «da rimborsare».</p><ul>';
		foreach ( $apps as $a ) {
			$age   = \AssociazioneSemplice\Age::years( $a['birth_date'] ?? null, \AssociazioneSemplice\Db::today() );
			$minor = ! empty( $a['guardian'] );
			echo '<li style="margin-bottom:14px"><strong>' . esc_html( $a['first_name'] . ' ' . $a['last_name'] ) . '</strong> <span class="description">' . esc_html( MemberType::label( $a['type'] ) )
				. ' · nato/a il ' . esc_html( \AssociazioneSemplice\Age::display( $a['birth_date'] ?? null ) ) . ( null !== $age ? ' (' . (int) $age . ' anni)' : '' )
				. ( ! empty( $a['email'] ) ? ' · ' . esc_html( (string) $a['email'] ) : '' ) . ( ! empty( $a['phone'] ) ? ' · ' . esc_html( (string) $a['phone'] ) : '' )
				. ' · ' . esc_html( mysql2date( 'd/m H:i', (string) $a['application_at'] ) ) . '</span>';
			if ( $minor ) {
				$g = $a['guardian'];
				echo '<br><span class="description">Genitore/tutore: <strong>' . esc_html( trim( $g['first_name'] . ' ' . $g['last_name'] ) ) . '</strong> · ' . esc_html( (string) $g['email'] ) . ' · ' . esc_html( (string) $g['phone'] ) . ' · ha accettato regolamento e privacy a nome del minore</span>';
			}
			if ( $minor && ! empty( $a['guardian']['email'] ) && \AssociazioneSemplice\Plugin::people()->find_by_email( strtolower( (string) $a['guardian']['email'] ), (int) $a['id'] ) ) {
				echo '<br><span class="description"><strong>Il genitore è già in anagrafica e non ha ancora confermato</strong>: se approvi, gli arriva un\'email e il collegamento con il minore si crea quando conferma.</span>';
			}
			if ( $a['fee_cents'] > 0 ) {
				echo wp_kses( '<br><span class="description">Quota ' . Ui::money( (int) $a['fee_cents'] ) . ' — ' . ( $a['paid'] ? '<strong>pagata online</strong> (' . Ui::money( (int) $a['paid']['cents'] ) . ')' : 'da pagare in sede' ) . '</span>', Html::allowed() );
			}
			echo '<br>';
			Ui::form_open( 'asem_application_approve', Ui::url( 'asem' ), false, 'asem-inline' );
			echo wp_kses( Ui::hidden( 'id', $a['id'] ) . '<label>Tessera n. <input type="text" name="card_number" value="' . esc_attr( (string) $a['suggested_card'] ) . '" size="8"></label> <button class="button button-primary button-small">Approva</button>', Html::allowed() );
			Ui::form_close();
			echo ' ';
			Ui::form_open( 'asem_application_reject', Ui::url( 'asem' ), false, 'asem-inline' );
			echo wp_kses( Ui::hidden( 'id', $a['id'] ) . '<button class="button button-small" data-confirm="Rifiutare la domanda?">Rifiuta</button>', Html::allowed() );
			Ui::form_close();
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/** Ospiti non soci appena entrati da invitare ad associarsi (avvisi del check-in): link alla scheda e «Fatto». Li vede chi ha l'area persone. */
	private static function invite_notices(): void {
		if ( ! Employees::can( EmployeeRules::PEOPLE ) ) {
			return;
		}
		$list = \AssociazioneSemplice\GuestInvite::pending();
		if ( ! $list ) {
			return;
		}
		echo '<div class="asem-card" id="asem-invite-notices"><h2>' . esc_html( \AssociazioneSemplice\Texts::t( 'Ospiti appena entrati' ) ) . ' (' . count( $list ) . ')</h2><ul>';
		foreach ( array_slice( $list, 0, 20 ) as $it ) {
			$p    = $it['person'];
			$link = '<a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $p['id'] ) ) ) . '">' . esc_html( trim( $p['first_name'] . ' ' . $p['last_name'] ) ) . '</a>';
			echo '<li>' . wp_kses(
				\AssociazioneSemplice\Texts::t(
					'Da invitare ad associarsi: {nome} ({motivo}, {data})',
					array( 'nome' => $link, 'motivo' => esc_html( \AssociazioneSemplice\GuestInvite::short( (array) $it['reasons'] ) ), 'data' => Ui::date( (string) $it['date'] ) )
				),
				Html::allowed()
			) . ' ';
			Ui::form_open( 'asem_invite_done', Ui::url( 'asem' ), false, 'asem-inline' );
			echo wp_kses( Ui::hidden( 'id', $it['id'] ) . '<button class="button button-small">' . esc_html( \AssociazioneSemplice\Texts::t( 'Fatto' ) ) . '</button>', Html::allowed() );
			Ui::form_close();
			echo '</li>';
		}
		if ( count( $list ) > 20 ) {
			echo '<li class="description">' . esc_html( \AssociazioneSemplice\Texts::t( '…e altri {n}.', array( 'n' => count( $list ) - 20 ) ) ) . '</li>';
		}
		echo '</ul></div>';
	}

	/** Beni in prestito il cui rientro è scaduto. */
	private static function overdue_loans(): void {
		$late = \AssociazioneSemplice\Inventory::overdue();
		if ( ! $late ) {
			return;
		}
		echo '<div class="asem-card" id="asem-loans-late"><h2>Prestiti da recuperare (' . count( $late ) . ')</h2><p class="description">Il rientro previsto è passato. Quando il bene torna, registra il rientro dall\'Inventario.</p><ul>';
		foreach ( array_slice( $late, 0, 10 ) as $l ) {
			echo '<li><a href="' . esc_url( Ui::url( 'asem-inventory', array( 'view' => (int) $l['item_id'] ) ) ) . '">' . esc_html( $l['item_name'] ) . '</a> <span class="description">a ' . esc_html( $l['person_name'] ) . ' · previsto il '
				. esc_html( ( new \DateTimeImmutable( $l['due_on'] ) )->format( 'd/m/Y' ) ) . ' · ' . (int) $l['days_late'] . ' giorni di ritardo</span></li>';
		}
		echo '</ul><p><a href="' . esc_url( Ui::url( 'asem-inventory', array( 'tab' => 'loans' ) ) ) . '">Tutti i prestiti →</a></p></div>';
	}

	/** Soci con la scheda incompleta: cosa manca, con il link per completarla. */
	private static function incomplete_cards(): void {
		$inc  = \AssociazioneSemplice\IncompleteCards::first( 20 ); // il conto vero e le prime venti: la bacheca non tiene in memoria tutte le schede
		$list = $inc['items'];
		if ( ! $inc['count'] ) {
			return;
		}
		echo '<div class="asem-card" id="asem-incomplete"><h2>Schede da completare (' . (int) $inc['count'] . ')</h2><p class="description">Mancano dati utili per il libro soci, le ricevute e le tessere degli enti di promozione. Apri la scheda per completarla.</p><ul>';
		foreach ( $list as $x ) {
			$p = $x['person'];
			echo '<li><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $p['id'] ) ) ) . '">' . esc_html( $p['first_name'] . ' ' . $p['last_name'] ) . '</a> <span class="description">manca: ' . esc_html( implode( ', ', $x['missing'] ) ) . '</span></li>';
		}
		if ( $inc['count'] > 20 ) {
			echo '<li class="description">…e altre ' . (int) ( $inc['count'] - 20 ) . '.</li>';
		}
		echo '</ul></div>';
	}

	/** Ragazzi ancora collegati a un tutore che hanno compiuto 18 anni: da invitare a creare il loro accesso. */
	private static function adults_to_invite(): void {
		$count = \AssociazioneSemplice\Guardians::adults_to_invite_count(); // il conto vero dal database, poi solo le prime venti righe
		if ( ! $count ) {
			return;
		}
		$list = \AssociazioneSemplice\Guardians::adults_to_invite( 20 );
		echo '<div class="asem-card"><h2>Maggiorenni da invitare (' . (int) $count . ')</h2><p class="description">Hanno compiuto 18 anni e hanno ancora il tutore al loro posto. Invitali a creare il loro accesso (serve la loro email). Il collegamento col tutore resta finché non lo togli dalla scheda.</p><ul>';
		foreach ( $list as $p ) {
			echo '<li><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $p['id'] ) ) ) . '">' . esc_html( $p['first_name'] . ' ' . $p['last_name'] ) . '</a> <span class="description">maggiorenne dal ' . esc_html( \AssociazioneSemplice\Age::display( (string) $p['adult_on'] ) ) . '</span> ';
			if ( ! empty( $p['email'] ) ) {
				Ui::form_open( 'asem_adult_invite', Ui::url( 'asem' ), false, 'asem-inline' );
				echo wp_kses( Ui::hidden( 'id', $p['id'] ) . '<button class="button button-small">Invita a creare l\'accesso</button>', Html::allowed() );
				Ui::form_close();
			} else {
				echo '<span class="description">manca l\'email: <a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $p['id'] ) ) ) . '">aggiungila nella scheda</a></span>';
			}
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/** Cassa rapida: un incasso o una spesa semplici in pochi campi (per il resto c'è la Contabilità). */
	private static function quick_cash(): void {
		$ledger   = Plugin::ledger();
		$accounts = array();
		foreach ( $ledger->accounts() as $a ) {
			$accounts[ $a['id'] ] = $a['name'];
		}
		$cats         = array();
		$income_ids   = array();
		$account_types = array();
		foreach ( $ledger->accounts() as $a ) {
			$account_types[ (int) $a['id'] ] = $a['type'];
		}
		foreach ( array( 'donation', 'other_income', 'general_cost' ) as $k ) {
			if ( ! Employees::can( 'general_cost' === $k ? EmployeeRules::EXPENSES : EmployeeRules::COLLECT ) ) { // solo ciò che il dipendente può registrare
				continue;
			}
			$id = $ledger->category_id_of_kind( $k );
			if ( $id && ! \AssociazioneSemplice\Labels::category_kinds()[ $k ][2] ) {
				$income_ids[] = (int) $id;
			}
			if ( $id ) {
				$cats[ $id ] = ( \AssociazioneSemplice\Labels::category_kinds()[ $k ][2] ? 'Spesa: ' : 'Incasso: ' ) . \AssociazioneSemplice\Labels::category_kinds()[ $k ][0];
			}
		}
		if ( ! $cats && Employees::denied_for( get_current_user_id() ) ) { // al dipendente sono stati tolti sia gli incassi sia le spese
			return;
		}
		$default = $ledger->default_account_for( 'cash' );
		echo '<div class="asem-card"><h2>Cassa rapida</h2>';
		Ui::form_open( 'asem_quick_cash', Ui::url( 'asem' ) );
		echo '<div data-asem-change data-types="' . esc_attr( wp_json_encode( $account_types ) ) . '" data-income="' . esc_attr( wp_json_encode( $income_ids ) ) . '">';
		echo wp_kses( '<p><select name="category_id" required>' . Ui::options( $cats, null ) . '</select> '
			. '<input type="text" name="amount" inputmode="decimal" placeholder="0,00" size="8" required> € </p>'
			. '<p><input type="text" name="description" class="regular-text" placeholder="Descrizione" required></p>'
			. '<p>Sul conto <select name="account_id">' . Ui::options( $accounts, $default ? $default['id'] : null ) . '</select></p>'
			. '<div class="asem-cashbox" style="display:none"><p>Contanti ricevuti <input type="text" class="asem-tendered" inputmode="decimal" placeholder="importo esatto" size="8"> € <span class="asem-quick"></span></p><p class="asem-change-out"></p></div></div>'
			. '<p><button class="button button-primary">Registra</button> <a href="' . esc_url( Ui::url( 'asem-income' ) ) . '">Incasso completo (quote, attività)</a> · <a href="' . esc_url( Ui::url( 'asem-expense' ) ) . '">Spesa completa</a></p>', Html::allowed() );
		Ui::form_close();
		echo '</div>';
	}

	/** Iscrizione rapida a un corso (dal mese in corso) o prenotazione a una data di un evento. */
	private static function quick_enroll(): void {
		if ( ! Employees::page_allowed( 'asem-activities' ) ) { // senza corsi né eventi non c'è niente a cui iscrivere
			return;
		}
		$acts    = Plugin::activities();
		$targets = array();
		foreach ( $acts->for_year( Settings::social_year()->label() ) as $a ) {
			if ( 'course' === $a['kind'] ) {
				$targets[ 'a:' . $a['id'] ] = 'Corso: ' . $a['name'];
			}
		}
		foreach ( $acts->upcoming_sessions( 30 ) as $s ) {
			$targets[ 's:' . $s['id'] ] = 'Evento: ' . $s['activity_name'] . ' — ' . Ui::date( $s['session_date'] );
		}
		echo '<div class="asem-card"><h2>Iscrizione a corsi ed eventi</h2>';
		if ( ! $targets ) {
			echo '<p>Nessun corso né evento in programma. <a href="' . esc_url( Ui::url( 'asem-activities' ) ) . '">Creane uno</a>.</p></div>';
			return;
		}
		Ui::form_open( 'asem_quick_enroll', Ui::url( 'asem' ) );
		echo wp_kses( '<p>' . Ui::person_select( 'person_id', Plugin::people()->search_light(), null, '— chi si iscrive —' ) . '</p>'
			. '<p><select name="target" required>' . Ui::options( $targets, null, '— a cosa —' ) . '</select></p>'
			. '<p><button class="button button-primary">Iscrivi</button>' . ( Employees::page_allowed( 'asem-income' ) ? ' <a href="' . esc_url( Ui::url( 'asem-income' ) ) . '">Poi incassa il contributo →</a>' : '' ) . '</p>', Html::allowed() );
		Ui::form_close();
		echo '</div>';
	}

	/** Chi ha fatto una prova gratuita da poco e non si è iscritto. */
	/** Importi a favore dei corsi a lezioni scaduti: si chiudono con una conferma e restano all'associazione come contributo per le attività. */
	private static function credits_expired(): void {
		if ( ! Employees::can( EmployeeRules::COURSES ) || ! Employees::can( EmployeeRules::COLLECT ) ) {
			return;
		}
		$rows = \AssociazioneSemplice\CourseCredits::expired_open();
		if ( ! $rows ) {
			return;
		}
		$tot = (int) array_sum( array_column( $rows, 'left' ) );
		$ppl = count( array_unique( array_column( $rows, 'person_id' ) ) );
		echo '<div class="asem-card"><h2>Importi a favore scaduti da chiudere</h2><ul>';
		foreach ( array_slice( $rows, 0, 12 ) as $r ) {
			echo '<li>' . esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) . ' · ' . $r['activity_name'] . ' · lezione del ' . Ui::date( (string) $r['lesson_date'] ) . ' · ' . Money::format( (int) $r['left'] ) ) . '</li>';
		}
		echo '</ul>';
		Ui::form_open( 'asem_course_credits_expire', Ui::url( 'asem' ) );
		echo wp_kses( '<p><label><input type="checkbox" name="confirm" value="1"> ' . esc_html( count( $rows ) . ' importi, ' . $ppl . ( 1 === $ppl ? ' persona' : ' persone' ) . ', totale ' . Money::format( $tot ) . ': restano all\'associazione come contributo per le attività' ) . '</label> <button class="button">Chiudi</button></p>', Html::allowed() );
		Ui::form_close();
		echo '</div>';
	}

	private static function trials_pending(): void {
		if ( ! Employees::can( EmployeeRules::PEOPLE ) || ! Employees::can( EmployeeRules::COURSES ) ) { // nomi di persone e di corsi
			return;
		}
		$rows = \AssociazioneSemplice\Trials::not_enrolled( gmdate( 'Y-m-d', strtotime( \AssociazioneSemplice\Db::today() . ' -45 days' ) ) );
		if ( ! $rows ) {
			return;
		}
		echo '<div class="asem-card"><h2>Prove fatte, non ancora iscritti (' . ( count( $rows ) > 200 ? 'più di 200' : count( $rows ) ) . ')</h2><p class="description">Prove gratuite degli ultimi 45 giorni. Chi si iscrive nello stesso mese paga dal giorno della prova.</p><ul>';
		foreach ( array_slice( $rows, 0, 12 ) as $r ) {
			echo wp_kses( '<li><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => (int) $r['person_id'] ) ) ) . '">' . esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ) . '</a> · <a href="' . esc_url( Ui::url( 'asem-activity', array( 'id' => (int) $r['activity_id'] ) ) . '#asem-trials' ) . '">' . esc_html( $r['activity_name'] ) . '</a> <span class="description">il ' . esc_html( Ui::date( (string) $r['last_date'] ) ) . ( (int) $r['n'] > 1 ? ' · ' . (int) $r['n'] . ' prove' : '' ) . '</span> ' . Ui::contact_links( $r ) . '</li>', Html::allowed() );
		}
		echo '</ul>' . ( count( $rows ) > 12 ? '<p class="description">Qui le ultime 12; le altre sono nella scheda di ogni corso.</p>' : '' ) . '</div>';
	}

	/** Pagamenti da incassare: per ogni persona, la quota associativa (se la tessera non è valida), le mensilità dei corsi già dovute e i contributi non versati. */
	private static function payments_due(): void {
		if ( ! Employees::can( EmployeeRules::COLLECT ) ) { // un dipendente senza il permesso «Incassi» non vede nemmeno cosa c'è da incassare
			return;
		}
		$acts   = Plugin::activities();
		$people = Plugin::people();
		$today  = current_time( 'Y-m-d' );
		$by     = array(); // person_id => [person, what[], cents]
		// Tutto ciò che serve per decidere chi deve la quota si legge prima, per tutti insieme (scadenza della tessera, anno della quota, già versato):
		// le stesse risposte di una lettura per persona, con poche interrogazioni in tutto.
		$light     = $people->search_light( array(), true ); // basta una riga leggera: la scheda intera serve solo alle prime 12 voci mostrate
		$courses   = array_values( array_filter( $acts->for_year( \AssociazioneSemplice\Settings::social_year()->label() ), function ( $a ) {
			return 'course' === $a['kind'];
		} ) );
		$statuses  = $acts->status_for_activities( $courses );
		$enrollees = array();
		foreach ( $courses as $a ) {
			foreach ( $statuses[ (int) $a['id'] ] ?? array() as $s ) {
				if ( null === $s['enrollment']['end_month'] && $s['summary']['unpaid_months'] ) {
					$enrollees[] = (int) $s['enrollment']['person_id'];
				}
			}
		}
		$full_of  = $people->get_many( $enrollees );
		$until_of = $people->active_until_many( $enrollees, $today ); // chi viene dalle righe leggere ha già la scadenza
		$cand     = $enrollees;
		foreach ( $light as $p ) {
			if ( empty( $p['active_until'] ) ) {
				$cand[] = (int) $p['id'];
			}
		}
		$plans   = $people->membership_plans_many( $cand, $today );
		$paid_of = null; // senza «tessera solo al saldo» non serve leggere i versamenti
		if ( \AssociazioneSemplice\Limits::flag( 'membership_on_balance' ) ) {
			$years = array();
			foreach ( $plans as $pid => $pl ) {
				$years[ $pid ] = $pl['year'];
			}
			$paid_of = $people->membership_paid_many( $years );
		}
		$member_due = function ( array $p ) use ( $people, $today, $until_of, $plans, $paid_of ) {
			$fee = \AssociazioneSemplice\Levels::fee_for( $p );
			if ( $fee <= 0 ||! MemberType::has_card( $p['type'] ) || MemberType::is_auto_renewed( $p['type'] ) || ! empty( $p['suspended_at'] ) ) {
				return null;
			}
			$pid = (int) $p['id'];
			if ( array_key_exists( $pid, $until_of ) ) {
				$until = $until_of[ $pid ];
			} elseif ( array_key_exists( 'active_until', $p ) ) {
				$until = $p['active_until']; // riga leggera: la scadenza è già calcolata con la stessa regola di active_until()
			} else {
				$until = $people->active_until( $pid, $today );
			}
			if ( $until && $until >= $today ) {
				return null; // tessera valida
			}
			$plan    = $plans[ $pid ] ?? $people->membership_plan( $pid, $today );
			$missing = $people->membership_missing( $p, $plan['year'], null === $paid_of ? null : ( $paid_of[ $pid ] ?? null ) ); // quota a rate: manca solo il residuo
			if ( $missing > 0 ) {
				return array( \AssociazioneSemplice\Athletes::fee_name( (string) $p['type'] ) . ' ' . $plan['year'] . ' (versati ' . \AssociazioneSemplice\Money::format( $fee - $missing ) . ' su ' . \AssociazioneSemplice\Money::format( $fee ) . ')', $missing );
			}
			return array( \AssociazioneSemplice\Athletes::fee_name( (string) $p['type'] ) . ' ' . $plan['year'] . ( $plan['free'] ? ' (' . $plan['free'] . ' in omaggio)' : '' ), $fee );
		};
		$add = function ( array $p, string $what, int $cents ) use ( &$by ) {
			$pid = (int) $p['id'];
			if ( ! isset( $by[ $pid ] ) ) {
				$by[ $pid ] = array( 'person' => $p, 'what' => array(), 'cents' => 0 );
			}
			$by[ $pid ]['what'][] = $what;
			$by[ $pid ]['cents'] += $cents;
		};
		// nuovi soci che non hanno mai pagato la quota
		foreach ( $light as $p ) {
			if ( empty( $p['active_until'] ) && ( $m = $member_due( $p ) ) ) {
				$add( $p, $m[0], $m[1] );
			}
		}
		// iscritti ai corsi con mensilità dovute: se la tessera non è valida, si aggiunge anche la quota associativa
		foreach ( $courses as $a ) {
			foreach ( $statuses[ (int) $a['id'] ] ?? array() as $s ) {
				if ( null !== $s['enrollment']['end_month'] || ! $s['summary']['unpaid_months'] ) {
					continue;
				}
				$p = $full_of[ (int) $s['enrollment']['person_id'] ] ?? null;
				if ( ! $p ) {
					continue;
				}
				if ( ! isset( $by[ (int) $p['id'] ] ) && ( $m = $member_due( $p ) ) ) {
					$add( $p, $m[0], $m[1] );
				}
				$months = implode( ', ', array_map( function ( $mm ) {
					return Ui::month( $mm['month'] );
				}, $s['summary']['unpaid_months'] ) );
				// mese scoperto ma versato di più su altri mesi del corso: la riga resta, senza importo (decisione del titolare, 4/12/2026)
				$add( $p, $a['name'] . ' · ' . $months . ( $s['summary']['balance'] >= 0 ? ' (coperto dal credito)' : '' ), max( 0, -$s['summary']['balance'] ) );
			}
		}
		if ( ! $by ) {
			return;
		}
		$rows = array_values( $by );
		echo '<div class="asem-card"><h2>Pagamenti da incassare (' . count( $rows ) . ')</h2><p class="description">Quote dei nuovi soci o con la tessera non valida, mensilità dei corsi (dovute dalla prima lezione del mese) e contributi non ancora versati.</p><ul>';
		$shown = array_slice( $rows, 0, 12 );
		$full  = $people->get_many( array_map( function ( $r ) {
			return (int) $r['person']['id'];
		}, $shown ) );
		foreach ( $shown as $r ) {
			$p = $full[ (int) $r['person']['id'] ] ?? $r['person']; // i contatti e il nome vengono dalla scheda intera
			$collect = (int) $r['cents'] > 0 // tutto coperto dal credito: niente importo né «Incassa» a 0,00 €
				? '<strong>' . esc_html( Money::format( (int) $r['cents'] ) ) . '</strong> <a class="button button-small asem-tap" href="' . esc_url( Ui::url( 'asem-income', array( 'person_id' => $p['id'], 'due' => 1 ) ) ) . '">Incassa</a> '
				: '';
			echo wp_kses( '<li><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $p['id'] ) ) ) . '">' . esc_html( $p['first_name'] . ' ' . $p['last_name'] ) . '</a> <span class="description">' . esc_html( implode( ' + ', $r['what'] ) ) . '</span> ' . $collect . Ui::contact_links( $p ) . '</li>', Html::allowed() );
		}
		echo wp_kses( '</ul>' . ( count( $rows ) > 12 ? '<p class="description">… e altri ' . ( count( $rows ) - 12 ) . '.</p>' : '' ) . '</div>', Html::allowed() );
	}

	/** Soci che non hanno rinnovato (tessera scaduta) o stanno per scadere (30 giorni): si incassa il rinnovo o si sospende il socio. */
	private static function renewals(): void {
		$today = current_time( 'Y-m-d' );
		$soon  = gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) );
		$list  = array();
		foreach ( Plugin::people()->search_light( array(), true ) as $p ) { // righe leggere: la scheda intera si legge solo per le 10 mostrate
			if ( MemberType::GUEST === $p['type'] || empty( $p['active_until'] ) || MemberType::is_auto_renewed( $p['type'] ) || ! empty( $p['suspended_at'] ) ) {
				continue;
			}
			if ( $p['active_until'] <= $soon ) {
				$list[] = $p;
			}
		}
		if ( ! $list ) {
			return;
		}
		usort( $list, function ( $a, $b ) {
			return strcmp( $a['active_until'], $b['active_until'] );
		} );
		echo '<div class="asem-card"><h2>Soci da rinnovare (' . count( $list ) . ')</h2><p class="description">Tessera scaduta o in scadenza entro 30 giorni. Un socio con la tessera scaduta non può prenotare: incassa il rinnovo oppure sospendilo (diventa inattivo, finché non rinnova).</p><ul>';
		$shown = array_slice( $list, 0, 10 );
		$full  = Plugin::people()->get_many( array_column( $shown, 'id' ) );
		foreach ( $shown as $p ) {
			$p = array_merge( $p, $full[ (int) $p['id'] ] ?? array() ); // la scheda intera per i contatti; la scadenza calcolata resta
			$expired = $p['active_until'] < $today;
			echo wp_kses( '<li><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $p['id'] ) ) ) . '">' . esc_html( $p['first_name'] . ' ' . $p['last_name'] ) . '</a> <span class="description">'
				. ( $expired ? 'scaduta il ' : 'scade il ' ) . esc_html( Ui::date( $p['active_until'] ) ) . '</span> '
				. '<a class="button button-small asem-tap" href="' . esc_url( Ui::url( 'asem-income', array( 'person_id' => $p['id'], 'due' => 1 ) ) ) . '">Incassa</a> ', Html::allowed() );
			if ( $expired ) {
				echo '<details class="asem-more"><summary>Altro</summary>';
				Ui::form_open( 'asem_suspend_member', Ui::url( 'asem' ), false, 'asem-inline' );
				echo wp_kses( Ui::hidden( 'id', $p['id'] ) . '<button class="button button-small asem-tap" data-confirm="Sospendere ' . esc_attr( $p['first_name'] . ' ' . $p['last_name'] ) . '? Diventa inattivo finché non rinnova.">Sospendi</button>', Html::allowed() );
				Ui::form_close();
				echo '</details> ';
			}
			echo wp_kses( Ui::contact_links( $p ) . '</li>', Html::allowed() );
		}
		echo '</ul>' . ( count( $list ) > 10 ? '<p><a href="' . esc_url( Ui::url( 'asem-people', array( 'status' => 'inactive' ) ) ) . '">Vedi tutti →</a></p>' : '' ) . '</div>';
	}

	/** Ospiti prenotati ai prossimi eventi che hanno già raggiunto la soglia: da invitare a diventare soci. */
	private static function expected_guests(): void {
		$acts = Plugin::activities();
		$rows = array();
		$seen = array(); // gli ospiti prenotati ai prossimi eventi: il quadro delle partecipazioni si calcola solo per loro
		foreach ( $acts->upcoming_sessions( 5 ) as $s ) {
			foreach ( $acts->bookings_for_session( (int) $s['id'] ) as $b ) {
				if ( MemberType::GUEST === $b['type'] && 'booked' === $b['status'] ) {
					$seen[] = array( $s, $b );
				}
			}
		}
		if ( ! $seen ) {
			return;
		}
		$ov = Plugin::people()->guest_overview( array_map( 'intval', array_column( array_column( $seen, 1 ), 'person_id' ) ) );
		foreach ( $seen as $sb ) {
			if ( ! empty( $ov[ (int) $sb[1]['person_id'] ]['flag'] ) ) {
				$rows[] = array( 'session' => $sb[0], 'booking' => $sb[1], 'overview' => $ov[ (int) $sb[1]['person_id'] ] );
			}
		}
		if ( ! $rows ) {
			return;
		}
		echo '<div class="asem-card"><h2>Ospiti attesi da invitare a diventare soci (' . count( $rows ) . ')</h2><p class="description">Prenotati ai prossimi eventi, hanno già raggiunto il numero massimo di partecipazioni come ospiti.</p><ul>';
		foreach ( $rows as $r ) {
			$b = $r['booking'];
			echo wp_kses( '<li><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $b['person_id'] ) ) ) . '">' . esc_html( $b['first_name'] . ' ' . $b['last_name'] ) . '</a> <span class="description">a '
				. esc_html( $r['session']['activity_name'] ) . ' il ' . esc_html( Ui::date( $r['session']['session_date'] ) ) . ' · ' . (int) $r['overview']['total'] . ' partecipazioni</span> ' . Ui::contact_links( $b ) . '</li>', Html::allowed() );
		}
		echo '</ul></div>';
	}
}
