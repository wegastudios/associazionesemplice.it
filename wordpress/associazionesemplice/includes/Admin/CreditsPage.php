<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\CreditRules;
use AssociazioneSemplice\Credits;
use AssociazioneSemplice\Html;
use AssociazioneSemplice\Labels;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;

defined( 'ABSPATH' ) || exit;

/** Crediti: pacchetti in vendita, vendita in segreteria, rettifiche a mano e ultimi movimenti. Specifica: docs/CREDITI.md. */
final class CreditsPage {

	/** Riga del modulo di un'attività: i crediti previsti per partecipare. Da chiamare solo se la funzione c'è. */
	public static function activity_row( ?int $activity_id ): string {
		$a = $activity_id ? Plugin::activities()->get( $activity_id ) : null;
		return '<tr><th>' . esc_html( \AssociazioneSemplice\CoinName::plural() ) . '</th><td><input type="number" name="credit_price" min="0" max="' . (int) CreditRules::MAX_CREDITS . '" style="width:80px" value="' . ( $a && ! empty( $a['credit_price'] ) ? (int) $a['credit_price'] : '' ) . '"> ' . esc_html( \AssociazioneSemplice\CoinName::plural() )
			. '<p class="description">' . esc_html( 'Vuoto o 0 = non si paga in ' . \AssociazioneSemplice\CoinName::plural() . '. Con un valore l\'attività compare nell\'incasso dal vivo dello staff e l\'importo si compila da solo.' ) . '</p></td></tr>';
	}

	private static function members(): array {
		return array_values(
			array_filter(
				Plugin::people()->search_light(),
				function ( $p ) {
					return \AssociazioneSemplice\MemberType::is_member( $p['type'] );
				}
			)
		);
	}

	/** Il nome della moneta: singolare e plurale, vuoti = AssoCredito. Solo l'amministratore lo cambia. */
	private static function name_card(): void {
		if ( ! current_user_can( \AssociazioneSemplice\Plugin::CAP ) ) {
			return;
		}
		echo '<div class="asem-card"><h2>Nome della moneta</h2>';
		Ui::form_open( 'asem_credit_name', Ui::url( 'asem-credits' ) );
		echo '<p><label>Singolare <input type="text" name="coin_singular" maxlength="' . (int) \AssociazioneSemplice\CoinName::MAX . '" placeholder="' . esc_attr( \AssociazioneSemplice\CoinName::SINGULAR ) . '" value="' . esc_attr( (string) \AssociazioneSemplice\Settings::get( 'coin_singular' ) ) . '"></label> '
			. '<label>Plurale <input type="text" name="coin_plural" maxlength="' . (int) \AssociazioneSemplice\CoinName::MAX . '" placeholder="' . esc_attr( \AssociazioneSemplice\CoinName::PLURAL ) . '" value="' . esc_attr( (string) \AssociazioneSemplice\Settings::get( 'coin_plural' ) ) . '"></label> <button class="button">Salva</button></p>'
			. '<p class="description">Come i soci vedono la moneta in area soci, email, ricevute ed esportazioni (per esempio «Stella» e «Stelle»). Vuoto = ' . esc_html( \AssociazioneSemplice\CoinName::SINGULAR . ' / ' . \AssociazioneSemplice\CoinName::PLURAL ) . '. I saldi non cambiano.</p>';
		Ui::form_close();
		echo '</div>';
	}

