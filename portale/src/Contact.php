<?php
namespace Portale;

/**
 * Modulo contatti (/contatti): il messaggio arriva per email alla casella dell'ente (impostazioni legali, di norma info@).
 * Anti-spam senza CAPTCHA: campo trappola, tempo minimo di compilazione (marca firmata), limiti per IP e globale, massimo 2 link.
 * Nessuna email di conferma al mittente (non si può usare il modulo per scrivere a indirizzi altrui) e nessun messaggio salvato nel database:
 * resta solo la casella di posta, conservata 24 mesi (lo dice l'informativa).
 */
final class Contact {

	const REASONS = array(
		'vendite'  => 'Vendite e piani',
		'supporto' => 'Supporto',
		'privacy'  => 'Privacy e dati personali',
		'altro'    => 'Altro',
	);
	const MIN_SECONDS = 4;       // sotto questo tempo di compilazione è un programma, non una persona
	const MAX_AGE     = 86400;   // la marca vale un giorno
	const PER_IP      = 5;       // messaggi per indirizzo IP ogni ora
	const PER_HOUR    = 60;      // messaggi in tutto ogni ora
	const MAX_LINKS   = 2;
	const MAX_BODY    = 5000;

	/** Marca firmata con l'ora di apertura del modulo (si mette in un campo nascosto). */
	public static function stamp( ?int $now = null ): string {
		$t = (string) ( $now ?? time() );
		return $t . '.' . substr( hash_hmac( 'sha256', 'contatti|' . $t, (string) Config::get( 'app_key', '' ) ), 0, 32 );
	}

	/** Secondi trascorsi dall'apertura del modulo, o null se la marca manca, è storta, falsa o troppo vecchia. */
	public static function age( string $stamp, ?int $now = null ): ?int {
		$now = $now ?? time();
		if ( 1 !== preg_match( '/^(\d{9,11})\.([0-9a-f]{32})$/', $stamp, $m ) ) {
			return null;
		}
		if ( ! hash_equals( substr( hash_hmac( 'sha256', 'contatti|' . $m[1], (string) Config::get( 'app_key', '' ) ), 0, 32 ), $m[2] ) ) {
			return null;
		}
		$age = $now - (int) $m[1];
		return ( $age < 0 || $age > self::MAX_AGE ) ? null : $age;
	}

	/**
	 * Controlla e inoltra. @param array $in motivo, nome, email, messaggio, privacy, sito (trappola), t (marca)
	 * @return array{0:string,1:string} [stato, testo]: «ok» (anche per i messaggi scartati in silenzio dalla trappola), «errore» (da correggere), «limite».
	 */
	public static function submit( Db $db, array $in, string $ip, ?int $now = null ): array {
		$now = $now ?? time();
		if ( '' !== trim( (string) ( $in['sito'] ?? '' ) ) ) {
			return array( 'ok', '' ); // un programma ha compilato il campo trappola: finge di essere andato bene, non invia nulla
		}
		$age = self::age( (string) ( $in['t'] ?? '' ), $now );
		if ( null === $age ) {
			return array( 'errore', 'Il modulo è scaduto: ricarica la pagina e riprova.' );
		}
		if ( $age < self::MIN_SECONDS ) {
			return array( 'errore', 'Hai compilato il modulo molto in fretta: aspetta qualche secondo e riprova.' );
		}
		$reason = (string) ( $in['motivo'] ?? '' );
		$name   = trim( preg_replace( '/\s+/u', ' ', (string) ( $in['nome'] ?? '' ) ) );
		$email  = trim( (string) ( $in['email'] ?? '' ) );
		$text   = trim( str_replace( "\r\n", "\n", (string) ( $in['messaggio'] ?? '' ) ) );
		if ( ! isset( self::REASONS[ $reason ] ) ) {
			return array( 'errore', 'Scegli il motivo del messaggio.' );
		}
		if ( '' === $name || mb_strlen( $name ) > 120 ) {
			return array( 'errore', 'Scrivi il tuo nome (al massimo 120 caratteri).' );
		}
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || strlen( $email ) > 190 ) {
			return array( 'errore', 'L\'indirizzo email non sembra corretto.' );
		}
		if ( mb_strlen( $text ) < 10 || mb_strlen( $text ) > self::MAX_BODY ) {
			return array( 'errore', 'Il messaggio deve avere tra 10 e ' . self::MAX_BODY . ' caratteri.' );
		}
		if ( empty( $in['privacy'] ) ) {
			return array( 'errore', 'Per inviare il messaggio devi accettare l\'informativa sulla privacy.' );
		}
		if ( preg_match_all( '~https?://|www\.~i', $text ) > self::MAX_LINKS ) {
			return array( 'errore', 'Il messaggio contiene troppi link: scrivine al massimo ' . self::MAX_LINKS . '.' );
		}
		if ( ! RateLimit::hit( $db, 'contatti_ip', $ip, self::PER_IP, $now ) || ! RateLimit::hit( $db, 'contatti_tutti', 'tutti', self::PER_HOUR, $now ) ) {
			return array( 'limite', 'Abbiamo ricevuto molti messaggi in poco tempo: riprova tra un\'ora.' );
		}
		$to      = (string) Legal::vars()['email'];
		$subject = '[Contatti sito – ' . self::REASONS[ $reason ] . '] ' . self::oneLine( $name );
		$body    = "Messaggio dal modulo contatti del sito.\n\nMotivo: " . self::REASONS[ $reason ] . "\nNome: " . self::oneLine( $name ) . "\nEmail per rispondere: " . $email . "\n\n" . $text . "\n";
		if ( ! Mailer::send( $to, $subject, $body, Mailer::BULK, $now, $email ) ) {
			return array( 'errore', 'Non siamo riusciti a inviare il messaggio: riprova tra qualche minuto o scrivi a ' . $to . '.' );
		}
		return array( 'ok', '' );
	}

	/** Toglie gli a-capo: nome e oggetto finiscono nelle intestazioni dell'email. */
	private static function oneLine( string $s ): string {
		return trim( preg_replace( '/[\r\n]+/', ' ', $s ) );
	}
}
