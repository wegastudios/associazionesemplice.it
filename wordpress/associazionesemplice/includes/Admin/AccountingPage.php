<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Fiscal;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\FivePerMille;
use AssociazioneSemplice\Modules;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Contabilità: per anno solare e per gli adempimenti. Usa la stessa prima nota di «Cassa»: qui si guarda il periodo,
 * si chiude l'anno, si preparano rendiconto e adempimenti (5 per mille, e con la partita IVA l'esportazione per il commercialista).
 */
final class AccountingPage {

	public static function render(): void {
		Ui::header( 'Contabilità' );
		WatchPage::box_html(); // rendiconto provvisorio e avvisi (Pro Fiscale)
		$cur = FiscalYears::current();
		$fy  = FiscalYears::get( $cur );
		echo '<div class="asem-grid"><div class="asem-card"><h2>Anno fiscale ' . (int) $cur . '</h2>';
		echo '<p>' . ( $fy && 'open' !== $fy['status'] ? '<strong class="asem-neg">Anno chiuso</strong>' : '<span class="asem-ok">Anno aperto</span>' ) . '</p>';
		echo '<p><a href="' . esc_url( Ui::url( 'asem-ledger', array( 'year' => $cur ) ) ) . '">Prima nota dell\'anno →</a><br>'
			. ( Modules::on( 'reports' ) ? '<a href="' . esc_url( Ui::url( 'asem-statement' ) ) . '">Rendiconto →</a><br><a href="' . esc_url( Ui::url( 'asem-reports' ) ) . '">Report →</a><br>' : '' )
			. '<a href="' . esc_url( Ui::url( 'asem-years' ) ) . '">Apertura e chiusura degli anni fiscali →</a></p>';
		echo '<p class="description">È la stessa prima nota di «Cassa»: qui si legge per anno fiscale, per chiudere l\'anno e preparare i documenti.</p></div>';

		echo '<div class="asem-card"><h2>Adempimenti</h2>';
		$any = false;
		if ( FivePerMille::enabled() ) {
			$any = true;
			$fp  = FivePerMille::alerts();
			echo '<p><a href="' . esc_url( Ui::url( 'asem-fivepm' ) ) . '"><strong>5 per mille</strong></a><br><span class="description">' . ( $fp ? esc_html( count( $fp ) . ( 1 === count( $fp ) ? ' contributo da rendicontare.' : ' contributi da rendicontare.' ) ) : 'Nessuna scadenza in vista.' ) . '</span></p>';
		}
		if ( \AssociazioneSemplice\VatRegisters::enabled() ) {
			$any = true;
			$vr  = \AssociazioneSemplice\VatRegisters::alerts();
			echo '<p><a href="' . esc_url( Ui::url( 'asem-vat-registers' ) ) . '"><strong>' . esc_html( \AssociazioneSemplice\Texts::t( 'Registri IVA' ) ) . '</strong></a>';
			foreach ( $vr as $vra ) {
				echo '<br><span class="asem-warn">' . esc_html( $vra ) . '</span>';
			}
			echo $vr ? '</p>' : '<br><span class="description">' . esc_html( \AssociazioneSemplice\Texts::t( 'Nessun promemoria.' ) ) . '</span></p>';
		}
		if ( \AssociazioneSemplice\MissionReport::enabled() ) {
			$any = true;
			echo '<p><a href="' . esc_url( Ui::url( 'asem-mission' ) ) . '"><strong>' . esc_html( \AssociazioneSemplice\Texts::t( 'Relazione di missione' ) ) . '</strong></a><br><span class="description">' . esc_html( \AssociazioneSemplice\Texts::t( 'Mod. C: un testo per ogni punto, per anno fiscale.' ) ) . '</span></p>';
		}
		if ( \AssociazioneSemplice\Regime398::enabled() ) {
			$any = true;
			$l3  = \AssociazioneSemplice\Regime398::alerts();
			echo '<p><a href="' . esc_url( Ui::url( 'asem-l398' ) ) . '"><strong>' . esc_html( \AssociazioneSemplice\Texts::t( 'Regime L. 398/1991' ) ) . '</strong></a>';
			foreach ( $l3 as $l3a ) {
				echo '<br><span class="' . ( $l3a['danger'] ? 'asem-neg' : 'asem-warn' ) . '">' . esc_html( $l3a['text'] ) . '</span>';
			}
			echo $l3 ? '</p>' : '<br><span class="description">' . esc_html( \AssociazioneSemplice\Texts::t( 'Nessun avviso.' ) ) . '</span></p>';
		}
		if ( \AssociazioneSemplice\Transparency::enabled() ) {
			$any = true;
			$tp  = \AssociazioneSemplice\Transparency::alert();
			echo '<p><a href="' . esc_url( Ui::url( 'asem-transparency' ) ) . '"><strong>' . esc_html( \AssociazioneSemplice\Texts::t( 'Trasparenza dei contributi pubblici' ) ) . '</strong></a><br><span class="' . ( $tp && $tp['late'] ? 'asem-neg' : 'description' ) . '">' . esc_html( $tp ? $tp['text'] : \AssociazioneSemplice\Texts::t( 'Nessuna pubblicazione da fare ora.' ) ) . '</span></p>';
		}
		if ( Fiscal::vat_applies() ) {
			$any = true;
			echo '<p><strong>IVA</strong> — partita IVA ' . esc_html( (string) Settings::get( 'vat_number' ) ) . '<br><span class="description">La prima nota registra aliquota e IVA contenuta di ogni riga: <a href="' . esc_url( Ui::url( 'asem-exports', array( 'year' => $cur ) ) ) . '">esportala per il commercialista</a>, che completa i quadri.</span></p>';
		}
		if ( ! $any ) {
			echo '<p class="description">Nessun adempimento attivo. Il 5 per mille si attiva dalla sua scheda; con la partita IVA compare l\'esportazione per il commercialista (Dati e fiscalità).</p>';
		}
		echo '</div></div>';
		Ui::footer();
	}
}
