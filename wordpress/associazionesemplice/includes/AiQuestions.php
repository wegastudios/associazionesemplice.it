<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Domande sui dati con l'AI e la chiave dell'ente (Pro, spenta di partenza; come nel gestionale, regole di sicurezza del 3/12/2026):
 *  - all'AI va solo la domanda e il catalogo delle metriche che chi chiede può vedere, mai i dati;
 *  - l'AI sceglie una metrica e gli anni (o la data), che qui si controllano;
 *  - la metrica la calcola il plugin e i numeri li scrive il plugin: l'AI non li vede;
 *  - nelle suddivisioni di persone i valori sotto 5 diventano «meno di 5».
 * La chiave è dell'ente (Anthropic, OpenAI, Gemini o Mistral) e resta cifrata nelle impostazioni. La cronologia è per utente e dura 90 giorni.
 */
final class AiQuestions {

	const MAX_LENGTH   = 300;
	const MAX_YEARS    = 10;
	const HISTORY_META = 'asem_ai_history';
	const HISTORY_MAX  = 30;
	const KEEP_DAYS    = 90;

	/** Fornitori e modelli proposti (il primo è quello di partenza), come nel gestionale. */
	const PROVIDERS = array(
		'anthropic' => array( 'Anthropic (Claude)', array( 'claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5' ) ),
		'openai'    => array( 'OpenAI', array( 'gpt-4o-mini', 'gpt-4o', 'gpt-4.1-mini', 'gpt-4.1' ) ),
		'gemini'    => array( 'Google Gemini', array( 'gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash' ) ),
		'mistral'   => array( 'Mistral', array( 'mistral-small-latest', 'mistral-medium-latest', 'mistral-large-latest' ) ),
	);

	public static function on(): bool {
		return ! empty( Settings::get( 'ai_on' ) ) && '' !== Settings::secret( 'ai_key' );
	}

	public static function provider(): string {
		$p = (string) Settings::get( 'ai_provider' );
		return isset( self::PROVIDERS[ $p ] ) ? $p : 'anthropic';
	}

	public static function model(): string {
		$m = trim( (string) Settings::get( 'ai_model' ) );
		return '' !== $m ? $m : self::PROVIDERS[ self::provider() ][1][0];
	}

	// ---------- Metriche ----------

	/**
	 * Le metriche che l'utente corrente può vedere: id => [nome, descrizione, parametro (years|date), area del dipendente, calcolo].
	 *
	 * @return array<string,array{0:string,1:string,2:string,3:string,4:callable}>
	 */
	public static function catalog(): array {
		$all = array(
			'members.active'     => array( 'Soci attivi', 'Numero di soci con la tessera valida in ogni anno fiscale.', 'years', EmployeeRules::PEOPLE, array( __CLASS__, 'members_active' ) ),
			'members.new'        => array( 'Nuovi soci', 'Numero di persone diventate socie in ogni anno fiscale (data di ingresso).', 'years', EmployeeRules::PEOPLE, array( __CLASS__, 'members_new' ) ),
			'members.by_type'    => array( 'Soci attivi per tipo', 'Soci con la tessera valida in un anno fiscale, divisi per tipo (fondatore, ordinario, volontario).', 'date', EmployeeRules::PEOPLE, array( __CLASS__, 'members_by_type' ) ),
			'income.total'       => array( 'Entrate', 'Totale delle entrate registrate in prima nota in ogni anno fiscale (giroconti esclusi).', 'years', EmployeeRules::FUNDS, array( __CLASS__, 'income_total' ) ),
			'expenses.total'     => array( 'Uscite', 'Totale delle uscite registrate in prima nota in ogni anno fiscale (giroconti esclusi).', 'years', EmployeeRules::FUNDS, array( __CLASS__, 'expenses_total' ) ),
			'income.by_category' => array( 'Entrate per voce', 'Entrate di un anno fiscale divise per voce della prima nota.', 'date', EmployeeRules::FUNDS, array( __CLASS__, 'income_by_category' ) ),
			'expenses.by_category' => array( 'Uscite per voce', 'Uscite di un anno fiscale divise per voce della prima nota.', 'date', EmployeeRules::FUNDS, array( __CLASS__, 'expenses_by_category' ) ),
			'activities.count'   => array( 'Corsi ed eventi', 'Numero di corsi ed eventi di ogni anno delle attività.', 'years', EmployeeRules::COURSES, array( __CLASS__, 'activities_count' ) ),
		);
		$out = array();
		foreach ( $all as $id => $m ) {
			if ( Employees::can( $m[3] ) ) {
				$out[ $id ] = $m;
			}
		}
		return $out;
	}

