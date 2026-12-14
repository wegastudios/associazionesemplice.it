<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Backup;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Texts;

defined( 'ABSPATH' ) || exit;

/**
 * Conferma comune degli strumenti di pulizia manuale (documenti, destinatari delle comunicazioni, certificati medici, ex soci): solo amministratori, invito a scaricare una copia
 * di sicurezza, avviso sulle copie già scaricate e parola da scrivere. L'elenco di ciò che si cancella lo mostra la pagina, prima di questi campi.
 */
final class CleanConfirm {

	const WORD = 'ELIMINA';

	public static function allowed(): bool {
		return current_user_can( Plugin::CAP );
	}

	/** Avvisi, parola da scrivere e pulsanti: si stampa dentro il modulo dell'azione. */
	public static function fields( string $button, string $cancel_url ): void {
		echo '<div class="notice notice-error inline"><p><strong>' . esc_html( Texts::t( 'Operazione definitiva: non si può annullare.' ) ) . '</strong> ';
		if ( Backup::downloaded_recently() ) {
			echo esc_html( Texts::t( 'Hai scaricato una copia di sicurezza nell\'ultima ora.' ) );
		} else {
			echo esc_html( Texts::t( 'Prima scarica una copia di sicurezza:' ) ) . ' <a href="' . esc_url( Ui::url( 'asem-backup' ) ) . '" target="_blank">' . esc_html( Texts::t( 'apri la pagina della copia' ) ) . '</a>.';
		}
		echo '</p><p>' . esc_html( Texts::t( 'Le copie di sicurezza già fatte o scaricate contengono ancora questi dati: se non devono più esistere, elimina anche quelle.' ) ) . '</p><p>' . esc_html( Texts::t( 'Le durate di conservazione le decidono i professionisti che seguono la tua associazione; il programma ti dà gli strumenti.' ) ) . '</p></div>';
		echo '<p><label>' . esc_html( Texts::t( 'Per confermare scrivi {word}', array( 'word' => self::WORD ) ) ) . '<br><input type="text" name="typed" class="regular-text" autocomplete="off" required pattern="\s*' . esc_attr( self::WORD ) . '\s*" title="' . esc_attr( self::WORD ) . '"></label></p>';
		echo '<p><button class="button button-primary" style="background:#b32d2e;border-color:#b32d2e">' . esc_html( $button ) . '</button> <a class="button" href="' . esc_url( $cancel_url ) . '">' . esc_html( Texts::t( 'Annulla' ) ) . '</a></p>';
	}

	/** Controlla permesso e parola scritta. @throws \InvalidArgumentException */
	public static function check( array $p ): void {
		if ( ! self::allowed() ) {
			throw new \InvalidArgumentException( 'Solo un amministratore può fare questa operazione.' );
		}
		if ( self::WORD !== trim( (string) ( $p['typed'] ?? '' ) ) ) {
			throw new \InvalidArgumentException( 'Scrivi ELIMINA per confermare: non è stato cancellato nulla.' );
		}
	}
}
