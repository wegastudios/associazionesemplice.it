<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Credits;
use AssociazioneSemplice\Plugin;

defined( 'ABSPATH' ) || exit;

/** Azioni dell'amministrazione sui crediti. Servono i permessi operativi (anche la segreteria). */
final class CreditsActions {

	const ACTIONS = array(
		'asem_credit_packs'  => 'packs',
		'asem_credit_sell'   => 'sell',
		'asem_credit_adjust' => 'adjust',
		'asem_credit_name'   => 'name',
		'asem_course_coins'  => 'course_coins',
		'asem_credit_rules'  => 'rules',
		'asem_course_coins_eur' => 'course_coins_eur',
		'asem_coin_revive'   => 'revive',
		'asem_coin_revive_fund' => 'revive_fund',
	);

	public static function register(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action(
				'admin_post_' . $action,
				function () use ( $action, $method ) {
					if ( ! current_user_can( in_array( $action, array( 'asem_credit_packs', 'asem_credit_name', 'asem_credit_rules' ), true ) ? Plugin::CAP : Plugin::CAP_OPS ) ) { // il listino dei pacchetti lo cambia solo l'amministratore
						wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
					}
					check_admin_referer( $action );
					$post = \AssociazioneSemplice\Plugin::post_data(); // phpcs:ignore WordPress.Security.NonceVerification
					$back = ! empty( $post['_back'] ) ? esc_url_raw( $post['_back'] ) : Ui::url( 'asem-credits' );
					try {
						Ui::redirect( $back, self::$method( $post ) );
					} catch ( \InvalidArgumentException $e ) {
						Ui::redirect( $back, '', $e->getMessage() );
					} catch ( \Throwable $e ) {
						Ui::redirect( $back, '', \AssociazioneSemplice\UnexpectedError::report( $e ) );
					}
				}
			);
		}
	}

	/** Dalla scheda del corso: paga il mese nella moneta interna dal saldo del socio. Serve anche il permesso Incassi. */
	public static function course_coins( array $p ): string {
		if ( ! \AssociazioneSemplice\Employees::can( \AssociazioneSemplice\EmployeeRules::COLLECT ) ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\EmployeeRules::denied_message( \AssociazioneSemplice\EmployeeRules::COLLECT ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$pid = (int) ( $p['person_id'] ?? 0 );
		$n   = \AssociazioneSemplice\CourseCoins::pay( (int) ( $p['activity_id'] ?? 0 ), $pid, (string) ( $p['month'] ?? '' ), $pid );
		return 'Mese pagato con ' . \AssociazioneSemplice\CoinName::n( $n ) . '.';
	}

	/** Le tre scelte sui corsi pagati in moneta (solo l'amministratore): valgono da adesso, il già pagato non cambia. */
	public static function rules( array $p ): string {
		$v = array();
		foreach ( array_keys( \AssociazioneSemplice\CourseCoins::SWITCHES ) as $k ) {
			$v[ $k ] = empty( $p[ $k ] ) ? 0 : 1;
		}
		\AssociazioneSemplice\Settings::update( $v );
		\AssociazioneSemplice\Audit::log( 'credits.rules', 'settings', 0, $v );
		if ( array_key_exists( 'coin_expiry', $p ) ) {
			\AssociazioneSemplice\CoinExpiry::set( '1' === (string) $p['coin_expiry'] );
		}
		return 'Regole salvate: valgono da adesso, quanto è già stato pagato non cambia.';
	}

	/** «Riattiva» la moneta scaduta di un socio: torna nel saldo come nuova, senza incasso. */
	public static function revive( array $p ): string {
		$qty = (int) ( $p['qty'] ?? 0 );
		\AssociazioneSemplice\CoinExpiry::revive( (int) ( $p['id'] ?? 0 ), $qty, (string) ( $p['reason'] ?? '' ) );
		return 'Riattivati ' . \AssociazioneSemplice\CoinName::n( $qty ) . ': tornano nel saldo come nuovi, senza incasso.';
	}

	/** «Riattiva» la parte in moneta scaduta di un fondo. */
	public static function revive_fund( array $p ): string {
		$qty = (int) ( $p['qty'] ?? 0 );
		\AssociazioneSemplice\CoinExpiry::revive_fund( (int) ( $p['id'] ?? 0 ), $qty, (string) ( $p['reason'] ?? '' ) );
		return 'Riattivati ' . \AssociazioneSemplice\CoinName::n( $qty ) . ' nel fondo, senza incasso.';
	}

	/** La segreteria restituisce in euro un mese pagato in moneta. Serve anche il permesso Incassi. */
	public static function course_coins_eur( array $p ): string {
		if ( ! \AssociazioneSemplice\Employees::can( \AssociazioneSemplice\EmployeeRules::COLLECT ) ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\EmployeeRules::denied_message( \AssociazioneSemplice\EmployeeRules::COLLECT ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$date = (string) ( $p['refund_date'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$date = \AssociazioneSemplice\Db::today();
		}
		$x = \AssociazioneSemplice\CourseCoins::refund_eur( (int) ( $p['id'] ?? 0 ), (int) ( $p['account_id'] ?? 0 ), '', $date );
		return 'Restituzione di ' . \AssociazioneSemplice\Money::format( $x ) . ' registrata in prima nota.';
	}

	public static function name( array $p ): string {
		\AssociazioneSemplice\Settings::update( array( 'coin_singular' => (string) ( $p['coin_singular'] ?? '' ), 'coin_plural' => (string) ( $p['coin_plural'] ?? '' ) ) );
		$warn = trim( \AssociazioneSemplice\CoinName::warning( \AssociazioneSemplice\CoinName::singular() ) . ' ' . ( \AssociazioneSemplice\CoinName::plural() !== \AssociazioneSemplice\CoinName::singular() ? \AssociazioneSemplice\CoinName::warning( \AssociazioneSemplice\CoinName::plural() ) : '' ) );
		return 'Nome salvato: ' . \AssociazioneSemplice\CoinName::singular() . ' / ' . \AssociazioneSemplice\CoinName::plural() . '.' . ( '' !== $warn ? ' ' . $warn : '' );
	}

	public static function packs( array $p ): string {
		Credits::save_packs( (string) ( $p['packs'] ?? '' ) );
		if ( array_key_exists( 'packs_vat', $p ) && \AssociazioneSemplice\Fiscal::vat_applies() ) {
			Credits::set_vat_rate( \AssociazioneSemplice\Fiscal::clean_rate( $p['packs_vat'] ) );
			return 'Pacchetti salvati. IVA dei pacchetti salvata.';
		}
		return 'Pacchetti salvati.';
	}

	public static function sell( array $p ): string {
		Credits::sell_at_desk( (int) ( $p['person_id'] ?? 0 ), (int) ( $p['credits'] ?? 0 ), (int) ( $p['account_id'] ?? 0 ), (string) ( $p['method'] ?? '' ) );
		return 'Pacchetto venduto: ' . \AssociazioneSemplice\CoinName::plural() . ' già sul conto del socio.';
	}

	public static function adjust( array $p ): string {
		Credits::adjust( (int) ( $p['person_id'] ?? 0 ), (int) ( $p['delta'] ?? 0 ), (string) ( $p['note'] ?? '' ) );
		return 'Rettifica registrata.';
	}
}
