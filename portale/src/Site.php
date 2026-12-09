<?php
namespace Portale;

/** Contenuti e percorso del sito pubblico condivisi tra le pagine: un solo posto per funzioni, domande, tappe e fascia di chiusura. */
final class Site {

	/** Tappe del percorso: funzioni → demo → prezzi → licenza. */
	const STEPS = array(
		'/funzioni' => 'Funzioni',
		'/prova'    => 'Demo',
		'/prezzi'   => 'Prezzi',
		'/free'     => 'Licenza',
	);

	/** Pagine di presentazione: solo qui compaiono la fascia di chiusura e la barra in basso da telefono. */
	const MARKETING = array( '/', '/funzioni', '/prova', '/prezzi', '/confronto', '/domande', '/free', '/accedi', '/plugin', '/saas', '/wordpress' );

	public static function path(): string {
		$p = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
		return '/' === $p ? '/' : rtrim( $p, '/' );
	}

	public static function isMarketing( string $path ): bool {
		return in_array( $path, self::MARKETING, true );
	}

	/** Descrizione per i motori di ricerca, una per pagina di presentazione (le altre usano quella generale). */
	public static function description( string $path ): string {
		$d = array(
			'/'          => 'Plugin WordPress per associazioni italiane: libro soci, tessere, eventi e corsi, prima nota e privacy. Gratuito, con piani Pro per pagamenti online e contabilità.',
			'/funzioni'  => 'Libro soci, eventi e corsi, prima nota, privacy e area soci: quello che serve alla segreteria di un\'associazione, dentro il tuo sito WordPress.',
			'/prova'     => 'La demo di Associazione Semplice: un sito WordPress con il plugin e il Pro già installati e dati inventati. Entri come segreteria, socio o amministratore, senza installare nulla.',
			'/prezzi'    => 'Il plugin è gratuito; i piani Pro aggiungono pagamenti online, contabilità e parte fiscale. Rinnovo mensile o annuale, si disdice dall\'area riservata.',
			'/confronto' => 'Funzione per funzione, cosa include la versione gratuita e cosa aggiungono i piani Pro: soci, eventi, cassa, pagamenti online, contabilità e fiscalità.',
			'/domande'   => 'Le risposte alle domande più comuni su Associazione Semplice: licenza e dominio, passaggio al Pro, rinnovo, pagamenti e cosa succede ai tuoi dati.',
			'/contatti'  => 'Scrivi ad Associazione Semplice: vendite e piani, supporto, privacy e dati personali. Rispondiamo all\'indirizzo che ci lasci.',
			'/free'      => 'Ottieni la licenza gratuita di Associazione Semplice: crei il tuo account e accedi al supporto. Non serve la carta di credito.',
			'/accedi'    => 'Area riservata di Associazione Semplice: chiave di licenza, dominio, pacchetti da scaricare, cambio di piano e disdetta.',
			'/saas'      => 'Il gestionale SaaS di Associazione Semplice: soci, quote, attività e prima nota dal browser, con l\'area soci su un indirizzo dedicato alla tua associazione.',
			'/wordpress' => 'Il plugin WordPress di Associazione Semplice: presentazione, novità di ogni versione e demo.',
			'/plugin'    => 'Cos\'è Associazione Semplice, il plugin WordPress per le piccole associazioni italiane: cosa include il gratuito, cosa aggiunge il Pro e cosa contatta.',
		);
		return $d[ $path ] ?? 'Soci, eventi, prima nota e privacy per la tua associazione. Plugin WordPress gratuito, con piani Pro per pagamenti online e contabilità.';
	}

	/** Funzioni in vetrina: icona, titolo, testo (home e /funzioni). */
	public static function features(): array {
		return array(
			array( 'users', 'Libro soci in ordine', 'Soci e ospiti, con tessera, quote e storico. Importi da Excel o CSV l\'elenco che hai già.' ),
			array( 'calendar', 'Eventi e corsi', 'Iscrizioni, prenotazioni, lista d\'attesa e calendario. Chi si iscrive riceve avvisi e promemoria per email.' ),
			array( 'book', 'Prima nota', 'Entrate e uscite in ordine di data, con scontrini e fatture allegati.' ),
			array( 'shield', 'Strumenti per la privacy', 'Consensi, informativa da compilare con i dati della tua associazione, esportazione dei dati e anonimizzazione quando serve.' ),
			array( 'card', 'Area soci', 'Ogni socio ha la sua pagina sul sito: tessera, pagamenti, ingressi. Ci arriva dal menu del sito, senza entrare nella bacheca di WordPress.' ),
			array( 'phone', 'Pagamenti e app', 'Con il Pro: quote e biglietti online con carta o PayPal, app installabile e tessera nel telefono.' ),
		);
	}

