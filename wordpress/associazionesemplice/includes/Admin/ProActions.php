<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\AssocPolicies;
use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\SatispayRules;
use AssociazioneSemplice\Attendance;
use AssociazioneSemplice\Audit;
use AssociazioneSemplice\Edition;
use AssociazioneSemplice\FivePerMille;
use AssociazioneSemplice\Fiscal;
use AssociazioneSemplice\Gateways;
use AssociazioneSemplice\Insurance;
use AssociazioneSemplice\Statement;
use AssociazioneSemplice\WooBridge;
use AssociazioneSemplice\WooLinks;
use AssociazioneSemplice\MemberType;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\PaymentConfig;
use AssociazioneSemplice\PeopleCsv;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Gestori dei moduli delle funzioni aggiuntive (pagamenti online, conti e fondi, anni solari, ricevute, comunicazioni, Wallet, testi, livelli).
 * Si registrano su Actions::add_handler(); senza la funzione l'azione si rifiuta con il messaggio standard.
 */
final class ProActions {

	/** Azione => [metodo, funzione, riservata all'amministratore]. */
	const MAP = array(
		'asem_save_payment_settings' => array( 'save_payment_settings', 'payments', true ),
		'asem_test_gateway' => array( 'test_gateway', 'payments', true ),
		'asem_import_woo_payments' => array( 'import_woo_payments', 'payments', true ),
		'asem_check_payments' => array( 'check_payments', 'payments', false ),
		'asem_payment_reviewed' => array( 'payment_reviewed', 'payments', false ),
		'asem_payment_refunded' => array( 'payment_refunded', 'payments', false ),
		'asem_payment_refund' => array( 'payment_refund', 'payments', false ), // come le altre azioni sull'elenco dei pagamenti (amministratore, segreteria, dipendente); le chiavi dei gateway restano solo all'amministratore
		'asem_save_group_cash' => array( 'save_group_cash', 'funds', false ),
		'asem_save_transfer' => array( 'save_transfer', 'funds', false ),
		'asem_add_account' => array( 'add_account', 'funds', false ),
		'asem_update_account' => array( 'update_account', 'funds', false ),
		'asem_close_account' => array( 'close_account', 'funds', false ),
		'asem_reopen_account' => array( 'reopen_account', 'funds', false ),
		'asem_fund_create' => array( 'fund_create', 'funds', false ),
		'asem_fund_deposit' => array( 'fund_deposit', 'funds', false ),
		'asem_fund_release' => array( 'fund_release', 'funds', false ),
		'asem_fund_settle' => array( 'fund_settle', 'funds', false ),
		'asem_fund_bring_to_zero' => array( 'fund_bring_to_zero', 'funds', false ),
		'asem_fund_coins_convert' => array( 'fund_coins_convert', 'funds', false ),
		'asem_fund_coins_credit' => array( 'fund_coins_credit', 'funds', false ),
		'asem_receipt_email' => array( 'receipt_email', 'receipts', false ),
		'asem_receipt_replace' => array( 'receipt_replace', 'receipts', false ),
		'asem_receipt_pdf_complete' => array( 'receipt_pdf_complete', 'receipts', true ),
		'asem_receipt_pdf_regen' => array( 'receipt_pdf_regen', 'receipts', true ),
		'asem_receipt_verify' => array( 'receipt_verify', 'receipts', true ),
		'asem_receipt_nodata_fix' => array( 'receipt_nodata_fix', 'receipts', true ),
		'asem_walk_in' => array( 'walk_in', 'door_sales', false ),
		'asem_broadcast_send' => array( 'broadcast_send', 'broadcasts', false ),
		'asem_broadcast_test' => array( 'broadcast_test', 'broadcasts', false ),
		'asem_broadcast_retry' => array( 'broadcast_retry', 'broadcasts', false ),
		'asem_broadcast_clean' => array( 'broadcast_clean', 'broadcasts', true ),
		'asem_fiscal_rule_save' => array( 'fiscal_rule_save', '', true ),
		'asem_double_entry_on' => array( 'double_entry_on', 'fiscal', true ),
		'asem_double_entry_start' => array( 'double_entry_start', 'fiscal', true ),
		'asem_double_entry_categories' => array( 'double_entry_categories', 'fiscal', true ),
		'asem_double_entry_sub_add' => array( 'double_entry_sub_add', 'fiscal', true ),
		'asem_double_entry_sub_remove' => array( 'double_entry_sub_remove', 'fiscal', true ),
		'asem_double_entry_assets_rules' => array( 'double_entry_assets_rules', 'fiscal', true ),
		'asem_double_entry_entry' => array( 'double_entry_entry', 'fiscal', false ),
		'asem_double_entry_void' => array( 'double_entry_void', 'fiscal', false ),
		'asem_double_entry_adjust' => array( 'double_entry_adjust', 'fiscal', false ),
		'asem_double_entry_dues' => array( 'double_entry_dues', 'fiscal', false ),
		'asem_double_entry_asset_add' => array( 'double_entry_asset_add', 'fiscal', false ),
		'asem_double_entry_asset_dispose' => array( 'double_entry_asset_dispose', 'fiscal', false ),
		'asem_double_entry_asset_remove' => array( 'double_entry_asset_remove', 'fiscal', false ),
		'asem_vat_registers_on' => array( 'vat_registers_on', 'vat', true ),
		'asem_vat_year_save' => array( 'vat_year_save', 'vat', false ),
		'asem_vat_close' => array( 'vat_close', 'vat', false ),
		'asem_vat_reopen' => array( 'vat_reopen', 'vat', false ),
		'asem_vat_paid' => array( 'vat_paid', 'vat', false ),
		'asem_mission_settings' => array( 'mission_settings', 'fiscal', true ),
		'asem_mission_save' => array( 'mission_save', 'fiscal', false ),
		'asem_l398_settings' => array( 'l398_settings', 'vat', true ),
		'asem_l398_paid' => array( 'l398_paid', 'vat', false ),
		'asem_l398_dismiss' => array( 'l398_dismiss', 'vat', false ),
		'asem_sport_work_on' => array( 'sport_work_on', 'affiliations', true ),
		'asem_sport_work_contract' => array( 'sport_work_contract', 'affiliations', false ),
		'asem_sport_work_contract_delete' => array( 'sport_work_contract_delete', 'affiliations', false ),
		'asem_sport_work_communicated' => array( 'sport_work_communicated', 'affiliations', false ),
		'asem_sport_work_payment' => array( 'sport_work_payment', 'affiliations', false ),
		'asem_sport_work_payment_delete' => array( 'sport_work_payment_delete', 'affiliations', false ),
		'asem_sport_work_other' => array( 'sport_work_other', 'affiliations', false ),
		'asem_sport_flat_on' => array( 'sport_flat_on', 'affiliations', true ),
		'asem_sport_flat_add' => array( 'sport_flat_add', 'affiliations', false ),
		'asem_sport_flat_delete' => array( 'sport_flat_delete', 'affiliations', false ),
		'asem_transparency_settings' => array( 'transparency_settings', 'fiscal', true ),
		'asem_transparency_published' => array( 'transparency_published', 'fiscal', false ),
		'asem_ai_settings' => array( 'ai_settings', 'reports', true ),
		'asem_ai_ask' => array( 'ai_ask', 'reports', false ),
		'asem_ai_clear' => array( 'ai_clear', 'reports', false ),
		'asem_save_broadcast_keep' => array( 'save_broadcast_keep', 'broadcasts', true ),
		'asem_save_wallet_apple' => array( 'save_wallet_apple', 'wallet', true ),
		'asem_save_wallet_google' => array( 'save_wallet_google', 'wallet', true ),
		'asem_wallet_clear' => array( 'wallet_clear', 'wallet', true ),
		'asem_save_terms' => array( 'save_terms', 'texts', true ),
		'asem_save_texts' => array( 'save_texts', 'texts', true ),
		'asem_import_texts' => array( 'import_texts', 'texts', true ),
		'asem_reset_texts' => array( 'reset_texts', 'texts', true ),
		'asem_add_text' => array( 'add_text', 'texts', true ),
		'asem_save_language' => array( 'save_language', 'texts', true ),
		'asem_import_language' => array( 'import_language', 'texts', true ),
		'asem_delete_language' => array( 'delete_language', 'texts', true ),
		'asem_save_levels' => array( 'save_levels', 'levels', true ),
		'asem_insurance_add' => array( 'insurance_add', 'insurance', false ),
		'asem_insurance_delete' => array( 'insurance_delete', 'insurance', false ),
		'asem_policy_add' => array( 'policy_add', 'insurance', false ),
		'asem_policy_delete' => array( 'policy_delete', 'insurance', false ),
		'asem_attendance_save' => array( 'attendance_save', 'insurance', false ),
		'asem_attendance_matrix_save' => array( 'attendance_matrix_save', 'insurance', false ),
		'asem_fivepm_settings' => array( 'fivepm_settings', 'fivepm', false ),
		'asem_fivepm_add' => array( 'fivepm_add', 'fivepm', false ),
		'asem_fivepm_report' => array( 'fivepm_report', 'fivepm', false ),
		'asem_fivepm_mark' => array( 'fivepm_mark', 'fivepm', false ),
		'asem_fivepm_delete' => array( 'fivepm_delete', 'fivepm', false ),
		'asem_statement_notes' => array( 'statement_notes', 'fiscal', false ),
		'asem_statement_backfill' => array( 'statement_backfill', 'fiscal', true ),
		'asem_save_woo' => array( 'save_woo', 'payments', true ),
		'asem_save_app' => array( 'save_app', 'pwa', true ),
		'asem_push_test' => array( 'push_test', 'pwa', true ),
		'asem_push_reset' => array( 'push_reset', 'pwa', true ),
	);

