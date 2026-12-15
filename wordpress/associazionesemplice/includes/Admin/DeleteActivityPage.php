<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\ActivityKind;
use AssociazioneSemplice\ActivityReset;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Html;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/**
 * Eliminazione completa di un evento, in due passaggi: 1) cosa fare delle somme incassate; 2) riepilogo e conferma scritta.
 * Solo amministratori.
 */
final class DeleteActivityPage {

	/** Parametri del passaggio 2, validati. @return array{0:string,1:bool,2:bool} modalità, avvisa, annulla le spese */
	private static function choices(): array {
		$mode = Ui::get_str( 'mode', ActivityReset::REFUND );
		$mode = ActivityReset::VOID === $mode ? ActivityReset::VOID : ActivityReset::REFUND;
		return array( $mode, '1' === Ui::get_str( 'notify' ), '1' === Ui::get_str( 'void_costs' ) );
	}

	public static function review_url( int $id, string $mode, bool $notify, bool $void_costs ): string {
		return Ui::url( 'asem-activity-delete', array( 'id' => $id, 'step' => 2, 'mode' => $mode, 'notify' => $notify ? 1 : 0, 'void_costs' => $void_costs ? 1 : 0 ) );
	}

	/** Conferma dell'eliminazione di più attività scelte dall'elenco (ids[] in GET). */
	private static function render_bulk(): void {
		$raw  = isset( $_GET['ids'] ) ? (array) wp_unslash( $_GET['ids'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sola lettura: ogni id è convertito in numero
		$ids  = array_map( 'intval', $raw );
		$plan = ActivityReset::bulk_plan( $ids );
		$back = Ui::url( 'asem-activities' );
		Ui::header( 'Elimina le attività scelte' );
		if ( ! $plan['ok'] && ! $plan['skipped'] ) {
			echo '<p>Nessuna attività scelta.</p><p><a href="' . esc_url( $back ) . '">← Torna all\'elenco</a></p>';
			Ui::footer();
			return;
		}
		if ( $plan['skipped'] ) {
			echo '<div class="notice notice-warning inline"><p><strong>Queste non si eliminano da qui</strong> e restano dove sono:</p><ul style="list-style:disc;margin-left:20px">';
			foreach ( $plan['skipped'] as $x ) {
				echo '<li>' . esc_html( $x['name'] ) . ': ' . esc_html( $x['why'] ) . '.</li>';
			}
			echo '</ul></div>';
		}
		if ( ! $plan['ok'] ) {
			echo '<p><a class="button" href="' . esc_url( $back ) . '">← Torna all\'elenco</a></p>';
			Ui::footer();
			return;
		}
		$n = count( $plan['ok'] );
		echo '<div class="notice notice-error inline"><p><strong>Operazione definitiva.</strong> Stai per eliminare ' . ( 1 === $n ? '1 attività' : (int) $n . ' attività' ) . ' con tutti i loro dati. Non si può annullare: prima scarica una <a href="' . esc_url( Ui::url( 'asem-backup' ) ) . '">copia di sicurezza</a>. La prima nota non cambia (nessuna ha incassi o spese).</p></div>';
		echo '<ul style="list-style:disc;margin-left:20px">';
		$ok_ids     = array();
		$recipients = 0;
		foreach ( $plan['ok'] as $p ) {
			$ok_ids[]    = (int) $p['activity']['id'];
			$recipients += (int) $p['recipients'];
			$bits        = array();
			if ( $p['sessions'] ) {
				$bits[] = (int) $p['sessions'] . ( 1 === $p['sessions'] ? ' data' : ' date' );
			}
			if ( $p['bookings'] ) {
				$bits[] = (int) $p['bookings'] . ( 1 === $p['bookings'] ? ' prenotazione attiva' : ' prenotazioni attive' );
			}
			if ( $p['enrollments'] ) {
				$bits[] = (int) $p['enrollments'] . ( 1 === $p['enrollments'] ? ' iscrizione in corso' : ' iscrizioni in corso' );
			}
			echo '<li><strong>' . esc_html( (string) $p['activity']['name'] ) . '</strong>' . ( $bits ? ' — ' . esc_html( implode( ', ', $bits ) ) . ' (verranno cancellate)' : ' — nessuna prenotazione o iscrizione' ) . '</li>';
		}
		echo '</ul>';
		Ui::form_open( 'asem_delete_activities', $back );
		echo wp_kses( Ui::hidden( 'ids', implode( ',', $ok_ids ) ), Html::allowed() );
		if ( $recipients > 0 ) {
			echo '<p><label><input type="checkbox" name="notify" value="1"> Avvisa per email le ' . (int) $recipients . ' persone prenotate o iscritte con un indirizzo email</label></p>';
		}
		echo '<p><label><input type="checkbox" name="confirm" value="1"> Ho letto e ho capito: l\'eliminazione è definitiva e non si può annullare.</label></p>';
		echo '<p><button class="button button-primary" style="background:#b32d2e;border-color:#b32d2e">Elimina ' . ( 1 === $n ? 'l\'attività' : 'le ' . (int) $n . ' attività' ) . '</button> <a class="button" href="' . esc_url( $back ) . '">Annulla</a></p>';
		Ui::form_close();
		Ui::footer();
	}

	public static function render(): void {
		if ( isset( $_GET['ids'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::render_bulk();
			return;
		}
		$id = Ui::get_int( 'id' );
		$p  = ActivityReset::preview( $id );
		$course = $p && ActivityKind::COURSE === (string) ( $p['activity']['kind'] ?? '' ); // un corso si chiama corso, non evento
		Ui::header( $course ? 'Elimina il corso' : 'Elimina l\'evento' );
		if ( ! $p ) {
			echo '<p>L\'evento non esiste (più).</p><p><a href="' . esc_url( Ui::url( 'asem-activities' ) ) . '">← Torna all\'elenco</a></p>';
			Ui::footer();
			return;
		}
		$a    = $p['activity'];
		$back = Ui::url( 'asem-activity', array( 'id' => $id ) );
		echo '<h2>' . esc_html( $a['name'] ) . '</h2>';
		echo '<div class="notice notice-error inline"><p><strong>Operazione definitiva.</strong> L\'eliminazione cancella ' . ( $course ? 'il corso' : 'l\'evento' ) . ' e tutti i suoi dati e non si può annullare. Prima scarica una <a href="' . esc_url( Ui::url( 'asem-backup' ) ) . '">copia di sicurezza</a>.</p></div>';

		echo '<h3>Cosa verrà eliminato</h3><ul style="list-style:disc;margin-left:20px">'
			. '<li>' . (int) $p['sessions'] . ( 1 === $p['sessions'] ? ' data' : ' date' ) . ' e tutte le prenotazioni (' . (int) $p['bookings'] . ' attive), la lista d\'attesa e le presenze</li>'
			. '<li>' . (int) $p['enrollments'] . ' iscrizioni in corso e ' . (int) $p['staff'] . ( 1 === (int) $p['staff'] ? ' persona dello staff</li>' : ' persone dello staff</li>' )
			. '<li>' . (int) $p['notices'] . ' avvisi inviati e i collegamenti (WooCommerce, pagine riservate)</li>'
			. ( $p['fund_cents'] > 0 ? '<li>' . esc_html( \AssociazioneSemplice\Texts::t( 'quanto resta nel fondo per il rimborso del referente (oggi {cents}) si libera e torna all\'associazione; le quote degli incassi che si annullano smettono di contare da sole', array( 'cents' => Money::format( (int) $p['fund_cents'] ) ) ) ) . '</li>' : '' )
			. '</ul>';

		echo '<h3>' . ( $course ? 'Soldi collegati al corso' : 'Soldi collegati all\'evento' ) . '</h3>';
		if ( ! $p['income']['count'] && ! $p['expense']['count'] ) {
			echo '<p>Nessun incasso né spesa registrati per ' . ( $course ? 'questo corso' : 'questo evento' ) . ': la prima nota non cambia.</p>';
		} else {
			echo '<ul style="list-style:disc;margin-left:20px"><li><strong>' . (int) $p['income']['count'] . ' incassi</strong> per ' . esc_html( Money::format( (int) $p['income']['cents'] ) )
				. ( $p['income']['online_cents'] > 0 ? ' (di cui ' . esc_html( Money::format( (int) $p['income']['online_cents'] ) ) . ' pagati online)' : '' ) . '</li>'
				. '<li>' . (int) $p['expense']['count'] . ' spese per ' . esc_html( Money::format( (int) $p['expense']['cents'] ) ) . '</li></ul>';
			if ( $p['income_fruited']['count'] ) {
				echo '<p class="description"><strong>' . (int) $p['income_fruited']['count'] . ' di questi incassi (' . esc_html( Money::format( (int) $p['income_fruited']['cents'] ) ) . ') riguardano date o mesi già svolti</strong>: restano in prima nota così come sono. Restituzione e annullamento valgono solo per le date e i mesi non ancora svolti.</p>';
			}
			if ( $p['income_partial']['cents'] > 0 ) {
				echo '<p><strong>' . esc_html( Texts::t( 'Importi a favore: {cents}.', array( 'cents' => Money::format( (int) $p['income_partial']['cents'] ) ) ) ) . '</strong> '
					. esc_html( Texts::t( 'Sono la parte già versata per lezioni non tenute (comprese quelle annullate) dei mesi già cominciati: senza il corso nessuno li scalerebbe più, quindi si restituiscono a chi li ha versati con qualunque scelta sulle somme.' ) ) . '</p>';
			}
		}

		foreach ( ActivityReset::other_payments( $id, 0, 0, '' ) as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}

		if ( ActivityReset::activity_is_free( $id ) ) { // nessun movimento in prima nota: una sola conferma (il pulsante)
			Ui::form_open( 'asem_delete_activity', $back );
			echo wp_kses( Ui::hidden( 'id', $id ), Html::allowed() );
			if ( $p['recipients'] > 0 ) {
				echo '<p><label><input type="checkbox" name="notify" value="1" checked> Avvisa per email ' . ( 1 === (int) $p['recipients'] ? 'la persona prenotata o iscritta' : 'le ' . (int) $p['recipients'] . ' persone prenotate o iscritte' ) . ' con un indirizzo email</label></p>';
			}
			echo '<p><button class="button button-primary" style="background:#b32d2e;border-color:#b32d2e">' . ( $course ? 'Elimina il corso' : 'Elimina l\'evento' ) . '</button> <a class="button" href="' . esc_url( $back ) . '">Annulla</a></p>';
			Ui::form_close();
			Ui::footer();
			return;
		}
		$step = Ui::get_int( 'step', 1 );
		if ( 2 === $step ) {
			self::review( $p, $back );
		} else {
			self::choose( $p, $back );
		}
		Ui::footer();
	}

	private static function choose( array $p, string $back ): void {
		$id = (int) $p['activity']['id'];
		echo '<form method="get"><input type="hidden" name="page" value="asem-activity-delete"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="step" value="2">';
		if ( $p['income']['count'] || ActivityReset::other_payments( $id, 0, 0, '' ) ) {
			echo '<h3>Cosa fare delle somme incassate</h3>';
			echo '<p><label><input type="radio" name="mode" value="refund" checked> <strong>Restituisci le somme</strong></label><br><span class="description">Gli incassi restano in prima nota e per ciascuno si registra l\'uscita di restituzione (stesso conto e stessa modalità). Il denaro va restituito davvero a chi ha pagato.</span></p>';
			echo '<p><label><input type="radio" name="mode" value="void"> <strong>Annulla gli incassi, come se non fossero mai avvenuti</strong></label><br><span class="description">Gli incassi vengono annullati: spariscono da saldi, report e rendiconto (restano nell\'elenco degli annullamenti e nel registro azioni). Nessuna restituzione viene registrata'
				. ( $p['income_partial']['cents'] > 0 ? ', ' . esc_html( Texts::t( 'tranne quella degli importi a favore ({cents}), che si restituiscono comunque.', array( 'cents' => Money::format( (int) $p['income_partial']['cents'] ) ) ) ) : '.' ) . '</span></p>';
			echo '<p style="margin-left:24px"><label><input type="checkbox" name="void_costs" value="1"> Annulla anche le spese registrate per questo evento <span class="description">(solo con «Annulla gli incassi»; di norma le spese sono costi veri e restano)</span></label></p>';
		}
		if ( $p['recipients'] > 0 ) {
			echo '<p><label><input type="checkbox" name="notify" value="1" checked> Avvisa per email ' . ( 1 === (int) $p['recipients'] ? 'la persona prenotata o iscritta' : 'le ' . (int) $p['recipients'] . ' persone prenotate o iscritte' ) . ' con un indirizzo email</label></p>';
		}
		echo '<p><button class="button button-primary">Continua</button> <a class="button" href="' . esc_url( $back ) . '">Annulla</a></p></form>';
	}

	private static function review( array $p, string $back ): void {
		$id                       = (int) $p['activity']['id'];
		list( $mode, $notify, $void_costs ) = self::choices();
		$blockers                 = ActivityReset::blockers( $id, $mode, $void_costs );
		$inc                      = ActivityReset::REFUND === $mode ? array_merge( $p['income_void'], $p['income_open'] ) : $p['income_void']; // si restituisce solo ciò che non è già stato restituito, e né si restituisce né si annulla ciò che è già stato fruito

		foreach ( ActivityReset::other_payments( $id, 0, 0, $mode ) as $line ) {
			echo '<p><strong>' . esc_html( $line ) . '</strong></p>';
		}
		$favor                    = $p['income_partial']; // importi a favore: si restituiscono con qualunque scelta
		echo '<div class="notice notice-warning inline" style="padding:12px 16px"><h3 style="margin-top:0">Cosa succede alla prima nota</h3>';
		if ( ! $inc['count'] && ! $favor['count'] && ! ( $void_costs && $p['expense']['count'] ) ) {
			echo '<p>Nessun movimento da modificare: la prima nota non cambia.</p>';
		} elseif ( ActivityReset::REFUND === $mode ) {
			echo '<p><strong>Gli ' . (int) $inc['count'] . ' incassi (' . esc_html( Money::format( (int) $inc['cents'] ) ) . ') restano in prima nota</strong> e viene registrata, a oggi, <strong>un\'uscita di restituzione per ciascuno</strong> (' . esc_html( Money::format( (int) $inc['cents'] ) ) . ' in tutto, come storno sulla stessa voce dell\'incasso), sullo stesso conto e con la stessa modalità. Nei saldi l\'effetto netto è zero.</p>';
			if ( $favor['cents'] > 0 ) {
				echo '<p>' . esc_html( Texts::t( 'Di queste restituzioni, {cents} sono importi a favore: la parte versata per lezioni non tenute (comprese quelle annullate) dei mesi già cominciati.', array( 'cents' => Money::format( (int) $favor['cents'] ) ) ) ) . '</p>';
			}
			echo '<p><strong>Il gestionale non restituisce il denaro:</strong> va riconsegnato a chi ha pagato' . ( $inc['online_cents'] > 0 ? '; per i pagamenti online (' . esc_html( Money::format( (int) $inc['online_cents'] ) ) . ') il rimborso va fatto a mano dal pannello del fornitore (Stripe, PayPal, negozio)' : '' ) . '.</p>';
		} else {
			if ( $inc['count'] ) {
				echo '<p><strong>Gli ' . (int) $inc['count'] . ' incassi (' . esc_html( Money::format( (int) $inc['cents'] ) ) . ') vengono ANNULLATI</strong>: <strong>spariscono da saldi, report, rendiconto e ricevute</strong>, come se non fossero mai avvenuti. Restano consultabili solo tra gli annullamenti e nel registro azioni.</p>';
			}
			if ( $favor['cents'] > 0 ) {
				echo '<p><strong>' . esc_html( Texts::t( 'Gli importi a favore si restituiscono comunque.' ) ) . '</strong> '
					. esc_html( Texts::n( (int) $favor['count'], 'Per 1 incasso di un mese già cominciato viene registrata, a oggi, l\'uscita di restituzione della parte versata per lezioni non tenute (comprese quelle annullate): {cents}, come storno sulla stessa voce dell\'incasso. L\'incasso resta in prima nota e il denaro va riconsegnato a chi l\'ha versato.', 'Per {n} incassi di mesi già cominciati viene registrata, a oggi, l\'uscita di restituzione della parte versata per lezioni non tenute (comprese quelle annullate): {cents} in tutto, come storno sulla stessa voce dell\'incasso. Gli incassi restano in prima nota e il denaro va riconsegnato a chi l\'ha versato.', array( 'cents' => Money::format( (int) $favor['cents'] ) ) ) )
					. ( $favor['online_cents'] > 0 ? ' ' . esc_html( Texts::t( 'Per i pagamenti online ({cents}) il rimborso va fatto a mano dal pannello del fornitore.', array( 'cents' => Money::format( (int) $favor['online_cents'] ) ) ) ) : '' ) . '</p>';
			}
			if ( $p['refund_exp']['count'] ) {
				echo '<p>Vengono annullate anche le <strong>' . (int) $p['refund_exp']['count'] . ' restituzioni</strong> già registrate per singole iscrizioni (' . esc_html( Money::format( (int) $p['refund_exp']['cents'] ) ) . '), perché compensavano incassi che ora si annullano.</p>';
			}
			if ( $void_costs && $p['expense']['count'] ) {
				echo '<p>Vengono annullate anche le <strong>' . (int) $p['expense']['count'] . ' spese</strong> (' . esc_html( Money::format( (int) $p['expense']['cents'] ) ) . ').</p>';
			}
			if ( $inc['count'] && $favor['cents'] > 0 ) {
				echo '<p><strong>' . esc_html( Texts::t( 'Per gli incassi annullati nessuna restituzione viene registrata e il denaro già incassato non viene restituito:' ) ) . '</strong> se va restituito, va gestito a parte' . ( $inc['online_cents'] > 0 ? ' (per i pagamenti online anche dal pannello del fornitore)' : '' ) . '. Il saldo dei conti scende di ' . esc_html( Money::format( (int) $inc['cents'] + (int) $favor['cents'] ) ) . '.</p>';
			} elseif ( $favor['cents'] > 0 ) {
				echo '<p>Il saldo dei conti scende di ' . esc_html( Money::format( (int) $favor['cents'] ) ) . '.</p>';
			} else {
				echo '<p><strong>Nessuna restituzione viene registrata e il denaro già incassato non viene restituito:</strong> se va restituito, va gestito a parte' . ( $inc['online_cents'] > 0 ? ' (per i pagamenti online anche dal pannello del fornitore)' : '' ) . '. Il saldo dei conti scende di ' . esc_html( Money::format( (int) $inc['cents'] ) ) . '.</p>';
			}
		}
		if ( ! empty( $inc['receipts'] ) ) {
			echo '<p>Le ricevute già emesse per questo evento (' . count( $inc['receipts'] ) . ') ' . ( ActivityReset::VOID === $mode ? 'non risultano più valide.' : 'restano valide e a esse si affianca la restituzione.' ) . '</p>';
		}
		echo '<p>I movimenti che restano in prima nota non sono più collegati all\'evento e riportano nella descrizione «[Evento eliminato: ' . esc_html( (string) $p['activity']['name'] ) . ']».</p></div>';

		if ( $blockers ) {
			echo '<div class="notice notice-error inline"><p><strong>Non si può procedere:</strong></p><ul style="list-style:disc;margin-left:20px">';
			foreach ( $blockers as $b ) {
				echo '<li>' . esc_html( $b ) . '</li>';
			}
			echo '</ul></div><p><a class="button" href="' . esc_url( Ui::url( 'asem-activity-delete', array( 'id' => $id ) ) ) . '">← Cambia scelta</a></p>';
			return;
		}

		echo '<h3>Conferma</h3>';
		Ui::form_open( 'asem_delete_activity', self::review_url( $id, $mode, $notify, $void_costs ) );
		echo wp_kses( Ui::hidden( 'id', $id ) . Ui::hidden( 'mode', $mode ) . Ui::hidden( 'notify', $notify ? 1 : 0 ) . Ui::hidden( 'void_costs', $void_costs ? 1 : 0 ), Html::allowed() );
		echo '<p><label><input type="checkbox" name="confirm" value="1"> Ho letto e ho capito: l\'eliminazione è definitiva e non si può annullare.</label></p>';
		echo '<p><label>Per confermare scrivi il nome dell\'evento: <strong>' . esc_html( (string) $p['activity']['name'] ) . '</strong><br><input type="text" name="typed" class="regular-text" autocomplete="off"></label></p>';
		echo '<p><button class="button button-primary" style="background:#b32d2e;border-color:#b32d2e">Elimina definitivamente</button> '
			. '<a class="button" href="' . esc_url( Ui::url( 'asem-activity-delete', array( 'id' => $id ) ) ) . '">← Cambia scelta</a> <a class="button" href="' . esc_url( $back ) . '">Annulla</a></p>';
		Ui::form_close();
		unset( $notify );
	}
}