	/** Anno fiscale in corso. */
	public static function current_year(): int {
		return FiscalYears::year_of( Db::today() );
	}

	/** Fine dell'anno fiscale, oppure oggi per quello in corso. */
	private static function cutoff( int $year ): string {
		$end = FiscalYears::range( $year )[1];
		return $end > Db::today() ? Db::today() : $end;
	}

	/** @param int[] $years @return array{rows:array<int,array{0:string,1:int}>,money:bool,people:bool} */
	public static function members_active( array $years ): array {
		$rows = array();
		foreach ( $years as $y ) {
			$rows[] = array( FiscalYears::label( $y ), (int) array_sum( array_intersect_key( Plugin::people()->count_by_type_for_year( Settings::membership_year( self::cutoff( $y ) ) ), array_flip( MemberType::member_types() ) ) ) );
		}
		return array( 'rows' => $rows, 'money' => false, 'people' => false );
	}

	public static function members_new( array $years ): array {
		$db   = Db::db();
		$rows = array();
		foreach ( $years as $y ) {
			list( $from, $to ) = FiscalYears::range( $y );
			$n                 = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'people' ) . " WHERE deleted_at IS NULL AND type IN ('founder','ordinary','volunteer') AND joined_on BETWEEN %s AND %s", $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
			$rows[]            = array( FiscalYears::label( $y ), $n );
		}
		return array( 'rows' => $rows, 'money' => false, 'people' => false );
	}

	public static function members_by_type( array $years ): array {
		$counts = Plugin::people()->count_by_type_for_year( Settings::membership_year( self::cutoff( (int) $years[0] ) ) );
		$rows   = array();
		foreach ( MemberType::labels() as $k => $label ) {
			if ( MemberType::is_member( $k ) ) {
				$rows[] = array( $label, (int) ( $counts[ $k ] ?? 0 ) );
			}
		}
		return array( 'rows' => $rows, 'money' => false, 'people' => true );
	}

	private static function ledger_total( array $years, string $type ): array {
		$db   = Db::db();
		$rows = array();
		foreach ( $years as $y ) {
			list( $from, $to ) = FiscalYears::range( $y );
			$rows[]            = array( FiscalYears::label( $y ), (int) $db->get_var( $db->prepare( 'SELECT COALESCE(SUM(amount_cents),0) FROM ' . Db::t( 'transactions' ) . ' WHERE voided_at IS NULL AND type = %s AND tx_date BETWEEN %s AND %s', $type, $from, $to ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome di tabella interno
		}
		return array( 'rows' => $rows, 'money' => true, 'people' => false );
	}

	public static function income_total( array $years ): array {
		return self::ledger_total( $years, 'income' );
	}

	public static function expenses_total( array $years ): array {
		return self::ledger_total( $years, 'expense' );
	}

	private static function by_category( array $years, string $type ): array {
		$db                = Db::db();
		list( $from, $to ) = FiscalYears::range( (int) $years[0] );
		$rows              = array();
		foreach ( $db->get_results( $db->prepare( 'SELECT c.name, SUM(t.amount_cents) AS total FROM ' . Db::t( 'transactions' ) . ' t JOIN ' . Db::t( 'categories' ) . ' c ON c.id = t.category_id WHERE t.voided_at IS NULL AND t.type = %s AND t.tx_date BETWEEN %s AND %s GROUP BY c.id, c.name ORDER BY total DESC', $type, $from, $to ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
			$rows[] = array( (string) $r['name'], (int) $r['total'] );
		}
		return array( 'rows' => $rows, 'money' => true, 'people' => false );
	}

	public static function income_by_category( array $years ): array {
		return self::by_category( $years, 'income' );
	}

	public static function expenses_by_category( array $years ): array {
		return self::by_category( $years, 'expense' );
	}

	public static function activities_count( array $years ): array {
		$rows = array();
		foreach ( $years as $y ) {
			$rows[] = array( FiscalYears::label( $y ), count( Plugin::activities()->for_year( Settings::social_year( self::cutoff( $y ) )->label() ) ) );
		}
		return array( 'rows' => $rows, 'money' => false, 'people' => false );
	}

	// ---------- Domanda ----------

	/**
	 * La scelta dell'AI, controllata: metrica che l'utente può vedere, anni fiscali esistenti (al massimo 10), una data per le metriche a un giorno.
	 *
	 * @param array $choice risposta dell'AI già letta come JSON
	 * @return array{metric:?string,years:int[],reason:string}
	 */
	public static function validate( array $choice, array $catalog ): array {
		$id = is_string( $choice['metric'] ?? null ) ? (string) $choice['metric'] : '';
		if ( ! isset( $catalog[ $id ] ) ) {
			$reason = is_string( $choice['reason'] ?? null ) ? mb_substr( trim( (string) $choice['reason'] ), 0, 300 ) : '';
			return array( 'metric' => null, 'years' => array(), 'reason' => '' !== $reason ? $reason : 'Non posso calcolarlo con i dati disponibili.' );
		}
		$cur   = self::current_year();
		$years = array();
		foreach ( (array) ( $choice['years'] ?? array() ) as $y ) {
			$y = (int) $y;
			if ( $y >= 1900 && $y <= $cur && ! in_array( $y, $years, true ) ) {
				$years[] = $y;
			}
		}
		if ( 'date' === $catalog[ $id ][2] ) {
			$years = array( $years ? max( $years ) : $cur );
		}
		sort( $years );
		$years = $years ? array_slice( $years, -self::MAX_YEARS ) : array( $cur );
		return array( 'metric' => $id, 'years' => $years, 'reason' => '' );
	}

	/** Le righe della risposta, con i numeri scritti dal plugin (sotto 5 persone: «meno di 5»). @return array{title:string,rows:array<int,array{0:string,1:string}>} */
	public static function render( string $id, array $catalog, array $years ): array {
		$res  = call_user_func( $catalog[ $id ][4], $years );
		$rows = array();
		foreach ( $res['rows'] as $r ) {
			$v      = (int) $r[1];
			$rows[] = array( (string) $r[0], $res['money'] ? Money::format( $v ) : ( $res['people'] && $v > 0 && $v < 5 ? Texts::t( 'meno di 5' ) : number_format_i18n( $v ) ) );
		}
		return array( 'title' => $catalog[ $id ][0], 'rows' => $rows );
	}

	/**
	 * Risponde a una domanda e la mette nella cronologia dell'utente.
	 *
	 * @return array{question:string,found:bool,title?:string,rows?:array,reason?:string,at:string}
	 * @throws \InvalidArgumentException
	 */
	public static function ask( string $question ): array {
		$question = trim( wp_strip_all_tags( $question ) );
		if ( '' === $question || mb_strlen( $question ) > self::MAX_LENGTH ) {
			throw new \InvalidArgumentException( Texts::t( 'Scrivi una domanda di al massimo {n} caratteri.', array( 'n' => self::MAX_LENGTH ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! self::on() ) {
			throw new \InvalidArgumentException( Texts::t( 'Le domande sui dati sono spente: un amministratore le accende con la chiave dell\'associazione.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$catalog = self::catalog();
		if ( ! $catalog ) {
			throw new \InvalidArgumentException( Texts::t( 'Con i tuoi permessi non ci sono dati su cui fare domande.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$choice = self::validate( self::interpret( $question, $catalog ), $catalog );
		$entry  = array( 'question' => $question, 'at' => Db::now() );
		if ( null === $choice['metric'] ) {
			$entry += array( 'found' => false, 'reason' => $choice['reason'] );
		} else {
			$entry += array( 'found' => true ) + self::render( $choice['metric'], $catalog, $choice['years'] );
		}
		self::remember( get_current_user_id(), $entry );
		Audit::log( 'ai.question', 'user', get_current_user_id(), array( 'metric' => (string) $choice['metric'], 'provider' => self::provider() ) );
		return $entry;
	}

	/** Chiede all'AI quale metrica usare: riceve la domanda e il catalogo, mai i dati. @return array */
	private static function interpret( string $question, array $catalog ): array {
		$list = array();
		foreach ( $catalog as $id => $m ) {
			$list[] = array( 'id' => $id, 'descrizione' => $m[1], 'parametri' => 'years' === $m[2] ? 'years: elenco di anni fiscali' : 'years: un solo anno fiscale' );
		}
		$system = "Sei l'assistente delle domande sui dati di un programma per associazioni. Non conosci i dati e non scrivi mai numeri: scegli UNA metrica dal catalogo e gli anni fiscali.\n"
			. 'Oggi è ' . Db::today() . '. L\'anno fiscale in corso è ' . self::current_year() . ' (un anno fiscale si indica con l\'anno in cui comincia).' . "\n"
			. 'Catalogo (JSON): ' . wp_json_encode( $list ) . "\n"
			. 'Rispondi SOLO con un oggetto JSON: {"metric": "id" oppure null, "years": [anni], "reason": "perché no, se metric è null"}. Al massimo ' . self::MAX_YEARS . ' anni.';
		$text = self::complete( $system, $question );
		if ( ! preg_match( '/\{.*\}/s', $text, $m ) ) {
			return array();
		}
		$j = json_decode( $m[0], true );
		return is_array( $j ) ? $j : array();
	}

	/** Una risposta di testo dal fornitore scelto, con la chiave dell'ente. @throws \InvalidArgumentException */
	public static function complete( string $system, string $user ): string {
		$key = Settings::secret( 'ai_key' );
		$p   = self::provider();
		$mdl = self::model();
		switch ( $p ) {
			case 'anthropic':
				$url  = 'https://api.anthropic.com/v1/messages';
				$head = array( 'x-api-key' => $key, 'anthropic-version' => '2023-06-01' );
				$body = array( 'model' => $mdl, 'max_tokens' => 300, 'system' => $system, 'messages' => array( array( 'role' => 'user', 'content' => $user ) ) );
				break;
			case 'gemini':
				$url  = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $mdl ) . ':generateContent';
				$head = array( 'x-goog-api-key' => $key );
				$body = array( 'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ), 'contents' => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $user ) ) ) ) );
				break;
			default:
				$url  = 'mistral' === $p ? 'https://api.mistral.ai/v1/chat/completions' : 'https://api.openai.com/v1/chat/completions';
				$head = array( 'Authorization' => 'Bearer ' . $key );
				$body = array( 'model' => $mdl, 'messages' => array( array( 'role' => 'system', 'content' => $system ), array( 'role' => 'user', 'content' => $user ) ) );
		}
		$r = wp_remote_post( $url, array( 'timeout' => 30, 'headers' => $head + array( 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( $body ) ) );
		if ( is_wp_error( $r ) ) {
			throw new \InvalidArgumentException( Texts::t( 'Il servizio di AI non risponde: riprova tra poco.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 401 === $code || 403 === $code ) {
			throw new \InvalidArgumentException( Texts::t( 'La chiave dell\'AI non è accettata dal fornitore: controllala nelle impostazioni.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $code < 200 || $code >= 300 ) {
			throw new \InvalidArgumentException( Texts::t( 'Il servizio di AI ha risposto con un errore ({code}): riprova, o cambia modello.', array( 'code' => $code ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		$t = 'anthropic' === $p ? ( $j['content'][0]['text'] ?? '' ) : ( 'gemini' === $p ? ( $j['candidates'][0]['content']['parts'][0]['text'] ?? '' ) : ( $j['choices'][0]['message']['content'] ?? '' ) );
		return is_string( $t ) ? $t : '';
	}

	// ---------- Cronologia ----------

	/** @return array<int,array> dalla più recente, senza quelle più vecchie di 90 giorni */
	public static function history( int $user_id ): array {
		$h     = get_user_meta( $user_id, self::HISTORY_META, true );
		$limit = gmdate( 'Y-m-d H:i:s', strtotime( Db::now() . ' -' . self::KEEP_DAYS . ' days' ) );
		return array_values(
			array_filter(
				is_array( $h ) ? $h : array(),
				function ( $e ) use ( $limit ) {
					return is_array( $e ) && (string) ( $e['at'] ?? '' ) >= $limit;
				}
			)
		);
	}

	private static function remember( int $user_id, array $entry ): void {
		$h = self::history( $user_id );
		array_unshift( $h, $entry );
		update_user_meta( $user_id, self::HISTORY_META, array_slice( $h, 0, self::HISTORY_MAX ) );
	}

	public static function clear( int $user_id ): void {
		delete_user_meta( $user_id, self::HISTORY_META );
	}
}
