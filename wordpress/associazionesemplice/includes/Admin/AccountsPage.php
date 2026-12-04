<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Labels;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;

defined( 'ABSPATH' ) || exit;

final class AccountsPage {

	private static function card( array $a, string $back, string $today ): void {
		$closed = null !== $a['closed_at'];
		echo '<div class="asem-card"><h2>' . esc_html( $a['name'] ) . ( $closed ? ' <span class="description">(chiuso)</span>' : '' ) . '</h2>'
			. '<p class="description">' . esc_html( Labels::account_types()[ $a['type'] ] ?? $a['type'] ) . '</p>';
		echo '<p class="asem-big">' . Ui::money( $a['balance'] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

		if ( ! $closed ) {
			echo '<details><summary>Verifica saldo</summary>';
			Ui::form_open( 'asem_cash_count', $back );
			echo Ui::hidden( 'account_id', $a['id'] ) . Ui::hidden( 'date', $today ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<p>Saldo reale (contanti contati o estratto conto): <input type="text" name="counted" inputmode="decimal" required> €</p>';
			echo '<p><label><input type="checkbox" name="adjust" value="1"> Registra una rettifica per riallineare il saldo</label></p>';
			echo '<button class="button">Verifica</button>';
			Ui::form_close();
			echo '</details>';
		}

		echo '<details><summary>Modifica</summary>';
		Ui::form_open( 'asem_update_account', $back );
		echo Ui::hidden( 'id', $a['id'] ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<table class="form-table"><tbody>'
			. '<tr><th>Nome</th><td><input type="text" name="name" class="regular-text" required value="' . esc_attr( $a['name'] ) . '"></td></tr>'
			. '<tr><th>Tipo</th><td><select name="type">' . Ui::options( Labels::account_types(), $a['type'] ) . '</select></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><th>Saldo di partenza</th><td><input type="text" name="opening" inputmode="decimal" value="' . esc_attr( Money::plain( (int) $a['opening_cents'] ) ) . '"> €<p class="description">È il saldo da cui parte il conto, prima dei movimenti registrati: il saldo attuale si ricalcola.</p></td></tr>'
			. '<tr><th>Commissione di incasso</th><td>fisso <input type="text" name="fee_fixed" size="5" inputmode="decimal" placeholder="0,10" value="' . esc_attr( (int) $a['fee_fixed_cents'] > 0 ? Money::plain( (int) $a['fee_fixed_cents'] ) : '' ) . '"> € '
			. '+ <input type="text" name="fee_pct" size="4" inputmode="decimal" placeholder="1,5" value="' . esc_attr( (int) $a['fee_bp'] > 0 ? rtrim( rtrim( number_format( (int) $a['fee_bp'] / 100, 2, ',', '' ), '0' ), ',' ) : '' ) . '"> % su ogni incasso'
			. '<p class="description">Per un POS o un conto che trattiene una commissione. A ogni incasso su questo conto la commissione entra da sola in prima nota come spesa. Gli incassi online hanno le loro commissioni in «Pagamenti online». Vuoto = nessuna commissione.</p></td></tr>'
			. '</tbody></table>';
		submit_button( 'Salva', 'secondary', 'submit', false );
		Ui::form_close();
		echo '</details>';

		if ( $closed ) {
			Ui::form_open( 'asem_reopen_account', $back );
			echo Ui::hidden( 'id', $a['id'] ) . '<button class="button">Riapri il conto</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_close();
		} else {
			Ui::form_open( 'asem_close_account', $back );
			echo Ui::hidden( 'id', $a['id'] ) . '<button class="button-link" onclick="return confirm(\'Chiudere il conto? Non accetterà più movimenti (si può riaprire).\')">Chiudi il conto</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_close();
		}
		echo '</div>';
	}

	/** Gli ultimi movimenti del fondo: importo in euro e, se il fondo ne ha, la colonna della moneta interna. */
	private static function fund_entries( array $f ): void {
		if ( ! method_exists( Plugin::funds(), 'entries' ) ) {
			return;
		}
		$rows = Plugin::funds()->entries( (int) $f['id'], 30 );
		if ( ! $rows ) {
			return;
		}
		$with_coins = false;
		foreach ( $rows as $r ) {
			$with_coins = $with_coins || (int) ( $r['coins'] ?? 0 ) > 0;
		}
		$kinds = array( 'share' => 'Accantonato', 'release' => 'Liberato', 'payout' => 'Liquidato' );
		echo '<details><summary>Movimenti</summary><table class="widefat striped"><thead><tr><th>Data</th><th>Movimento</th><th>Importo</th>' . ( $with_coins ? '<th>' . esc_html( \AssociazioneSemplice\CoinName::plural() ) . '</th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$sign = 'share' === $r['kind'] ? '' : '− ';
			$c    = (int) ( $r['coins'] ?? 0 );
			echo '<tr' . ( ! empty( $r['voided'] ) ? ' class="asem-muted"' : '' ) . '><td>' . esc_html( Ui::date( (string) $r['entry_date'] ) ) . '</td><td>' . esc_html( ( $kinds[ $r['kind'] ] ?? $r['kind'] ) . ( '' !== (string) $r['note'] ? ': ' . $r['note'] : '' ) . ( ! empty( $r['voided'] ) ? ' (incasso annullato)' : '' ) ) . '</td>'
				. '<td>' . ( (int) $r['cents'] ? esc_html( $sign . Money::format( (int) $r['cents'] ) ) : '' ) . '</td>' . ( $with_coins ? '<td>' . ( $c ? esc_html( $sign . $c ) : '' ) . '</td>' : '' ) . '</tr>';
		}
		echo '</tbody></table></details>';
	}

	/** @var array|null fondi per anno fiscale, letti una volta per pagina */
	private static $annual = null;

	/** Il fondo nell'anno fiscale in corso (saldo dall'anno prima, accantonato, uscito), oppure null. */
	private static function fund_year( int $fund_id ): ?array {
		if ( ! method_exists( Plugin::funds(), 'annual' ) ) {
			return null;
		}
		if ( null === self::$annual ) {
			self::$annual = Plugin::funds()->annual()['per_fund'];
		}
		return self::$annual[ $fund_id ][ \AssociazioneSemplice\FiscalYears::current() ] ?? null;
	}

	private static function fund_card( array $f, string $back, string $today ): void {
		$accounts = array();
		foreach ( Plugin::ledger()->accounts() as $a ) {
			$accounts[ $a['id'] ] = $a['name'];
		}
		$coins = (int) ( $f['coins'] ?? 0 );
		$coin  = \AssociazioneSemplice\CoinName::class;
		echo '<div class="asem-card"><h2>' . esc_html( $f['name'] ) . '</h2><p class="asem-big">' . Ui::money( $f['balance'] ) . ( $coins ? ' <span class="description">· ' . esc_html( $coin::n( $coins ) ) . '</span>' : '' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		$yr = self::fund_year( (int) $f['id'] );
		if ( $yr && 0 !== $yr['opening'] ) { // il fondo vive nel suo anno fiscale: si vede il saldo arrivato dall'anno prima (regola del titolare, 4/12/2026)
			echo '<p class="description">' . esc_html( \AssociazioneSemplice\Texts::t( 'Saldo dall\'anno prima {saldo}, accantonato nell\'anno {acc}, rimborsato o liberato nell\'anno {out}.', array( 'saldo' => \AssociazioneSemplice\Money::format( $yr['opening'] ), 'acc' => \AssociazioneSemplice\Money::format( $yr['accrued'] ), 'out' => \AssociazioneSemplice\Money::format( $yr['out'] ) ) ) ) . '</p>';
		}
		if ( $coins ) {
			echo '<p class="description">' . esc_html( 'Quota dei mesi di corso pagati in ' . $coin::plural() . ': non è denaro e non entra nei saldi dei conti né nel rendiconto. Convertila in euro per liquidarla, oppure accreditala al volontario socio.' ) . '</p>';
			echo '<details><summary>' . esc_html( 'Converti ' . $coin::plural() . ' in euro' ) . '</summary><p class="description">Scrivi quanto vale in euro la quota da convertire: entra nel fondo e si liquida come sempre. Restano scritti i due movimenti.</p>';
			Ui::form_open( 'asem_fund_coins_convert', $back );
			echo Ui::hidden( 'id', $f['id'] ) . Ui::hidden( 'date', $today ) . '<p><input type="number" name="coins" min="1" max="' . (int) $coins . '" value="' . (int) $coins . '" style="width:90px" required> ' . esc_html( $coin::plural() ) . ' = <input type="text" name="amount" inputmode="decimal" required placeholder="0,00"> € <button class="button">Converti</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_close();
			echo '</details>';
			if ( ! empty( $f['person_id'] ) ) {
				echo '<details><summary>' . esc_html( 'Accredita ' . $coin::plural() . ' al volontario' ) . '</summary><p class="description">' . esc_html( 'Vanno sul saldo ' . $coin::plural() . ' del volontario, se è socio. Il fondo scende della stessa quantità.' ) . '</p>';
				Ui::form_open( 'asem_fund_coins_credit', $back );
				echo Ui::hidden( 'id', $f['id'] ) . Ui::hidden( 'date', $today ) . '<p><input type="number" name="coins" min="1" max="' . (int) $coins . '" value="' . (int) $coins . '" style="width:90px" required> ' . esc_html( $coin::plural() ) . ' <button class="button">Accredita</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
				Ui::form_close();
				echo '</details>';
			}
		}
		self::fund_entries( $f );
		echo '<details><summary>Accantona una somma</summary><p class="description">Aggiunge soldi al fondo: si sottraggono dalla disponibilità reale.</p>';
		Ui::form_open( 'asem_fund_deposit', $back );
		echo Ui::hidden( 'id', $f['id'] ) . Ui::hidden( 'date', $today ) . '<p><input type="text" name="amount" inputmode="decimal" required placeholder="0,00"> € <button class="button">Accantona</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		Ui::form_close();
		echo '</details>';
		echo '<details><summary>Libera una parte del fondo</summary><p class="description">Restituisce una parte all\'associazione: torna nella disponibilità reale. Non muove contanti né conti.</p>';
		Ui::form_open( 'asem_fund_release', $back );
		echo Ui::hidden( 'id', $f['id'] ) . Ui::hidden( 'date', $today ) . '<p><input type="text" name="amount" inputmode="decimal" required placeholder="0,00"> € <button class="button">Libera</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		Ui::form_close();
		echo '</details>';
		echo '<details><summary>Chiudi il fondo e paga il rimborso</summary><p class="description">Registra in prima nota l\'uscita di ' . esc_html( Money::format( $f['balance'] ) ) . ' (rimborso al volontario) e chiude il fondo.</p>';
		Ui::form_open( 'asem_fund_settle', $back );
		echo Ui::hidden( 'id', $f['id'] ) . Ui::hidden( 'date', $today ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p>Pagato da <select name="account_id">' . Ui::options( $accounts, null ) . '</select></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<button class="button" onclick="return confirm(\'Registrare il rimborso e chiudere il fondo?\')">Chiudi il fondo</button>';
		Ui::form_close();
		echo '</details></div>';
	}

	/** Fondi sotto zero, aperti o chiusi: rimborsi o liberazioni oltre l'accantonato (per esempio dopo l'annullo di un incasso). «Porta a zero» lo sistema a mano. */
	private static function funds_below_zero( string $back ): void {
		if ( ! method_exists( Plugin::funds(), 'bring_to_zero' ) ) {
			return;
		}
		$neg = array_filter(
			Plugin::funds()->all( true ),
			function ( $f ) {
				return (int) $f['balance'] < 0;
			}
		);
		if ( ! $neg ) {
			return;
		}
		echo '<h2>Fondi sotto zero</h2><p class="description">Si è rimborsato o liberato più di quanto resta accantonato, di solito perché dopo il rimborso è stato annullato un incasso. Nel rendiconto la parte in più conta già come uscita dell\'anno della quota venuta meno, cioè dell\'anno in cui il referente ha lavorato («Rimborsi pagati oltre l\'accantonato»). Con «Porta a zero» la differenza diventa un accantonamento di quelle stesse date e il fondo torna a zero: l\'anno della spesa non cambia. Se quell\'anno è chiuso, va nel primo anno aperto come rettifica di anni precedenti.</p><div class="asem-grid">';
		foreach ( $neg as $f ) {
			echo '<div class="asem-card"><h2>' . esc_html( $f['name'] ) . ( null !== $f['closed_at'] ? ' <span class="description">(chiuso)</span>' : '' ) . '</h2><p class="asem-big">' . Ui::money( (int) $f['balance'] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			self::fund_entries( $f );
			Ui::form_open( 'asem_fund_bring_to_zero', $back );
			echo Ui::hidden( 'id', $f['id'] ) . '<p><button class="button" onclick="return confirm(\'Contare la differenza come accantonamento e portare il fondo a zero?\')">Porta a zero</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_close();
			echo '</div>';
		}
		echo '</div>';
	}

	public static function render(): void {
		$back  = Ui::url( 'asem-accounts' );
		$today = current_time( 'Y-m-d' );
		$avail = Plugin::funds()->available();
		Ui::header( 'Conti e cassa' );
		echo '<div class="asem-card"><h2>Disponibilità reale dell\'associazione</h2><p class="asem-big">' . Ui::money( $avail['available'] ) . '</p>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<p class="description">Saldi dei conti ' . esc_html( Money::format( $avail['accounts'] ) ) . ' meno fondi accantonati ' . esc_html( Money::format( $avail['funds'] ) ) . '.</p></div>';
		echo '<p class="description">Il saldo registrato deve coincidere con quello reale: con "Verifica saldo" confronti il contante contato o l\'estratto conto e, se serve, registri una rettifica.</p>';

		$open   = array();
		$closed = array();
		foreach ( Plugin::ledger()->balances( null, true ) as $a ) {
			if ( null !== $a['closed_at'] ) {
				$closed[] = $a;
			} else {
				$open[] = $a;
			}
		}
		echo '<h2>Conti</h2><div class="asem-grid">';
		foreach ( $open as $a ) {
			self::card( $a, $back, $today );
		}
		echo '</div>';

		$funds = Plugin::funds()->all();
		echo '<h2>Fondi per i rimborsi</h2><p class="description">Un corso o un evento può destinare una parte di ogni pagamento al rimborso del volontario. Il pagamento resta nel conto in cui è entrato; la parte accantonata sta qui e non fa parte della disponibilità reale finché il fondo non è chiuso o liberato.</p>';
		if ( $funds ) {
			echo '<div class="asem-grid">';
			foreach ( $funds as $f ) {
				self::fund_card( $f, $back, $today );
			}
			echo '</div>';
		} else {
			echo '<p>Nessun fondo aperto. Si creano da soli quando incassi un corso o un evento con una parte per il rimborso (si imposta nella scheda dell\'attività), oppure a mano con "Nuovo fondo" qui sotto.</p>';
		}

		self::funds_below_zero( $back );
		ReportsPage::funds_by_year();
		WatchPage::funds_lists(); // spese documentate non rimborsate e fondi non documentati (Pro Fiscale)

		if ( $closed ) {
			echo '<h2>Conti chiusi</h2><div class="asem-grid">';
			foreach ( $closed as $a ) {
				self::card( $a, $back, $today );
			}
			echo '</div>';
		}

		echo '<div class="asem-card"><h2>Nuovo fondo</h2><p class="description">Per mettere da parte una somma che hai in cassa ma non è tua (una gita, un rimborso, una raccolta…). Si sottrae dalla disponibilità reale finché non lo chiudi.</p>';
		Ui::form_open( 'asem_fund_create', $back );
		echo '<table class="form-table"><tbody><tr><th>Nome</th><td><input type="text" name="name" class="regular-text" required placeholder="es. Rimborso Mario — Gita"></td></tr>'
			. '<tr><th>Somma già accantonata</th><td><input type="text" name="amount" inputmode="decimal" placeholder="0,00"> €</td></tr>'
			. '<tr><th>Da rimborsare a</th><td>' . Ui::person_select( 'person_id', Plugin::people()->search_light(), null, '— nessuno —' ) . '<p class="description">Facoltativo: il volontario o socio che riceverà il rimborso.</p></td></tr></tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput
		submit_button( 'Crea il fondo' );
		Ui::form_close();
		echo '</div>';

		echo '<div class="asem-card"><h2>Nuovo conto</h2>';
		Ui::form_open( 'asem_add_account', $back );
		echo '<table class="form-table"><tbody><tr><th>Nome</th><td><input type="text" name="name" class="regular-text" required placeholder="es. Conto POS"></td></tr>';
		echo '<tr><th>Tipo</th><td><select name="type">' . Ui::options( Labels::account_types(), 'bank' ) . '</select></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<tr><th>Saldo di partenza</th><td><input type="text" name="opening" inputmode="decimal" placeholder="0,00"> €</td></tr></tbody></table>';
		submit_button( 'Aggiungi conto' );
		Ui::form_close();
		echo '</div>';
		Ui::footer();
	}
}
