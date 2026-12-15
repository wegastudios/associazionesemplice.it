<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Regole fiscali impostabili dall'ente (Associazione Semplice Pro): limiti e termini di legge che il plugin usa nei calcoli, con il valore di legge
 * di partenza e la fonte. Ogni cambio vale da un giorno scelto («valido dal»): per una data vale la scelta più recente con «valido dal» non dopo quella
 * data; senza scelte, il valore di partenza. Stesse chiavi, valori e fonti del gestionale SaaS (decisione del 9/12/2026: le leggi cambiano, le regole
 * le adatta il commercialista dell'ente). Le cambiano solo gli amministratori; ogni cambio va nel registro delle azioni.
 */
final class FiscalRules {

	const REFUND_DAY   = 'rimborsi.autocertificazione_giorno';
	const REFUND_MONTH = 'rimborsi.autocertificazione_mese';
	const FPM_MONTHS   = 'cinque_per_mille.rendiconto_mesi';
	const TRANSP_THRESHOLD  = 'trasparenza.soglia';
	const TRANSP_MONTH      = 'trasparenza.scadenza_mese';
	const TRANSP_DAY        = 'trasparenza.scadenza_giorno';
	const SPORT_FLAT        = 'sport.volunteer_flat_cents';
	const SPORT_CONTRIB     = 'sport.contribution_threshold_cents';
	const SPORT_TAX         = 'sport.tax_threshold_cents';
	const SPORT_WITHHOLDING = 'sport.withholding_bp';
	const SPORT_RASD_DAY    = 'sport.rasd_day';
	const L398_CAP          = 'legge_398.limite';
	const L398_WARN         = 'legge_398.avviso';
	const L398_FIXED        = 'legge_398.avviso_fisso';
	const FUND_ACCOUNT      = 'fondi.conto';
	const FUND_COST         = 'fondi.costo';
	const FUND_RELEASE      = 'fondi.liberato';
	const MAX_CHANGES  = 50; // scelte conservate per ogni regola (le più vecchie si tolgono)

	/**
	 * Le regole, nell'ordine della pagina: sezione, etichetta, tipo (cents, months, month = mese dell'anno, day = giorno del mese, choice = una delle voci in «choices», salvata col suo numero d'ordine), valore di partenza, minimo, massimo, fonte, funzione che la usa.
	 *
	 * @return array<string,array{section:string,label:string,type:string,default:int,min:int,max:int,source:string,feature:string,choices?:array<string,string>}>
	 */
	public static function catalog(): array {
		$cts = 'D.Lgs. 117/2017 (Codice del Terzo settore) art. 17 c. 4';
		return array(
			self::REFUND_DAY   => array( 'section' => 'Rimborsi ai volontari', 'label' => 'Autocertificazione: massimo al giorno per volontario', 'type' => 'cents', 'default' => 1000, 'min' => 0, 'max' => 100000, 'source' => $cts, 'feature' => 'refunds' ),
			self::REFUND_MONTH => array( 'section' => 'Rimborsi ai volontari', 'label' => 'Autocertificazione: massimo al mese per volontario', 'type' => 'cents', 'default' => 15000, 'min' => 0, 'max' => 1000000, 'source' => $cts, 'feature' => 'refunds' ),
			self::FPM_MONTHS   => array( 'section' => '5 per mille', 'label' => 'Mesi dall\'accredito per redigere il rendiconto', 'type' => 'months', 'default' => 12, 'min' => 1, 'max' => 36, 'source' => 'D.P.C.M. 23/7/2020 art. 16 c. 1', 'feature' => 'fivepm' ),
			// Trasparenza dei contributi pubblici: da far controllare ai consulenti (soglia sul totale dell'anno o per ente erogante)
			self::TRANSP_THRESHOLD => array( 'section' => 'Trasparenza', 'label' => 'Contributi pubblici dell\'anno da cui vanno pubblicati', 'type' => 'cents', 'default' => 1000000, 'min' => 0, 'max' => 10000000000, 'source' => 'L. 124/2017 art. 1 c. 125. Da far controllare ai consulenti', 'feature' => 'fiscal' ),
			self::TRANSP_MONTH     => array( 'section' => 'Trasparenza', 'label' => 'Mese della scadenza della pubblicazione, nell\'anno dopo', 'type' => 'month', 'default' => 6, 'min' => 1, 'max' => 12, 'source' => 'L. 124/2017 art. 1 c. 125, termine del 30 giugno dal DL 34/2019 art. 35', 'feature' => 'fiscal' ),
			self::TRANSP_DAY       => array( 'section' => 'Trasparenza', 'label' => 'Giorno della scadenza della pubblicazione', 'type' => 'day', 'default' => 30, 'min' => 1, 'max' => 31, 'source' => 'L. 124/2017 art. 1 c. 125, termine del 30 giugno dal DL 34/2019 art. 35', 'feature' => 'fiscal' ),
			self::SPORT_FLAT       => array( 'section' => 'Sport', 'label' => 'Tetto mensile dei rimborsi forfettari ai volontari sportivi', 'type' => 'cents', 'default' => 40000, 'min' => 0, 'max' => 10000000, 'source' => 'D.Lgs. 36/2021, art. 29; i rimborsi concorrono alla soglia imponibile. Da far controllare ai consulenti.', 'feature' => 'affiliations' ),
			self::SPORT_CONTRIB     => array( 'section' => 'Lavoro sportivo', 'label' => 'Compensi annui fino a cui non si pagano contributi previdenziali', 'type' => 'cents', 'default' => 500000, 'min' => 0, 'max' => 100000000, 'source' => 'D.Lgs. 36/2021 artt. 35-36; interpello AdE 14/2025. Da far controllare ai consulenti.', 'feature' => 'affiliations' ),
			self::SPORT_TAX         => array( 'section' => 'Lavoro sportivo', 'label' => 'Compensi annui fino a cui non c\'è reddito imponibile', 'type' => 'cents', 'default' => 1500000, 'min' => 0, 'max' => 100000000, 'source' => 'D.Lgs. 36/2021 artt. 35-36; interpello AdE 14/2025. Da far controllare ai consulenti.', 'feature' => 'affiliations' ),
			self::SPORT_WITHHOLDING => array( 'section' => 'Lavoro sportivo', 'label' => 'Ritenuta sulla parte oltre la soglia imponibile', 'type' => 'percent', 'default' => 2000, 'min' => 0, 'max' => 10000, 'source' => 'D.Lgs. 36/2021 artt. 35-36; interpello AdE 14/2025. Da far controllare ai consulenti.', 'feature' => 'affiliations' ),
			self::SPORT_RASD_DAY    => array( 'section' => 'Lavoro sportivo', 'label' => 'Giorno del mese successivo entro cui comunicare un rapporto (RASD / UNILAV-Sport)', 'type' => 'day', 'default' => 30, 'min' => 1, 'max' => 31, 'source' => 'FAQ del Dipartimento per lo Sport, 19 marzo 2024. Da far controllare ai consulenti.', 'feature' => 'affiliations' ),
			// Regime L. 398/1991: da far controllare ai consulenti; le due soglie degli avvisi sono una scelta del programma (titolare, 3/12/2026)
			self::L398_CAP          => array( 'section' => 'Regime L.398', 'label' => 'Limite dei proventi commerciali dell\'anno', 'type' => 'cents', 'default' => 40000000, 'min' => 0, 'max' => 10000000000, 'source' => 'L. 398/1991 art. 1 c. 1. Superato il limite, il regime cessa dal mese dopo: lo valuta il commercialista', 'feature' => 'vat' ),
			self::L398_WARN         => array( 'section' => 'Regime L.398', 'label' => 'Avviso che si può chiudere, dai proventi dell\'anno di', 'type' => 'cents', 'default' => 30000000, 'min' => 0, 'max' => 10000000000, 'source' => 'Scelta del programma, non di legge (decisione del titolare 3/12/2026)', 'feature' => 'vat' ),
			self::L398_FIXED        => array( 'section' => 'Regime L.398', 'label' => 'Avviso che resta fino a fine anno, dai proventi dell\'anno di', 'type' => 'cents', 'default' => 38000000, 'min' => 0, 'max' => 10000000000, 'source' => 'Scelta del programma, non di legge (decisione del titolare 3/12/2026)', 'feature' => 'vat' ),
			// Partita doppia: conto dei fondi e contropartite li sceglie l'ente, come nel gestionale (titolare, 10 e 15/12/2026)
			self::FUND_ACCOUNT      => array( 'section' => 'Fondi', 'label' => 'Partita doppia: conto dei fondi per i rimborsi ai volontari (vale per gli anni fiscali che finiscono dal giorno scelto in poi)', 'type' => 'choice', 'default' => 0, 'min' => 0, 'max' => 2, 'source' => 'D.M. 5/3/2020, Mod. A (stato patrimoniale). Cambia solo il conto del passivo: il costo si sceglie a parte, qui sotto. Da far controllare ai consulenti', 'feature' => 'fiscal', 'choices' => array( 'fondo' => 'Fondo: B.3 Altri fondi per rischi e oneri', 'debito' => 'Debito: D.12 Altri debiti', 'risconto' => 'Risconto: E Ratei e risconti passivi' ) ),
			self::FUND_COST         => array( 'section' => 'Fondi', 'label' => 'Partita doppia: costo della parte messa da parte per i rimborsi ai volontari (vale per gli anni fiscali che finiscono dal giorno scelto in poi)', 'type' => 'choice', 'default' => 0, 'min' => 0, 'max' => 1, 'source' => 'D.M. 5/3/2020, Mod. B (rendiconto gestionale). Il risultato dell\'anno non cambia. Le somme senza un incasso collegato, come quelle messe da parte a mano, restano in A.6. Da far controllare ai consulenti', 'feature' => 'fiscal', 'choices' => array( 'accantonamento' => 'A.6 Accantonamenti per rischi ed oneri', 'proventi' => 'In meno dai proventi da cui viene la somma' ) ),
			self::FUND_RELEASE      => array( 'section' => 'Fondi', 'label' => 'Partita doppia: parte liberata dei fondi per i rimborsi ai volontari (vale per gli anni fiscali che finiscono dal giorno scelto in poi)', 'type' => 'choice', 'default' => 0, 'min' => 0, 'max' => 1, 'source' => 'D.M. 5/3/2020, Mod. B (rendiconto gestionale). Il risultato dell\'anno non cambia. Da far controllare ai consulenti', 'feature' => 'fiscal', 'choices' => array( 'riduzione' => 'In meno dalla voce usata per metterla da parte', 'ricavi' => 'A.10 Altri ricavi, rendite e proventi' ) ),
		);
	}

	/**
	 * Il valore che vale in un giorno: la scelta con «valido dal» più recente non dopo quel giorno (a parità, l'ultima salvata), altrimenti il valore di partenza.
	 *
	 * @param array[] $history scelte salvate: from (AAAA-MM-GG), value
	 * @param string  $date    giorno (AAAA-MM-GG)
	 */
	public static function pick( array $history, string $date, int $default ): int {
		$best = null;
		foreach ( $history as $h ) {
			$from = (string) ( $h['from'] ?? '' );
			if ( '' === $from || $from > $date ) {
				continue;
			}
			if ( null === $best || $from >= $best['from'] ) {
				$best = array( 'from' => $from, 'value' => (int) ( $h['value'] ?? $default ) );
			}
		}
		return null === $best ? $default : $best['value'];
	}

	/** Le scelte salvate di una regola, nell'ordine in cui sono state fatte. @return array[] from, value, by, at */
	public static function history( string $key ): array {
		$all = Settings::get( 'fiscal_rules' );
		return is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? array_values( $all[ $key ] ) : array();
	}

	/** Valore della regola in un giorno (vuoto = oggi). Una chiave sconosciuta vale 0. */
	public static function int( string $key, string $date = '' ): int {
		$rule = self::catalog()[ $key ] ?? null;
		if ( ! $rule ) {
			return 0;
		}
		return self::pick( self::history( $key ), '' !== $date ? $date : Db::today(), $rule['default'] );
	}

	/** La voce scelta in un giorno, per una regola di tipo «choice». */
	public static function choice( string $key, string $date = '' ): string {
		$keys = array_keys( self::catalog()[ $key ]['choices'] ?? array() );
		return (string) ( $keys[ self::int( $key, $date ) ] ?? '' );
	}

	/** Il valore come va nel campo del modulo. */
	public static function input( string $key, int $value ): string {
		$rule = self::catalog()[ $key ];
		if ( 'choice' === $rule['type'] ) {
			return (string) ( array_keys( $rule['choices'] )[ $value ] ?? '' );
		}
		return 'cents' === $rule['type'] ? Money::plain( $value ) : ( 'percent' === $rule['type'] ? self::percent( $value ) : (string) $value );
	}

	/**
	 * Salva una scelta: il valore vale dal giorno indicato. Il giorno non può cadere in un anno fiscale chiuso (il chiuso non cambia).
	 *
	 * @param string $raw  valore come scritto nel modulo (importo in euro o numero di mesi)
	 * @param string $from giorno da cui vale (AAAA-MM-GG)
	 * @throws \InvalidArgumentException
	 */
	public static function set( string $key, string $raw, string $from ): void {
		$rule = self::catalog()[ $key ] ?? null;
		if ( ! $rule ) {
			throw new \InvalidArgumentException( 'Regola non trovata.' );
		}
		if ( 'choice' === $rule['type'] ) {
			$value = array_search( $raw, array_keys( $rule['choices'] ), true );
			if ( false === $value ) {
				throw new \InvalidArgumentException( Texts::t( 'Scegli una delle voci proposte.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
		} elseif ( 'percent' === $rule['type'] ) {
			$value = preg_match( '/^\s*(\d{1,3})(?:[.,](\d{1,2}))?\s*%?\s*$/', $raw, $m ) ? (int) $m[1] * 100 + (int) str_pad( $m[2] ?? '', 2, '0' ) : null; // percentuale in centesimi di punto (2000 = 20%)
		} else {
			$value = 'cents' === $rule['type'] ? Money::parse( $raw ) : ( preg_match( '/^\s*\d{1,4}\s*$/', $raw ) ? (int) $raw : null );
		}
		if ( null === $value || $value < $rule['min'] || $value > $rule['max'] ) {
			throw new \InvalidArgumentException( Texts::t( 'Valore non valido: scegli tra {min} e {max}.', array( 'min' => self::show( $key, $rule['min'] ), 'max' => self::show( $key, $rule['max'] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		if ( ! LoanRules::is_date( $from ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Indica da che giorno vale.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( YearLock::is_closed_date( $from ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Quel giorno è in un anno fiscale chiuso: le regole degli anni chiusi non cambiano. Scegli un giorno di un anno aperto.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$all = Settings::get( 'fiscal_rules' );
		$all = is_array( $all ) ? $all : array();
		$list   = self::history( $key );
		$list[] = array( 'from' => $from, 'value' => $value, 'by' => get_current_user_id(), 'at' => Db::now() );
		$all[ $key ] = array_slice( $list, -self::MAX_CHANGES );
		Settings::update( array( 'fiscal_rules' => $all ) );
		DoubleEntry::forget();
		Audit::log( 'fiscal_rule.changed', 'fiscal_rule', null, array( 'key' => $key, 'value' => $value, 'from' => $from, 'legal' => $value === $rule['default'] ) );
	}

	/** Il valore come si legge: importo in euro o numero di mesi. */
	public static function show( string $key, int $value ): string {
		$rule = self::catalog()[ $key ] ?? null;
		if ( $rule && 'choice' === $rule['type'] ) {
			return Texts::t( (string) ( array_values( $rule['choices'] )[ $value ] ?? '' ) );
		}
		if ( $rule && 'months' === $rule['type'] ) {
			return Texts::n( $value, '1 mese', '{n} mesi' );
		}
		if ( $rule && 'percent' === $rule['type'] ) {
			return self::percent( $value ) . '%';
		}
		if ( $rule && 'month' === $rule['type'] ) {
			return date_i18n( 'F', (int) gmmktime( 0, 0, 0, max( 1, min( 12, $value ) ), 1, 2000 ) );
		}
		if ( $rule && 'day' === $rule['type'] ) {
			return (string) $value;
		}
		return Money::format( $value );
	}

	/** Percentuale in centesimi di punto come si scrive: 2000 → «20», 2050 → «20,5». */
	public static function percent( int $bp ): string {
		return rtrim( rtrim( number_format( $bp / 100, 2, ',', '' ), '0' ), ',' );
	}

	/** Pulizia dell'impostazione «fiscal_rules»: solo regole conosciute, scelte con giorno e valore nei limiti. @param mixed $raw */
	public static function sanitize( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $list ) {
			$rule = self::catalog()[ $key ] ?? null;
			if ( ! $rule || ! is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $h ) {
				$from  = is_array( $h ) ? (string) ( $h['from'] ?? '' ) : '';
				$value = is_array( $h ) ? (int) ( $h['value'] ?? -1 ) : -1;
				if ( LoanRules::is_date( $from ) && $value >= $rule['min'] && $value <= $rule['max'] ) {
					$out[ $key ][] = array( 'from' => $from, 'value' => $value, 'by' => (int) ( $h['by'] ?? 0 ), 'at' => (string) ( $h['at'] ?? '' ) );
				}
			}
			if ( isset( $out[ $key ] ) ) {
				$out[ $key ] = array_slice( $out[ $key ], -self::MAX_CHANGES );
			}
		}
		return $out;
	}
}
