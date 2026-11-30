<?php
use AssociazioneSemplice\Pdf;
use AssociazioneSemplice\SignatureImage as S;
use PHPUnit\Framework\TestCase;

/** Sistemazione della firma: immagini di prova generate con GD (foglio bianco, tratti scuri), PNG in uscita leggibile dal PDF. */
final class SignatureImageTest extends TestCase {

	protected function setUp(): void {
		if ( ! S::gd_available() ) {
			$this->markTestSkipped( 'GD non disponibile' );
		}
	}

	/** Foglio quasi bianco (con un po' di grana) e una «firma» scura. @return string JPEG o PNG */
	private function photo( int $w, int $h, bool $ink = true, string $format = 'jpeg', int $paper = 238, array $color = array( 25, 25, 30 ), int $scale = 1 ) {
		$im = imagecreatetruecolor( $w, $h );
		imagefill( $im, 0, 0, imagecolorallocate( $im, $paper, $paper, $paper - 4 ) );
		mt_srand( 7 );
		for ( $i = 0; $i < 3000; $i++ ) { // grana del foglio
			$g = $paper - mt_rand( 0, 12 );
			imagesetpixel( $im, mt_rand( 0, $w - 1 ), mt_rand( 0, $h - 1 ), imagecolorallocate( $im, $g, $g, $g ) );
		}
		if ( $ink ) {
			$c = imagecolorallocate( $im, $color[0], $color[1], $color[2] );
			imagesetthickness( $im, 4 * $scale );
			$x0 = (int) ( 0.25 * $w );
			$y0 = (int) ( 0.45 * $h );
			for ( $k = 0; $k < 6; $k++ ) { // onde come una firma corsiva
				imagearc( $im, $x0 + $k * 50 * $scale, $y0, 60 * $scale, 50 * $scale, 180, 360, $c );
				imagearc( $im, $x0 + $k * 50 * $scale + 25 * $scale, $y0, 60 * $scale, 50 * $scale, 0, 180, $c );
			}
			imageline( $im, $x0 - 10 * $scale, $y0 + 40 * $scale, $x0 + 320 * $scale, $y0 + 30 * $scale, $c );
		}
		ob_start();
		if ( 'png' === $format ) {
			imagepng( $im );
		} else {
			imagejpeg( $im, null, 90 );
		}
		imagedestroy( $im );
		return (string) ob_get_clean();
	}

	/** Pixel (r, g, b, alfa 0..255) del PNG in uscita, letto con GD. */
	private function pixels( string $png ): array {
		$im  = imagecreatefromstring( $png );
		$out = array( 'transparent' => 0, 'ink' => 0, 'light_opaque' => 0, 'total' => imagesx( $im ) * imagesy( $im ) );
		for ( $y = 0; $y < imagesy( $im ); $y++ ) {
			for ( $x = 0; $x < imagesx( $im ); $x++ ) {
				$c = imagecolorat( $im, $x, $y );
				$a = ( $c >> 24 ) & 0x7F;
				$l = 0.299 * ( ( $c >> 16 ) & 0xFF ) + 0.587 * ( ( $c >> 8 ) & 0xFF ) + 0.114 * ( $c & 0xFF );
				if ( 127 === $a ) {
					$out['transparent']++;
				} elseif ( 0 === $a ) {
					$out['ink']++;
					if ( $l > 100 ) {
						$out['light_opaque']++;
					}
				}
			}
		}
		imagedestroy( $im );
		return $out;
	}

	public function test_white_paper_with_dark_strokes_gives_a_cropped_transparent_png(): void {
		$src = $this->photo( 900, 600 );
		$r   = S::clean( $src );
		$this->assertSame( "\x89PNG\r\n\x1a\n", substr( $r['png'], 0, 8 ) );
		$this->assertLessThanOrEqual( 600, $r['w'] );
		$this->assertLessThan( 600, $r['h'], 'i margini vuoti sono tagliati' );
		$this->assertLessThan( 450, $r['w'], 'ritagliata attorno all\'inchiostro (la firma è larga circa 330 pixel)' );
		$this->assertGreaterThan( 300, $r['w'] );
		$p = $this->pixels( $r['png'] );
		$this->assertGreaterThan( 0.5 * $p['total'], $p['transparent'], 'lo sfondo chiaro è trasparente' );
		$this->assertGreaterThan( 100, $p['ink'], 'l\'inchiostro resta, pieno' );
		$this->assertSame( 0, $p['light_opaque'], 'l\'inchiostro è scuro' );
		$img = Pdf::load_image( $r['png'] );
		$this->assertIsArray( $img, 'il PDF sa leggere il PNG' );
		$this->assertSame( $r['w'], $img['w'] );
		$this->assertArrayHasKey( 'smask', $img, 'con la trasparenza' );
		// IHDR: 8 bit, RGBA (6), non interlacciato
		$this->assertSame( array( 8, 6, 0 ), array( ord( $r['png'][24] ), ord( $r['png'][25] ), ord( $r['png'][28] ) ) );
	}

	public function test_large_photo_is_reduced_to_600_pixels(): void {
		$r = S::clean( $this->photo( 1600, 900, true, 'png', 240, array( 25, 25, 30 ), 3 ) ); // firma larga circa 1000 pixel
		$this->assertSame( 600, $r['w'] );
		$this->assertLessThanOrEqual( 300, $r['h'] );
		$this->assertIsArray( Pdf::load_image( $r['png'] ) );
	}

