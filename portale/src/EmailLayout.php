<?php
namespace Portale;

/**
 * Veste in HTML (tema «Indaco») il testo di un'email. Il testo dei modelli NON cambia: il layout lo incornicia e ne ricava titolo (l'oggetto),
 * anteprima della casella (la prima frase dopo il saluto) e pulsante (il primo indirizzo scritto su una riga a sé).
 *
 * Solo stili in linea (i programmi di posta ignorano il resto), tabelle per l'impaginazione, versione scura con prefers-color-scheme
 * (dove il programma la supporta; altrove resta la chiara). Il testo semplice parte sempre insieme all'HTML: {@see Mailer::mime()}.
 */
final class EmailLayout {

	const LIGHT = array(
		'page' => '#f5f6fa', 'card' => '#ffffff', 'ink' => '#181a2e', 'muted' => '#5d6078', 'line' => '#e2e5ee', 'head' => '#1f218c', 'headInk' => '#ffffff',
		'accent' => '#efca5c', 'btn' => '#efca5c', 'btnInk' => '#11122a', 'box' => '#e8e9fb', 'boxInk' => '#1f218c', 'link' => '#1f218c',
	);
	const DARK  = array(
		'page' => '#11122a', 'card' => '#1b1d3d', 'ink' => '#eceefa', 'muted' => '#a9acc6', 'line' => '#2f3260', 'head' => '#26285a', 'headInk' => '#ffffff',
		'accent' => '#efca5c', 'btn' => '#efca5c', 'btnInk' => '#11122a', 'box' => '#26285a', 'boxInk' => '#d9dbff', 'link' => '#a6a9ff',
	);
	/** Colore della striscia e dell'etichetta, per tono. */
	const TONES = array(
		'info'   => array( '#1f218c', 'Il tuo account' ),
		'ok'     => array( '#2f7a5f', 'Tutto a posto' ),
		'warn'   => array( '#b7791f', 'Da sapere' ),
		'danger' => array( '#b42318', 'Azione richiesta' ),
		'promo'  => array( '#9a6b00', 'Per te' ),
	);

	/**
	 * @param string $title     titolo grande (di solito l'oggetto)
	 * @param string $text      testo del modello, già con i segnaposto sostituiti, senza la firma finale
	 * @param array  $o         tone (info|ok|warn|danger|promo), button (etichetta del pulsante), help_url (supporto)
	 */
	public static function render( string $title, string $text, array $o = array() ): string {
		$tone   = isset( self::TONES[ $o['tone'] ?? '' ] ) ? $o['tone'] : 'info';
		$button = trim( (string) ( $o['button'] ?? '' ) ) ?: 'Apri';
		$help   = trim( (string) ( $o['help_url'] ?? '' ) );
		list( $toneColor, $toneLabel ) = self::TONES[ $tone ];
		$L = self::LIGHT;

		list( $content, $pre ) = self::body( $text, $button );
		$legal                 = Legal::footerLine();

		$dark = '';
		foreach ( array( 'page' => 'bg-page', 'card' => 'bg-card', 'head' => 'bg-head', 'box' => 'bg-box' ) as $k => $cls ) {
			$dark .= '.' . $cls . '{background-color:' . self::DARK[ $k ] . ' !important}';
		}
		$dark .= '.t-ink{color:' . self::DARK['ink'] . ' !important}.t-muted{color:' . self::DARK['muted'] . ' !important}.t-box{color:' . self::DARK['boxInk'] . ' !important}'
			. '.a-link{color:' . self::DARK['link'] . ' !important}.bd-line{border-color:' . self::DARK['line'] . ' !important}';

		$h  = '<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		$h .= '<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><title>' . e( $title ) . '</title>';
		$h .= '<style>:root{color-scheme:light dark;supported-color-schemes:light dark}@media (prefers-color-scheme: dark){' . $dark . '}@media (max-width:620px){.pad{padding:24px 20px !important}}</style></head>';
		$h .= '<body class="bg-page" style="margin:0;padding:0;background-color:' . $L['page'] . ';-webkit-text-size-adjust:100%">';
		$h .= '<div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:' . $L['page'] . '">' . e( $pre ) . str_repeat( '&#847;&zwnj;&nbsp;', 20 ) . '</div>';
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="bg-page" style="background-color:' . $L['page'] . '"><tr><td align="center" style="padding:24px 12px">';
		$h .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" class="bg-card" style="width:600px;max-width:100%;background-color:' . $L['card'] . ';border-radius:14px;overflow:hidden;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif">';
		// Fascia con il nome e il tono.
		$h .= '<tr><td class="bg-head" style="background-color:' . $L['head'] . ';padding:18px 32px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
			. '<td style="font-size:18px;font-weight:800;color:' . $L['headInk'] . '">Associazione <span style="color:' . $L['accent'] . '">Semplice</span></td>'
			. '<td align="right" style="font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:' . $L['headInk'] . ';opacity:.85">' . e( $toneLabel ) . '</td></tr></table></td></tr>';
		$h .= '<tr><td height="4" style="height:4px;line-height:4px;font-size:0;background-color:' . $toneColor . '">&nbsp;</td></tr>';
		$h .= '<tr><td class="pad" style="padding:32px"><h1 class="t-ink" style="margin:0 0 20px;font-size:26px;line-height:1.25;font-weight:800;color:' . $L['ink'] . '">' . e( $title ) . '</h1>' . $content . '</td></tr>';
		// Piè di pagina.
		$h .= '<tr><td class="bd-line" style="padding:20px 32px 28px;border-top:1px solid ' . $L['line'] . ';font-size:13px;line-height:1.55;color:' . $L['muted'] . '"><div class="t-muted" style="color:' . $L['muted'] . '">';
		if ( '' !== $help ) {
			$h .= 'Hai bisogno di aiuto? Scrivici da <a class="a-link" href="' . e( $help ) . '" style="color:' . $L['link'] . '">' . e( $help ) . '</a><br>';
		}
		if ( '' !== $legal ) {
			$h .= e( $legal ) . '<br>';
		}
		$h .= 'Ricevi questa email perché hai un account o hai fatto una richiesta su Associazione Semplice.</div></td></tr>';
		$h .= '</table></td></tr></table></body></html>';
		return $h;
	}