	/** Domande frequenti (tutte in /domande, le prime tre anche in home). */
	public static function faq(): array {
		return array(
			array( 'Devo pagare per usare Associazione Semplice?', 'No. Il plugin è gratuito e resta tale. La licenza gratuita è facoltativa: vale per il dominio del tuo sito, ti fa scrivere al supporto e provare gratis un piano Pro. Arriva appena confermi l\'email.' ),
			array( 'Cosa significa «licenza legata a un dominio»?', 'La chiave funziona sul sito per cui l\'hai chiesta, compresi i sottodomini di prova (staging, test…). Se cambi indirizzo lo aggiorni tu dall\'area riservata. Dopo un cambio aspetti ' . Settings::limit( 'domain_lock_days' ) . ' giorni prima di farne un altro: se hai urgenza, scrivici dal supporto.' ),
			array( 'Posso passare dal gratuito al Pro più avanti?', 'Sì, in qualsiasi momento. I dati restano dove sono: si attivano soltanto le funzioni in più.' ),
			array( 'Come funziona il rinnovo?', 'Il rinnovo è automatico, mensile o annuale a scelta. Puoi disdire quando vuoi dall\'area riservata: la licenza resta valida fino alla scadenza già pagata.' ),
			array( 'Cosa succede se un pagamento non va a buon fine?', 'Ti avvisiamo per email. Hai circa una settimana per regolarizzare il pagamento, ma dalla scadenza alcune funzioni avanzate si fermano subito; se la licenza resta scaduta restano le funzioni del piano gratuito. I tuoi dati non vengono mai cancellati.' ),
			array( 'Dove stanno i dati dei miei soci?', 'Sul tuo sito WordPress, non da noi. Il plugin gratuito non invia dati dei soci né dell\'associazione: se lo scarichi dal sito Associazione Semplice chiede solo, una volta al giorno, se c\'è una versione nuova (si può spegnere; per controllare subito usa «Controlla di nuovo» in Bacheca → Aggiornamenti). Il Pro, di norma una volta al giorno, verifica la licenza e cerca aggiornamenti inviando solo chiave, dominio e versione; per controllare subito c\'è il link «Controlla aggiornamenti» nella pagina Plugin di WordPress.' ),
			array( 'Cosa succede ai dati se disdico o la licenza scade?', 'Restano sul tuo sito. Alla scadenza restano le funzioni del piano gratuito: i dati non vengono cancellati e si possono sempre esportare.' ),
			array( 'Come pago?','Con carta tramite Stripe oppure con PayPal. Non vediamo né conserviamo i dati della tua carta.' ),
		);
	}

