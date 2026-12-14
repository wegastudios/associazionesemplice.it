<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\FiscalRules;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/** Impostazioni → Contabilità → Regole fiscali (solo amministratori): limiti e termini di legge con valore di partenza, fonte e «valido dal». */
final class FiscalRulesPage {

	public static function render(): void {
		Ui::header( Texts::t( 'Regole fiscali' ) );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Texts::t( 'I valori di partenza sono quelli di legge alla data indicata nella fonte. Prima di cambiarli, chiedi al commercialista dell\'associazione.' ) ) . '</p></div>';
		echo '<p class="description">' . esc_html( Texts::t( 'Ogni cambio vale dal giorno che scegli: per le date precedenti resta il valore di prima. I giorni degli anni fiscali chiusi non si possono scegliere. Ogni cambio va nel registro delle azioni.' ) ) . '</p>';
		$section = '';
		$shown   = 0;
		foreach ( FiscalRules::catalog() as $key => $rule ) {
			if ( ! Edition::has( $rule['feature'] ) ) {
				continue;
			}
			++$shown;
			if ( $section !== $rule['section'] ) {
				$section = $rule['section'];
				echo '<h2>' . esc_html( Texts::t( $section ) ) . '</h2>';
			}
			self::rule_card( $key, $rule );
		}
		if ( 0 === $shown ) {
			echo '<p>' . esc_html( Texts::t( 'Nessuna regola fiscale per le funzioni installate.' ) ) . '</p>';
		}
		Ui::footer();
	}

	private static function rule_card( string $key, array $rule ): void {
		$now   = FiscalRules::int( $key );
		$legal = $now === $rule['default'];
		echo '<div class="asem-card"><h3>' . esc_html( Texts::t( $rule['label'] ) ) . '</h3>';
		echo '<p><strong>' . esc_html( Texts::t( 'Oggi vale:' ) ) . ' ' . esc_html( FiscalRules::show( $key, $now ) ) . '</strong> '
			. ( $legal ? '<span class="description">(' . esc_html( Texts::t( 'valore di legge' ) ) . ')</span>' : '<span class="asem-warn">' . esc_html( Texts::t( 'cambiato dall\'associazione: da far controllare al commercialista' ) ) . '</span>' ) . '</p>';
		echo '<p class="description">' . esc_html( Texts::t( 'Valore di legge: {value}. Fonte: {source}.', array( 'value' => FiscalRules::show( $key, $rule['default'] ), 'source' => $rule['source'] ) ) ) . '</p>';
		$history = FiscalRules::history( $key );
		if ( $history ) {
			echo '<table class="widefat striped" style="max-width:520px"><thead><tr><th>' . esc_html( Texts::t( 'Valido dal' ) ) . '</th><th>' . esc_html( Texts::t( 'Valore' ) ) . '</th><th>' . esc_html( Texts::t( 'Salvato il' ) ) . '</th></tr></thead><tbody>';
			foreach ( array_reverse( $history ) as $h ) {
				echo '<tr><td>' . esc_html( Ui::date( $h['from'] ) ) . '</td><td>' . esc_html( FiscalRules::show( $key, (int) $h['value'] ) ) . '</td><td>' . esc_html( '' !== (string) $h['at'] ? mysql2date( 'd/m/Y H:i', (string) $h['at'] ) : '—' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		$value = 'cents' === $rule['type'] ? Money::plain( $now ) : ( 'percent' === $rule['type'] ? \AssociazioneSemplice\FiscalRules::percent( $now ) : (string) $now );
		Ui::form_open( 'asem_fiscal_rule_save', Ui::url( 'asem-fiscal-rules' ) );
		echo Ui::hidden( 'key', $key ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p><label>' . esc_html( Texts::t( 'Nuovo valore' ) ) . ' <input type="text" inputmode="decimal" name="value" value="' . esc_attr( $value ) . '" style="width:110px" required> ' . esc_html( self::unit( $rule['type'] ) ) . '</label> '
			. '<label>' . esc_html( Texts::t( 'valido dal' ) ) . ' <input type="date" name="from" value="' . esc_attr( Db::today() ) . '" required></label> '
			. '<button class="button button-primary">' . esc_html( Texts::t( 'Salva' ) ) . '</button></p>';
		Ui::form_close();
		if ( ! $legal ) {
			Ui::form_open( 'asem_fiscal_rule_save', Ui::url( 'asem-fiscal-rules' ), false, 'asem-inline' );
			echo Ui::hidden( 'key', $key ) . Ui::hidden( 'value', 'cents' === $rule['type'] ? Money::plain( $rule['default'] ) : ( 'percent' === $rule['type'] ? \AssociazioneSemplice\FiscalRules::percent( $rule['default'] ) : (string) $rule['default'] ) ) . Ui::hidden( 'from', Db::today() ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<p><button class="button">' . esc_html( Texts::t( 'Torna al valore di legge da oggi' ) ) . '</button></p>';
			Ui::form_close();
		}
		echo '</div>';
	}

	/** L'unità accanto al campo del nuovo valore. */
	private static function unit( string $type ): string {
		$units = array( 'cents' => '€', 'percent' => '%', 'months' => Texts::t( 'mesi' ), 'month' => Texts::t( 'mese (1-12)' ), 'day' => Texts::t( 'giorno del mese' ) );
		return $units[ $type ] ?? '';
	}
}
