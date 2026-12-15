<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Avvio di Associazione Semplice Pro: dichiara al plugin base le funzioni che porta e si aggancia ai suoi punti di estensione (filtri e azioni `asem_*`).
 * Qui stanno anche la licenza (chiave, livelli, avvisi, aggiornamenti diretti) e il modo in cui il livello della licenza limita le funzioni.
 * Il plugin base non conosce né i nomi né le regole di queste funzioni.
 */
final class ProBoot {

	/** Funzione => file (dentro includes/) che la contiene. */
	const FEATURES = array(
		'vat'        => 'Admin/VatFields.php',     // IVA: campi nei moduli e impostazioni fiscali
		'levels'     => 'Admin/LevelsEditor.php',  // più livelli di socio, ognuno con la sua quota
		'payments'   => 'PaymentService.php',      // pagamenti online
		'funds'      => 'Admin/AccountsPage.php',  // conti multipli, giroconti, fondi e cassa per più persone
		'reports'    => 'Admin/ReportsPage.php',   // report di gestione (saldi, attività)
		'fiscal'     => 'Statement.php',           // contabilità e rendiconto per il commercialista (gli anni fiscali sono nel gratuito)
		'watch'      => 'BalanceWatch.php',        // Pro Fiscale: controllo di bilancio, avvisi, istantanee mensili, spese attribuite ai fondi, inizio dell'anno fiscale
		'fivepm'     => 'FivePerMille.php',        // 5 per mille
		'insurance'  => 'Insurance.php',           // assicurazioni e presenze
		'broadcasts' => 'Broadcasts.php',          // comunicazioni di massa
		'pwa'        => 'Pwa.php',                 // app installabile e notifiche
		'wallet'     => 'Wallet.php',              // tessera in Apple e Google Wallet
		'receipts'   => 'Receipts.php',            // ricevute PDF
		'door_sales' => 'DoorSales.php',           // incasso sul posto
		'resources'  => 'Resources.php',           // risorse prenotabili: campi, sale, posti auto, armadietti, posti barca
		'credits'    => 'Credits.php',             // crediti prepagati: acquisto, spesa nelle attività e nelle risorse, addebito dal vivo con QR
		'texts'      => 'TextsEngine.php',         // personalizzazione dei testi, lingue, tipo di ente e termini
		'medical'      => 'Certificates.php',      // certificato medico sportivo: scadenze, attività che lo richiedono, promemoria
		'affiliations' => 'Affiliations.php',      // affiliazioni agli enti (CONI/RAS, UISP, CSEN, ACSI, AICS) e tesseramento dei soci
		'budget'       => 'Budget.php',            // bilancio preventivo e confronto con il consuntivo della prima nota
		'refunds'      => 'Refunds.php',           // rimborsi ai volontari: richiesta, approvazione, pagamento e prima nota
		'assemblies'   => 'Assemblies.php',        // assemblee dei soci: convocazione, presenze, deleghe, numero legale e verbale
		'sms'          => 'Sms.php',               // SMS ai soci: comunicazioni, promemoria facoltativi, registro e nuovi tentativi
		'newsletter'   => 'Newsletter.php',        // newsletter: sincronizzazione dei soci con Brevo, Mailchimp e MailPoet, solo con il consenso
		'attestati'    => 'Attestati.php',         // attestati di partecipazione a corsi ed eventi, dal registro presenze, con le firme
	);

	/** Pagine di amministrazione di ogni funzione: se la funzione non c'è, spariscono dal menu e dalle schede. */
	const PAGES = array(
		'payments'   => array( 'asem-payments' ),
		'funds'      => array( 'asem-accounts', 'asem-transfer', 'asem-group' ),
		'receipts'   => array( 'asem-receipt-replace', 'asem-receipt-check' ),
		'reports'    => array( 'asem-reports' ),
		'fiscal'     => array( 'asem-double-entry', 'asem-accounting', 'asem-statement', 'asem-acct', 'asem-transparency', 'asem-mission' ), // Opzioni contabili (cassa o competenza): scelta fiscale, Pro Fiscale (4/12/2026)
		'watch'      => array( 'asem-watch' ),
		'fivepm'     => array( 'asem-fivepm' ),
		'vat'        => array( 'asem-l398', 'asem-vat-registers' ),
		'insurance'  => array( 'asem-volunteers', 'asem-attendance' ),
		'broadcasts' => array( 'asem-messages' ),
		'pwa'        => array( 'asem-app' ),
		'texts'      => array( 'asem-texts' ),
		'resources'  => array( 'asem-resources', 'asem-resource', 'asem-res-report' ),
		'credits'    => array( 'asem-credits' ),
		'medical'      => array( 'asem-medical' ),
		'affiliations' => array( 'asem-affiliations', 'asem-sport-flat', 'asem-sport-work' ),
		'budget'       => array( 'asem-budget' ),
		'refunds'      => array( 'asem-refunds' ),
		'assemblies'   => array( 'asem-assemblies' ),
		'attestati'    => array( 'asem-attestati' ),
	);