	/** @return array [html del corpo, anteprima] */
	private static function body( string $text, string $button ): array {
		$L      = self::LIGHT;
		$blocks = preg_split( '/\n{2,}/', trim( str_replace( array( "\r\n", "\r" ), "\n", $text ) ) ) ?: array();
		$out    = '';
		$pre    = '';
		$used   = false;
		$p      = function ( string $inner ) use ( $L ): string {
			return '<p class="t-ink" style="margin:0 0 16px;font-size:16px;line-height:1.6;color:' . $L['ink'] . '">' . $inner . '</p>';
		};
		foreach ( $blocks as $i => $block ) {
			$lines = array_values( array_filter( array_map( 'rtrim', explode( "\n", $block ) ), function ( $l ) {
				return '' !== trim( $l );
			} ) );
			if ( ! $lines ) {
				continue;
			}
			if ( '' === $pre && ( $i > 0 || count( $lines ) > 1 ) && ! preg_match( '~^https?://\S+$~', $lines[0] ) ) {
				$pre = trim( preg_replace( '/\s+/', ' ', implode( ' ', 0 === $i ? array_slice( $lines, 1 ) : $lines ) ) );
				$pre = function_exists( 'mb_substr' ) ? mb_substr( $pre, 0, 110 ) : substr( $pre, 0, 110 );
			}
			// Elenco puntato.
			$bullets = array_filter( $lines, function ( $l ) {
				return 0 === strpos( ltrim( $l ), '- ' );
			} );
			if ( count( $bullets ) === count( $lines ) ) {
				$out .= '<ul class="t-ink" style="margin:0 0 16px;padding-left:22px;font-size:16px;line-height:1.6;color:' . $L['ink'] . '">';
				foreach ( $lines as $l ) {
					$out .= '<li style="margin:0 0 6px">' . self::inline( substr( ltrim( $l ), 2 ) ) . '</li>';
				}
				$out .= '</ul>';
				continue;
			}
			// Dati «Voce: valore» su più righe: riquadro.
			$pairs = array_filter( $lines, function ( $l ) {
				return (bool) preg_match( '/^[^:\/]{2,30}: \S/u', $l );
			} );
			if ( count( $lines ) >= 2 && count( $pairs ) === count( $lines ) ) {
				$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px"><tr><td class="bg-box t-box" style="background-color:' . $L['box'] . ';border-radius:10px;padding:14px 18px;font-size:15px;line-height:1.7;color:' . $L['boxInk'] . '">';
				foreach ( $lines as $l ) {
					list( $k, $v ) = explode( ': ', $l, 2 );
					$out          .= '<strong>' . e( $k ) . ':</strong> ' . self::inline( $v ) . '<br>';
				}
				$out .= '</td></tr></table>';
				continue;
			}
			// Testo con eventuali indirizzi su una riga a sé: il primo diventa il pulsante.
			$buf = array();
			foreach ( $lines as $l ) {
				if ( preg_match( '~^\s*(https?://\S+)\s*$~', $l, $m ) ) {
					if ( $buf ) {
						$out .= $p( implode( '<br>', $buf ) );
						$buf  = array();
					}
					if ( ! $used ) {
						$used = true;
						$out .= self::button( $m[1], $button );
					} else {
						$out .= $p( self::inline( $m[1] ) );
					}
					continue;
				}
				$buf[] = self::inline( $l );
			}
			if ( $buf ) {
				$out .= $p( implode( '<br>', $buf ) );
			}
		}
		return array( $out, $pre );
	}

	private static function button( string $url, string $label ): string {
		$L = self::LIGHT;
		return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 12px"><tr><td align="center" bgcolor="' . $L['btn'] . '" style="background-color:' . $L['btn'] . ';border-radius:10px">'
			. '<a href="' . e( $url ) . '" style="display:inline-block;padding:14px 28px;font-size:16px;font-weight:700;color:' . $L['btnInk'] . ';text-decoration:none;border-radius:10px">' . e( $label ) . '</a></td></tr></table>'
			. '<p class="t-muted" style="margin:0 0 20px;font-size:13px;line-height:1.5;color:' . $L['muted'] . ';word-break:break-all">Se il pulsante non funziona, copia questo indirizzo nel browser:<br>' . e( $url ) . '</p>';
	}

	/** Testo semplice → HTML: caratteri protetti e indirizzi cliccabili. */
	private static function inline( string $s ): string {
		$L = self::LIGHT;
		return (string) preg_replace_callback( '~https?://[^\s<]*[^\s<.,;:)»]~u', function ( $m ) use ( $L ) {
			return '<a class="a-link" href="' . $m[0] . '" style="color:' . $L['link'] . ';word-break:break-all">' . $m[0] . '</a>';
		}, e( $s ) );
	}
}