	/**
	 * Fascia di chiusura di ogni pagina di presentazione: tappa corrente, invito, link principale e secondario.
	 * @return array{step:int,title:string,text:string,primary:array,secondary:array}|null
	 */
	public static function band( string $path ): ?array {
		$demo = array( 'Prova la demo', '/prova' );
		$plans = array( 'Vedi i prezzi', '/prezzi' );
		$free = array( 'Ottieni la licenza gratuita', '/free' );
		$map = array(
			'/'          => array( 0, 'Provala prima di decidere', 'Una demo già piena di dati inventati: entri come segreteria o come socio e clicchi dove vuoi.', $demo, $plans ),
			'/funzioni'  => array( 1, 'Prossimo passo: provala', 'Entra nella demo come segreteria o come socio: dati inventati, niente da installare.', $demo, array( 'Confronta i piani', '/confronto' ) ),
			'/prova'     => array( 2, 'Prossimo passo: scegli il piano', 'Si parte gratis. I piani Pro servono per incassi online, ricevute e contabilità.', $plans, $free ),
			'/prezzi'    => array( 3, 'Prossimo passo: la licenza', 'Parti dalla licenza gratuita: arriva appena confermi la tua email e al Pro passi quando vuoi, senza reinstallare.', $free, array( 'Leggi le domande', '/domande' ) ),
			'/confronto' => array( 3, 'Prossimo passo: scegli il piano', 'Hai visto cosa cambia tra i piani: ora i prezzi, con rinnovo mensile o annuale.', $plans, $free ),
			'/domande'   => array( 0, 'Vuoi vedere come funziona?', 'Nella demo vedi tutto in funzione: provala senza registrarti.', $demo, $plans ),
			'/free'      => array( 4, 'Vuoi guardarti intorno prima?', 'Puoi provare la demo e leggere i prezzi: la licenza gratuita ti aspetta quando vuoi.', $demo, $plans ),
			'/accedi'    => array( 0, 'Non hai ancora una licenza?', 'La licenza gratuita arriva appena confermi la tua email. Se vuoi prima vedere il programma, c\'è la demo.', $free, $demo ),
			'/saas'      => array( 0, 'Vuoi vedere i piani?', 'Prezzi e confronto tra i piani, con rinnovo mensile o annuale.', $plans, array( 'Confronta i piani', '/confronto' ) ),
			'/wordpress' => array( 0, 'Vuoi provarlo?', 'Una demo con dati inventati: entri come segreteria o come socio e clicchi dove vuoi.', $demo, $plans ),
			'/plugin'    => array( 3, 'Pronto a installarlo?', 'Chiedi la licenza gratuita: incolli la chiave nel plugin e la procedura guidata fa il resto.', $free, $plans ),
		);
		if ( ! isset( $map[ $path ] ) ) {
			return null;
		}
		$m = $map[ $path ];
		return array( 'step' => $m[0], 'title' => $m[1], 'text' => $m[2], 'primary' => $m[3], 'secondary' => $m[4] );
	}

	/** Barra in basso da telefono: due scorciatoie, mai quella della pagina in cui sei. */
	public static function bar( string $path ): array {
		$demo = array( 'Prova la demo', '/prova' );
		$plans = array( 'Prezzi', '/prezzi' );
		$free = array( 'Licenza gratuita', '/free' );
		if ( '/prova' === $path ) {
			return array( $plans, $free );
		}
		if ( '/prezzi' === $path ) {
			return array( $free, $demo );
		}
		if ( '/free' === $path ) {
			return array( $demo, $plans );
		}
		return array( $demo, $plans );
	}

	/** Indirizzi fissi dei piani (non cambiano se il nome si modifica dal pannello): codice interno → slug. */
	const SLUGS = array( 'lite' => 'procontabile', 'full' => 'profiscale' );

	public static function slug( string $code ): string {
		return self::SLUGS[ $code ] ?? $code;
	}

	/** Slug (o codice) → codice interno del piano. */
	public static function code( string $slug ): string {
		$flip = array_flip( self::SLUGS );
		return $flip[ $slug ] ?? $slug;
	}

	/** Nome pubblico di un piano: quello del pannello (Prezzi → «Nome sul sito»), altrimenti uno di riserva. */
	public static function planName( string $code ): string {
		$fallback = array( 'free' => 'Gratuito', 'lite' => 'Pro Contabile', 'full' => 'Pro Fiscale' );
		$name     = trim( (string) Config::get( 'plans.' . $code . '.label', '' ) );
		return '' !== $name ? $name : ( $fallback[ $code ] ?? $code );
	}

	/** Elenco pubblico dei piani per altri siti (supporto): slug fisso e nome commerciale del pannello (Prezzi → «Nome sul sito»). Nessun prezzo né dato riservato. */
	public static function publicPlans(): array {
		$out = array();
		foreach ( array( 'free', 'lite', 'full' ) as $code ) {
			$out[] = array( 'slug' => self::slug( $code ), 'nome' => self::planName( $code ) );
		}
		return array( 'piani' => $out );
	}

	/** Frase breve per ogni piano nei riepiloghi. */
	public static function blurb( string $code ): string {
		$b = array(
			'free' => 'Per partire subito: soci, eventi, prima nota e privacy. Senza costi e senza scadenza.',
			'lite' => 'In più incassi online, ricevute, più livelli di socio e comunicazioni ai soci.',
			'full' => 'In più IVA, 5 per mille e rendiconto per cassa, per la parte fiscale dell\'ente.',
		);
		return $b[ $code ] ?? '';
	}
}