	/** Azioni di amministrazione di ogni funzione: senza la funzione si bloccano. */
	const ACTIONS = array(
		'payments'   => array( 'asem_save_payment_settings', 'asem_test_gateway', 'asem_import_woo_payments','asem_satispay_connect', 'asem_check_payments', 'asem_payment_reviewed', 'asem_payment_refunded', 'asem_payment_refund' ),
		'watch'      => array( 'asem_expense_fund_attach', 'asem_expense_fund_undo', 'asem_watch_snapshot', 'asem_watch_csv', 'asem_discrepancy_approve', 'asem_discrepancy_revoke' ),
		'funds'      => array( 'asem_save_group_cash', 'asem_save_transfer', 'asem_add_account', 'asem_update_account', 'asem_close_account', 'asem_reopen_account', 'asem_fund_create', 'asem_fund_deposit', 'asem_fund_release', 'asem_fund_settle', 'asem_fund_bring_to_zero' ),
		'receipts'   => array( 'asem_receipt_email', 'asem_receipt_replace', 'asem_receipt_pdf_complete', 'asem_receipt_pdf_regen', 'asem_receipt_nodata_fix', 'asem_receipt_verify' ),
		'door_sales' => array( 'asem_walk_in' ),
		'broadcasts' => array( 'asem_broadcast_send', 'asem_broadcast_test', 'asem_broadcast_retry', 'asem_broadcast_clean', 'asem_save_broadcast_keep' ),
		'wallet'     => array( 'asem_save_wallet_apple', 'asem_save_wallet_google', 'asem_wallet_clear' ),
		'medical'      => array( 'asem_cert_add', 'asem_cert_delete', 'asem_cert_keep', 'asem_save_cert_settings' ),
		'affiliations' => array( 'asem_aff_save', 'asem_aff_delete', 'asem_card_add', 'asem_card_update', 'asem_card_delete', 'asem_card_bulk', 'asem_save_aff_settings' ),
		'budget'       => array( 'asem_budget_save', 'asem_budget_lines', 'asem_budget_copy', 'asem_budget_approve', 'asem_budget_reopen', 'asem_budget_delete' ),
		'refunds'      => array( 'asem_refund_request', 'asem_refund_approve', 'asem_refund_reject', 'asem_refund_cancel', 'asem_refund_pay', 'asem_save_refund_settings', 'asem_front_refund', 'asem_front_refund_cancel' ),
		'assemblies'   => array( 'asem_assembly_save', 'asem_assembly_delete', 'asem_assembly_convene', 'asem_assembly_hold', 'asem_assembly_cancel', 'asem_assembly_draft', 'asem_assembly_attendance', 'asem_assembly_proxy_add', 'asem_assembly_proxy_revoke', 'asem_assembly_minutes', 'asem_front_proxy', 'asem_front_proxy_revoke' ),
		'sms'          => array( 'asem_save_sms', 'asem_test_sms', 'asem_sms_retry' ),
		'newsletter'   => array( 'asem_save_newsletter', 'asem_newsletter_lists', 'asem_test_newsletter', 'asem_newsletter_sync' ),
		'attestati'    => array( 'asem_signature_preview', 'asem_signature_save', 'asem_signature_delete', 'asem_attestato_pdf', 'asem_attestato_email', 'asem_attestati_send' ),
		'texts'      => array( 'asem_save_terms', 'asem_save_texts', 'asem_import_texts', 'asem_reset_texts', 'asem_add_text', 'asem_save_language', 'asem_import_language', 'asem_delete_language' ),
	);

	/** Funzioni fiscali: solo con il piano più completo (IVA, 5 per mille, anni solari e rendiconto; più avanti la fatturazione elettronica). */
	const FISCAL = array( 'vat', 'fivepm', 'fiscal', 'watch' );

	/** Funzioni di contabilità: conti e fondi, report, ricevute. Mancano nel piano senza contabilità; ci sono nel piano completo e nel livello intermedio. */
	const ACCOUNTING = array( 'funds', 'reports', 'receipts', 'budget' );

	/**
	 * Versione dello schema delle tabelle del Pro (la storia dei cambi è accanto a {@see ProSchema::VERSION}, che vale questa).
	 * Sta qui perché si confronta a ogni richiesta: ProSchema, grande, si carica solo quando c'è da aggiornare.
	 */
	const SCHEMA_VERSION = '24';

