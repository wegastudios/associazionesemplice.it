<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Regole del verbale firmato (senza WordPress, provate da sole): stato della firma, tipi di file ammessi e lettura della firma digitale PAdES dentro
 * un PDF (nome e data, come sono scritti nel file). Il plugin non verifica la validità legale della firma (catena dei certificati, revoca): per quella
 * si usa un servizio di verifica. Decisione del titolare del 14/12/2026: proposta a costo zero, nessun fornitore a pagamento.
 */
final class MinuteSignRules {

	const UNSIGNED = '';
	const DIGITAL  = 'digital';
	const HAND     = 'hand';

	const EXTENSIONS = array( 'pdf', 'jpg', 'jpeg', 'png' );
	const MAX_NAMES  = 5;

	/** @return array<string,string> stato => nome che si legge */
	public static function labels(): array {
		return array( self::UNSIGNED => 'Da firmare', self::DIGITAL => 'Firmato digitalmente', self::HAND => 'Firmato a mano (scansione)' );
	}

	public static function label( ?string $kind ): string {
		return self::labels()[ (string) $kind ] ?? self::labels()[ self::UNSIGNED ];
	}

	public static function extension_ok( string $ext ): bool {
		return in_array( strtolower( $ext ), self::EXTENSIONS, true );
	}

	/**
	 * Cerca nel PDF una firma digitale (dizionario /Type /Sig con /ByteRange) e ne legge nomi e date come scritti nel file.
	 *
	 * @return array{signed:bool,names:string[],dates:string[]}
	 */
	public static function pades( string $pdf ): array {
		$signed = 1 === preg_match( '#/Type\s*/Sig\b#', $pdf ) && 1 === preg_match( '#/ByteRange\s*\[#', $pdf );
		$names  = array();
		$dates  = array();
		if ( $signed ) {
			if ( preg_match_all( '#/Name\s*\(((?:\\\\.|[^\\\\)])*)\)#s', $pdf, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$n = self::pdf_string( $raw );
					if ( '' !== $n && ! in_array( $n, $names, true ) ) {
						$names[] = $n;
					}
				}
			}
			if ( preg_match_all( '#/M\s*\(D:(\d{4})(\d{2})(\d{2})#', $pdf, $d, PREG_SET_ORDER ) ) {
				foreach ( $d as $x ) {
					$ymd = $x[1] . '-' . $x[2] . '-' . $x[3];
					if ( checkdate( (int) $x[2], (int) $x[3], (int) $x[1] ) && ! in_array( $ymd, $dates, true ) ) {
						$dates[] = $ymd;
					}
				}
			}
		}
		return array( 'signed' => $signed, 'names' => array_slice( $names, 0, self::MAX_NAMES ), 'dates' => array_slice( $dates, 0, self::MAX_NAMES ) );
	}

	/** Stato da salvare: digitale se il PDF ha una firma, altrimenti firmato a mano (scansione o foto). */
	public static function kind_for( string $ext, bool $pades ): string {
		return 'pdf' === strtolower( $ext ) && $pades ? self::DIGITAL : self::HAND;
	}

	/** Testo di una stringa PDF tra parentesi: sequenze di escape, UTF-16 con BOM, solo caratteri stampabili, al più 120. */
	public static function pdf_string( string $raw ): string {
		$s = preg_replace_callback(
			'#\\\\([nrtbf()\\\\]|[0-7]{1,3})#',
			function ( $m ) {
				$map = array( 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c", '(' => '(', ')' => ')', '\\' => '\\' );
				return $map[ $m[1] ] ?? chr( octdec( $m[1] ) & 0xFF );
			},
			$raw
		);
		$s = (string) $s;
		if ( "\xFE\xFF" === substr( $s, 0, 2 ) && function_exists( 'mb_convert_encoding' ) ) {
			$s = (string) mb_convert_encoding( substr( $s, 2 ), 'UTF-8', 'UTF-16BE' );
		} elseif ( ! preg_match( '//u', $s ) && function_exists( 'mb_convert_encoding' ) ) {
			$s = (string) mb_convert_encoding( $s, 'UTF-8', 'ISO-8859-1' );
		}
		$s = trim( (string) preg_replace( '/[^\P{C}]+/u', ' ', $s ) );
		return mb_substr( $s, 0, 120 );
	}
}