	public function test_blue_ink_stays_dark_blue(): void {
		$r  = S::clean( $this->photo( 900, 600, true, 'png', 238, array( 30, 50, 170 ) ) );
		$im = imagecreatefromstring( $r['png'] );
		$blue = false;
		for ( $y = 0; $y < imagesy( $im ) && ! $blue; $y++ ) {
			for ( $x = 0; $x < imagesx( $im ); $x++ ) {
				$c = imagecolorat( $im, $x, $y );
				if ( 0 === ( ( $c >> 24 ) & 0x7F ) ) {
					$blue = ( $c & 0xFF ) > ( ( $c >> 16 ) & 0xFF ) + 40;
					break;
				}
			}
		}
		imagedestroy( $im );
		$this->assertTrue( $blue, 'una firma a penna blu resta blu scuro' );
	}

	public function test_all_white_image_is_rejected(): void {
		try {
			S::clean( $this->photo( 900, 600, false ) );
			$this->fail( 'un foglio bianco non è una firma' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertSame( S::MSG_NOT_FOUND, $e->getMessage() );
		}
	}

	public function test_all_dark_image_is_rejected(): void {
		$im = imagecreatetruecolor( 400, 300 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 20, 20, 20 ) );
		ob_start();
		imagepng( $im );
		imagedestroy( $im );
		$this->expectExceptionMessage( S::MSG_NOT_FOUND );
		S::clean( (string) ob_get_clean() );
	}

	public function test_tiny_signature_is_rejected(): void {
		$im = imagecreatetruecolor( 1200, 900 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 240, 240, 240 ) );
		$c = imagecolorallocate( $im, 20, 20, 20 );
		imagesetthickness( $im, 3 );
		imageline( $im, 600, 450, 660, 455, $c ); // 60 pixel su 1200
		imageline( $im, 600, 455, 640, 470, $c );
		ob_start();
		imagepng( $im );
		imagedestroy( $im );
		$this->expectExceptionMessage( S::MSG_TOO_SMALL );
		S::clean( (string) ob_get_clean() );
	}

	public function test_not_an_image_and_too_big(): void {
		try {
			S::clean( '%PDF-1.4 non è un\'immagine' );
			$this->fail( 'un PDF non si accetta' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertSame( S::MSG_UNREADABLE, $e->getMessage() );
		}
		$this->expectExceptionMessage( S::MSG_TOO_BIG );
		S::clean( "\x89PNG\r\n\x1a\n" . str_repeat( 'x', S::MAX_BYTES ) );
	}

	public function test_without_gd_only_a_transparent_png_is_accepted(): void {
		$ready = S::clean( $this->photo( 900, 600 ) )['png']; // già sistemata: trasparente
		$plain = S::clean( $ready, false );
		$this->assertSame( $ready, $plain['png'], 'il PNG trasparente si tiene com\'è' );
		try {
			S::clean( $this->photo( 900, 600 ), false );
			$this->fail( 'senza GD una foto JPEG non si accetta' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertSame( S::MSG_NO_GD, $e->getMessage() );
		}
		$this->expectExceptionMessage( S::MSG_NO_GD );
		S::clean( $this->photo( 900, 600, true, 'png' ), false ); // PNG senza trasparenza
	}

	public function test_exif_orientation_is_read_without_the_exif_extension(): void {
		$this->assertSame( 1, S::exif_orientation( $this->photo( 200, 100 ) ), 'senza EXIF: già dritta' );
		$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'v', 0x0112 ) . pack( 'v', 3 ) . pack( 'V', 1 ) . pack( 'v', 6 ) . "\0\0" . pack( 'V', 0 );
		$app1 = "Exif\0\0" . $tiff;
		$jpeg = $this->photo( 200, 100 );
		$with = "\xFF\xD8" . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 );
		$this->assertSame( 6, S::exif_orientation( $with ) );
		$mm   = 'MM' . pack( 'n', 42 ) . pack( 'N', 8 ) . pack( 'n', 1 ) . pack( 'n', 0x0112 ) . pack( 'n', 3 ) . pack( 'N', 1 ) . pack( 'n', 8 ) . "\0\0" . pack( 'N', 0 );
		$app1 = "Exif\0\0" . $mm;
		$this->assertSame( 8, S::exif_orientation( "\xFF\xD8\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 ) ) );
	}

	public function test_rotated_photo_is_straightened(): void {
		// Foto «sdraiata» (più alta che larga) con l'EXIF che dice di girarla di 90° in senso orario: la firma esce più larga che alta.
		$im = imagecreatefromstring( $this->photo( 900, 600 ) );
		$r  = imagerotate( $im, 90, 0 );
		ob_start();
		imagejpeg( $r, null, 90 );
		$jpeg = (string) ob_get_clean();
		imagedestroy( $im );
		imagedestroy( $r );
		$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'v', 0x0112 ) . pack( 'v', 3 ) . pack( 'V', 1 ) . pack( 'v', 6 ) . "\0\0" . pack( 'V', 0 );
		$app1 = "Exif\0\0" . $tiff;
		$out  = S::clean( "\xFF\xD8\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 ) );
		$this->assertGreaterThan( $out['h'], $out['w'] );
	}
}
