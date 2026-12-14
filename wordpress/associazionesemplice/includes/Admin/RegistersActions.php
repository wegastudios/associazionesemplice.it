<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Guide;
use AssociazioneSemplice\MemberBook;
use AssociazioneSemplice\Minutes;
use AssociazioneSemplice\Plugin;

defined( 'ABSPATH' ) || exit;

/** Azioni dei registri: cessazione dei soci, verbali, guida iniziale. Servono i permessi operativi (anche la segreteria). */
final class RegistersActions {

	const ACTIONS = array(
		'asem_member_left'      => 'member_left',
		'asem_minute_save'      => 'minute_save',
		'asem_minute_delete'    => 'minute_delete',
		'asem_minute_signed_upload' => 'minute_signed_upload',
		'asem_minute_signed_remove' => 'minute_signed_remove',
		'asem_guide_dismiss'    => 'guide_dismiss',
	);

	public static function register(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			if ( ! Plugin::wants_action( $action ) ) {
				continue; // con un'azione chiesta si registra solo quella
			}
			add_action(
				'admin_post_' . $action,
				function () use ( $action, $method ) {
					if ( ! current_user_can( Plugin::CAP_OPS ) ) {
						wp_die( 'Non hai il permesso per questa operazione: chiedilo a un amministratore.', 403 );
					}
					check_admin_referer( $action );
					$post = \AssociazioneSemplice\Plugin::post_data(); // phpcs:ignore WordPress.Security.NonceVerification
					$back = ! empty( $post['_back'] ) ? esc_url_raw( $post['_back'] ) : Ui::url( 'asem' );
					try {
						$res = self::$method( $post );
						Ui::redirect( $res[0], $res[1] );
					} catch ( \InvalidArgumentException $e ) {
						Ui::redirect( $back, '', $e->getMessage() );
					} catch ( \Throwable $e ) {
						Ui::redirect( $back, '', \AssociazioneSemplice\UnexpectedError::report( $e ) );
					}
				}
			);
		}
	}

	public static function member_left( array $p ): array {
		$id = (int) ( $p['id'] ?? 0 );
		MemberBook::set_left( $id, (string) ( $p['left_on'] ?? '' ), (string) ( $p['left_reason'] ?? '' ) );
		return array( Ui::url( 'asem-person', array( 'id' => $id ) ), '' === trim( (string) ( $p['left_on'] ?? '' ) ) ? 'Cessazione tolta: il socio torna in carica.' : 'Cessazione registrata nel libro soci.' );
	}

	public static function minute_save( array $p ): array {
		$id = Minutes::save( (int) ( $p['id'] ?? 0 ), $p, get_current_user_id() );
		return array( Ui::url( 'asem-minutes', array( 'view' => $id ) ), 'Verbale salvato.' );
	}

	public static function minute_delete( array $p ): array {
		Minutes::delete( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-minutes' ), 'Verbale eliminato.' );
	}










	/** Verbale firmato dall'ente con il suo strumento (firma digitale, CIE o a penna e scansione), ricaricato qui. */
	public static function minute_signed_upload( array $p ): array {
		$id   = (int) ( $p['id'] ?? 0 );
		$kind = \AssociazioneSemplice\MinuteSignatures::attach( $id, \AssociazioneSemplice\MinuteSignatures::prepare_upload(), get_current_user_id() );
		return array( Ui::url( 'asem-minutes', array( 'view' => $id ) ), \AssociazioneSemplice\Texts::t( 'Verbale firmato caricato: {kind}.', array( 'kind' => \AssociazioneSemplice\Texts::t( \AssociazioneSemplice\MinuteSignRules::label( $kind ) ) ) ) );
	}

	public static function minute_signed_remove( array $p ): array {
		$id = (int) ( $p['id'] ?? 0 );
		\AssociazioneSemplice\MinuteSignatures::remove( $id );
		return array( Ui::url( 'asem-minutes', array( 'view' => $id ) ), \AssociazioneSemplice\Texts::t( 'File firmato tolto: il verbale torna da firmare.' ) );
	}

	public static function guide_dismiss( array $p ): array {
		Guide::dismiss( get_current_user_id(), ! empty( $p['on'] ) && '0' !== (string) $p['on'] );
		return array( Ui::url( 'asem-guide' ), 'Preferenza salvata.' );
	}

}
