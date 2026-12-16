<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\AssetRegister;
use AssociazioneSemplice\ChartOfAccounts;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\DoubleEntry;
use AssociazioneSemplice\DoubleEntryBook;
use AssociazioneSemplice\DoubleEntryRules;
use AssociazioneSemplice\FinancialStatements;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Partita doppia: le schede di assestamento, beni e ammortamenti, stato patrimoniale e rendiconto gestionale, e la partenza. */
final class DoubleEntryForms {

	const FREE_LINES  = 6;
	const START_LINES = 5;

	private static function back( string $tab, int $year ): string {
		return Ui::url( 'asem-double-entry', array( 'tab' => $tab, 'year' => $year ) );
	}

	/** <option> dei conti, di una natura o tutti quelli passati. */
	private static function account_options( array $names, string $selected = '', ?string $nature = null ): string {
		$html = '';
		foreach ( $names as $code => $name ) {
			$code = (string) $code;
			if ( null === $nature || ChartOfAccounts::nature( $code ) === $nature ) {
				$html .= '<option value="' . esc_attr( $code ) . '"' . selected( $code, $selected, false ) . '>' . esc_html( $code . ' · ' . $name ) . '</option>';
			}
		}
		return $html;
	}

	private static function closed_notice( int $year ): bool {
		$last = FiscalYears::last_closed();
		if ( null === $last || $last < $year ) {
			return false;
		}
		echo '<p><strong>' . esc_html( Texts::t( 'Anno chiuso: si legge soltanto.' ) ) . '</strong></p>';
		return true;
	}

	private static function th( array $labels, array $right = array() ): void {
		echo '<thead><tr>';
		foreach ( $labels as $i => $l ) {
			echo '<th' . ( in_array( $i, $right, true ) ? ' style="text-align:right"' : '' ) . '>' . esc_html( $l ) . '</th>';
		}
		echo '</tr></thead>';
	}

	private static function money( int $cents ): string {
		return '<td style="text-align:right">' . esc_html( Money::format( $cents ) ) . '</td>';
	}