	/** Le tre scelte dell'associazione sui corsi e la bozza del regolamento. Le scelte le cambia solo l'amministratore. */
	private static function rules_card(): void {
		$m = \AssociazioneSemplice\CoinName::plural();
		echo '<div class="asem-card" id="asem-coin-rules"><h2>' . esc_html( 'Regole dei corsi in ' . $m ) . '</h2>';
		if ( current_user_can( \AssociazioneSemplice\Plugin::CAP ) ) {
			Ui::form_open( 'asem_credit_rules', Ui::url( 'asem-credits' ) . '#asem-coin-rules' );
			$box = function ( string $key, bool $on, string $label ): string {
				return '<p><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"' . checked( $on, true, false ) . '> ' . esc_html( $label ) . '</label></p>';
			};
			echo $box( 'coin_course_months', \AssociazioneSemplice\CourseCoins::months_on(), 'Il mese di un corso si può pagare in ' . $m ) // phpcs:ignore WordPress.Security.EscapeOutput -- costruito con esc_attr ed esc_html
				. $box( 'coin_refund_in_coins', \AssociazioneSemplice\CourseCoins::refund_in_coins(), 'Lezioni annullate e iscrizioni cancellate restituiscono ' . $m ) // phpcs:ignore WordPress.Security.EscapeOutput
				. $box( 'coin_for_minors', \AssociazioneSemplice\CourseCoins::minors_on(), 'Il genitore può pagare in ' . $m . ' per il figlio minorenne' ) // phpcs:ignore WordPress.Security.EscapeOutput
				. '<p class="description">' . esc_html( 'Spegnere una scelta vale da quel momento: quanto è già stato pagato in ' . $m . ' resta com\'è. Con la restituzione spenta, per una lezione annullata il valore resta a favore in euro (scheda del corso); per un\'iscrizione cancellata la segreteria restituisce gli euro qui sotto.' ) . '</p>';
			$exp = \AssociazioneSemplice\CoinExpiry::on();
			echo '<p><strong>A fine anno sociale</strong><br><label><input type="radio" name="coin_expiry" value="0"' . checked( ! $exp, true, false ) . '> ' . esc_html( 'La moneta resta valida (di partenza)' ) . '</label><br>'
				. '<label><input type="radio" name="coin_expiry" value="1"' . checked( $exp, true, false ) . '> ' . esc_html( 'La moneta non usata scade' ) . '</label></p>'
				. '<p class="description">' . esc_html( 'Vale per i saldi dei soci e per la parte in ' . $m . ' dei fondi degli istruttori. Se scade, il saldo rimasto si azzera il primo giorno del nuovo anno sociale, a partire dalla prossima fine d\'anno: i saldi degli anni passati non scadono. Nel libro della moneta resta la voce «Scaduti» e la segreteria può riattivarli. Un mese prima i soci con un saldo ricevono un\'email, una sola. La parte fiscale e contrattuale è dell\'associazione.' ) . '</p>'
				. '<p><button class="button">Salva le regole</button></p>';
			Ui::form_close();
		}
		echo '<details><summary>' . esc_html( 'Regolamento ' . $m . ' (bozza)' ) . '</summary><p class="description">Un testo di partenza con il nome della moneta e le scelte di adesso: copialo, adattalo e fallo approvare prima di pubblicarlo. Il programma non lo pubblica da solo.</p>'
			. '<p><textarea readonly rows="14" class="large-text" onclick="this.select()">' . esc_textarea( \AssociazioneSemplice\CourseCoins::rules_draft() ) . '</textarea></p></details>';
		echo '</div>';
	}

	/** Scadenza a fine anno sociale: riepilogo e «Riattiva» per i soci e i fondi (solo con la scadenza accesa o con voci da riattivare). */
	private static function expiry_card( string $back ): void {
		$m    = \AssociazioneSemplice\CoinName::plural();
		$sum  = \AssociazioneSemplice\CoinExpiry::summary( \AssociazioneSemplice\Db::today() );
		$rows = \AssociazioneSemplice\CoinExpiry::revivable_all();
		$fund = array();
		foreach ( Plugin::funds()->all( true ) as $f ) {
			foreach ( \AssociazioneSemplice\CoinExpiry::fund_revivable( (int) $f['id'] ) as $e ) {
				$fund[] = $e + array( 'fund_name' => (string) $f['name'] );
			}
		}
		if ( ! $sum && ! $rows && ! $fund ) {
			return;
		}
		echo '<div class="asem-card" id="asem-coin-expiry"><h2>' . esc_html( $m . ' a fine anno sociale' ) . '</h2>';
		if ( $sum ) {
			echo '<p>' . esc_html( 'Scadenza del ' . wp_date( 'd/m/Y', strtotime( $sum['end'] ) ) . ': ' . $sum['people'] . ' soci con un saldo, per un totale di ' . \AssociazioneSemplice\CoinName::n( $sum['coins'] ) . '. L\'email di avviso parte il ' . wp_date( 'd/m/Y', strtotime( $sum['notice'] ) ) . '.' ) . '</p>';
		}
		$form = function ( string $action, array $e, string $who ) use ( $back ): void {
			echo '<li>' . esc_html( $who . ' — ' . ( $e['label'] ?? $e['note'] ) . ': −' . \AssociazioneSemplice\CoinName::n( (int) $e['left'] ) ) . ' ';
			Ui::form_open( $action, $back . '#asem-coin-expiry', false, 'asem-inline' );
			echo wp_kses( Ui::hidden( 'id', (int) $e['id'] ) . ' <label>Quanti riattivare <input type="number" name="qty" min="1" max="' . (int) $e['left'] . '" value="' . (int) $e['left'] . '" style="width:80px"></label> <label>Motivo <input type="text" name="reason" required maxlength="120"></label> <button class="button button-small">Riattiva</button>', Html::allowed() );
			Ui::form_close();
			echo '</li>';
		};
		if ( $rows || $fund ) {
			echo '<ul>';
			foreach ( $rows as $e ) {
				$form( 'asem_coin_revive', $e, trim( $e['last_name'] . ' ' . $e['first_name'] ) );
			}
			foreach ( $fund as $e ) {
				$e['left'] = (int) $e['coins'];
				$form( 'asem_coin_revive_fund', $e, (string) $e['fund_name'] );
			}
			echo '</ul><p class="description">' . esc_html( 'Riattivare rimette la moneta nel saldo come nuova, senza un incasso e senza movimenti in prima nota. Si può fare una volta sola per ogni scadenza, per tutto o per una parte.' ) . '</p>';
		}
		echo '</div>';
	}