	public static function register(): void {
		foreach ( self::MAP as $action => $row ) {
			Actions::add_handler( $action, self::guarded( $row[0], $row[1] ), $row[2] );
		}
	}

	private static function guarded( string $method, string $feature ): callable {
		return function ( array $p ) use ( $method, $feature ) {
			if ( '' !== $feature && ! Edition::has( $feature ) ) { // senza funzione indicata: vale per tutte (per esempio le regole fiscali)
				throw new \InvalidArgumentException( Edition::missing_message( $feature ) );
			}
			return self::$method( $p );
		};
	}

	public static function save_language( array $p ): array {
		$code = (string) ( $p['language'] ?? '' );
		if ( ! isset( \AssociazioneSemplice\Languages::available()[ $code ] ) ) {
			throw new \InvalidArgumentException( 'Lingua non disponibile.' );
		}
		Settings::update( array( 'language' => $code ) );
		\AssociazioneSemplice\Texts::flush();
		return array( Ui::url( 'asem-texts' ), 'Lingua impostata: ' . \AssociazioneSemplice\Languages::available()[ $code ] . '.' );
	}

	public static function import_language( array $p ): array {
		if ( empty( $_FILES['lang_file']['tmp_name'] ) || UPLOAD_ERR_OK !== (int) $_FILES['lang_file']['error'] || ! is_uploaded_file( $_FILES['lang_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security
			throw new \InvalidArgumentException( 'Scegli il file della traduzione.' );
		}
		if ( (int) $_FILES['lang_file']['size'] > 5 * 1048576 ) { // phpcs:ignore WordPress.Security
			throw new \InvalidArgumentException( 'Il file è troppo grande (massimo 5 MB).' );
		}
		$name   = (string) $_FILES['lang_file']['name']; // phpcs:ignore WordPress.Security
		$pairs  = array();
		if ( 'json' === strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			$j = json_decode( (string) file_get_contents( (string) $_FILES['lang_file']['tmp_name'] ), true ); // phpcs:ignore WordPress.Security
			$pairs = is_array( $j ) && isset( $j['strings'] ) && is_array( $j['strings'] ) ? $j['strings'] : ( is_array( $j ) ? $j : array() );
		} else {
			$err = null;
			foreach ( \AssociazioneSemplice\SheetReader::read( (string) $_FILES['lang_file']['tmp_name'], $name ) as $s ) { // phpcs:ignore WordPress.Security
				try {
					$pairs = \AssociazioneSemplice\Languages::pairs_from_rows( $s['rows'] );
					break;
				} catch ( \InvalidArgumentException $e ) {
					$err = $e;
				}
			}
			if ( ! $pairs && $err ) {
				throw $err;
			}
		}
		$code = trim( (string) ( $p['code'] ?? '' ) );
		$n    = \AssociazioneSemplice\Languages::save_pack( $code, (string) ( $p['name'] ?? '' ), $pairs );
		return array( Ui::url( 'asem-texts' ), 'Traduzione caricata: ' . $n . ' frasi. Ora puoi sceglierla tra le lingue.' );
	}

	public static function delete_language( array $p ): array {
		$code = (string) ( $p['code'] ?? '' );
		\AssociazioneSemplice\Languages::delete_pack( $code );
		if ( Settings::get( 'language' ) === $code ) {
			Settings::update( array( 'language' => 'it' ) );
		}
		return array( Ui::url( 'asem-texts' ), 'Traduzione eliminata.' );
	}

	public static function save_levels( array $p ): array {
		if ( ! \AssociazioneSemplice\Edition::has( 'levels' ) ) {
			throw new \InvalidArgumentException( 'Qui la quota associativa è una sola: i livelli di socio sono in Associazione Semplice Pro.' );
		}
		$rows = array();
		foreach ( (array) ( $p['level'] ?? array() ) as $r ) {
			if ( is_array( $r ) ) {
				$rows[] = $r;
			}
		}
		\AssociazioneSemplice\Levels::save( $rows );
		return array( Ui::url( 'asem-settings' ), 'Livelli di socio salvati.' );
	}

	public static function receipt_email( array $p ): array {
		\AssociazioneSemplice\Contacts::assert_can_write( true ); // invio manuale: servono i contatti della segreteria
		\AssociazioneSemplice\Receipts::email( (string) ( $p['key'] ?? '' ) );
		return array( $p['_back'] ?? Ui::url( 'asem-ledger' ), 'Ricevuta inviata per email.' );
	}

	/** Emette la ricevuta sostitutiva per le righe rimaste dopo l'annullo di una riga. */
	public static function receipt_replace( array $p ): array {
		$r = \AssociazioneSemplice\Receipts::issue_replacement( (string) ( $p['key'] ?? '' ) );
		return array( $p['_back'] ?? Ui::url( 'asem-ledger' ), 'Ricevuta sostitutiva n. ' . $r['number'] . ' emessa: sostituisce la n. ' . $r['replaces'] . ' annullata. La scarichi dalla riga dell\'incasso con «Ricevuta PDF».' );
	}

	public static function save_terms( array $p ): array {
		if ( ! empty( $p['preset'] ) ) { // versione base: femminile (associazione, socie) o maschile (comitato, soci)
			$pre = \AssociazioneSemplice\Terms::PRESETS[ (string) $p['preset'] ] ?? null;
			if ( ! $pre ) {
				throw new \InvalidArgumentException( 'Versione non valida.' );
			}
			Settings::update( array( 'entity_type' => $pre[0], 'member_term' => $pre[1] ) );
			return array( Ui::url( 'asem-texts' ), 'Versione ' . $p['preset'] . ' impostata: tutti i testi sono adattati.' );
		}
		$ec = (string) ( $p['entity_types_custom'] ?? '' );
		$mc = (string) ( $p['member_terms_custom'] ?? '' );
		$ents = \AssociazioneSemplice\Terms::entity_types( $ec );
		$mems = \AssociazioneSemplice\Terms::member_terms( $mc );
		$ent  = mb_strtolower( trim( (string) ( $p['entity_type'] ?? '' ) ), 'UTF-8' );
		$mem  = mb_strtolower( trim( (string) ( $p['member_term'] ?? '' ) ), 'UTF-8' );
		if ( ! isset( $ents[ $ent ] ) ) {
			throw new \InvalidArgumentException( 'Scegli un tipo di ente dall\'elenco (o aggiungilo a mano: una riga «nome;m» oppure «nome;f»).' );
		}
		if ( ! isset( $mems[ $mem ] ) ) {
			throw new \InvalidArgumentException( 'Scegli un termine dall\'elenco (o aggiungilo a mano: una riga «singolare;plurale;m» oppure «…;f»).' );
		}
		Settings::update( array( 'entity_type' => $ent, 'entity_types_custom' => $ec, 'member_term' => $mem, 'member_terms_custom' => $mc ) );
		return array( Ui::url( 'asem-texts' ), 'Tipo di ente e termini salvati: i testi sono adattati.' );
	}

	public static function save_texts( array $p ): array {
		$ov = \AssociazioneSemplice\TextsEngine::overrides();
		$by = array();
		foreach ( \AssociazioneSemplice\TextsEngine::rows() as $r ) {
			$by[ md5( $r['text'] ) ] = $r['text'];
		}
		foreach ( (array) ( $p['t'] ?? array() ) as $hash => $custom ) {
			if ( ! isset( $by[ (string) $hash ] ) ) {
				continue; // solo testi che esistono davvero
			}
			$custom = trim( str_replace( "\r\n", "\n", (string) $custom ) );
			if ( '' === $custom ) {
				unset( $ov[ $by[ $hash ] ] );
			} else {
				$ov[ $by[ $hash ] ] = $custom;
			}
		}
		\AssociazioneSemplice\TextsEngine::save_overrides( $ov );
		return array( $p['_back'] ?? Ui::url( 'asem-texts' ), 'Testi salvati.' );
	}

	public static function import_texts( array $p ): array {
		if ( empty( $_FILES['texts_file']['tmp_name'] ) || UPLOAD_ERR_OK !== (int) $_FILES['texts_file']['error'] || ! is_uploaded_file( $_FILES['texts_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security
			throw new \InvalidArgumentException( 'Scegli il file da importare.' );
		}
		if ( (int) $_FILES['texts_file']['size'] > 5 * 1048576 ) { // phpcs:ignore WordPress.Security
			throw new \InvalidArgumentException( 'Il file è troppo grande (massimo 5 MB).' );
		}
		$sheets = \AssociazioneSemplice\SheetReader::read( (string) $_FILES['texts_file']['tmp_name'], (string) $_FILES['texts_file']['name'] ); // phpcs:ignore WordPress.Security
		$res    = null;
		$err    = null;
		foreach ( $sheets as $s ) {
			try {
				$res = \AssociazioneSemplice\TextsEngine::import_rows( $s['rows'] );
				break;
			} catch ( \InvalidArgumentException $e ) {
				$err = $e;
			}
		}
		if ( ! $res ) {
			throw $err ?: new \InvalidArgumentException( 'File non valido: usa il file esportato da questa pagina (CSV o Excel).' );
		}
		return array( Ui::url( 'asem-texts' ), 'Importazione completata: ' . $res['set'] . ' testi impostati, ' . $res['removed'] . ' ripristinati, ' . $res['manual'] . ' sostituzioni aggiunte' . ( $res['ignored'] ? ', ' . $res['ignored'] . ' righe ignorate' : '' ) . '.' );
	}

	public static function reset_texts( array $p ): array {
		\AssociazioneSemplice\TextsEngine::save_overrides( array() );
		return array( Ui::url( 'asem-texts' ), 'Testi originali ripristinati.' );
	}

	public static function add_text( array $p ): array {
		$o = trim( (string) ( $p['original'] ?? '' ) );
		$c = trim( (string) ( $p['custom'] ?? '' ) );
		if ( strlen( $o ) < \AssociazioneSemplice\TextsEngine::MIN_LEN || '' === $c ) {
			throw new \InvalidArgumentException( 'Scrivi il testo di oggi (almeno 3 caratteri) e quello nuovo.' );
		}
		$ov       = \AssociazioneSemplice\TextsEngine::overrides();
		$ov[ $o ] = $c;
		\AssociazioneSemplice\TextsEngine::save_overrides( $ov );
		return array( $p['_back'] ?? Ui::url( 'asem-texts' ), 'Sostituzione aggiunta.' );
	}

	/**
	 * Chi si presenta senza aver prenotato: prenota (creando l'ospite se serve), incassa il contributo e registra l'ingresso.
	 * Tutto insieme: se qualcosa non va (posti esauriti, conto non valido...) non resta scritto nulla.
	 */
	public static function walk_in( array $p ): array {
		$msg = \AssociazioneSemplice\DoorSales::sell( $p );
		return array( Ui::url( 'asem-activity', array( 'id' => (int) ( $p['activity_id'] ?? 0 ) ) ), $msg );
	}

	public static function broadcast_send( array $p ): array {
		list( $g, $ref ) = MessagesPage::parse_audience( (string) ( $p['audience'] ?? '' ) );
		$channels = isset( $p['channels'] ) ? array_map( 'sanitize_key', (array) $p['channels'] ) : array( 'email' );
		\AssociazioneSemplice\Contacts::assert_can_write(); // testo scritto a mano e inviato dalla segreteria (email, SMS, notifiche): servono i suoi contatti
		$id = \AssociazioneSemplice\Broadcasts::create( (string) ( $p['subject'] ?? '' ), (string) ( $p['body'] ?? '' ), $g, $ref, $channels );
		$b  = \AssociazioneSemplice\Broadcasts::get( $id );
		$sc = \AssociazioneSemplice\Sms::counts( $id );
		$parts = array();
		if ( (int) $b['total'] > 0 ) {
			$parts[] = (int) $b['sent'] . ' email inviate su ' . (int) $b['total'];
		}
		if ( array_sum( $sc ) > 0 ) {
			$parts[] = (int) $sc['sent'] . ' SMS inviati su ' . (int) array_sum( $sc );
		}
		$left = (int) $b['total'] - (int) $b['sent'] - (int) $b['failed'] + (int) $sc['queued'] + (int) $sc['sending'];
		$wait = $left > 0 ? \AssociazioneSemplice\MailBudget::waiting_text() : '';
		return array( Ui::url( 'asem-messages', array( 'view' => $id ) ), 'Comunicazione avviata: ' . implode( ', ', $parts ) . ( $left > 0 ? ', gli altri partono da soli.' : '.' ) . ( '' !== $wait ? ' ' . $wait : '' ) );
	}

	/** Pulizia manuale dei destinatari delle comunicazioni finite, dopo la conferma scritta. */
	public static function broadcast_clean( array $p ): array {
		CleanConfirm::check( $p );
		$before = (string) ( $p['before'] ?? '' );
		$r      = \AssociazioneSemplice\Broadcasts::clean_recipients( $before );
		if ( $r['left'] > 0 ) {
			return array( Ui::url( 'asem-messages', array( 'clean' => 1, 'before' => $before ) ), \AssociazioneSemplice\Texts::t( 'Destinatari cancellati: {n}. Ne restano {left}: conferma di nuovo per continuare.', array( 'n' => number_format_i18n( $r['deleted'] ), 'left' => number_format_i18n( $r['left'] ) ) ) );
		}
		return array( Ui::url( 'asem-messages' ), \AssociazioneSemplice\Texts::t( 'Destinatari cancellati: {n}. Testi e totali delle comunicazioni restano.', array( 'n' => number_format_i18n( $r['deleted'] ) ) ) );
	}

	/** Partita doppia: accensione e impostazioni (solo amministratori). */
	public static function double_entry_on( array $p ): array {
		Settings::update( array( 'double_entry_on' => ! empty( $p['double_entry_on'] ) ? 1 : 0 ) );
		return array( Ui::url( 'asem-double-entry' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function double_entry_start( array $p ): array {
		$lines = self::double_entry_lines( $p );
		\AssociazioneSemplice\DoubleEntry::set_start_year( (int) ( $p['year'] ?? 0 ) );
		\AssociazioneSemplice\DoubleEntryBook::save_start( $lines );
		return array( Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ), \AssociazioneSemplice\Texts::t( 'Partenza salvata.' ) );
	}

	/** Un importo del modulo in centesimi; vuoto vale zero. @param mixed $raw @throws \InvalidArgumentException */
	private static function double_entry_cents( $raw ): int {
		$raw   = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		$cents = '' === $raw ? 0 : \AssociazioneSemplice\Money::parse( $raw );
		if ( null === $cents ) {
			\AssociazioneSemplice\DoubleEntryRules::fail( 'Importo non valido.' );
		}
		return (int) $cents;
	}

	/** Le righe in dare e in avere di un modulo. @return array[] @throws \InvalidArgumentException */
	private static function double_entry_lines( array $p ): array {
		$out = array();
		foreach ( (array) ( $p['lines'] ?? array() ) as $l ) {
			$l     = (array) $l;
			$out[] = array( 'code' => (string) ( $l['code'] ?? '' ), 'debit' => self::double_entry_cents( $l['debit'] ?? '' ), 'credit' => self::double_entry_cents( $l['credit'] ?? '' ), 'detail' => sanitize_text_field( (string) ( $l['detail'] ?? '' ) ) );
		}
		return $out;
	}

	/** Dove tornare; le azioni della partita doppia valgono solo se è accesa. @throws \InvalidArgumentException */
	private static function double_entry_back( array $p, string $tab ): string {
		if ( ! \AssociazioneSemplice\DoubleEntry::enabled() ) {
			\AssociazioneSemplice\DoubleEntryRules::fail( 'La partita doppia è spenta.' );
		}
		return Ui::url( 'asem-double-entry', array( 'tab' => $tab, 'year' => (int) ( $p['year'] ?? 0 ) ) );
	}

	public static function double_entry_entry( array $p ): array {
		$back     = self::double_entry_back( $p, 'assestamento' );
		$template = (string) ( $p['template'] ?? '' );
		if ( \AssociazioneSemplice\DoubleEntryRules::FREE === $template ) {
			\AssociazioneSemplice\DoubleEntryBook::add_free( (int) ( $p['year'] ?? 0 ), (string) ( $p['date'] ?? '' ), (string) ( $p['description'] ?? '' ), self::double_entry_lines( $p ), ! empty( $p['reverse'] ) );
		} else {
			\AssociazioneSemplice\DoubleEntryBook::add_from_template( (int) ( $p['year'] ?? 0 ), (string) ( $p['date'] ?? '' ), (string) ( $p['description'] ?? '' ), $template, (string) ( $p['code'] ?? '' ), self::double_entry_cents( $p['amount'] ?? '' ) );
		}
		return array( $back, \AssociazioneSemplice\Texts::t( 'Scrittura registrata.' ) );
	}

	public static function double_entry_void( array $p ): array {
		$back = self::double_entry_back( $p, 'assestamento' );
		\AssociazioneSemplice\DoubleEntryBook::void( (int) ( $p['id'] ?? 0 ) );
		return array( $back, \AssociazioneSemplice\Texts::t( 'Scrittura annullata.' ) );
	}

	public static function double_entry_adjust( array $p ): array {
		$back = self::double_entry_back( $p, 'assestamento' );
		$n    = \AssociazioneSemplice\DoubleEntryBook::accept_proposals( (int) ( $p['year'] ?? 0 ), array_map( 'strval', (array) ( $p['keys'] ?? array() ) ) );
		return array( $back, \AssociazioneSemplice\Texts::t( 'Risconti registrati: {n}.', array( 'n' => $n ) ) );
	}

	public static function double_entry_dues( array $p ): array {
		$back   = self::double_entry_back( $p, 'assestamento' );
		$cents  = (array) ( $p['cents'] ?? array() );
		$chosen = array();
		foreach ( array_map( 'intval', (array) ( $p['pick'] ?? array() ) ) as $id ) {
			$chosen[ $id ] = self::double_entry_cents( $cents[ $id ] ?? '' );
		}
		$n = \AssociazioneSemplice\DoubleEntryBook::book_dues( (int) ( $p['year'] ?? 0 ), (string) ( $p['code'] ?? '' ), $chosen );
		return array( $back, \AssociazioneSemplice\Texts::t( 'Quote da incassare registrate: {n}.', array( 'n' => $n ) ) );
	}

	public static function double_entry_asset_add( array $p ): array {
		$back   = self::double_entry_back( $p, 'beni' );
		$kind   = (string) ( $p['kind'] ?? '' );
		$rate   = self::double_entry_cents( $p['rate'] ?? '' ); // «15,5» diventa 1.550 centesimi di punto
		$origin = (string) ( $p['origin'] ?? 'tx' );
		$tx     = 'tx' === $origin ? (int) ( $p['tx_id'] ?? 0 ) : 0;
		if ( 'tx' === $origin && ! $tx ) {
			\AssociazioneSemplice\DoubleEntryRules::fail( 'Scegli una spesa valida della prima nota, non già collegata a un bene.' );
		}
		\AssociazioneSemplice\AssetRegister::add(
			array(
				'name'        => (string) ( $p['name'] ?? '' ),
				'kind'        => $kind,
				'rate_bp'     => $rate ? $rate : (int) ( \AssociazioneSemplice\DoubleEntryRules::ASSET_KINDS[ $kind ][2] ?? 0 ),
				'half'        => ! empty( $p['half'] ),
				'method'      => (string) ( $p['method'] ?? '' ),
				'cost_code'   => (string) ( $p['cost_code'] ?? '' ),
				'tx_id'       => $tx,
				'donated'     => 'gift' === $origin,
				'acquired_on' => (string) ( $p['acquired_on'] ?? '' ),
				'cost'        => self::double_entry_cents( $p['cost'] ?? '' ),
				'prior'       => self::double_entry_cents( $p['prior'] ?? '' ),
			)
		);
		return array( $back, \AssociazioneSemplice\Texts::t( 'Bene aggiunto al registro.' ) );
	}

	public static function double_entry_asset_dispose( array $p ): array {
		$back = self::double_entry_back( $p, 'beni' );
		$date = (string) ( $p['date'] ?? '' );
		\AssociazioneSemplice\AssetRegister::dispose( (int) ( $p['id'] ?? 0 ), $date );
		return array( $back, '' === $date ? \AssociazioneSemplice\Texts::t( 'Dismissione tolta.' ) : \AssociazioneSemplice\Texts::t( 'Bene dismesso.' ) );
	}

	public static function double_entry_asset_remove( array $p ): array {
		$back = self::double_entry_back( $p, 'beni' );
		\AssociazioneSemplice\AssetRegister::remove( (int) ( $p['id'] ?? 0 ) );
		return array( $back, \AssociazioneSemplice\Texts::t( 'Bene tolto dal registro.' ) );
	}

	public static function double_entry_assets_rules( array $p ): array {
		$back = self::double_entry_back( $p, 'beni' );
		\AssociazioneSemplice\AssetRegister::save_settings( self::double_entry_cents( $p['small'] ?? '' ), ! empty( $p['quota'] ) );
		return array( $back, \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function double_entry_categories( array $p ): array {
		\AssociazioneSemplice\DoubleEntry::save_categories( array_map( 'strval', (array) ( $p['cat'] ?? array() ) ) );
		return array( Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ), \AssociazioneSemplice\Texts::t( 'Conti delle categorie salvati.' ) );
	}

	public static function double_entry_sub_add( array $p ): array {
		$code = \AssociazioneSemplice\DoubleEntry::add_subaccount( (string) ( $p['parent'] ?? '' ), (string) ( $p['name'] ?? '' ) );
		return array( Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ), \AssociazioneSemplice\Texts::t( 'Sottoconto {codice} aggiunto.', array( 'codice' => $code ) ) );
	}

	public static function double_entry_sub_remove( array $p ): array {
		\AssociazioneSemplice\DoubleEntry::remove_subaccount( (string) ( $p['code'] ?? '' ) );
		return array( Ui::url( 'asem-double-entry', array( 'tab' => 'piano' ) ), \AssociazioneSemplice\Texts::t( 'Sottoconto tolto.' ) );
	}

	/** Registri IVA: accensione (solo amministratori). */
	public static function vat_registers_on( array $p ): array {
		Settings::update( array( 'vat_registers_on' => ! empty( $p['vat_registers_on'] ) ? 1 : 0 ) );
		return array( Ui::url( 'asem-vat-registers' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function vat_year_save( array $p ): array {
		$year    = (int) ( $p['year'] ?? 0 );
		$opening = \AssociazioneSemplice\Money::parse( (string) ( $p['opening'] ?? '0' ) );
		$raw     = trim( str_replace( ',', '.', (string) ( $p['prorata'] ?? '' ) ) );
		if ( null === $opening || ( '' !== $raw && ! is_numeric( $raw ) ) ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\Texts::t( 'Importo o percentuale non validi.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		\AssociazioneSemplice\VatRegisters::save_year( $year, (string) ( $p['regime'] ?? '' ), $opening, '' === $raw ? null : (int) round( (float) $raw * 100 ) );
		return array( Ui::url( 'asem-vat-registers', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function vat_close( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\VatRegisters::close( $year, (string) ( $p['period'] ?? '' ) );
		return array( Ui::url( 'asem-vat-registers', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Liquidazione chiusa: passala al commercialista.' ) );
	}

	public static function vat_reopen( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\VatRegisters::reopen( $year, (string) ( $p['period'] ?? '' ) );
		return array( Ui::url( 'asem-vat-registers', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Liquidazione riaperta.' ) );
	}

	public static function vat_paid( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\VatRegisters::paid( $year, (string) ( $p['period'] ?? '' ), (string) ( $p['paid_on'] ?? '' ) );
		return array( Ui::url( 'asem-vat-registers', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Versamento salvato.' ) );
	}

	/** Relazione di missione: accensione (solo amministratori). */
	public static function mission_settings( array $p ): array {
		Settings::update( array( 'mission_report_on' => ! empty( $p['mission_report_on'] ) ? 1 : 0 ) );
		return array( Ui::url( 'asem-mission' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function mission_save( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\MissionReport::save( $year, array_map( 'strval', (array) ( $p['texts'] ?? array() ) ) );
		return array( Ui::url( 'asem-mission', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Relazione di missione salvata.' ) );
	}

	/** Prospetto L. 398: accensione, data dell'opzione e tipo di provento delle voci (solo amministratori). */
	public static function l398_settings( array $p ): array {
		\AssociazioneSemplice\Regime398::save_categories( array_map( 'strval', (array) ( $p['kinds'] ?? array() ) ) );
		Settings::update( array( 'l398_on' => ! empty( $p['l398_on'] ) ? 1 : 0 ) );
		\AssociazioneSemplice\Regime398::save_option( (string) ( $p['l398_since'] ?? '' ) );
		return array( Ui::url( 'asem-l398' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function l398_paid( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\Regime398::paid( $year, (int) ( $p['quarter'] ?? 0 ), (string) ( $p['paid_on'] ?? '' ) );
		return array( Ui::url( 'asem-l398', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Versamento salvato.' ) );
	}

	public static function l398_dismiss( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\Regime398::dismiss_warning( $year );
		return array( Ui::url( 'asem-l398', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Avviso chiuso per quest\'anno.' ) );
	}

	/** Lavoro sportivo: accensione (solo amministratori). */
	public static function sport_work_on( array $p ): array {
		Settings::update( array( 'sport_work_on' => ! empty( $p['sport_work_on'] ) ? 1 : 0 ) );
		return array( Ui::url( 'asem-sport-work' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	private static function sport_work_ready(): void {
		if ( ! \AssociazioneSemplice\SportWork::enabled() ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\Texts::t( 'Il lavoro sportivo è spento' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
	}

	public static function sport_work_contract( array $p ): array {
		self::sport_work_ready();
		\AssociazioneSemplice\SportWork::add_contract( (int) ( $p['person_id'] ?? 0 ), $p );
		return array( Ui::url( 'asem-sport-work' ), \AssociazioneSemplice\Texts::t( 'Rapporto registrato. Ricorda la comunicazione entro la scadenza.' ) );
	}

	public static function sport_work_contract_delete( array $p ): array {
		\AssociazioneSemplice\SportWork::delete_contract( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-sport-work' ), \AssociazioneSemplice\Texts::t( 'Rapporto eliminato.' ) );
	}

	public static function sport_work_communicated( array $p ): array {
		\AssociazioneSemplice\SportWork::mark_communicated( (int) ( $p['id'] ?? 0 ), (string) ( $p['on'] ?? '' ) );
		return array( Ui::url( 'asem-sport-work' ), \AssociazioneSemplice\Texts::t( 'Comunicazione segnata.' ) );
	}

	public static function sport_work_payment( array $p ): array {
		self::sport_work_ready();
		$date = (string) ( $p['paid_on'] ?? '' );
		\AssociazioneSemplice\SportWork::add_payment( (int) ( $p['contract_id'] ?? 0 ), $date, (int) \AssociazioneSemplice\Money::parse( (string) ( $p['amount'] ?? '' ) ), (string) ( $p['notes'] ?? '' ) );
		return array( Ui::url( 'asem-sport-work', array( 'year' => (int) substr( $date, 0, 4 ) ) ), \AssociazioneSemplice\Texts::t( 'Compenso registrato.' ) );
	}

	public static function sport_work_payment_delete( array $p ): array {
		\AssociazioneSemplice\SportWork::delete_payment( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-sport-work' ), \AssociazioneSemplice\Texts::t( 'Compenso eliminato.' ) );
	}

	public static function sport_work_other( array $p ): array {
		self::sport_work_ready();
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\SportWork::declare_other( (int) ( $p['person_id'] ?? 0 ), $year, (int) \AssociazioneSemplice\Money::parse( (string) ( $p['amount'] ?? '' ) ), (string) ( $p['signed_on'] ?? '' ) );
		return array( Ui::url( 'asem-sport-work', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Autodichiarazione salvata.' ) );
	}

	/** Registro dei rimborsi forfettari sportivi: accensione (solo amministratori). */
	public static function sport_flat_on( array $p ): array {
		Settings::update( array( 'sport_flat_on' => ! empty( $p['sport_flat_on'] ) ? 1 : 0 ) );
		return array( Ui::url( 'asem-sport-flat' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function sport_flat_add( array $p ): array {
		if ( ! \AssociazioneSemplice\SportFlatRefunds::enabled() ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\Texts::t( 'Il registro dei rimborsi forfettari è spento' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$cents = \AssociazioneSemplice\Money::parse( (string) ( $p['amount'] ?? '' ) );
		$date  = (string) ( $p['paid_on'] ?? '' );
		\AssociazioneSemplice\SportFlatRefunds::add( (int) ( $p['person_id'] ?? 0 ), $date, (string) ( $p['event'] ?? '' ), (string) ( $p['resolution'] ?? '' ), (int) $cents, (string) ( $p['notes'] ?? '' ) );
		return array( Ui::url( 'asem-sport-flat', array( 'year' => (int) substr( $date, 0, 4 ) ) ), \AssociazioneSemplice\Texts::t( 'Rimborso registrato.' ) );
	}

	public static function sport_flat_delete( array $p ): array {
		\AssociazioneSemplice\SportFlatRefunds::delete( (string) ( $p['id'] ?? '' ) );
		return array( Ui::url( 'asem-sport-flat' ), \AssociazioneSemplice\Texts::t( 'Rimborso eliminato.' ) );
	}

	/** Trasparenza dei contributi pubblici: accensione e voci d'entrata (solo amministratori). */
	public static function transparency_settings( array $p ): array {
		\AssociazioneSemplice\Transparency::save_categories( array_map( 'intval', (array) ( $p['categories'] ?? array() ) ) );
		Settings::update( array( 'transparency_on' => ! empty( $p['transparency_on'] ) ? 1 : 0 ) );
		return array( Ui::url( 'asem-transparency' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function transparency_published( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		\AssociazioneSemplice\Transparency::published( $year, (string) ( $p['published_on'] ?? '' ) );
		return array( Ui::url( 'asem-transparency', array( 'year' => $year ) ), \AssociazioneSemplice\Texts::t( 'Pubblicazione salvata.' ) );
	}

	/** Domande sui dati: accensione, fornitore, modello e chiave dell'ente (solo amministratori). */
	public static function ai_settings( array $p ): array {
		if ( ! empty( $p['clear_key'] ) ) {
			Settings::clear_secret( 'ai_key' );
			Settings::update( array( 'ai_on' => 0 ) );
			return array( Ui::url( 'asem-ai' ), \AssociazioneSemplice\Texts::t( 'Chiave tolta: le domande sui dati sono spente.' ) );
		}
		Settings::update( array( 'ai_on' => ! empty( $p['ai_on'] ) ? 1 : 0, 'ai_provider' => (string) ( $p['ai_provider'] ?? '' ), 'ai_model' => (string) ( $p['ai_model'] ?? '' ), 'ai_key' => (string) ( $p['ai_key'] ?? '' ) ) );
		\AssociazioneSemplice\Audit::log( 'ai.settings', 'settings', null, array( 'on' => ! empty( $p['ai_on'] ), 'provider' => (string) ( $p['ai_provider'] ?? '' ) ) );
		return array( Ui::url( 'asem-ai' ), \AssociazioneSemplice\Texts::t( 'Impostazioni salvate.' ) );
	}

	public static function ai_ask( array $p ): array {
		\AssociazioneSemplice\AiQuestions::ask( (string) ( $p['question'] ?? '' ) );
		return array( Ui::url( 'asem-ai' ), '' );
	}

	public static function ai_clear( array $p ): array {
		unset( $p );
		\AssociazioneSemplice\AiQuestions::clear( get_current_user_id() );
		return array( Ui::url( 'asem-ai' ), \AssociazioneSemplice\Texts::t( 'Cronologia cancellata.' ) );
	}

	/** Regole fiscali: un nuovo valore da un giorno scelto (solo amministratori). */
	public static function fiscal_rule_save( array $p ): array {
		\AssociazioneSemplice\FiscalRules::set( (string) ( $p['key'] ?? '' ), (string) ( $p['value'] ?? '' ), (string) ( $p['from'] ?? '' ) );
		return array( Ui::url( 'asem-fiscal-rules' ), \AssociazioneSemplice\Texts::t( 'Regola fiscale salvata.' ) );
	}

	/** Mesi in cui si conserva l'elenco dei destinatari (solo amministratori, come la pulizia manuale). */
	public static function save_broadcast_keep( array $p ): array {
		Settings::update( array( 'broadcast_keep_months' => max( 1, min( 120, (int) ( $p['broadcast_keep_months'] ?? \AssociazioneSemplice\Broadcasts::KEEP_RECIPIENTS_MONTHS ) ) ) ) );
		return array( Ui::url( 'asem-messages' ), \AssociazioneSemplice\Texts::t( 'Durata dell\'elenco dei destinatari salvata.' ) );
	}

	public static function broadcast_test( array $p ): array {
		if ( ! \AssociazioneSemplice\Broadcasts::send_test( (string) ( $p['subject'] ?? '' ), (string) ( $p['body'] ?? '' ) ) ) {
			throw new \InvalidArgumentException( 'Invio della prova non riuscito: controlla «Posta in uscita» in Strumenti → Integrazioni.' );
		}
		return array( $p['_back'] ?? Ui::url( 'asem-messages' ), 'Prova inviata al tuo indirizzo email.' );
	}

	public static function broadcast_retry( array $p ): array {
		$id = (int) ( $p['id'] ?? 0 );
		$n  = \AssociazioneSemplice\Broadcasts::retry_failed( $id );
		return array( Ui::url( 'asem-messages', array( 'view' => $id ) ), $n . ( 1 === $n ? ' email rimessa in coda.' : ' email rimesse in coda.' ) );
	}

	/**
	 * Cassa per più persone: chi paga salda eventi, corsi e quote per sé e per altri. Tutto in un'unica operazione (se qualcosa non va non resta scritto nulla):
	 * crea i nuovi ospiti, prenota o iscrive chi non lo è ancora e registra un solo incasso con le voci intestate ai beneficiari.
	 * Eccezione voluta: un evento si può pagare anche per un socio sospeso o con la tessera non in regola; per i corsi la tessera deve essere in regola.
	 */
	public static function save_group_cash( array $p ): array {
		$summary = \AssociazioneSemplice\GroupCash::record( $p );
		return array( Ui::url( 'asem-ledger' ), 'Incasso registrato: ' . $summary['lines'] . ( 1 === $summary['lines'] ? ' voce' : ' voci' ) . ' per ' . $summary['people'] . ( 1 === $summary['people'] ? ' persona' : ' persone' ) . ', totale ' . Money::format( $summary['cents'] ) . '.' );
	}

	public static function save_transfer( array $p ): array {
		Plugin::ledger()->record_transfer(
			(string) ( $p['date'] ?? '' ), (int) ( $p['from_id'] ?? 0 ), (int) ( $p['to_id'] ?? 0 ),
			Money::parse( $p['amount'] ?? '' ) ?? 0, (string) ( $p['method'] ?? '' ), trim( (string) ( $p['description'] ?? '' ) )
		);
		return array( Ui::url( 'asem-ledger' ), 'Giroconto registrato.' );
	}

	public static function add_account( array $p ): array {
		Plugin::ledger()->add_account( (string) ( $p['name'] ?? '' ), (string) ( $p['type'] ?? '' ), Money::parse( $p['opening'] ?? '' ) ?? 0 );
		return array( Ui::url( 'asem-accounts' ), 'Conto aggiunto.' );
	}

	public static function update_account( array $p ): array {
		Plugin::ledger()->update_account( (int) ( $p['id'] ?? 0 ), (string) ( $p['name'] ?? '' ), (string) ( $p['type'] ?? '' ), Money::parse( $p['opening'] ?? '' ) ?? 0 );
		$pct = (float) str_replace( ',', '.', sanitize_text_field( (string) ( $p['fee_pct'] ?? '' ) ) );
		Plugin::ledger()->set_account_fee( (int) ( $p['id'] ?? 0 ), Money::parse( sanitize_text_field( (string) ( $p['fee_fixed'] ?? '' ) ) ) ?? 0, (int) round( max( 0, min( 25, $pct ) ) * 100 ) );
		return array( Ui::url( 'asem-accounts' ), 'Conto aggiornato: i saldi sono stati ricalcolati.' );
	}

	public static function fund_create( array $p ): array {
		Plugin::funds()->create( (string) ( $p['name'] ?? '' ), Money::parse( $p['amount'] ?? '' ) ?? 0, ! empty( $p['person_id'] ) ? (int) $p['person_id'] : null );
		return array( Ui::url( 'asem-accounts' ), 'Fondo creato.' );
	}

	public static function fund_deposit( array $p ): array {
		Plugin::funds()->deposit( (int) ( $p['id'] ?? 0 ), Money::parse( $p['amount'] ?? '' ) ?? 0, (string) ( $p['date'] ?? current_time( 'Y-m-d' ) ) );
		return array( Ui::url( 'asem-accounts' ), 'Somma accantonata nel fondo.' );
	}

	public static function fund_release( array $p ): array {
		$cents = Money::parse( $p['amount'] ?? '' );
		if ( null === $cents ) {
			throw new \InvalidArgumentException( 'Indica l\'importo da liberare.' );
		}
		Plugin::funds()->release( (int) ( $p['id'] ?? 0 ), $cents, (string) ( $p['date'] ?? current_time( 'Y-m-d' ) ) );
		return array( Ui::url( 'asem-accounts' ), 'Somma liberata: è tornata nella disponibilità reale.' );
	}

	/** La moneta interna del fondo diventa euro: la segreteria scrive la cifra. */
	public static function fund_coins_convert( array $p ): array {
		if ( ! method_exists( Plugin::funds(), 'convert_coins' ) ) {
			throw new \InvalidArgumentException( 'Aggiorna Associazione Semplice per usare questa funzione.' );
		}
		$cents = Money::parse( $p['amount'] ?? '' );
		if ( null === $cents ) {
			throw new \InvalidArgumentException( 'Indica in euro quanto vale la conversione.' );
		}
		$coins = (int) ( $p['coins'] ?? 0 );
		Plugin::funds()->convert_coins( (int) ( $p['id'] ?? 0 ), $coins, $cents, (string) ( $p['date'] ?? current_time( 'Y-m-d' ) ) );
		return array( Ui::url( 'asem-accounts' ), \AssociazioneSemplice\CoinName::n( $coins ) . ' convertiti in ' . Money::format( $cents ) . ': ora si liquidano in euro come sempre.' );
	}

	/** La moneta interna del fondo va sul saldo del volontario socio, nella stessa operazione. */
	public static function fund_coins_credit( array $p ): array {
		if ( ! method_exists( Plugin::funds(), 'coins_paid_out' ) ) {
			throw new \InvalidArgumentException( 'Aggiorna Associazione Semplice per usare questa funzione.' );
		}
		if ( ! Edition::has( 'credits' ) ) {
			throw new \InvalidArgumentException( Edition::missing_message( 'credits' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$id    = (int) ( $p['id'] ?? 0 );
		$coins = (int) ( $p['coins'] ?? 0 );
		$f     = Plugin::funds()->get( $id );
		if ( ! $f || empty( $f['person_id'] ) ) {
			throw new \InvalidArgumentException( 'Il fondo non ha un volontario a cui accreditare.' );
		}
		$who = Plugin::people()->get( (int) $f['person_id'] );
		if ( ! $who || ! MemberType::is_member( (string) $who['type'] ) ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\CoinName::plural() . ' si accreditano solo a un volontario socio.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$date = (string) ( $p['date'] ?? current_time( 'Y-m-d' ) );
		Plugin::ledger()->in_batch(
			function () use ( $id, $coins, $date, $f, $who ) {
				Plugin::funds()->coins_paid_out( $id, $coins, $date, 'Accreditati a ' . trim( $who['first_name'] . ' ' . $who['last_name'] ) );
				\AssociazioneSemplice\Credits::adjust( (int) $who['id'], $coins, mb_substr( 'Quota del fondo «' . $f['name'] . '»', 0, 190 ) );
				Audit::log( 'fund.coins_credited', 'fund', $id, array( 'coins' => $coins, 'person_id' => (int) $who['id'] ) );
			}
		);
		return array( Ui::url( 'asem-accounts' ), \AssociazioneSemplice\CoinName::n( $coins ) . ' accreditati a ' . trim( $who['first_name'] . ' ' . $who['last_name'] ) . '.' );
	}

	public static function fund_settle( array $p ): array {
		$tx = Plugin::funds()->settle( (int) ( $p['id'] ?? 0 ), (int) ( $p['account_id'] ?? 0 ), (string) ( $p['method'] ?? '' ), (string) ( $p['date'] ?? current_time( 'Y-m-d' ) ) );
		return array( Ui::url( 'asem-accounts' ), $tx ? 'Rimborso registrato in prima nota e fondo chiuso.' : 'Fondo a zero: chiuso.' );
	}

	/** Fondo sotto zero (rimborsi o liberazioni oltre l'accantonato): la differenza diventa un accantonamento alle date di competenza (regole del titolare, 3/12 e 4/12/2026). */
	public static function fund_bring_to_zero( array $p ): array {
		if ( ! method_exists( Plugin::funds(), 'bring_to_zero' ) ) {
			throw new \InvalidArgumentException( 'Aggiorna Associazione Semplice per usare questa funzione.' );
		}
		$cents = Plugin::funds()->bring_to_zero( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-accounts' ), \AssociazioneSemplice\Texts::t( 'Fondo portato a zero: {importo} contati come accantonamento alle date delle quote venute meno.', array( 'importo' => Money::format( $cents ) ) ) );
	}

	public static function close_account( array $p ): array {
		Plugin::ledger()->close_account( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-accounts' ), 'Conto chiuso.' );
	}

	public static function reopen_account( array $p ): array {
		Plugin::ledger()->reopen_account( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-accounts' ), 'Conto riaperto.' );
	}

	public static function save_payment_settings( array $p ): array {
		$txt = function ( string $k ) use ( $p ) {
			return sanitize_text_field( $p[ $k ] ?? '' );
		};
		$fees = array( 'pay_fee_book' => ! empty( $p['pay_fee_book'] ) ? 1 : 0 );
		foreach ( PaymentConfig::fee_gateways() as $g ) { // commissioni di incasso: «1,50» per cento e «0,25» euro → punti base e centesimi
			$pct                       = (float) str_replace( ',', '.', $txt( 'pay_fee_pct_' . $g ) );
			$fees[ 'pay_fee_fixed_' . $g ] = Money::parse( $txt( 'pay_fee_fixed_' . $g ) ) ?? 0;
			$fees[ 'pay_fee_pct_' . $g ]   = (int) round( max( 0, min( 25, $pct ) ) * 100 );
			$fees[ 'pay_fee_pass_' . $g ]  = ! empty( $p[ 'pay_fee_pass_' . $g ] ) ? 1 : 0;
		}
		if ( $txt( 'satispay_mode' ) !== (string) Settings::get( 'satispay_mode' ) && '' !== (string) Settings::get( 'satispay_key_id' ) ) { // la chiave di prova non vale per il conto reale (e viceversa): va ricollegato
			Settings::update( array( 'satispay_key_id' => '' ) );
			Settings::clear_secret( 'satispay_private_key' );
		}
		Settings::update(
			$fees + array(
				'payment_provider'        => $txt( 'payment_provider' ),
				'donation_on'             => ! empty( $p['donation_on'] ) ? 1 : 0,
				'donation_amount_cents'   => Money::parse( $txt( 'donation_amount' ) ) ?? 500,
				'sumup_api_key'           => $txt( 'sumup_api_key' ),
				'sumup_merchant_code'     => $txt( 'sumup_merchant_code' ),
				'pay_label_sumup'         => $txt( 'pay_label_sumup' ),
				'pay_note_sumup'          => $txt( 'pay_note_sumup' ),
				'satispay_mode'           => $txt( 'satispay_mode' ),
				'pay_label_satispay'      => $txt( 'pay_label_satispay' ),
				'pay_note_satispay'       => $txt( 'pay_note_satispay' ),
				'stripe_klarna'           => ! empty( $p['stripe_klarna'] ) ? 1 : 0,
				'stripe_mode'             => $txt( 'stripe_mode' ),
				'stripe_publishable_key'  => $txt( 'stripe_publishable_key' ),
				'stripe_secret_key'       => $txt( 'stripe_secret_key' ),     // vuoto = lascia quella salvata
				'stripe_webhook_secret'   => $txt( 'stripe_webhook_secret' ),
				'paypal_mode'             => $txt( 'paypal_mode' ),
				'paypal_client_id'        => $txt( 'paypal_client_id' ),
				'paypal_client_secret'    => $txt( 'paypal_client_secret' ),
				'pay_label_stripe'        => $txt( 'pay_label_stripe' ),
				'pay_note_stripe'         => $txt( 'pay_note_stripe' ),
				'pay_label_paypal'        => $txt( 'pay_label_paypal' ),
				'pay_note_paypal'         => $txt( 'pay_note_paypal' ),
				'pay_label_woocommerce'   => $txt( 'pay_label_woocommerce' ),
				'pay_note_woocommerce'    => $txt( 'pay_note_woocommerce' ),
			)
		);
		foreach ( \AssociazioneSemplice\Settings::secret_keys() as $k ) {
			if ( ! empty( $p[ 'clear_' . $k ] ) ) {
				Settings::clear_secret( $k );
			}
		}
		$check = PaymentConfig::validate( \AssociazioneSemplice\ProSettings::payment_config() );
		$msg   = 'Impostazioni dei pagamenti salvate.';
		if ( $check['errors'] ) {
			$msg .= ' Attenzione: ' . implode( ' ', $check['errors'] );
		}
		return array( Ui::url( 'asem-payments' ), $msg );
	}

	/** Prova la connessione a Stripe o PayPal con le chiavi salvate (solo quando l'amministratore preme il pulsante). */
	public static function test_gateway( array $p ): array {
		$provider = in_array( $p['provider'] ?? '', array( PaymentConfig::STRIPE, PaymentConfig::PAYPAL, PaymentConfig::SUMUP, SatispayRules::ID ), true ) ? $p['provider'] : '';
		$res      = Gateways::test( $provider, \AssociazioneSemplice\ProSettings::payment_config(), array( Gateways::class, 'wp_http' ) );
		Audit::log( 'gateway.tested', 'settings', null, array( 'provider' => $provider, 'ok' => $res['ok'] ) );
		if ( ! $res['ok'] ) {
			throw new \InvalidArgumentException( $res['message'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		return array( Ui::url( 'asem-payments' ), $res['message'] );
	}

	/**
	 * Copia nelle impostazioni le chiavi di Stripe, PayPal o SumUp già inserite nei plugin di WooCommerce di questo sito.
	 * Importa solo i metodi spuntati e solo se le chiavi superano i controlli; il metodo di incasso scelto non cambia.
	 */
	public static function import_woo_payments( array $p ): array {
		$found = \AssociazioneSemplice\WooImport::found();
		$pick  = array_values( array_intersect( array_keys( $found ), array_map( 'strval', (array) ( $p['gateways'] ?? array() ) ) ) );
		if ( ! $pick ) {
			throw new \InvalidArgumentException( 'Spunta almeno un metodo da importare.' );
		}
		$https   = 0 === strpos( home_url(), 'https://' ) ? 1 : 0;
		$done    = array();
		$skipped = array();
		foreach ( $pick as $g ) {
			$check = PaymentConfig::validate_gateway( $found[ $g ]['values'] + array( 'site_https' => $https ), $g );
			if ( $check['errors'] ) {
				$skipped[] = $found[ $g ]['name'] . ' non importato. ' . implode( ' ', $check['errors'] );
				continue;
			}
			Settings::update( $found[ $g ]['values'] );
			$done[] = $found[ $g ]['name'];
		}
		Audit::log( 'payments.woo_imported', 'settings', null, array( 'imported' => implode( ', ', $done ), 'skipped' => count( $skipped ) ) );
		if ( ! $done ) {
			throw new \InvalidArgumentException( implode( ' ', $skipped ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$msg = 'Chiavi importate da WooCommerce: ' . implode( ', ', $done ) . '. Ora premi «Verifica connessione», poi scegli il metodo in «Come incassare online» e salva.';
		if ( in_array( 'Stripe', $done, true ) ) {
			$msg .= ' Per Stripe crea un webhook nuovo con l\'indirizzo che trovi in questa pagina, nella sezione di Stripe: quello di WooCommerce non vale per questo plugin.';
		}
		return array( Ui::url( 'asem-payments' ), $msg . ( $skipped ? ' ' . implode( ' ', $skipped ) : '' ) );
	}

	/** Salva la chiave di licenza e la verifica subito con il server. */
	public static function check_payments( array $p ): array {
		$r = Plugin::payments()->check_pending( true );
		return array( Ui::url( 'asem-payments' ), 'Controllati ' . $r['checked'] . ', registrati ' . $r['registered'] . ', scaduti ' . $r['expired'] . '.' );
	}

	public static function payment_refunded( array $p ): array {
		Plugin::payments()->mark_refunded( (int) $p['id'] );
		return array( Ui::url( 'asem-payments' ), 'Rimborso segnato come fatto.' );
	}

	/** Rimborso (totale o parziale) di un pagamento Stripe o PayPal: importo scritto a mano e spunta «non si può annullare». */
	public static function payment_refund( array $p ): array {
		if ( empty( $p['ack'] ) ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\Texts::t( 'Per restituire i soldi spunta «Ho capito: il rimborso non si può annullare».' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$cents = Money::parse( (string) ( $p['amount'] ?? '' ) );
		if ( null === $cents || $cents <= 0 ) {
			throw new \InvalidArgumentException( \AssociazioneSemplice\Texts::t( 'Importo non valido.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$r   = Plugin::payments()->refund( (int) ( $p['id'] ?? 0 ), $cents, (int) ( $p['expected'] ?? -1 ), (string) ( $p['reason'] ?? '' ) );
		$msg = \AssociazioneSemplice\Texts::t( 'Rimborso di {importo} inviato al socio.', array( 'importo' => Money::format( $r['cents'] ) ) );
		$msg .= ' ' . ( $r['mailed'] ? \AssociazioneSemplice\Texts::t( 'Il socio è stato avvisato per email.' ) : \AssociazioneSemplice\Texts::t( 'Il socio non ha un\'email o l\'invio non è riuscito: avvisalo tu.' ) );
		return array( Ui::url( 'asem-payments' ), $msg );
	}

	public static function payment_reviewed( array $p ): array {
		Plugin::payments()->mark_reviewed( (int) $p['id'] );
		return array( Ui::url( 'asem-payments' ), 'Pagamento segnato come controllato.' );
	}

	public static function save_wallet_apple( array $p ): array {
		$msg = \AssociazioneSemplice\Wallet::save_apple( array( 'password' => $p['apple_password'] ?? '', 'pass_type' => $p['pass_type'] ?? '', 'team' => $p['team'] ?? '' ), Actions::uploaded_bytes( 'apple_p12' ), Actions::uploaded_bytes( 'apple_wwdr' ) );
		return array( Ui::url( 'asem-card' ), $msg );
	}

	public static function save_wallet_google( array $p ): array {
		return array( Ui::url( 'asem-card' ), \AssociazioneSemplice\Wallet::save_google( array( 'issuer' => $p['issuer'] ?? '' ), Actions::uploaded_bytes( 'google_json' ) ) );
	}

	public static function wallet_clear( array $p ): array {
		\AssociazioneSemplice\Wallet::clear( (string) ( $p['which'] ?? '' ) );
		return array( Ui::url( 'asem-card' ), 'Credenziali rimosse.' );
	}


	public static function insurance_add( array $p ): array {
		Insurance::add( (int) ( $p['person_id'] ?? 0 ), (string) ( $p['company'] ?? '' ), (string) ( $p['policy_no'] ?? '' ), (string) ( $p['valid_from'] ?? '' ), (string) ( $p['valid_to'] ?? '' ), (string) ( $p['notes'] ?? '' ) );
		return array( Ui::url( 'asem-volunteers' ), 'Polizza registrata.' );
	}

	public static function insurance_delete( array $p ): array {
		Insurance::delete( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-volunteers' ), 'Polizza eliminata.' );
	}

	public static function policy_add( array $p ): array {
		AssocPolicies::add( (string) ( $p['kind'] ?? '' ), (string) ( $p['company'] ?? '' ), (string) ( $p['policy_no'] ?? '' ), (string) ( $p['valid_from'] ?? '' ), (string) ( $p['valid_to'] ?? '' ), (string) ( $p['premium'] ?? '' ), (string) ( $p['coverage'] ?? '' ) );
		return array( Ui::url( 'asem-volunteers' ), 'Polizza registrata.' );
	}

	public static function policy_delete( array $p ): array {
		AssocPolicies::delete( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-volunteers' ), 'Polizza eliminata.' );
	}

	public static function attendance_save( array $p ): array {
		$aid  = (int) ( $p['activity_id'] ?? 0 );
		$date = (string) ( $p['date'] ?? '' );
		$n    = Attendance::save( $aid, $date, array_map( 'intval', (array) ( $p['present'] ?? array() ) ), get_current_user_id() );
		return array( Ui::url( 'asem-attendance', array( 'activity' => $aid, 'ym' => substr( $date, 0, 7 ), 'date' => $date ) ), 'Presenze registrate (' . $n . ' persone).' );
	}

	/** Salva le presenze di più lezioni insieme (vista a calendario). Le date mai registrate e senza nessun segno restano come sono. */
	public static function attendance_matrix_save( array $p ): array {
		$aid     = (int) ( $p['activity_id'] ?? 0 );
		$ym      = (string) ( $p['ym'] ?? '' );
		$present = (array) ( $p['present'] ?? array() );
		$saved   = 0;
		foreach ( (array) ( $p['dates'] ?? array() ) as $date ) {
			$date = (string) $date;
			$ids  = array_map( 'intval', (array) ( $present[ $date ] ?? array() ) );
			if ( ! $ids && ! Attendance::marks( $aid, $date ) ) {
				continue;
			}
			Attendance::save( $aid, $date, $ids, get_current_user_id() );
			$saved++;
		}
		return array( Ui::url( 'asem-attendance', array( 'activity' => $aid, 'ym' => $ym, 'view' => 'matrix' ) ), 'Presenze registrate per ' . $saved . ( 1 === $saved ? ' lezione.' : ' lezioni.' ) );
	}

	public static function fivepm_settings( array $p ): array {
		if ( ! current_user_can( Plugin::CAP ) ) {
			throw new \InvalidArgumentException( 'Solo un amministratore può attivare il 5 per mille.' );
		}
		Settings::update( array( 'fivepm_enabled' => ! empty( $p['fivepm_enabled'] ) ? 1 : 0, 'fivepm_text' => (string) ( $p['fivepm_text'] ?? '' ) ) );
		return array( Ui::url( 'asem-fivepm' ), 'Impostazioni del 5 per mille salvate.' );
	}

	public static function fivepm_add( array $p ): array {
		FivePerMille::add( (int) ( $p['year'] ?? 0 ), (string) ( $p['amount'] ?? '' ), (int) ( $p['choices'] ?? 0 ), (string) ( $p['received_on'] ?? '' ) );
		return array( Ui::url( 'asem-fivepm' ), 'Contributo registrato.' );
	}

	public static function fivepm_report( array $p ): array {
		FivePerMille::report( (int) ( $p['id'] ?? 0 ), (string) ( $p['reported_on'] ?? '' ), (string) ( $p['report_notes'] ?? '' ) );
		return array( Ui::url( 'asem-fivepm' ), 'Rendiconto registrato.' );
	}

	public static function fivepm_mark( array $p ): array {
		FivePerMille::mark( (int) ( $p['id'] ?? 0 ), (string) ( $p['sent_on'] ?? '' ), (string) ( $p['published_on'] ?? '' ), (string) ( $p['published_url'] ?? '' ) );
		return array( Ui::url( 'asem-fivepm' ), \AssociazioneSemplice\Texts::t( 'Trasmissione e pubblicazione salvate.' ) );
	}

	public static function fivepm_delete( array $p ): array {
		FivePerMille::delete( (int) ( $p['id'] ?? 0 ) );
		return array( Ui::url( 'asem-fivepm' ), 'Contributo eliminato.' );
	}

	public static function statement_notes( array $p ): array {
		$year = (int) ( $p['year'] ?? 0 );
		Statement::save_notes( $year, (string) ( $p['notes'] ?? '' ) );
		return array( Ui::url( 'asem-statement', array( 'year' => $year ) ), 'Relazione salvata.' );
	}


	/** Fotografa il rendiconto degli esercizi chiusi che non ce l'hanno (ricostruito dai dati di oggi): serve la conferma esplicita. */
	public static function statement_backfill( array $p ): array {
		if ( empty( $p['confirm_retro'] ) ) {
			throw new \InvalidArgumentException( 'Spunta la conferma: i dati di allora vengono ricostruiti da quelli di oggi.' );
		}
		$n = \AssociazioneSemplice\StatementSnapshot::backfill();
		return array( Ui::url( 'asem-years' ), 0 === $n ? 'Nessun rendiconto da emettere.' : ( 1 === $n ? 'Emesso il rendiconto definitivo di 1 anno fiscale già chiuso' : 'Emesso il rendiconto definitivo di ' . $n . ' anni fiscali già chiusi' ) . ': ricostruito dai dati di oggi, con numero e data di emissione.' );
	}

	/** Fissa a lotti i PDF definitivi delle ricevute che ancora non ce l'hanno. */
	public static function receipt_pdf_complete( array $p ): array {
		return ReceiptCheckPage::complete( $p );
	}

	/** Fotografa i dati di oggi e fissa il PDF delle ricevute emesse prima che si salvassero i dati (a lotti). */
	public static function receipt_nodata_fix( array $p ): array {
		return ReceiptCheckPage::fix_nodata( $p );
	}

	/** Un giro della verifica dei PDF delle ricevute (a lotti, con cursore e blocco): parte solo da questo pulsante. */
	public static function receipt_verify( array $p ): array {
		return ReceiptCheckPage::verify( $p );
	}

	/** Rifà dai dati salvati il PDF mancante o alterato di una ricevuta. */
	public static function receipt_pdf_regen( array $p ): array {
		return ReceiptCheckPage::regenerate( $p );
	}

	public static function save_woo( array $p ): array {
		$on = ! empty( $p['woo_enabled'] );
		if ( $on && ! WooBridge::active() ) {
			throw new \InvalidArgumentException( 'WooCommerce non è attivo su questo sito: installalo e attivalo prima.' );
		}
		$default = (int) ( $p['woo_default_product'] ?? 0 );
		if ( $default > 0 ) {
			WooBridge::assert_product( $default );
		}
		foreach ( (array) ( $p['link_level'] ?? array() ) as $id => $product ) {
			WooLinks::set( WooLinks::LEVEL, (int) $id, (int) $product );
		}
		foreach ( (array) ( $p['link_activity'] ?? array() ) as $id => $product ) {
			WooLinks::set( WooLinks::ACTIVITY, (int) $id, (int) $product );
		}
		$provider = (string) Settings::get( 'payment_provider' );
		if ( $on ) {
			$provider = PaymentConfig::WOOCOMMERCE;
		} elseif ( PaymentConfig::WOOCOMMERCE === $provider ) {
			$provider = PaymentConfig::NONE;
		}
		Settings::update( array( 'payment_provider' => $provider, 'woo_default_product' => $default ) );
		return array( Ui::url( 'asem-tech' ), $on ? 'WooCommerce attivo: i pagamenti passano dal negozio.' : 'Impostazioni di WooCommerce salvate.' );
	}

	public static function save_app( array $p ): array {
		$push = ! empty( $p['push_enabled'] );
		$pwa  = ! empty( $p['pwa_enabled'] );
		if ( $push && ! \AssociazioneSemplice\WebPush::supported() ) {
			throw new \InvalidArgumentException( 'Le notifiche non si possono attivare: sul server manca l\'estensione openssl di PHP. Chiedi a chi gestisce il sito di attivarla.' );
		}
		$vals = array( 'pwa_enabled' => $pwa ? 1 : 0, 'push_enabled' => ( $push && $pwa ) ? 1 : 0, 'pwa_name' => (string) ( $p['pwa_name'] ?? '' ), 'pwa_short_name' => (string) ( $p['pwa_short_name'] ?? '' ) );
		if ( ! empty( $p['pwa_icon_remove'] ) ) {
			$vals['pwa_icon_id'] = 0;
		}
		if ( ! empty( $_FILES['pwa_icon']['tmp_name'] ) && UPLOAD_ERR_OK === (int) $_FILES['pwa_icon']['error'] ) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- valore verificato e ripulito da chi lo usa
			$vals['pwa_icon_id'] = self::upload_icon( $_FILES['pwa_icon'] ); // phpcs:ignore WordPress.Security
		}
		Settings::update( $vals );
		if ( $pwa ) {
			\AssociazioneSemplice\Push::vapid(); // crea le chiavi del sito se non ci sono
		}
		return array( Ui::url( 'asem-app' ), $pwa ? 'App e notifiche salvate.' : 'App spenta.' );
	}

	/** Icona dell'app: PNG quadrato di almeno 192 pixel (meglio 512). @return int id dell'immagine nella libreria media */
	public static function upload_icon( array $file ): int {
		if ( ! is_uploaded_file( (string) $file['tmp_name'] ) || (int) $file['size'] > 2 * 1048576 ) {
			throw new \InvalidArgumentException( 'Caricamento dell\'icona non riuscito (PNG, massimo 2 MB).' );
		}
		$info = @getimagesize( (string) $file['tmp_name'] );
		if ( ! $info || IMAGETYPE_PNG !== $info[2] || $info[0] !== $info[1] || $info[0] < 192 ) {
			throw new \InvalidArgumentException( 'L\'icona deve essere un\'immagine PNG quadrata di almeno 192 pixel (meglio 512×512).' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$up = wp_handle_upload( $file, array( 'test_form' => false, 'mimes' => array( 'png' => 'image/png' ) ) );
		if ( ! empty( $up['error'] ) ) {
			throw new \InvalidArgumentException( 'Caricamento dell\'icona non riuscito: ' . $up['error'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno, mostrato solo dopo esc_html
		}
		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'Icona dell\'app', 'post_status' => 'inherit' ), $up['file'] );
		if ( ! $id || is_wp_error( $id ) ) {
			throw new \InvalidArgumentException( 'L\'icona non è stata salvata: riprova.' );
		}
		wp_update_attachment_metadata( (int) $id, wp_generate_attachment_metadata( (int) $id, $up['file'] ) );
		return (int) $id;
	}

	public static function push_test( array $p ): array {
		if ( ! \AssociazioneSemplice\Push::enabled() ) {
			throw new \InvalidArgumentException( 'Le notifiche non sono attive: accendile e salva.' );
		}
		$n = \AssociazioneSemplice\Push::notify_users( array( get_current_user_id() ), 'Prova delle notifiche', 'Se leggi questo messaggio le notifiche funzionano.', \AssociazioneSemplice\Gatekeeper::area_url() );
		return array( Ui::url( 'asem-app' ), $n > 0 ? 'Notifica di prova inviata a ' . $n . ( 1 === $n ? ' dispositivo.' : ' dispositivi.' ) : 'Nessun dispositivo collegato al tuo utente: apri l\'area soci dal telefono e attiva le notifiche.' );
	}

	public static function push_reset( array $p ): array {
		\AssociazioneSemplice\Push::reset_keys();
		return array( Ui::url( 'asem-app' ), 'Chiavi rigenerate: i soci devono riattivare le notifiche sul telefono.' );
	}

}