	/** Opzione con la versione salvata dello schema del Pro (la stessa di {@see ProSchema::VERSION_OPTION}). */
	const SCHEMA_OPTION = 'asem_pro_db_version';

	/** Opzione dello stato del recupero dei PDF delle ricevute (la stessa di {@see ReceiptFiles::FLAG}): «done» = finito. */
	const RECEIPT_BACKFILL_OPTION = 'asem_receipt_pdfs_backfill';

	/** @var bool */
	private static $done = false;

	/** Richiesta della parte di gestione (bacheca, admin-post, admin-ajax), di WP-Cron o di WP-CLI: sul sito pubblico è falso. */
	public static function backend(): bool {
		return is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/** Lo schema del Pro è pronto? (versione salvata = versione del codice; senza caricare ProSchema). */
	public static function schema_ready(): bool {
		return self::SCHEMA_VERSION === (string) get_option( self::SCHEMA_OPTION, '' );
	}

	/** Filtro `asem_extension_schema_ready`: il gratuito rifiuta le scritture finché lo schema del Pro è a metà. @param mixed $ready */
	public static function filter_schema_ready( $ready ): bool {
		return $ready && self::schema_ready();
	}

	/** Se lo schema del Pro è cambiato (o è la prima volta) ricrea le tabelle mancanti; altrimenti ProSchema nemmeno si carica. */
	public static function maybe_upgrade_schema(): void {
		if ( self::SCHEMA_VERSION !== (string) get_option( self::SCHEMA_OPTION, '' ) ) {
			ProSchema::maybe_upgrade();
		}
	}

	/**
	 * PDF definitivi delle ricevute: gli hook si registrano con il nome della classe, che si carica solo quando servono.
	 * Il recupero dei PDF delle ricevute già emesse parte solo finché non è finito (opzione caricata con le altre: nessuna domanda in più).
	 */
	private static function receipt_files(): void {
		add_action( 'asem_year_closed', array( ReceiptFiles::class, 'on_year_closed' ) );
		add_action(
			'plugins_loaded',
			function () {
				if ( 'done' !== get_option( self::RECEIPT_BACKFILL_OPTION ) && Edition::has( 'receipts' ) ) {
					ReceiptFiles::maybe_backfill();
				}
			},
			20 // dopo l'aggiornamento dello schema (priorità 12)
		);
		add_action( 'asem_receipt_pdfs_batch', array( ReceiptFiles::class, 'cron_batch' ), 10, 2 );
		add_filter( 'asem_year_archive_files', array( ReceiptFiles::class, 'year_archive_files' ), 10, 2 ); // rendiconto e ricevute nella copia completa dell'anno
		add_filter( 'asem_file_sources', array( ReceiptFiles::class, 'file_sources' ) ); // i PDF si cifrano come gli altri file riservati
		add_filter( 'asem_backup_documents', array( ReceiptFiles::class, 'backup_documents' ) );
		add_filter( 'asem_backup_restore_documents', array( ReceiptFiles::class, 'restore_documents' ), 10, 4 );
		add_action( 'asem_reset_private_files', array( ReceiptFiles::class, 'delete_all' ) );
	}

	/**
	 * Vanno aggiunti i gestori delle azioni (bacheca e moduli del sito)? Lo decide il gratuito (solo admin-post.php e admin-ajax.php con un'azione
	 * asem_…, sempre in WP-CLI); con un gratuito di una versione precedente, che non lo sa dire, sempre come prima.
	 */
	public static function handlers_needed( string $prefix = 'asem_' ): bool {
		return ! method_exists( Plugin::class, 'action_handlers_needed' ) || Plugin::action_handlers_needed( $prefix );
	}

	/** Si chiama una volta, dopo `Edition::add_dir()`, prima che Associazione Semplice si avvii. */
	public static function init(): void {
		if ( self::$done ) {
			return;
		}
		self::$done = true;
		Edition::register( self::FEATURES, self::PAGES, self::ACTIONS );

		// Come la licenza limita le funzioni.
		add_filter( 'asem_schema_tables', array( ProSchema::class, 'tables' ), 10, 3 ); // tabelle delle funzioni aggiuntive
		add_filter( 'asem_extension_schema_ready', array( __CLASS__, 'filter_schema_ready' ) ); // con lo schema del Pro a metà le scritture aspettano, come per quello del gratuito
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade_schema' ), 12 ); // dopo l'aggiornamento dello schema del gratuito (priorità 10)
		ProData::register(); // esportazione, anonimizzazione ed eliminazioni
		CourseCoins::register(); // mensilità dei corsi pagate nella moneta interna
		ProSettings::register();
		LevelVoting::register(); // diritto di voto per livello di socio
		ProBlockC::register(); // certificati medici e affiliazioni agli enti
		ProBlockD::register(); // assemblee, bilancio preventivo e rimborsi ai volontari
		add_filter( 'asem_file_sources', array( Certificates::class, 'file_source' ) ); // file e campi dei certificati medici: si cifrano per primi
		add_filter( 'asem_file_sources', array( Refunds::class, 'file_source' ) ); // giustificativi dei rimborsi
		add_filter( 'asem_file_sources', array( Signatures::class, 'file_source' ) ); // firme per gli attestati: dato personale, sempre cifrate
		add_filter(
			'asem_file_license_code', // il codice di licenza è anche la frase che riapre i documenti cifrati
			function ( $code ) {
				$key = License::key();
				return '' !== $key ? $key : $code;
			}
		);
		ProWatch::register(); // controllo di bilancio, spese attribuite ai fondi e inizio dell'anno fiscale (Pro Fiscale)
		ProBlockE::register(); // SMS, newsletter, Satispay e Klarna
		DocsPro::register();
		StatementSnapshot::register(); // rendiconto fotografato alla chiusura di un anno fiscale e PDF emesso
		self::receipt_files(); // PDF definitivi delle ricevute: file nella cartella privata, copia di sicurezza, lotti alla chiusura dell'anno
		add_action( 'asem_backup_page_after', array( Admin\ReceiptCheckPage::class, 'backup_card' ), 20 ); // verifica delle impronte, nelle pagine Copia di sicurezza…
		add_action( 'asem_year_closing', array( DoubleEntry::class, 'on_closing' ), 20 ); // partita doppia: fotografia dell'anno che si chiude
		add_action( 'asem_members_suspended_expired', array( DoubleEntryBook::class, 'on_suspended' ) ); // partita doppia: la quota da incassare di chi non ha rinnovato diventa una perdita
		add_action( 'asem_years_page_after', array( Admin\ReceiptCheckPage::class, 'years_card' ), 25 ); // … e Anni fiscali
		add_filter( 'asem_ceded_payer_ok', array( Receipts::class, 'ceded_payer_ok' ), 10, 3 ); // posti ceduti prima della 1.5.0: una ricevuta uscita con un altro nome non si sposta da sola
		add_action( // l'annullo di un incasso annulla subito la ricevuta emessa (Receipts::register() parte solo sulle richieste di scarico, non su quelle di annullo)
			'asem_tx_voided',
			function ( $tx_id, $reason = '' ) {
				Receipts::on_void( (int) $tx_id, (string) $reason ); // senza ricevute emesse non fa nulla
			},
			10,
			2
		);
		add_action( 'asem_tx_voided', array( Refunds::class, 'on_tx_voided' ), 15, 1 ); // uscita di un rimborso pagato annullata: il rimborso torna «Approvato, da pagare» (come nel gestionale)
		add_filter( 'asem_competence_adjust', array( Refunds::class, 'competence_adjust' ), 10, 3 ); // rimborsi spese approvati: uscita dell'anno della spesa nel rendiconto per competenza (4/12/2026)
		add_action( 'asem_tx_voided', array( PaymentService::class, 'on_tx_voided' ), 20, 2 ); // incasso online annullato: il pagamento si segna «da controllare» (da rimborsare?), senza rimborsare nulla
		add_filter( 'asem_settings_defaults', array( ProSettings::class, 'defaults' ) );
		add_filter( 'asem_settings_clean', array( ProSettings::class, 'clean' ), 10, 2 );
		if ( self::backend() ) {
			Admin\ProMenu::register(); // pagine, schede e permessi dell'amministrazione: sul sito pubblico non servono e non si caricano
		}
		Frontend\ProViews::register(); // sezioni e viste del sito
		Frontend\AttestatiFront::register(); // area soci degli attestati: scarico del PDF e «La mia firma»
		add_filter( 'asem_long_jobs', array( AttestatiMail::class, 'long_jobs' ) ); // «Manda a tutti» gli attestati, a tappe (anche dal cron, se la pagina si chiude)
		if ( self::handlers_needed( 'asem_front_' ) ) {
			Frontend\ProActions::register(); // azioni dei moduli del sito: si aggiungono solo quando admin-post.php ne chiede una
		}
		Frontend\DonationPage::register(); // donazioni dal pagamento del sito, aperte anche a chi non è socio
		add_filter( 'asem_features_suspended', array( __CLASS__, 'suspended' ) );
		add_filter( 'asem_feature_available', array( __CLASS__, 'available' ), 10, 2 );
		add_filter( 'asem_feature_unavailable_message', array( __CLASS__, 'message' ), 10, 2 );
		add_filter( 'asem_feature_unavailable_html', array( __CLASS__, 'html' ) );

		// Impostazioni, limiti e sezione «Licenza» nelle impostazioni.
		add_filter( 'asem_settings_defaults', array( __CLASS__, 'settings_defaults' ) );
		add_filter( 'asem_settings_clean', array( __CLASS__, 'settings_clean' ) );
		add_filter( 'asem_secret_keys', array( __CLASS__, 'secret_keys' ) ); // la chiave di licenza si tiene cifrata, come le chiavi dei pagamenti
		add_action( 'admin_init', array( License::class, 'encrypt_legacy_key' ) ); // chiave salvata in chiaro da una versione precedente: si cifra alla prima visita
		add_filter( 'asem_limits_defs', array( __CLASS__, 'limits' ) );
		add_filter( 'asem_portal_license_key', array( License::class, 'key' ) ); // l'aggiornatore (nel gratuito) manda la chiave solo per il Pro
		add_filter( 'asem_portal_is_local', function () { return LicenseClient::is_local(); } );
		add_filter( 'asem_portal_domain', function () { return LicenseClient::normalize_domain( home_url() ); } );
		add_action( 'asem_settings_page_end', array( Admin\LicensePanel::class, 'render' ) );

		// Azioni di amministrazione della licenza.
		if ( is_admin() && self::handlers_needed() ) { // le azioni passano da admin-post.php e admin-ajax.php (anche quelle dell'area soci): sulle pagine pubbliche, sulle pagine della bacheca e per il battito non servono e le loro classi non si caricano
			add_action( 'plugins_loaded', array( __CLASS__, 'handlers' ), 6 );
		}

		// Avvisi, aggiornamenti diretti e lavori periodici.
		add_action( 'plugins_loaded', array( __CLASS__, 'late' ), 11 );
		if ( self::free_runs_jobs() ) {
			add_filter( 'asem_scheduled_jobs', array( __CLASS__, 'jobs' ) ); // i lavori periodici del Pro girano con quelli del gratuito
		}
		add_action( 'asem_license_check', array( License::class, 'cron' ) );
		add_action( 'asem_update_check', array( UpdateCheck::class, 'cron' ) );
		add_action( 'asem_license_resync', array( License::class, 'resync' ) );
	}

	public static function handlers(): void {
		Admin\Actions::add_handler( 'asem_save_license', array( __CLASS__, 'save_license' ) );
		Admin\Actions::add_handler( 'asem_license_check', array( __CLASS__, 'license_check' ) );
		Admin\ProActions::register();
		Admin\BlockCActions::register();
		Admin\SignatureActions::register(); // firma per gli attestati: anteprima, conferma, cancellazione
		Admin\AttestatiPage::register(); // pannello degli attestati: scarico, invio per email, invio a tutti
		Admin\BlockDProActions::register();
		Admin\BlockEActions::register();
		Admin\WatchActions::register();
	}

	/** Dopo l'avvio di Associazione Semplice: avvisi, aggiornatore, lavori periodici. */
	public static function late(): void {
		add_action( 'admin_notices', array( Admin\LicenseNotice::class, 'print_notice' ) ); // avvisi in bacheca: le classi si caricano solo lì
		add_action( 'admin_notices', array( Admin\UpdateNotice::class, 'print_notice' ) );
		if ( Edition::has( 'pwa' ) && Settings::get( 'pwa_enabled' ) ) {
			Pwa::register(); // app installabile e notifiche
		}
		if ( Edition::installed( 'payments' ) && class_exists( 'WooCommerce', false ) ) {
			add_action( 'plugins_loaded', array( WooBridge::class, 'register' ), 20 ); // compatibilità con WooCommerce
		}
		License::maybe_resync();
		if ( ! self::free_runs_jobs() ) { // gratuito di una versione precedente: ogni lavoro ha il suo evento, come prima
			ProBlockE::schedule();
			if ( ! wp_next_scheduled( 'asem_license_check' ) ) {
				wp_schedule_event( time() + 1800, 'daily', 'asem_license_check' );
			}
			if ( ! wp_next_scheduled( 'asem_update_check' ) ) {
				wp_schedule_event( time() + 2400, 'hourly', 'asem_update_check' );
			}
		}
	}

	/** Il gratuito esegue i lavori periodici in fila dentro due soli eventi (Jobs)? Allora i lavori del Pro entrano nel suo elenco. */
	public static function free_runs_jobs(): bool {
		return defined( Plugin::class . '::JOBS_HOURLY' );
	}

	/**
	 * Lavori periodici del Pro nel giro dei lavori del gratuito (filtro `asem_scheduled_jobs`): licenza, versioni, SMS e newsletter.
	 * I gestori restano quelli registrati qui e in ProBlockE (stessi nomi delle azioni).
	 */
	public static function jobs( array $jobs ): array {
		return $jobs + array(
			'asem_license_check'   => array( 'daily', 1800, 'License', 'cron', '' ),
			'asem_update_check'    => array( 'hourly', 2400, 'UpdateCheck', 'cron', '' ),
			ProBlockE::SMS_JOB     => array( 'hourly', 900, 'Sms', 'job', 'sms' ),
			'asem_newsletter_sync' => array( 'daily', 3000, 'Newsletter', 'job', 'newsletter' ),
		);
	}

	/** Alla disattivazione si tolgono i lavori periodici. */
	public static function deactivate(): void {
		ProBlockE::unschedule();
		License::forget();
		foreach ( array( 'asem_license_check', 'asem_update_check', 'asem_license_resync', 'asem_watch_month_end' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	// ---------- Licenza e funzioni ----------

	/** Con la licenza non in regola le funzioni aggiunte sono sospese. */
	public static function suspended( $value ) {
		return $value || License::degraded();
	}

	/** Il livello della licenza esclude questa funzione? (piano completo: nessuna esclusione; intermedio: le fiscali; senza contabilità: fiscali e contabilità; gratuita: tutte.) */
	public static function plan_blocks( string $feature ): bool {
		switch ( License::plan() ) {
			case License::PLAN_FREE:
				return true;
			case License::PLAN_LITE:
				return in_array( $feature, self::FISCAL, true ) || in_array( $feature, self::ACCOUNTING, true );
			case License::PLAN_ACCOUNTING:
				return in_array( $feature, self::FISCAL, true );
		}
		return false;
	}

	public static function available( $ok, $feature ) {
		return $ok && ! License::degraded() && ! self::plan_blocks( (string) $feature );
	}

	/** Perché una funzione non è disponibile, a seconda della licenza. */
	public static function message( $default, $feature ) {
		$feature = (string) $feature;
		if ( '' !== $feature && Edition::installed( $feature ) && ! License::degraded() && self::plan_blocks( $feature ) ) {
			switch ( License::plan() ) {
				case License::PLAN_FREE:
					return LicensePolicy::STATUS_NOKEY === License::state()['status']
						? 'Questa funzione fa parte di Associazione Semplice Pro: inserisci la chiave di licenza in Impostazioni → Licenza per usarla.'
						: 'Questa funzione è compresa nei piani a pagamento di Associazione Semplice. Ora stai usando la licenza gratuita.';
				case License::PLAN_LITE:
					return 'Questa funzione è compresa in un piano più completo di Associazione Semplice. Il tuo piano è «' . License::plan_label( License::PLAN_LITE ) . '», senza la parte contabile.';
			}
			return 'Questa funzione non è compresa nella tua licenza di Associazione Semplice Pro.';
		}
		if ( License::degraded() ) {
			return 'La licenza di Associazione Semplice Pro non è in regola: questa funzione è sospesa. Quando la licenza torna in regola, la funzione si riattiva da sola; intanto il resto funziona e i dati sono al sicuro.';
		}
		return $default;
	}

	/** Con la licenza scaduta, il collegamento per regolarizzarla al posto di quello che presenta il Pro. */
	public static function html( $html ) {
		if ( ! License::degraded() ) {
			return $html;
		}
		$out = '<p>' . esc_html( Edition::missing_message() ) . '</p>';
		$url = License::payment_url();
		return $out . ( $url
			? '<p><a class="button button-primary" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Regolarizza la licenza</a></p>'
			: '<p>Scrivi ad Associazione Semplice dall\'area riservata di associazionesemplice.it per regolarizzare la licenza, poi inseriscila in Impostazioni → Licenza.</p>' );
	}

	// ---------- Impostazioni e limiti ----------

	public static function settings_defaults( $d ) {
		$d['license_key'] = ''; // chiave di licenza
		$d['fiscal_rules'] = array(); // regole fiscali cambiate dall'ente (FiscalRules): vuoto = valori di legge
		$d['double_entry_on'] = 0; // partita doppia (DoubleEntry): spenta di partenza, da far controllare
		$d['vat_registers_on'] = 0; // registri IVA (VatRegisters): spenti di partenza
		$d['mission_report_on'] = 0; // relazione di missione (MissionReport): spenta di partenza
		$d['l398_on']         = 0;       // prospetto L. 398 (Regime398): spento di partenza
		$d['l398_since']      = '';      // data dell'opzione per il regime; vuoto = non in 398
		$d['l398_categories'] = array(); // voce d'entrata => tipo di provento
		$d['l398_paid']       = array(); // anno => trimestre => giorno del versamento
		$d['l398_dismissed']  = array(); // anni in cui l'avviso del primo livello è chiuso
		$d['sport_work_on'] = 0; // lavoro sportivo (SportWork): spento di partenza, da far controllare
		$d['sport_flat_on'] = 0; // registro dei rimborsi forfettari ai volontari sportivi (SportFlatRefunds): spento di partenza
		$d['transparency_on']         = 0;       // trasparenza dei contributi pubblici (Transparency): spenta di partenza
		$d['transparency_categories'] = array(); // voci d'entrata dei contributi pubblici
		$d['transparency_published']  = array(); // anno => giorno della pubblicazione
		$d['ai_on']        = 0;  // domande sui dati con l'AI (AiQuestions): spente di partenza
		$d['ai_provider']  = 'anthropic';
		$d['ai_model']     = '';
		$d['ai_key']       = ''; // chiave dell'ente presso il fornitore di AI (cifrata)
		return $d;
	}

	public static function settings_clean( $clean ) {
		$key = trim( (string) ( $clean['license_key'] ?? '' ) );
		$clean['license_key'] = Secrets::is_encrypted( $key ) ? $key : mb_substr( $key, 0, 120 ); // il valore cifrato non si accorcia: non si aprirebbe più
		$clean['fiscal_rules'] = FiscalRules::sanitize( $clean['fiscal_rules'] ?? array() );
		$clean['double_entry_on'] = empty( $clean['double_entry_on'] ) ? 0 : 1;
		$clean['vat_registers_on'] = empty( $clean['vat_registers_on'] ) ? 0 : 1;
		$clean['mission_report_on'] = empty( $clean['mission_report_on'] ) ? 0 : 1;
		$clean['l398_on']    = empty( $clean['l398_on'] ) ? 0 : 1;
		$clean['l398_since'] = LoanRules::is_date( (string) ( $clean['l398_since'] ?? '' ) ) ? (string) $clean['l398_since'] : '';
		$l3_map              = array();
		foreach ( (array) ( $clean['l398_categories'] ?? array() ) as $l3_id => $l3_k ) {
			if ( (int) $l3_id > 0 && in_array( (string) $l3_k, array( Regime398::GENERAL, Regime398::SPONSORSHIP, Regime398::BROADCAST ), true ) ) {
				$l3_map[ (int) $l3_id ] = (string) $l3_k;
			}
		}
		$clean['l398_categories'] = $l3_map;
		$l3_paid                  = array();
		foreach ( (array) ( $clean['l398_paid'] ?? array() ) as $l3_y => $l3_qs ) {
			foreach ( (array) $l3_qs as $l3_q => $l3_d ) {
				if ( (int) $l3_y >= 2000 && (int) $l3_q >= 1 && (int) $l3_q <= 4 && LoanRules::is_date( (string) $l3_d ) ) {
					$l3_paid[ (int) $l3_y ][ (int) $l3_q ] = (string) $l3_d;
				}
			}
		}
		$clean['l398_paid']      = $l3_paid;
		$clean['l398_dismissed'] = array_values( array_filter( array_map( 'intval', (array) ( $clean['l398_dismissed'] ?? array() ) ) ) );
		$clean['sport_work_on'] = empty( $clean['sport_work_on'] ) ? 0 : 1;
		$clean['sport_flat_on'] = empty( $clean['sport_flat_on'] ) ? 0 : 1;
		$clean['transparency_on']         = empty( $clean['transparency_on'] ) ? 0 : 1;
		$clean['transparency_categories'] = array_values( array_filter( array_map( 'intval', (array) ( $clean['transparency_categories'] ?? array() ) ) ) );
		$tp_pub                           = array();
		foreach ( (array) ( $clean['transparency_published'] ?? array() ) as $tp_y => $tp_d ) {
			if ( (int) $tp_y >= 2000 && LoanRules::is_date( (string) $tp_d ) ) {
				$tp_pub[ (int) $tp_y ] = (string) $tp_d;
			}
		}
		$clean['transparency_published'] = $tp_pub;
		$clean['ai_on']        = empty( $clean['ai_on'] ) ? 0 : 1;
		$clean['ai_provider']  = isset( AiQuestions::PROVIDERS[ (string) ( $clean['ai_provider'] ?? '' ) ] ) ? (string) $clean['ai_provider'] : 'anthropic';
		$clean['ai_model']     = mb_substr( preg_replace( '/[^A-Za-z0-9._:-]/', '', (string) ( $clean['ai_model'] ?? '' ) ), 0, 80 );
		return $clean;
	}

	public static function secret_keys( $keys ) {
		$keys   = (array) $keys;
		$keys[] = 'license_key';
		$keys[] = 'ai_key';
		return $keys;
	}

	/** Limiti della licenza e degli aggiornamenti (stessa forma di quelli di Associazione Semplice). */
	public static function limits( $d ) {
		$add = function ( string $key, string $group, string $label, string $unit, int $default, int $min, int $max, string $what, string $raise, string $lower ) use ( &$d ) {
			$d[ $key ] = array( 'group' => $group, 'label' => $label, 'unit' => $unit, 'default' => $default, 'min' => $min, 'max' => $max, 'what' => $what, 'raise' => $raise, 'lower' => $lower );
		};
		$add(
			'update_notice', 'comunicazioni', 'Avviso «ci sono aggiornamenti» di Associazione Semplice', 'flag', 1, 0, 1,
			'Con una chiave di licenza inserita (anche la gratuita), il plugin chiede al portale di Associazione Semplice qual è l\'ultima versione e mostra un avviso chiudibile alla segreteria e agli amministratori quando ne esiste una più recente. Non invia la chiave né dati del sito.',
			'Il sito fa una richiesta al portale di tanto in tanto (solo per leggere l\'ultima versione, senza inviare dati) e mostra l\'avviso: rischi trascurabili.',
			'Se lo disattivi, il plugin non contatta più il portale per le versioni e non vedrai l\'avviso: dovrai controllare a mano nell\'area riservata, con il rischio di restare su versioni vecchie e senza correzioni di sicurezza.'
		);
		$add(
			'license_offline_days', 'accesso', 'Giorni senza un controllo riuscito della licenza prima di sospendere le funzioni Pro', 'giorni', 7, 1, 60,
			'La conferma della licenza vale circa due giorni; se il sito non riesce a rinnovarla (portale irraggiungibile, chiamate bloccate) si aspettano questi giorni in più prima di sospendere le funzioni Pro.',
			'Chi blocca le chiamate verso il portale tiene il piano più a lungo, anche se la licenza nel frattempo è scaduta o revocata. Alzalo se il tuo hosting ha spesso problemi di rete.',
			'Un problema di rete o del portale sospende le funzioni Pro (e l\'accesso dei soci) più in fretta.'
		);
		$add(
			'license_first_check_days', 'accesso', 'Giorni consentiti prima del primo controllo della licenza', 'giorni', 7, 1, 60,
			'Su un sito vero, finché il primo controllo della licenza non riesce, le funzioni sono tutte disponibili: questi sono i giorni di attesa prima di sospendere le funzioni Pro.',
			'Se i controlli automatici di WordPress sono disattivati le funzioni Pro restano disponibili senza licenza più a lungo.',
			'Se il primo controllo tarda (sito appena installato, controlli automatici di WordPress lenti) le funzioni Pro si sospendono prima del necessario.'
		);
		return $d;
	}

	// ---------- Azioni di amministrazione della licenza ----------

	public static function save_license( array $p ): array {
		$key = mb_substr( sanitize_text_field( $p['license_key'] ?? '' ), 0, 120 );
		License::forget(); // chiave nuova o tolta: si controlla subito, senza usare l'esito ricordato
		if ( '' !== $key ) {
			Settings::update( array( 'license_key' => $key ) );
			$note = 'Chiave salvata. ';
		} elseif ( ! empty( $p['clear_license_key'] ) ) {
			Settings::clear_secret( 'license_key' );
			$note = 'Chiave rimossa. ';
		} else {
			$note = 'Chiave invariata. '; // campo vuoto = si tiene quella che c'è
		}
		$r = License::sync( true );
		return array( Admin\Ui::url( 'asem-settings' ), $note . $r['message'] );
	}

	public static function license_check( array $p ): array {
		$r   = License::sync( true ); // «Controlla adesso»: controllo immediato, senza l'esito ricordato
		$msg = $r['message'];
		if ( \AssociazioneSemplice\UpdateCheck::enabled() ) {
			\AssociazioneSemplice\UpdateCheck::fetch(); // «Controlla adesso» salta anche l'attesa tra un controllo di versione e l'altro
			$msg .= ' ' . \AssociazioneSemplice\UpdateCheck::summary();
		}
		return array( Admin\Ui::url( 'asem-settings' ), $msg );
	}

}