	/** Righe in dare e in avere da compilare. @param array[] $lines */
	private static function line_inputs( array $names, array $lines, int $blank ): void {
		echo '<div style="overflow-x:auto"><table class="widefat">';
		self::th( array( Texts::t( 'Conto' ), Texts::t( 'Dare' ), Texts::t( 'Avere' ), Texts::t( 'Dettaglio' ) ) );
		echo '<tbody>';
		$total = count( $lines ) + $blank;
		for ( $i = 0; $i < $total; $i++ ) {
			$l = $lines[ $i ] ?? array( 'code' => '', 'debit' => 0, 'credit' => 0, 'detail' => '' );
			$n = 'lines[' . $i . ']';
			echo '<tr><td><select name="' . esc_attr( $n ) . '[code]" aria-label="' . esc_attr( Texts::t( 'Conto' ) ) . '" style="max-width:24em"><option value="">' . esc_html( Texts::t( '— scegli —' ) ) . '</option>' . self::account_options( $names, (string) $l['code'] ) . '</select></td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				. '<td><input type="text" inputmode="decimal" size="10" name="' . esc_attr( $n ) . '[debit]" aria-label="' . esc_attr( Texts::t( 'Dare' ) ) . '" value="' . esc_attr( $l['debit'] ? Money::plain( (int) $l['debit'] ) : '' ) . '"></td>'
				. '<td><input type="text" inputmode="decimal" size="10" name="' . esc_attr( $n ) . '[credit]" aria-label="' . esc_attr( Texts::t( 'Avere' ) ) . '" value="' . esc_attr( $l['credit'] ? Money::plain( (int) $l['credit'] ) : '' ) . '"></td>'
				. '<td><input type="text" maxlength="120" name="' . esc_attr( $n ) . '[detail]" aria-label="' . esc_attr( Texts::t( 'Dettaglio' ) ) . '" value="' . esc_attr( (string) $l['detail'] ) . '"></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	// ---------- Assestamento ----------

	public static function entries( int $year ): void {
		$closed = self::closed_notice( $year );
		$names  = DoubleEntry::names();
		$back   = self::back( 'assestamento', $year );
		$end    = FiscalYears::range( $year )[1];
		echo '<p class="description">' . esc_html( Texts::t( 'Scritture che non muovono denaro: ratei, risconti, fatture da ricevere o da emettere, delibere dell\'assemblea. Quelle di assestamento si stornano da sole il primo giorno dell\'anno dopo.' ) ) . '</p>';
		echo '<h2>' . esc_html( Texts::t( 'Scritture registrate' ) ) . '</h2><div style="overflow-x:auto"><table class="widefat striped">';
		self::th( array( Texts::t( 'Data' ), Texts::t( 'Scrittura' ), Texts::t( 'Righe' ), '' ) );
		echo '<tbody>';
		$list = DoubleEntryBook::entries( $year );
		if ( ! $list ) {
			echo '<tr><td colspan="4">' . esc_html( Texts::t( 'Nessuna scrittura nell\'anno.' ) ) . '</td></tr>';
		}
		foreach ( $list as $e ) {
			echo '<tr><td>' . esc_html( mysql2date( 'd/m/Y', $e['date'] ) ) . '</td><td>' . esc_html( $e['description'] ) . '<br><span class="description">' . esc_html( DoubleEntryBook::template_label( $e['template'] ) . ( ! empty( $e['reverse'] ) ? ' · ' . Texts::t( 'si storna l\'anno dopo' ) : '' ) ) . '</span></td><td>';
			foreach ( $e['lines'] as $l ) {
				$detail = DoubleEntry::detail( $l );
				echo esc_html( ( $l['debit'] ? Texts::t( 'Dare' ) : Texts::t( 'Avere' ) ) . ' ' . $l['code'] . ' · ' . ( $names[ $l['code'] ] ?? $l['code'] ) . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . ': ' . Money::format( (int) ( $l['debit'] ?: $l['credit'] ) ) ) . '<br>';
			}
			echo '</td><td>';
			if ( '' !== $e['voided'] ) {
				echo esc_html( Texts::t( 'annullata' ) );
			} elseif ( ! $closed ) {
				Ui::form_open( 'asem_double_entry_void', $back, false, 'asem-inline' );
				echo Ui::hidden( 'year', $year ) . Ui::hidden( 'id', $e['id'] ) . '<button class="button-link-delete" data-confirm="' . esc_attr( Texts::t( 'Annullare questa scrittura?' ) ) . '">' . esc_html( Texts::t( 'annulla' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		self::dues( $year, $closed, $names, $back );
		if ( $closed ) {
			return;
		}

		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Risconti proposti' ) ) . '</h2>';
		$props = DoubleEntryBook::proposals( $year );
		if ( ! $props ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Nessun movimento dell\'anno ha il mese di competenza nell\'anno dopo.' ) ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html( Texts::t( 'Movimenti di quest\'anno con il mese di competenza nell\'anno dopo: scegli quelli da registrare all\'ultimo giorno dell\'anno.' ) ) . '</p>';
			Ui::form_open( 'asem_double_entry_adjust', $back );
			echo Ui::hidden( 'year', $year ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			foreach ( $props as $p ) {
				echo '<p><label><input type="checkbox" name="keys[]" value="' . esc_attr( $p['key'] ) . '"' . ( $p['done'] ? ' disabled' : ' checked' ) . '> ' . esc_html( $p['description'] . ' · ' . Money::format( $p['cents'] ) . ( $p['done'] ? ' · ' . Texts::t( 'già registrato' ) : '' ) ) . '</label></p>';
			}
			echo '<p><button class="button button-primary">' . esc_html( Texts::t( 'Registra i risconti scelti' ) ) . '</button></p>';
			Ui::form_close();
		}
		echo '</div>';

		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Nuova scrittura da modello' ) ) . '</h2>';
		Ui::form_open( 'asem_double_entry_entry', $back );
		echo Ui::hidden( 'year', $year ) . '<p><label>' . esc_html( Texts::t( 'Modello' ) ) . ' <select name="template" required>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		foreach ( DoubleEntryRules::TEMPLATES as $k => $t ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( Texts::t( $t[0] ) . ' (' . ( ChartOfAccounts::COST === $t[4] ? Texts::t( 'costo' ) : Texts::t( 'ricavo' ) ) . ')' ) . '</option>';
		}
		echo '</select></label></p><ul class="description">';
		foreach ( DoubleEntryRules::TEMPLATES as $t ) {
			echo '<li><strong>' . esc_html( Texts::t( $t[0] ) ) . '</strong>: ' . esc_html( Texts::t( $t[1] ) ) . '</li>';
		}
		echo '</ul><p><label>' . esc_html( Texts::t( 'Costo o ricavo' ) ) . ' <select name="code" required style="max-width:min(100%,30em)"><option value="">' . esc_html( Texts::t( '— scegli —' ) ) . '</option><optgroup label="' . esc_attr( Texts::t( 'Costi' ) ) . '">' . self::account_options( $names, '', ChartOfAccounts::COST ) . '</optgroup><optgroup label="' . esc_attr( Texts::t( 'Ricavi' ) ) . '">' . self::account_options( $names, '', ChartOfAccounts::REVENUE ) . '</optgroup></select></label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		echo '<p><label>' . esc_html( Texts::t( 'Importo €' ) ) . ' <input type="text" inputmode="decimal" name="amount" size="10" required></label> <label>' . esc_html( Texts::t( 'Data' ) ) . ' <input type="date" name="date" value="' . esc_attr( $end ) . '" required></label> <label>' . esc_html( Texts::t( 'Descrizione' ) ) . ' <input type="text" name="description" maxlength="200" class="regular-text"></label></p><p><button class="button button-primary">' . esc_html( Texts::t( 'Registra la scrittura' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';

		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Scrittura libera' ) ) . '</h2><p class="description">' . esc_html( Texts::t( 'Per esempio la delibera che destina l\'avanzo dell\'anno prima. Dare e avere devono coincidere.' ) ) . '</p>';
		Ui::form_open( 'asem_double_entry_entry', $back );
		echo Ui::hidden( 'year', $year ) . Ui::hidden( 'template', DoubleEntryRules::FREE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		echo '<p><label>' . esc_html( Texts::t( 'Data' ) ) . ' <input type="date" name="date" value="' . esc_attr( $end ) . '" required></label> <label>' . esc_html( Texts::t( 'Descrizione' ) ) . ' <input type="text" name="description" maxlength="200" class="regular-text" required></label></p>';
		self::line_inputs( $names, array(), self::FREE_LINES );
		echo '<p><label><input type="checkbox" name="reverse" value="1"> ' . esc_html( Texts::t( 'Stornala il primo giorno dell\'anno dopo' ) ) . '</label></p><p><button class="button button-primary">' . esc_html( Texts::t( 'Registra la scrittura' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';
	}

	/** Quote dei soci ancora da incassare. */
	private static function dues( int $year, bool $closed, array $names, string $back ): void {
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Quote dei soci da incassare ({anno})', array( 'anno' => DoubleEntryBook::dues_label( $year ) ) ) ) . '</h2>';
		echo '<p class="description">' . esc_html( Texts::t( 'Soci con almeno una presenza nell\'anno e senza la tessera di quell\'anno. Il credito si chiude da solo quando pagano; se vengono sospesi perché non rinnovano diventa una perdita.' ) ) . '</p>';
		$rows = DoubleEntryBook::dues_rows( $year );
		if ( $rows ) {
			echo '<table class="widefat striped">';
			self::th( array( Texts::t( 'Socio' ), Texts::t( 'Quota' ), Texts::t( 'Stato' ) ), array( 1 ) );
			echo '<tbody>';
			foreach ( $rows as $r ) {
				$state = $r['paid'] >= $r['cents'] ? Texts::t( 'incassata' ) : ( $r['lost'] ? Texts::t( 'chiusa come perdita' ) : ( $r['paid'] ? Texts::t( 'incassata in parte' ) : Texts::t( 'da incassare' ) ) );
				echo '<tr><td>' . esc_html( $r['name'] ) . '</td>' . self::money( $r['cents'] ) . '<td>' . esc_html( $state ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			}
			echo '</tbody></table>';
		}
		$list = $closed ? array() : DoubleEntryBook::dues_candidates( $year );
		if ( ! $list ) {
			echo $closed ? '' : '<p>' . esc_html( Texts::t( 'Nessun socio da aggiungere.' ) ) . '</p>';
			echo '</div>';
			return;
		}
		Ui::form_open( 'asem_double_entry_dues', $back );
		echo Ui::hidden( 'year', $year ) . '<p><label>' . esc_html( Texts::t( 'Conto del ricavo' ) ) . ' <select name="code" style="max-width:min(100%,30em)">' . self::account_options( $names, ChartOfAccounts::default_for( 'membership', true ), ChartOfAccounts::REVENUE ) . '</select></label></p><table class="widefat striped">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		self::th( array( '', Texts::t( 'Socio' ), Texts::t( 'Quota da incassare €' ) ) );
		echo '<tbody>';
		foreach ( $list as $c ) {
			echo '<tr><td><input type="checkbox" name="pick[]" value="' . (int) $c['id'] . '" aria-label="' . esc_attr( $c['name'] ) . '"></td><td>' . esc_html( $c['name'] ) . '</td><td><input type="text" inputmode="decimal" size="8" name="cents[' . (int) $c['id'] . ']" aria-label="' . esc_attr( Texts::t( 'Quota da incassare €' ) ) . '" value="' . esc_attr( $c['cents'] > 0 ? Money::plain( $c['cents'] ) : '' ) . '"></td></tr>';
		}
		echo '</tbody></table><p><button class="button button-primary">' . esc_html( Texts::t( 'Registra le quote scelte' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';
	}

	// ---------- Beni e ammortamenti ----------

	public static function assets( int $year, bool $admin ): void {
		$closed = self::closed_notice( $year );
		$back   = self::back( 'beni', $year );
		echo '<p><a class="button" href="' . esc_url( DoubleEntryPage::csv_url( $year, 'beni' ) ) . '">' . esc_html( Texts::t( 'Scarica il registro dei beni (CSV)' ) ) . '</a></p><div style="overflow-x:auto"><table class="widefat striped">';
		self::th( array( Texts::t( 'Bene' ), Texts::t( 'Acquisto' ), Texts::t( 'Costo' ), Texts::t( 'Aliquota' ), Texts::t( 'Quota dell\'anno' ), Texts::t( 'Fondo' ), Texts::t( 'Residuo' ), '' ), array( 2, 4, 5, 6 ) );
		echo '<tbody>';
		$list = AssetRegister::register( $year );
		if ( ! $list ) {
			echo '<tr><td colspan="8">' . esc_html( Texts::t( 'Nessun bene nel registro.' ) ) . '</td></tr>';
		}
		foreach ( $list as $a ) {
			$origin = $a['donated'] ? Texts::t( 'ricevuto in dono' ) : ( $a['tx_id'] ? Texts::t( 'dalla prima nota' ) : Texts::t( 'di prima' ) );
			echo '<tr><td>' . esc_html( $a['name'] ) . '<br><span class="description">' . esc_html( Texts::t( DoubleEntryRules::ASSET_KINDS[ $a['kind'] ][0] ?? $a['kind'] ) . ' · ' . $origin ) . '</span></td><td>' . esc_html( mysql2date( 'd/m/Y', $a['acquired_on'] ) ) . ( '' !== $a['disposed_on'] ? '<br>' . esc_html( Texts::t( 'dismesso il {data}', array( 'data' => mysql2date( 'd/m/Y', $a['disposed_on'] ) ) ) ) : '' ) . '</td>' . self::money( (int) $a['cost'] ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				. '<td>' . esc_html( self::percent( (int) $a['rate_bp'] ) . ( DoubleEntryRules::DECLINING === $a['method'] ? ' ' . Texts::t( 'sul residuo' ) : '' ) . ( $a['half'] ? ' · ' . Texts::t( 'metà il primo anno' ) : '' ) ) . '</td>' . self::money( $a['quota'] ) . self::money( $a['fund'] ) . self::money( $a['residual'] ) . '<td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
			if ( ! $closed ) {
				Ui::form_open( 'asem_double_entry_asset_dispose', $back, false, 'asem-inline' );
				echo Ui::hidden( 'id', $a['id'] ) . Ui::hidden( 'year', $year ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				if ( '' === $a['disposed_on'] ) {
					echo '<input type="date" name="date" required max="' . esc_attr( Db::today() ) . '" aria-label="' . esc_attr( Texts::t( 'Data della dismissione' ) ) . '"> <button class="button">' . esc_html( Texts::t( 'Dismetti' ) ) . '</button>';
				} else {
					echo '<button class="button">' . esc_html( Texts::t( 'Togli la dismissione' ) ) . '</button>';
				}
				Ui::form_close();
				Ui::form_open( 'asem_double_entry_asset_remove', $back, false, 'asem-inline' );
				echo Ui::hidden( 'id', $a['id'] ) . Ui::hidden( 'year', $year ) . ' <button class="button-link-delete" data-confirm="' . esc_attr( Texts::t( 'Togliere questo bene dal registro? Si usa solo per un bene scritto per sbaglio.' ) ) . '">' . esc_html( Texts::t( 'togli' ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
				Ui::form_close();
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( ! $closed ) {
			self::asset_form( $year, $back );
		}
		if ( $admin ) {
			echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Regole dei beni' ) ) . '</h2>';
			Ui::form_open( 'asem_double_entry_assets_rules', $back );
			echo '<p><label>' . esc_html( Texts::t( 'Fino a questo costo il bene va a costo dell\'anno, non nel registro: €' ) ) . ' <input type="text" inputmode="decimal" size="8" name="small" value="' . esc_attr( Money::plain( AssetRegister::small_threshold() ) ) . '"></label></p><p><label><input type="checkbox" name="quota" value="1"' . checked( DoubleEntryBook::data()['quota'], true, false ) . '> ' . esc_html( Texts::t( 'Nell\'anno della dismissione conta la quota fino a quel giorno' ) ) . '</label></p><p><button class="button">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
			Ui::form_close();
			echo '</div>';
		}
	}

	private static function asset_form( int $year, string $back ): void {
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Nuovo bene' ) ) . '</h2>';
		Ui::form_open( 'asem_double_entry_asset_add', $back );
		echo Ui::hidden( 'year', $year ) . '<p><label>' . esc_html( Texts::t( 'Nome' ) ) . ' <input type="text" name="name" maxlength="120" required class="regular-text"></label> <label>' . esc_html( Texts::t( 'Tipo' ) ) . ' <select name="kind">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		foreach ( DoubleEntryRules::ASSET_KINDS as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( Texts::t( $v[0] ) . ' (' . self::percent( $v[2] ) . ')' ) . '</option>';
		}
		echo '</select></label></p><p><label>' . esc_html( Texts::t( 'Aliquota % (vuota = quella del tipo)' ) ) . ' <input type="text" inputmode="decimal" name="rate" size="6"></label> <label>' . esc_html( Texts::t( 'Piano' ) ) . ' <select name="method"><option value="straight">' . esc_html( Texts::t( 'quote costanti' ) ) . '</option><option value="declining">' . esc_html( Texts::t( 'quote decrescenti sul residuo' ) ) . '</option></select></label> <label><input type="checkbox" name="half" value="1" checked> ' . esc_html( Texts::t( 'metà il primo anno' ) ) . '</label></p>';
		echo '<p><label>' . esc_html( Texts::t( 'Conto degli ammortamenti' ) ) . ' <select name="cost_code" style="max-width:min(100%,30em)">' . self::account_options( DoubleEntry::names(), DoubleEntryRules::DEPRECIATION, ChartOfAccounts::COST ) . '</select></label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper
		echo '<p><label>' . esc_html( Texts::t( 'Da dove viene' ) ) . ' <select name="origin"><option value="tx">' . esc_html( Texts::t( 'da una spesa della prima nota' ) ) . '</option><option value="gift">' . esc_html( Texts::t( 'ricevuto in dono' ) ) . '</option><option value="before">' . esc_html( Texts::t( 'comprato prima del primo anno in partita doppia' ) ) . '</option></select></label></p>';
		echo '<p><label>' . esc_html( Texts::t( 'Spesa della prima nota' ) ) . ' <select name="tx_id" style="max-width:min(100%,30em)"><option value="">' . esc_html( Texts::t( '— scegli —' ) ) . '</option>';
		foreach ( AssetRegister::linkable( $year ) as $t ) {
			echo '<option value="' . (int) $t['id'] . '">' . esc_html( mysql2date( 'd/m/Y', $t['date'] ) . ' · ' . ( '' !== $t['description'] ? $t['description'] : Texts::t( 'Spesa' ) ) . ' · ' . Money::format( $t['net'] ) ) . '</option>';
		}
		echo '</select></label></p><p>' . esc_html( Texts::t( 'Solo per un bene ricevuto in dono o comprato prima:' ) ) . ' <label>' . esc_html( Texts::t( 'Data' ) ) . ' <input type="date" name="acquired_on"></label> <label>' . esc_html( Texts::t( 'Costo o valore €' ) ) . ' <input type="text" inputmode="decimal" name="cost" size="10"></label> <label>' . esc_html( Texts::t( 'Ammortamento già fatto €' ) ) . ' <input type="text" inputmode="decimal" name="prior" size="10"></label></p><p><button class="button button-primary">' . esc_html( Texts::t( 'Aggiungi il bene' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';
	}

	/** Un'aliquota in centesimi di punto come «15,5%». */
	public static function percent( int $bp ): string {
		return rtrim( rtrim( number_format( $bp / 100, 2, ',', '' ), '0' ), ',' ) . '%';
	}

	// ---------- Stato patrimoniale e rendiconto gestionale ----------

	public static function statements( int $year ): void {
		$s     = FinancialStatements::year( $year );
		$sheet = $s['sheet'];
		$op    = $s['operating'];
		$prev  = $sheet['previous'];
		echo '<p>' . esc_html( null !== DoubleEntry::snapshot( $year ) ? Texts::t( 'Anno chiuso: prospetti salvati alla chiusura.' ) : Texts::t( 'Bozza: cambia finché l\'anno è aperto.' ) ) . '</p><p><a class="button" href="' . esc_url( DoubleEntryPage::csv_url( $year, 'bilancio' ) ) . '">' . esc_html( Texts::t( 'Scarica i prospetti (CSV)' ) ) . '</a></p>';
		echo '<h2>' . esc_html( Texts::t( 'Stato patrimoniale' ) ) . ' (Mod. A)</h2>';
		foreach ( array( 'assets' => Texts::t( 'Attivo' ), 'liabilities' => Texts::t( 'Passivo' ) ) as $side => $label ) {
			echo '<h3>' . esc_html( $label ) . '</h3>';
			self::table_open( $prev );
			foreach ( $sheet[ $side ] as $sec ) {
				self::row( Texts::t( ChartOfAccounts::SECTIONS[ $sec['key'] ] ), $sec['total'], $prev, true );
				self::rows( $sec['rows'], $prev );
			}
			self::row( 'assets' === $side ? Texts::t( 'Totale attivo' ) : Texts::t( 'Totale passivo' ), $sheet[ 'total_' . $side ], $prev, true );
			echo '</tbody></table>';
		}
		echo '<p>' . ( $sheet['total_assets'][0] === $sheet['total_liabilities'][0] ? esc_html( Texts::t( 'Attivo e passivo coincidono.' ) ) : '<strong class="asem-neg">' . esc_html( Texts::t( 'Attivo e passivo non coincidono: segnalalo all\'assistenza.' ) ) . '</strong>' ) . '</p>';
		echo '<h2>' . esc_html( Texts::t( 'Rendiconto gestionale' ) ) . ' (Mod. B)</h2>';
		self::table_open( $prev );
		foreach ( $op['areas'] as $a ) {
			self::row( Texts::t( ChartOfAccounts::SECTIONS[ $a['key'] ] ), null, $prev, true );
			self::rows( $a['costs'], $prev );
			self::row( Texts::t( 'Totale oneri e costi' ), $a['costs_total'], $prev, false );
			self::rows( $a['revenues'], $prev );
			self::row( Texts::t( 'Totale proventi e ricavi' ), $a['revenues_total'], $prev, false );
			self::row( Texts::t( 'Avanzo o disavanzo' ), $a['result'], $prev, true );
		}
		self::row( Texts::t( 'Avanzo o disavanzo prima delle imposte' ), $op['before_taxes'], $prev, true );
		self::row( Texts::t( 'Imposte' ), $op['taxes'], $prev, false );
		self::row( Texts::t( 'Avanzo o disavanzo d\'esercizio' ), $op['result'], $prev, true );
		echo '</tbody></table>';
	}

	private static function table_open( bool $prev ): void {
		echo '<table class="widefat">';
		self::th( $prev ? array( Texts::t( 'Voce' ), Texts::t( 'Anno' ), Texts::t( 'Anno prima' ) ) : array( Texts::t( 'Voce' ), Texts::t( 'Anno' ) ), array( 1, 2 ) );
		echo '<tbody>';
	}

	private static function rows( array $rows, bool $prev ): void {
		foreach ( $rows as $r ) {
			self::row( '– ' . $r['name'], $r['amount'], $prev, false );
		}
	}

	/** @param array{0:int,1:int}|null $amount */
	private static function row( string $label, ?array $amount, bool $prev, bool $strong ): void {
		$tag = $strong ? 'th' : 'td';
		echo '<tr><' . $tag . '>' . esc_html( $label ) . '</' . $tag . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- th o td
		for ( $i = 0; $i < ( $prev ? 2 : 1 ); $i++ ) {
			echo '<' . $tag . ' style="text-align:right">' . ( null === $amount ? '' : esc_html( Money::format( $amount[ $i ] ) ) ) . '</' . $tag . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- th o td
		}
		echo '</tr>';
	}

	// ---------- Partenza ----------

	/** Le scelte dell'ente sui fondi per i rimborsi: si cambiano nelle Regole fiscali. */
	private static function fund_choices(): void {
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Fondi per i rimborsi ai volontari' ) ) . '</h2><ul>';
		foreach ( array( FiscalRules::FUND_ACCOUNT => Texts::t( 'Conto dei fondi' ), FiscalRules::FUND_COST => Texts::t( 'Costo della parte messa da parte' ), FiscalRules::FUND_RELEASE => Texts::t( 'Parte liberata' ) ) as $key => $label ) {
			echo '<li>' . esc_html( $label ) . ': <strong>' . esc_html( FiscalRules::show( $key, FiscalRules::int( $key ) ) ) . '</strong></li>';
		}
		echo '</ul><p><a class="button" href="' . esc_url( Ui::url( 'asem-fiscal-rules' ) ) . '">' . esc_html( Texts::t( 'Cambia nelle Regole fiscali' ) ) . '</a></p></div>';
	}

	public static function start(): void {
		self::fund_choices();
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Primo anno e saldi di partenza' ) ) . '</h2>';
		Ui::form_open( 'asem_double_entry_start', Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ) );
		echo '<p><label>' . esc_html( Texts::t( 'Primo anno in partita doppia' ) ) . ' <input type="number" name="year" min="2000" max="' . (int) FiscalYears::current() . '" value="' . (int) DoubleEntry::start_year() . '" style="width:7em"></label></p><p class="description">' . esc_html( Texts::t( 'Scegli un anno ancora aperto. Cassa, banca, fondi per i rimborsi, rimborsi da pagare e beni del registro entrano da soli: qui sotto scrivi solo gli altri crediti, debiti e patrimonio. La differenza va nelle riserve di avanzi; gli anni dopo si aprono con la chiusura dell\'anno prima.' ) ) . '</p>';
		self::line_inputs( DoubleEntryBook::start_accounts(), DoubleEntryBook::data()['start'], self::START_LINES );
		echo '<p><button class="button button-primary">' . esc_html( Texts::t( 'Salva la partenza' ) ) . '</button></p>';
		Ui::form_close();
		echo '</div>';
	}
}
