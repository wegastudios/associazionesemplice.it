<?php
namespace Portale;

/**
 * Toglie dai registri del portale le righe più vecchie di N giorni (decisione di Luca, 10/12/2026: registri tecnici «fino a 90 giorni»).
 * Riconosce le date `[17-Oct-2026 12:16:53 …]` (log PHP) e `2026-11-01T…` (lavori pianificati). Una riga senza data prende quella della
 * riga datata che la precede (a inizio file, della prima che segue); se in tutto il file non c'è nessuna data non si tocca nulla.
 */
final class LogPrune {

	public const DAYS = 90;

	/** Giorno (Y-m-d) iniziale della riga, o null. */
	public static function dayOf( string $line ): ?string {
		if ( 1 === preg_match( '/^\[(\d{2})-([A-Za-z]{3})-(\d{4})[ \]]/', $line, $m ) ) {
			$t = strtotime( $m[1] . ' ' . $m[2] . ' ' . $m[3] . ' UTC' );
			return false === $t ? null : gmdate( 'Y-m-d', $t );
		}
		if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})[T ]/', $line, $m ) ) {
			return $m[1];
		}
		return null;
	}

	/**
	 * Il testo del file senza le righe più vecchie di `$days` giorni, e quante ne ha tolte. @return array{0:string,1:int}
	 */
	public static function filter( string $text, int $now, int $days = self::DAYS ): array {
		$cut   = gmdate( 'Y-m-d', $now - $days * 86400 );
		$lines = preg_split( '/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		$days_ = array();
		$prev  = null;
		foreach ( $lines as $i => $l ) {
			$d = self::dayOf( $l );
			$days_[ $i ] = $d ?? $prev;
			$prev        = $d ?? $prev;
		}
		$next = null;
		for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
			if ( null === $days_[ $i ] ) {
				$days_[ $i ] = $next; // righe senza data a inizio file: la data della prima riga datata che segue
			} elseif ( null !== self::dayOf( $lines[ $i ] ) ) {
				$next = $days_[ $i ];
			}
		}
		$keep = '';
		$cuts = 0;
		foreach ( $lines as $i => $l ) {
			if ( null !== $days_[ $i ] && $days_[ $i ] < $cut ) {
				++$cuts;
				continue;
			}
			$keep .= $l;
		}
		return array( $keep, $cuts );
	}

	/**
	 * Un file: in prova non scrive niente; con `$apply` riscrive il file (via file temporaneo, stessi permessi). @return int righe tolte (o da togliere)
	 */
	public static function file( string $path, int $now, bool $apply, int $days = self::DAYS ): int {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return 0;
		}
		list( $keep, $cuts ) = self::filter( (string) file_get_contents( $path ), $now, $days );
		if ( $apply && $cuts > 0 ) {
			$tmp = $path . '.tmp' . getmypid();
			if ( false === file_put_contents( $tmp, $keep ) ) {
				throw new \RuntimeException( 'scrittura non riuscita: ' . basename( $path ) );
			}
			@chmod( $tmp, (int) ( fileperms( $path ) & 0777 ) );
			rename( $tmp, $path );
		}
		return $cuts;
	}
}