	/** Mesi pagati in moneta da restituire in euro (restituzione in moneta spenta): la segreteria registra l'uscita. */
	private static function eur_card( string $back ): void {
		$rows = \AssociazioneSemplice\CourseCoins::pending_eur();
		if ( ! $rows ) {
			return;
		}
		$accts = array();
		foreach ( Plugin::ledger()->accounts() as $ac ) {
			$accts[ (int) $ac['id'] ] = $ac['name'];
		}
		$collect = \AssociazioneSemplice\Employees::can( \AssociazioneSemplice\EmployeeRules::COLLECT );
		echo '<div class="asem-card" id="asem-coin-eur"><h2>Da restituire in euro</h2><p class="description">' . esc_html( 'Mesi di corso pagati in ' . \AssociazioneSemplice\CoinName::plural() . ' e poi cancellati, con la restituzione in moneta spenta: la restituzione entra in prima nota sul conto e alla data scelti.' ) . '</p><ul>';
		foreach ( $rows as $r ) {
			echo '<li>' . esc_html( $r['activity_name'] . ' · ' . Ui::month( (string) $r['month'] ) . ' · ' . trim( (string) $r['first_name'] . ' ' . (string) $r['last_name'] ) . ( (int) $r['payer_id'] !== (int) $r['person_id'] ? ' (pagato da ' . trim( (string) $r['payer_first'] . ' ' . (string) $r['payer_last'] ) . ')' : '' ) . ' · ' . Money::format( \AssociazioneSemplice\CourseCoins::eur_pending( $r ) ) ) . ' ';
			if ( $collect && $accts ) {
				Ui::form_open( 'asem_course_coins_eur', $back . '#asem-coin-eur', false, 'asem-inline' );
				echo wp_kses( Ui::hidden( 'id', (int) $r['id'] ) . ' da <select name="account_id">' . Ui::options( $accts ) . '</select> il <input type="date" name="refund_date" value="' . esc_attr( \AssociazioneSemplice\Db::today() ) . '"> <button class="button button-small" data-confirm="Registrare la restituzione in prima nota?">Restituisci</button>', Html::allowed() );
				Ui::form_close();
			}
			echo '</li>';
		}
		echo '</ul></div>';
	}

