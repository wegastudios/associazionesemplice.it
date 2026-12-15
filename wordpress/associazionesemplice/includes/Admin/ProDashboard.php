<?php
namespace AssociazioneSemplice\Admin;

defined( 'ABSPATH' ) || exit;

/** Avvisi delle funzioni aggiuntive nella Bacheca (assicurazioni, 5 per mille). */
final class ProDashboard {

	public static function register(): void {
		add_action( 'asem_dashboard_alerts', array( __CLASS__, 'alerts' ) );
		add_action( 'asem_years_page_after', array( ReportsPage::class, 'funds_by_year' ) ); // nella pagina Anni fiscali (gratuita) i fondi per anno
	}

	public static function alerts(): void {
		if ( \AssociazioneSemplice\Edition::has( 'resources' ) && current_user_can( \AssociazioneSemplice\Plugin::CAP_OPS ) && \AssociazioneSemplice\Employees::can( \AssociazioneSemplice\EmployeeRules::RESOURCES ) ) {
			$ov = \AssociazioneSemplice\Resources::existing_overlaps(); // già presenti: non si cambiano da sole, vanno sistemate a mano
			if ( $ov ) {
				echo Dismiss::html( 'res-overlap-' . count( $ov ), 'warning', '<strong>Risorse occupate due volte (' . count( $ov ) . ').</strong> ' . esc_html( implode( ' · ', array_slice( $ov, 0, 4 ) ) ) . ( count( $ov ) > 4 ? ' …' : '' ) . ' Vanno sistemate a mano: sposta o annulla una delle due. <a href="' . esc_url( Ui::url( 'asem-resources' ) ) . '">Apri le risorse</a>.', 7 ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		if ( \AssociazioneSemplice\Edition::has( 'payments' ) && current_user_can( \AssociazioneSemplice\Plugin::CAP_OPS ) && \AssociazioneSemplice\Employees::can( \AssociazioneSemplice\EmployeeRules::COLLECT ) ) {
			$rv = \AssociazioneSemplice\PaymentService::engine()->review_count(); // rimborsi, contestazioni e incassi dubbi segnalati dal gestore o dal sito
			if ( $rv > 0 ) {
				echo Dismiss::html( 'payments-review-' . $rv, 'warning', '<strong>Pagamenti online da controllare:</strong> <span>' . (int) $rv . '</span> <a href="' . esc_url( Ui::url( 'asem-payments', array( 'review' => 1 ) ) ) . '">Apri i pagamenti</a>.', 7 ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		$ins_ok = \AssociazioneSemplice\Edition::has( 'insurance' ) && \AssociazioneSemplice\Employees::page_allowed( 'asem-volunteers' ); // le assicurazioni le vede chi ne apre la pagina
		if ( $ins_ok && (bool) \AssociazioneSemplice\Settings::get( 'insurance_association' ) ) {
			$rc = \AssociazioneSemplice\AssocPolicies::rc_status();
			if ( \AssociazioneSemplice\Insurance::VALID !== $rc ) {
				$msg = array( \AssociazioneSemplice\Insurance::NONE => 'non risulta nessuna polizza di responsabilità civile dell\'associazione', \AssociazioneSemplice\Insurance::EXPIRED => 'la polizza di responsabilità civile dell\'associazione è scaduta', \AssociazioneSemplice\Insurance::EXPIRING => 'la polizza di responsabilità civile dell\'associazione sta per scadere' );
				echo Dismiss::html( 'insurance-rc-' . $rc, 'warning', 'Assicurazione: ' . esc_html( $msg[ $rc ] ) . '. <a href="' . esc_url( Ui::url( 'asem-volunteers' ) ) . '">Apri le assicurazioni</a>.', 7 ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		if ( \AssociazioneSemplice\Edition::has( 'fivepm' ) && \AssociazioneSemplice\FivePerMille::enabled() && \AssociazioneSemplice\Employees::page_allowed( 'asem-fivepm' ) ) {
			$fp = \AssociazioneSemplice\FivePerMille::alerts();
			if ( $fp ) {
				echo Dismiss::html( 'fivepm-' . count( $fp ), 'warning', '5 per mille: ' . count( $fp ) . ( 1 === count( $fp ) ? ' contributo ha il rendiconto sull\'utilizzo scaduto o in scadenza' : ' contributi hanno il rendiconto sull\'utilizzo scaduto o in scadenza' ) . '. <a href="' . esc_url( Ui::url( 'asem-fivepm' ) ) . '">Apri il 5 per mille</a>.', 7 ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		$ins = $ins_ok && (bool) \AssociazioneSemplice\Settings::get( 'insurance_volunteers' ) ? \AssociazioneSemplice\Insurance::counts() : array( 'none' => 0, 'expired' => 0, 'expiring' => 0 );
		if ( $ins['none'] + $ins['expired'] + $ins['expiring'] > 0 ) {
			echo Dismiss::html( 'insurance-vol-' . ( $ins['none'] + $ins['expired'] ) . '-' . $ins['expiring'], 'warning', 'Assicurazione dei volontari: ' // phpcs:ignore WordPress.Security.EscapeOutput -- html già protetto
				. (int) ( $ins[ \AssociazioneSemplice\Insurance::NONE ] + $ins[ \AssociazioneSemplice\Insurance::EXPIRED ] ) . ' senza copertura valida, ' . (int) $ins[ \AssociazioneSemplice\Insurance::EXPIRING ] . ' in scadenza. '
				. '<a href="' . esc_url( Ui::url( 'asem-volunteers' ) ) . '">Apri il registro</a>.', 7 ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}
