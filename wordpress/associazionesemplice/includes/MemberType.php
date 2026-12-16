<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Le figure gestite dall'associazione.
 *
 *  - founder   Socio fondatore: tessera sempre rinnovata (scadenza a 99 anni, configurabile).
 *  - ordinary  Socio ordinario: tessera valida per un anno sociale (con gennaio, l'anno solare), rinnovata con la quota.
 *  - volunteer Socio e volontario: come l'ordinario, e può tenere le attività.
 *  - athlete   Tesserato sportivo: non è socio; partecipa alle attività con una tessera che vale una stagione sportiva e una quota propria.
 *  - guest     Ospite di un socio: non è socio, partecipa alle attività tramite un socio.
 *  - supporter Sostenitore (non socio): ha fatto una donazione dal sito, esiste solo per la ricevuta; fuori dal libro soci e dal RUNTS.
 */
final class MemberType {
	const FOUNDER   = 'founder';
	const ORDINARY  = 'ordinary';
	const VOLUNTEER = 'volunteer';
	const ATHLETE   = 'athlete';
	const GUEST     = 'guest';
	const GUARDIAN  = 'guardian';
	const SUPPORTER = 'supporter';

	public static function labels(): array {
		return array(
			self::FOUNDER   => 'Socio fondatore',
			self::ORDINARY  => 'Socio ordinario',
			self::VOLUNTEER => 'Socio e volontario',
			self::ATHLETE   => 'Tesserato sportivo (non socio)',
			self::GUEST     => 'Ospite di un socio',
			self::GUARDIAN  => 'Genitore o tutore (non socio)',
			self::SUPPORTER => 'Sostenitore (non socio)',
		);
	}

	/** Tipi che sono soci veri: libro soci, assemblee, voto, cariche, RUNTS. */
	public static function member_types(): array {
		return array( self::FOUNDER, self::ORDINARY, self::VOLUNTEER );
	}

	/** Tipi che hanno una tessera e una quota: i soci e i tesserati sportivi (attività, prenotazioni, certificati, pagamenti). */
	public static function card_types(): array {
		return array( self::FOUNDER, self::ORDINARY, self::VOLUNTEER, self::ATHLETE );
	}

	/** Ha una tessera propria? Vale per i soci e per i tesserati sportivi; per ciò che spetta solo ai soci usare {@see is_member()}. */
	public static function has_card( string $type ): bool {
		return in_array( $type, self::card_types(), true );
	}

	/** Rinnova la tessera pagando una quota? Tutti quelli con la tessera, tranne il fondatore. */
	public static function pays_fee( string $type ): bool {
		return self::has_card( $type ) && ! self::is_auto_renewed( $type );
	}

	/** Chi può entrare nell'area soci: chi ha una tessera e i genitori o tutori (che non sono soci: seguono i figli, senza tessera né quota). */
	public static function can_login( string $type ): bool {
		return self::has_card( $type ) || self::GUARDIAN === $type;
	}

	public static function label( string $type ): string {
		$l = self::labels();
		return $l[ $type ] ?? $type;
	}

	public static function is_valid( string $type ): bool {
		return isset( self::labels()[ $type ] );
	}

	public static function is_member( string $type ): bool {
		return in_array( $type, self::member_types(), true );
	}

	/** Solo i "soci e volontari" tengono le attività. */
	public static function can_teach( string $type ): bool {
		return self::VOLUNTEER === $type;
	}

	/** Il fondatore ha la tessera sempre rinnovata, senza pagare la quota ogni anno. */
	public static function is_auto_renewed( string $type ): bool {
		return self::FOUNDER === $type;
	}

	/** Indica i tipi che hanno un accesso: l'email resta facoltativa (senza, il socio si attiva con un link da mandare su WhatsApp). */
	public static function requires_email( string $type ): bool {
		return self::has_card( $type );
	}

	public static function requires_host( string $type ): bool {
		return self::GUEST === $type;
	}

	/** Riconosce il tipo da testo libero (import CSV). Null se non riconosciuto. */
	public static function from_text( string $text ): ?string {
		$n = Text::normalize( $text );
		$map = array(
			'fondatore' => self::FOUNDER, 'sociofondatore' => self::FOUNDER, 'fondatrice' => self::FOUNDER,
			'ordinario' => self::ORDINARY, 'socioordinario' => self::ORDINARY, 'ordinaria' => self::ORDINARY, 'socio' => self::ORDINARY,
			'volontario' => self::VOLUNTEER, 'volontaria' => self::VOLUNTEER, 'sociovolontario' => self::VOLUNTEER,
			'socioevolontario' => self::VOLUNTEER, 'socievolontari' => self::VOLUNTEER, 'sociaevolontaria' => self::VOLUNTEER,
			'tesserato' => self::ATHLETE, 'tesserata' => self::ATHLETE, 'tesseratosportivo' => self::ATHLETE, 'tesseratasportiva' => self::ATHLETE, 'tesseratononsocio' => self::ATHLETE, 'atleta' => self::ATHLETE,
			'ospite' => self::GUEST, 'ospitediunsocio' => self::GUEST,
		);
		return $map[ $n ] ?? null;
	}
}
