<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Soci e volontari lavorano nell'area soci del sito, non in wp-admin: l'area di amministrazione
 * resta solo per gli amministratori. Vale per gli utenti che hanno SOLO il ruolo "Socio": chi ha anche
 * altri ruoli (editor, amministratore…) non viene toccato.
 */
final class Gatekeeper {

	/** @param string[] $roles ruoli dell'utente */
	public static function is_member_only( array $roles ): bool {
		return array( Plugin::ROLE_MEMBER ) === array_values( $roles );
	}

	public static function register(): void {
		add_filter( 'show_admin_bar', array( __CLASS__, 'filter_admin_bar' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'filter_login_redirect' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'keep_out_of_admin' ) );
	}

	private static function current_is_member_only(): bool {
		$user = wp_get_current_user();
		return $user && $user->exists() && self::is_member_only( (array) $user->roles ) && ! user_can( $user, Plugin::CAP_OPS ); // presidente e vicepresidente lavorano come la segreteria
	}

	/** Pagina dell'area soci scelta nelle impostazioni, altrimenti la home. */
	public static function area_url(): string {
		$id = (int) Settings::get( 'member_area_page_id' );
		if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
			$url = get_permalink( $id );
			if ( $url ) {
				return $url;
			}
		}
		return home_url( '/' );
	}

	public static function filter_admin_bar( $show ) {
		return self::current_is_member_only() ? false : $show;
	}

	public static function filter_login_redirect( $redirect_to, $requested, $user ) {
		if ( $user instanceof \WP_User && self::is_member_only( (array) $user->roles ) && ! user_can( $user, Plugin::CAP_OPS ) ) {
			$back = is_string( $requested ) && '' !== $requested ? wp_validate_redirect( $requested, '' ) : ''; // chi arriva da una pagina del sito (area tesoriere, segreteria…) torna lì
			if ( '' !== $back && false === strpos( $back, '/wp-admin' ) && false === strpos( $back, 'wp-login.php' ) ) {
				return $back;
			}
			return self::area_url();
		}
		// Segreteria e dipendenti non scrivono articoli: WordPress, senza una pagina precisa, li manderebbe sul loro profilo invece che sulla Bacheca del plugin.
		if ( $user instanceof \WP_User && ! user_can( $user, 'edit_posts' ) && user_can( $user, Plugin::CAP_OPS ) && in_array( rtrim( (string) $redirect_to, '/' ), array( '', 'wp-admin', rtrim( admin_url(), '/' ) ), true ) ) {
			return admin_url( 'admin.php?page=asem' );
		}
		return $redirect_to;
	}

	/** Chi non è amministratore non deve restare in wp-admin (ajax e admin-post restano raggiungibili: controllano loro i permessi). */
	public static function keep_out_of_admin(): void {
		if ( ! self::current_is_member_only() || wp_doing_ajax() ) {
			return;
		}
		global $pagenow;
		if ( 'admin-post.php' === $pagenow || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		wp_safe_redirect( self::area_url() );
		exit;
	}
}