	public static function render(): void {
		Ui::header( \AssociazioneSemplice\CoinName::plural() );
		$back  = Ui::url( 'asem-credits' );
		$packs = Credits::packs();
		echo '<p class="description">' . esc_html( 'Il socio compra pacchetti di ' . \AssociazioneSemplice\CoinName::plural() . ' e li spende nelle risorse e nelle attività che li accettano, anche dal vivo con un QR. In circolazione: ' ) . '<strong>' . esc_html( \AssociazioneSemplice\CoinName::n( (int) Credits::outstanding() ) ) . '</strong>. '
			. 'Quando vendi un pacchetto l\'incasso entra in prima nota; quando il socio li spende la prima nota non cambia.</p>';
		self::name_card();
		self::rules_card();
		self::expiry_card( $back );
		self::eur_card( $back );

		echo '<div class="asem-card"><h2>Pacchetti in vendita</h2>';
		if ( ! current_user_can( \AssociazioneSemplice\Plugin::CAP ) ) { // il listino lo cambia solo l'amministratore
			echo '<p class="description">Il listino dei pacchetti lo modifica un amministratore.</p></div>';
			$packs_form = false;
		} else {
			$packs_form = true;
		}
		if ( $packs_form ) {
		Ui::form_open( 'asem_credit_packs', $back );
		echo '<p><textarea name="packs" rows="5" cols="30" placeholder="10 = 10,00&#10;50 = 45,00">' . esc_textarea( CreditRules::packs_text( $packs ) ) . '</textarea></p>'
			. '<p class="description">Una riga per pacchetto: quantità = prezzo in euro (al massimo 12). Il socio li compra online dalla sua area; in segreteria si vendono qui sotto.</p>';
		if ( \AssociazioneSemplice\Fiscal::vat_applies() ) { // solo con la gestione dell'IVA accesa
			$vr = Credits::vat_rate();
			$vo = array( 'none' => 'Senza IVA (di partenza)' );
			foreach ( \AssociazioneSemplice\Fiscal::rate_options() as $k => $l ) {
				if ( 'none' !== $k ) {
					$vo[ $k ] = 'Con IVA, aliquota ' . $l;
				}
			}
			echo '<p><label><strong>IVA dei pacchetti</strong> <select name="packs_vat">' . Ui::options( $vo, null === $vr ? 'none' : (string) $vr ) . '</select></label></p>' // phpcs:ignore WordPress.Security.EscapeOutput -- opzioni di Ui già protette
				. '<p class="description">L\'acquisto dei pacchetti è un\'entrata nel momento in cui il socio paga. Con o senza IVA lo decide l\'associazione, secondo come usa la moneta: la parte fiscale e contrattuale è dell\'associazione. Di partenza i pacchetti sono senza IVA, anche se l\'associazione ha la partita IVA.</p>';
		}
		echo '<p><button class="button button-primary">Salva i pacchetti</button></p>';
		Ui::form_close();
		echo '</div>';
		}

		$accounts = array();
		foreach ( Plugin::ledger()->accounts() as $a ) {
			$accounts[ $a['id'] ] = $a['name'];
		}
		if ( $packs && $accounts ) {
			$map = array();
			foreach ( $packs as $p ) {
				$map[ $p['credits'] ] = $p['credits'] . ' ' . ( 1 === (int) $p['credits'] ? \AssociazioneSemplice\CoinName::singular() : \AssociazioneSemplice\CoinName::plural() ) . ' — ' . Money::format( (int) $p['price_cents'] );
			}
			echo '<div class="asem-card"><h2>Vendi un pacchetto in segreteria</h2>';
			Ui::form_open( 'asem_credit_sell', $back );
			echo '<p>' . Ui::person_select( 'person_id', self::members(), null, '— socio —', 'asem-credit-sell' ) // phpcs:ignore WordPress.Security.EscapeOutput
				. ' <select name="credits">' . Ui::options( $map ) . '</select> <select name="method">' . Ui::options( Labels::methods(), 'cash' ) . '</select> <select name="account_id">' . Ui::options( $accounts ) . '</select> '
				. '<button class="button button-primary">Vendi</button></p><p class="description">L\'incasso entra in prima nota come «Altra entrata» e il socio li riceve subito.</p>';
			Ui::form_close();
			echo '</div>';
		}

		echo '<div class="asem-card"><h2>Rettifica a mano</h2>';
		Ui::form_open( 'asem_credit_adjust', $back );
		echo '<p>' . Ui::person_select( 'person_id', self::members(), null, '— socio —', 'asem-credit-adj' ) // phpcs:ignore WordPress.Security.EscapeOutput
			. ' <input type="number" name="delta" style="width:90px" placeholder="± quantità"> <input type="text" name="note" class="regular-text" maxlength="190" placeholder="Motivo (obbligatorio)"> <button class="button">Applica</button></p>'
			. '<p class="description">Per regali, errori o rimborsi: si aggiunge o si toglie una quantità con il motivo, che resta nei movimenti. Il saldo non scende sotto zero.</p>';
		Ui::form_close();
		echo '</div>';

		echo '<div class="asem-card"><h2>Ultimi movimenti</h2>';
		$rows = Credits::recent( 40 );
		if ( ! $rows ) {
			echo '<p class="description">Nessun movimento.</p>';
		} else {
			$kinds = array( 'buy' => 'Acquisto', 'spend' => 'Spesa', 'refund' => 'Rimborso', 'adjust' => 'Rettifica' );
			echo '<table class="widefat striped"><thead><tr><th>Data</th><th>Socio</th><th>Tipo</th><th>' . esc_html( \AssociazioneSemplice\CoinName::plural() ) . '</th><th>Note</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				echo '<tr><td>' . esc_html( Ui::date( substr( (string) $r['created_at'], 0, 10 ) ) ) . '</td><td>' . esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ) . '</td><td>' . esc_html( $kinds[ $r['kind'] ] ?? $r['kind'] )
					. '</td><td><strong>' . ( (int) $r['delta'] > 0 ? '+' : '' ) . (int) $r['delta'] . '</strong></td><td>' . esc_html( (string) $r['label'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
		Ui::footer();
	}
}
