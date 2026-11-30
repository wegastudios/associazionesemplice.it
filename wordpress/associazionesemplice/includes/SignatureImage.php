<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Sistemazione dell'immagine di una firma per gli attestati: da una foto o da una scansione (JPG o PNG) a un PNG con lo sfondo trasparente,
 * l'inchiostro scuro, i margini tagliati e al massimo 600 pixel di larghezza. Senza la libreria GD si accetta solo un PNG già trasparente.
 *
 * Logica pura, senza WordPress (la usa {@see Signatures}). Il PNG in uscita è sempre a 8 bit RGBA non interlacciato: lo legge {@see Pdf::load_image()}.
 */
final class SignatureImage {

	/** Peso massimo del file caricato. */
	const MAX_BYTES = 5242880;

	/** Larghezza e altezza massime della firma sistemata. */
	const OUT_W = 600;
	const OUT_H = 300;

	/** Lato massimo dell'immagine su cui si lavora (le foto del telefono si riducono prima: più veloce, stesso risultato). */
	const WORK = 1200;

	/** Senza GD: lato massimo del PNG trasparente accettato così com'è. */
	const PLAIN_MAX_W = 1200;
	const PLAIN_MAX_H = 600;

	const MSG_NOT_FOUND = 'Non trovo la firma nell\'immagine: usa una foto con la firma in nero su foglio bianco, ben illuminata.';
	const MSG_TOO_SMALL = 'La firma è troppo piccola nell\'immagine: fotografala più da vicino, in modo che occupi quasi tutta la foto.';
	const MSG_TOO_BIG   = 'L\'immagine è troppo grande: il massimo è 5 MB.';
	const MSG_UNREADABLE = 'Non riesco a leggere l\'immagine: carica un file JPG o PNG.';
	const MSG_NO_GD     = 'Questo server non può sistemare le immagini (manca la libreria GD di PHP): carica un PNG con lo sfondo già trasparente, largo al massimo 1200 pixel.';

	/** Il server può sistemare le immagini? */
	public static function gd_available(): bool {
		return function_exists( 'imagecreatefromstring' ) && function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagecopyresampled' );
	}

