<?php
namespace AssociazioneSemplice;

use AssociazioneSemplice\Admin\Ui;

defined( 'ABSPATH' ) || exit;

/**
 * Conto sotto zero: solo un avviso, mai un blocco (decisione del titolare, 1/12/2026, uguale al gestionale SaaS). Un'uscita, un giroconto in
 * uscita o un annullamento che lascia un conto sotto zero si registra sempre. A fine richiesta i conti toccati finiti sotto zero si ricordano per
 * chi ha registrato e l'avviso compare, chiudibile, sulla pagina successiva del pannello; in Bacheca resta una voce per ogni conto sotto zero
 * finché non torna a zero o sopra. L'avviso dopo il salvataggio mostra sempre l'importo a chi ha registrato; in Bacheca solo a chi vede i saldi.
 */
final class Overdraft {

	const KEY = 'asem_overdraft_';

	/** @var array<int,bool> conti toccati in questa richiesta */
	private static $touched = array();

	private static $hooked = false;

	/** Un movimento che può abbassare il saldo (uscita, giroconto in uscita, annullamento) ha toccato il conto. */
	public static function touch( int $account_id ): void {
		if ( $account_id <= 0 ) {
			return;
		}
		self::$touched[ $account_id ] = true;
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 4 );
		}
	}

	/** I conti aperti sotto zero, eventualmente solo tra quelli indicati. @return array<int,array{name:string,balance:int}> */
	public static function negative( ?array $only = null ): array {
		$out = array();
		foreach ( Plugin::ledger()->balances() as $a ) {
			if ( (int) $a['balance'] < 0 && ( null === $only || isset( $only[ (int) $a['id'] ] ) ) ) {
				$out[ (int) $a['id'] ] = array( 'name' => (string) $a['name'], 'balance' => (int) $a['balance'] );
			}
		}
		return $out;
	}

	/** A fine richiesta: i conti toccati finiti sotto zero, per l'avviso dopo il salvataggio di chi ha registrato. */
	public static function flush(): void {
		$touched       = self::$touched;
		self::$touched = array();
		$uid           = get_current_user_id();
		if ( ! $touched || $uid <= 0 ) {
			return; // senza un utente (pagamenti online, lavori notturni) resta la voce della Bacheca
		}
		$neg = self::negative( $touched );
		if ( $neg ) {
			set_transient( self::KEY . $uid, $neg, HOUR_IN_SECONDS );
		}
	}

	/** Il testo dell'avviso dopo il salvataggio, con l'importo: chi ha appena registrato vede la conferma (titolare, 1/12/2026). @param array<int,array{name:string,balance:int}> $neg */
	public static function message( array $neg ): string {
		$parts = array();
		foreach ( $neg as $a ) {
			$parts[] = '«' . $a['name'] . '» (' . Money::format( $a['balance'] ) . ')';
		}
		return ( 1 === count( $parts ) ? 'Il conto ' . $parts[0] . ' è sotto zero' : 'I conti ' . implode( ', ', $parts ) . ' sono sotto zero' ) . ': controlla se manca un incasso.';
	}

	/** Avviso giallo chiudibile sulla pagina dopo il salvataggio; si mostra una volta sola. */
	public static function notice_html(): string {
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return '';
		}
		$neg = get_transient( self::KEY . $uid );
		if ( ! is_array( $neg ) || ! $neg ) {
			return '';
		}
		delete_transient( self::KEY . $uid );
		$still = self::negative( $neg ); // se intanto è tornato a zero o sopra, niente avviso
		return $still ? '<div class="notice notice-warning is-dismissible asem-overdraft"><p>' . esc_html( self::message( $still ) ) . '</p></div>' : '';
	}

	/** Voci della Bacheca: una per conto sotto zero, finché resta sotto zero. Solo per chi vede la prima nota. */
	public static function dashboard_html(): string {
		if ( ! Employees::page_allowed( 'asem-ledger' ) ) {
			return '';
		}
		$out = '';
		foreach ( self::negative() as $a ) {
			$label = 'Il conto «' . $a['name'] . '»' . ( Employees::can( EmployeeRules::FUNDS ) ? ' (' . Money::format( $a['balance'] ) . ')' : '' ) . ' è sotto zero';
			$out  .= '<div class="notice notice-warning inline asem-overdraft"><p><strong>' . esc_html( $label ) . '</strong> — <a href="' . esc_url( Ui::url( 'asem-ledger' ) ) . '">' . esc_html( 'Controlla se manca un incasso' ) . '</a></p></div>';
		}
		return $out;
	}
}
