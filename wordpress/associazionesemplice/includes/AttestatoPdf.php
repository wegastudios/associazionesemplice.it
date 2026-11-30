<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Il PDF di un attestato di partecipazione (Associazione Semplice Pro): A4 verticale, sobrio. In alto logo, nome e codice fiscale dell'associazione;
 * al centro titolo, testo e numero con la data di rilascio; in basso le firme (una o due colonne) e la riga in fondo.
 *
 * Il PDF non si conserva: si rigenera ogni volta dal registro ({@see Attestati::document()}). Le firme si leggono decifrate solo in memoria.
 */
final class AttestatoPdf {

	/** Margine laterale del testo, in punti. */
	const MARGIN = 78.0;

	/** Righe di separazione e testi secondari. */
	const GRAY      = 0.55;
	const TEXT_GRAY = '#555555';

	/**
	 * Il PDF dell'attestato con quel numero del registro, con il nome del file da scaricare.
	 *
	 * @return array{pdf:string,filename:string}
	 * @throws \InvalidArgumentException se l'attestato non c'è più
	 */
	public static function for_record( int $id ): array {
		$doc = Attestati::document( $id );
		return array( 'pdf' => self::build( $doc ), 'filename' => self::filename( $doc ) );
	}

	/** «attestato-12-2026.pdf». */
	public static function filename( array $doc ): string {
		return 'attestato-' . str_replace( '/', '-', (string) ( $doc['number'] ?? '' ) ) . '.pdf';
	}

	/**
	 * I byte del PDF, dai dati di {@see Attestati::document()}.
	 *
	 * @param array $doc number, issued_on, title, text, footer, association, tax_code, signers (role, person_id, name, label)
	 * @param array<int,string>|null $signatures person_id => PNG della firma (per le prove); null = si leggono dalle firme salvate
	 */
	public static function build( array $doc, ?array $signatures = null ): string {
		$pdf = new Pdf();
		$pdf->compress();
		$w = Pdf::W;
		$h = Pdf::H;

		// Cornice sottile, doppia: grigia fuori, più chiara dentro
		self::frame( $pdf, 26.0, 0.7, self::GRAY );
		self::frame( $pdf, 31.0, 0.35, 0.78 );

		// Intestazione: logo (se c'è), nome e codice fiscale dell'associazione
		$y    = 62.0;
		$logo = self::logo();
		if ( $logo ) {
			list( $lw, $lh ) = self::fit( (float) $logo['w'], (float) $logo['h'], 150.0, 64.0 );
			$pdf->image( $logo, ( $w - $lw ) / 2, $y, $lw, $lh, 'logo' );
			$y += $lh + 16;
		}
		$assoc = trim( (string) ( $doc['association'] ?? '' ) );
		foreach ( '' !== $assoc ? Pdf::wrap( $assoc, $w - 2 * self::MARGIN, 14, true ) : array() as $line ) {
			$y += 14;
			$pdf->text( $w / 2, $y, $line, 14, true, 'C' );
			$y += 4;
		}
		$cf = trim( (string) ( $doc['tax_code'] ?? '' ) );
		if ( '' !== $cf ) {
			$y += 13;
			$pdf->color( self::TEXT_GRAY );
			$pdf->text( $w / 2, $y, Texts::t( 'Codice fiscale {cf}', array( 'cf' => $cf ) ), 9.5, false, 'C' );
			$pdf->color();
		}
		$y += 22;
		$pdf->rect( $w / 2 - 40, $y, 80, 0.8, self::GRAY );

		// Titolo
		$title = (string) ( $doc['title'] ?? Texts::t( 'Attestato di partecipazione' ) );
		$ts    = 26.0;
		while ( $ts > 16 && Pdf::width( $title, $ts, true ) > $w - 2 * self::MARGIN ) {
			$ts -= 1;
		}
		$y = max( $y + 62, 236.0 );
		$pdf->text( $w / 2, $y, $title, $ts, true, 'C' );

		// Testo: centrato, in un corpo che lascia spazio alle firme anche con un testo lungo
		$signers  = array_values( (array) ( $doc['signers'] ?? array() ) );
		$sig_top  = 612.0; // dove inizia lo spazio delle firme
		$top      = $y + 46;
		$room     = $sig_top - 58 - $top; // spazio per il testo, con il numero sotto
		$size     = 13.0;
		$lines    = Pdf::wrap( (string) ( $doc['text'] ?? '' ), $w - 2 * self::MARGIN, $size );
		while ( $size > 9 && count( $lines ) * $size * 1.55 > $room ) {
			$size -= 0.5;
			$lines = Pdf::wrap( (string) ( $doc['text'] ?? '' ), $w - 2 * self::MARGIN, $size );
		}
		$lh = $size * 1.55;
		$y  = $top;
		foreach ( $lines as $line ) {
			$pdf->text( $w / 2, $y, $line, $size, false, 'C' );
			$y += $lh;
		}

		// Numero e data di rilascio
		$issued = AttestatoRules::it_date( (string) ( $doc['issued_on'] ?? '' ) );
		$pdf->color( self::TEXT_GRAY );
		$pdf->text( $w / 2, $y + 18, Texts::t( 'N. {numero} — rilasciato il {data}', array( 'numero' => (string) ( $doc['number'] ?? '' ), 'data' => $issued ) ), 10, false, 'C' );
		$pdf->color();

		// Firme: una colonna a destra, oppure due
		$cols = 1 === count( $signers ) ? array( $w * 0.68 ) : array( $w * 0.30, $w * 0.70 );
		foreach ( array_slice( $signers, 0, 2 ) as $i => $s ) {
			$png = null === $signatures ? Signatures::bytes( (int) $s['person_id'] ) : (string) ( $signatures[ (int) $s['person_id'] ] ?? '' );
			self::signature( $pdf, $cols[ $i ], $sig_top, $s, '' !== $png ? Pdf::load_image( $png ) : null, (int) $s['person_id'] );
		}

		// Riga in fondo
		$footer = trim( (string) ( $doc['footer'] ?? '' ) );
		if ( '' !== $footer ) {
			$fl = Pdf::wrap( $footer, $w - 2 * self::MARGIN, 8.5 );
			$fy = $h - 52 - ( count( $fl ) - 1 ) * 11;
			$pdf->color( self::TEXT_GRAY );
			foreach ( $fl as $line ) {
				$pdf->text( $w / 2, $fy, $line, 8.5, false, 'C' );
				$fy += 11;
			}
			$pdf->color();
		}
		return $pdf->output();
	}