	/**
	 * Dal file caricato al PNG della firma.
	 *
	 * @param string    $bytes contenuto del file caricato
	 * @param bool|null $gd    usare GD (null = se c'è): le prove lo spengono per controllare la strada senza GD
	 * @return array{png:string,w:int,h:int}
	 * @throws \InvalidArgumentException con un messaggio da mostrare così com'è
	 */
	public static function clean( string $bytes, ?bool $gd = null ): array {
		if ( strlen( $bytes ) > self::MAX_BYTES ) {
			throw new \InvalidArgumentException( self::MSG_TOO_BIG ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- frase fissa, mostrata solo dopo esc_html
		}
		if ( '' === $bytes || ! self::is_jpeg( $bytes ) && ! self::is_png( $bytes ) ) {
			throw new \InvalidArgumentException( self::MSG_UNREADABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- frase fissa, mostrata solo dopo esc_html
		}
		$gd = null === $gd ? self::gd_available() : ( $gd && self::gd_available() );
		return $gd ? self::with_gd( $bytes ) : self::without_gd( $bytes );
	}

	public static function is_jpeg( string $b ): bool {
		return "\xFF\xD8\xFF" === substr( $b, 0, 3 );
	}

	public static function is_png( string $b ): bool {
		return "\x89PNG\r\n\x1a\n" === substr( $b, 0, 8 );
	}

	// ---------- Senza GD ----------

	/** Senza GD si accetta solo un PNG già trasparente (con il canale alfa), non troppo grande. */
	private static function without_gd( string $bytes ): array {
		$img = self::is_png( $bytes ) ? Pdf::load_image( $bytes ) : null;
		if ( ! $img || empty( $img['smask'] ) || $img['w'] > self::PLAIN_MAX_W || $img['h'] > self::PLAIN_MAX_H ) {
			throw new \InvalidArgumentException( self::MSG_NO_GD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- frase fissa, mostrata solo dopo esc_html
		}
		return array( 'png' => $bytes, 'w' => (int) $img['w'], 'h' => (int) $img['h'] );
	}

	// ---------- Con GD ----------

	private static function with_gd( string $bytes ): array {
		$src = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- un file rovinato dà un avviso di GD: si risponde con il messaggio chiaro
		if ( ! $src ) {
			throw new \InvalidArgumentException( self::MSG_UNREADABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- frase fissa, mostrata solo dopo esc_html
		}
		$src = self::to_truecolor( $src );
		if ( self::is_jpeg( $bytes ) ) {
			$src = self::orient( $src, self::exif_orientation( $bytes ) );
		}
		$src = self::fit( $src, self::WORK, self::WORK );
		$w   = imagesx( $src );
		$h   = imagesy( $src );

		// Scala di grigi (un pixel trasparente vale bianco) e istogramma.
		$lum  = ''; // un byte per pixel: poca memoria anche con una foto grande
		$hist = array_fill( 0, 256, 0 );
		$rgb  = array( 0, 0, 0 );
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				$c = imagecolorat( $src, $x, $y );
				$a = ( $c >> 24 ) & 0x7F; // 0 = pieno, 127 = trasparente
				$r = ( $c >> 16 ) & 0xFF;
				$g = ( $c >> 8 ) & 0xFF;
				$b = $c & 0xFF;
				$l = (int) round( 0.299 * $r + 0.587 * $g + 0.114 * $b );
				if ( $a > 0 ) {
					$l = (int) round( $l + ( 255 - $l ) * $a / 127 );
				}
				$lum .= chr( $l );
				$hist[ $l ]++;
			}
		}
		$n    = $w * $h;
		$bg   = self::percentile( $hist, $n, 0.90 ); // lo sfondo: il foglio occupa quasi tutta la foto
		$dark = self::darkest( $hist, max( 20, (int) ( $n * 0.0002 ) ) ); // l'inchiostro più scuro (qualche pixel isolato non conta)
		if ( $bg < 110 || $bg - $dark < 60 ) { // tutta scura, oppure senza differenza tra foglio e tratti
			imagedestroy( $src );
			throw new \InvalidArgumentException( self::MSG_NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- frase fissa, mostrata solo dopo esc_html
		}
		$hi = $dark + (int) round( ( $bg - $dark ) * 0.60 ); // sopra: sfondo (trasparente)
		$lo = $dark + (int) round( ( $bg - $dark ) * 0.30 ); // sotto: inchiostro pieno; in mezzo, bordo sfumato

		// Riquadro dell'inchiostro e colore medio dei tratti.
		$x0 = $w;
		$y0 = $h;
		$x1 = -1;
		$y1 = -1;
		$ink = 0;
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				if ( ord( $lum[ $y * $w + $x ] ) >= $lo ) {
					continue;
				}
				$ink++;
				$x0 = min( $x0, $x );
				$x1 = max( $x1, $x );
				$y0 = min( $y0, $y );
				$y1 = max( $y1, $y );
				if ( 0 === $ink % 7 ) { // un campione basta per il colore
					$c       = imagecolorat( $src, $x, $y );
					$rgb[0] += ( $c >> 16 ) & 0xFF;
					$rgb[1] += ( $c >> 8 ) & 0xFF;
					$rgb[2] += $c & 0xFF;
				}
			}
		}
		if ( $ink < 30 || $ink > 0.35 * $n ) { // niente tratti, oppure tanto scuro da non essere una firma su un foglio
			imagedestroy( $src );
			throw new \InvalidArgumentException( self::MSG_NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- frase fissa, mostrata solo dopo esc_html
		}
		$bw = $x1 - $x0 + 1;
		$bh = $y1 - $y0 + 1;
		if ( $bw < 100 || $bh < 15 || $bw < 0.08 * $w ) {
			imagedestroy( $src );
			throw new \InvalidArgumentException( self::MSG_TOO_SMALL ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- frase fissa, mostrata solo dopo esc_html
		}
		$samples = max( 1, intdiv( $ink, 7 ) );
		$blue    = $rgb[2] / $samples > $rgb[0] / $samples + 25;
		$color   = $blue ? array( 20, 40, 110 ) : array( 17, 17, 17 ); // blu scuro se la firma è a penna blu, altrimenti quasi nero

		// Ritaglio con un piccolo margine, inchiostro con la sua trasparenza.
		$m  = max( 6, (int) round( 0.04 * max( $bw, $bh ) ) );
		$cx = max( 0, $x0 - $m );
		$cy = max( 0, $y0 - $m );
		$cw = min( $w, $x1 + $m + 1 ) - $cx;
		$ch = min( $h, $y1 + $m + 1 ) - $cy;
		$cut = imagecreatetruecolor( $cw, $ch );
		imagealphablending( $cut, false );
		imagesavealpha( $cut, true );
		for ( $y = 0; $y < $ch; $y++ ) {
			for ( $x = 0; $x < $cw; $x++ ) {
				$l = ord( $lum[ ( $y + $cy ) * $w + $x + $cx ] );
				if ( $l >= $hi ) {
					$alpha = 127;
				} elseif ( $l <= $lo ) {
					$alpha = 0;
				} else {
					$alpha = (int) round( 127 * ( $l - $lo ) / ( $hi - $lo ) );
				}
				imagesetpixel( $cut, $x, $y, ( $alpha << 24 ) | ( $color[0] << 16 ) | ( $color[1] << 8 ) | $color[2] );
			}
		}
		imagedestroy( $src );
		unset( $lum );
		$cut = self::fit( $cut, self::OUT_W, self::OUT_H );
		$out = self::encode( $cut );
		$res = array( 'png' => $out, 'w' => imagesx( $cut ), 'h' => imagesy( $cut ) );
		imagedestroy( $cut );
		return $res;
	}

	/** Il valore sotto cui sta la quota $q dei pixel. */
	private static function percentile( array $hist, int $n, float $q ): int {
		return self::darkest( $hist, max( 1, (int) ceil( $n * $q ) ) );
	}

	/** Il valore più scuro raggiunto da almeno $want pixel. */
	private static function darkest( array $hist, int $want ): int {
		$acc = 0;
		foreach ( $hist as $v => $count ) {
			$acc += $count;
			if ( $acc >= $want ) {
				return (int) $v;
			}
		}
		return 255;
	}

	/** Un'immagine a tavolozza (PNG indicizzato, GIF) diventa a colori pieni con la trasparenza. @param resource|\GdImage $im @return resource|\GdImage */
	private static function to_truecolor( $im ) {
		if ( imageistruecolor( $im ) ) {
			return $im;
		}
		$w  = imagesx( $im );
		$h  = imagesy( $im );
		$tc = imagecreatetruecolor( $w, $h );
		imagealphablending( $tc, false );
		imagesavealpha( $tc, true );
		imagefill( $tc, 0, 0, imagecolorallocatealpha( $tc, 255, 255, 255, 127 ) );
		imagecopy( $tc, $im, 0, 0, 0, 0, $w, $h );
		imagedestroy( $im );
		return $tc;
	}

	/** Riduce (mai ingrandisce) per stare in $max_w × $max_h, tenendo la trasparenza. @param resource|\GdImage $im @return resource|\GdImage */
	private static function fit( $im, int $max_w, int $max_h ) {
		$w = imagesx( $im );
		$h = imagesy( $im );
		$k = min( 1, $max_w / $w, $max_h / $h );
		if ( $k >= 1 ) {
			return $im;
		}
		$nw = max( 1, (int) round( $w * $k ) );
		$nh = max( 1, (int) round( $h * $k ) );
		$to = imagecreatetruecolor( $nw, $nh );
		imagealphablending( $to, false );
		imagesavealpha( $to, true );
		imagefill( $to, 0, 0, imagecolorallocatealpha( $to, 255, 255, 255, 127 ) );
		imagecopyresampled( $to, $im, 0, 0, 0, 0, $nw, $nh, $w, $h );
		imagedestroy( $im );
		return $to;
	}

	/**
	 * Raddrizza una foto secondo l'orientamento EXIF (1 = già dritta). @param resource|\GdImage $im @return resource|\GdImage
	 */
	private static function orient( $im, int $o ) {
		$bg = imagecolorallocatealpha( $im, 255, 255, 255, 127 );
		switch ( $o ) {
			case 2:
				imageflip( $im, IMG_FLIP_HORIZONTAL );
				break;
			case 3:
				$im = self::rotate( $im, 180, $bg );
				break;
			case 4:
				imageflip( $im, IMG_FLIP_VERTICAL );
				break;
			case 5:
				$im = self::rotate( $im, 270, $bg );
				imageflip( $im, IMG_FLIP_HORIZONTAL );
				break;
			case 6:
				$im = self::rotate( $im, 270, $bg ); // imagerotate gira in senso antiorario: 270 = 90 in senso orario
				break;
			case 7:
				$im = self::rotate( $im, 90, $bg );
				imageflip( $im, IMG_FLIP_HORIZONTAL );
				break;
			case 8:
				$im = self::rotate( $im, 90, $bg );
				break;
		}
		return $im;
	}

	/** @param resource|\GdImage $im @return resource|\GdImage */
	private static function rotate( $im, int $deg, int $bg ) {
		$r = imagerotate( $im, $deg, $bg );
		if ( ! $r ) {
			return $im;
		}
		imagedestroy( $im );
		return $r;
	}

	/**
	 * Orientamento scritto nei dati EXIF di un JPEG (etichetta 0x0112 della prima cartella), senza l'estensione exif di PHP. 1 se non c'è.
	 */
	public static function exif_orientation( string $b ): int {
		$len = strlen( $b );
		$pos = 2;
		while ( $pos + 4 <= $len && "\xFF" === $b[ $pos ] ) {
			$marker = ord( $b[ $pos + 1 ] );
			$size   = ( ord( $b[ $pos + 2 ] ) << 8 ) + ord( $b[ $pos + 3 ] );
			if ( 0xDA === $marker || $size < 2 ) { // inizio dei dati dell'immagine: niente EXIF prima
				break;
			}
			if ( 0xE1 === $marker && "Exif\0\0" === substr( $b, $pos + 4, 6 ) ) {
				return self::tiff_orientation( substr( $b, $pos + 10, $size - 8 ) );
			}
			$pos += 2 + $size;
		}
		return 1;
	}

	private static function tiff_orientation( string $t ): int {
		if ( strlen( $t ) < 8 ) {
			return 1;
		}
		$le  = 'II' === substr( $t, 0, 2 );
		$u16 = function ( int $o ) use ( $t, $le ): int {
			$v = unpack( $le ? 'v' : 'n', substr( $t, $o, 2 ) );
			return (int) $v[1];
		};
		$u32 = function ( int $o ) use ( $t, $le ): int {
			$v = unpack( $le ? 'V' : 'N', substr( $t, $o, 4 ) );
			return (int) $v[1];
		};
		$ifd = $u32( 4 );
		if ( $ifd + 2 > strlen( $t ) ) {
			return 1;
		}
		$count = $u16( $ifd );
		for ( $i = 0; $i < $count; $i++ ) {
			$e = $ifd + 2 + $i * 12;
			if ( $e + 12 > strlen( $t ) ) {
				break;
			}
			if ( 0x0112 === $u16( $e ) ) {
				$v = $u16( $e + 8 );
				return $v >= 1 && $v <= 8 ? $v : 1;
			}
		}
		return 1;
	}

	/**
	 * Scrive il PNG a mano (8 bit RGBA, non interlacciato, righe senza filtro): sempre lo stesso formato, qualunque cosa faccia la GD del server.
	 *
	 * @param resource|\GdImage $im
	 */
	private static function encode( $im ): string {
		$w   = imagesx( $im );
		$h   = imagesy( $im );
		$raw = '';
		for ( $y = 0; $y < $h; $y++ ) {
			$row = "\0";
			for ( $x = 0; $x < $w; $x++ ) {
				$c    = imagecolorat( $im, $x, $y );
				$a    = ( $c >> 24 ) & 0x7F;
				$row .= chr( ( $c >> 16 ) & 0xFF ) . chr( ( $c >> 8 ) & 0xFF ) . chr( $c & 0xFF ) . chr( 255 - (int) round( $a * 255 / 127 ) );
			}
			$raw .= $row;
		}
		return "\x89PNG\r\n\x1a\n"
			. self::chunk( 'IHDR', pack( 'NNCCCCC', $w, $h, 8, 6, 0, 0, 0 ) )
			. self::chunk( 'IDAT', (string) gzcompress( $raw, 9 ) )
			. self::chunk( 'IEND', '' );
	}

	private static function chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) & 0xFFFFFFFF );
	}
}