	/** Una firma: immagine appoggiata sulla riga, poi nome e carica. Senza immagine resta la riga vuota con il nome. */
	private static function signature( Pdf $pdf, float $cx, float $top, array $s, ?array $img, int $pid ): void {
		$box_w = 170.0;
		$box_h = 64.0;
		$line  = $top + $box_h + 8;
		if ( $img ) {
			list( $iw, $ih ) = self::fit( (float) $img['w'], (float) $img['h'], $box_w - 10, $box_h );
			$pdf->image( $img, $cx - $iw / 2, $line - 4 - $ih, $iw, $ih, 'firma' . $pid );
		}
		$pdf->line( $cx - $box_w / 2, $line, $cx + $box_w / 2, $line, 0.5 );
		$name = (string) ( $s['name'] ?? '' );
		$ns   = 11.0;
		while ( $ns > 8 && Pdf::width( $name, $ns, true ) > $box_w + 20 ) {
			$ns -= 0.5;
		}
		$pdf->text( $cx, $line + 16, $name, $ns, true, 'C' );
		$pdf->color( self::TEXT_GRAY );
		$pdf->text( $cx, $line + 30, (string) ( $s['label'] ?? '' ), 9.5, false, 'C' );
		$pdf->color();
	}

	/** Cornice di quattro righe sottili, a $inset punti dal bordo del foglio. */
	private static function frame( Pdf $pdf, float $inset, float $t, float $gray ): void {
		$w = Pdf::W - 2 * $inset;
		$h = Pdf::H - 2 * $inset;
		$pdf->rect( $inset, $inset, $w, $t, $gray );
		$pdf->rect( $inset, $inset + $h - $t, $w, $t, $gray );
		$pdf->rect( $inset, $inset, $t, $h, $gray );
		$pdf->rect( $inset + $w - $t, $inset, $t, $h, $gray );
	}

	/** Misure di un'immagine ridotta per stare nel riquadro, senza deformarla e senza ingrandirla oltre il doppio. @return float[] larghezza, altezza */
	private static function fit( float $w, float $h, float $max_w, float $max_h ): array {
		if ( $w <= 0 || $h <= 0 ) {
			return array( 0.0, 0.0 );
		}
		$k = min( $max_w / $w, $max_h / $h, 2.0 );
		return array( $w * $k, $h * $k );
	}

	/** Il logo dell'associazione (quello delle impostazioni o del sito), pronto per il PDF; null se non c'è o non è un formato che il PDF sa usare. */
	private static function logo(): ?array {
		$id = (int) Settings::get( 'logo_id' );
		if ( $id <= 0 ) {
			$url = Frontend\Assets::logo_url();
			$id  = '' !== $url ? (int) attachment_url_to_postid( $url ) : 0;
		}
		$file = $id > 0 ? get_attached_file( $id ) : false;
		if ( ! $file || ! is_readable( $file ) ) {
			return null;
		}
		$b = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file della libreria media, non un indirizzo remoto
		return false === $b ? null : Pdf::load_image( $b );
	}
}
