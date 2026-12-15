<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Tabelle delle funzioni aggiuntive. Le crea il Pro agganciandosi allo schema di Associazione Semplice (filtro `asem_schema_tables`);
 * le tabelle già esistenti non si toccano (dbDelta aggiunge solo ciò che manca).
 */
final class ProSchema {

	const VERSION_OPTION = 'asem_pro_db_version'; // uguale a ProBoot::SCHEMA_OPTION
	const VERSION        = '24'; // dalla 24 l'IVA delle singole spese (expense_vat); dalla 23 il lavoro sportivo (sport_contracts, sport_payments, sport_other_income); si cambia insieme a ProBoot::SCHEMA_VERSION (che si confronta a ogni richiesta senza caricare questa classe; una prova controlla che siano uguali); dalla 21 gli attestati di partecipazione (impostazioni per attività attestato_activities, firme cifrate signatures, registro attestati); dalla 20 il pagamento online tiene il rimborso in corso o non confermato (refund_pending_cents, refund_pending_at); dalla 19 i PDF delle ricevute portano la versione della cifratura (pdf_enc_ver, void_pdf_enc_ver); dalla 18 certificati medici e rimborsi hanno l'impronta del file e la versione della cifratura (file_sha256, enc_ver) e medico e nome del file stanno cifrati (colonne di testo lungo); dalla 17 il PDF della ricevuta si fissa in un file della cartella privata, con la sua impronta (pdf_*, void_pdf_*); dalla 16 il pagamento online conserva il rimborso fatto dal gateway (refunded_cents, refund_id, refunded_at); dalla 15 la ricevuta sostitutiva (replaces_id); dalla 14 il rendiconto chiuso è fotografato (statement_snapshot); dalla 13 la ricevuta emessa conserva i suoi dati (data, content_hash) e l'eventuale annullo (voided_*)

	/** Se lo schema del Pro è cambiato (o è la prima volta) ricrea le tabelle mancanti. */
	public static function maybe_upgrade(): void {
		if ( self::VERSION !== (string) get_option( self::VERSION_OPTION, '' ) ) {
			if ( ! Install::can_upgrade_here() ) { // una visita al sito non aspetta le tabelle: le sistema il cron o il primo amministratore
				Install::schedule_upgrade();
				return;
			}
			self::create();
		}
	}

	public static function create(): void {
		Install::create_tables();
		Install::ensure_indexes(); // anche le tabelle di questa estensione hanno i loro indici (solo se mancano)
		update_option( self::VERSION_OPTION, self::VERSION );
	}

	/**
	 * @param string[] $tables istruzioni CREATE TABLE già pronte
	 * @return string[]
	 */
	public static function tables( array $tables, string $p, string $c ): array {
		$tables[] = "CREATE TABLE {$p}insurance (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  company varchar(120) NOT NULL,
  policy_no varchar(80) DEFAULT NULL,
  valid_from date NOT NULL,
  valid_to date NOT NULL,
  notes varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}assoc_policies (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL,
  company varchar(120) NOT NULL,
  policy_no varchar(80) DEFAULT NULL,
  valid_from date NOT NULL,
  valid_to date NOT NULL,
  premium_cents bigint(20) DEFAULT NULL,
  coverage varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY kind (kind)
) $c;";

		$tables[] = "CREATE TABLE {$p}fivepm (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  year smallint(5) unsigned NOT NULL,
  amount_cents bigint(20) NOT NULL,
  choices int(11) NOT NULL DEFAULT 0,
  received_on date NOT NULL,
  reported_on date DEFAULT NULL,
  report_notes text,
  sent_on date DEFAULT NULL,
  published_on date DEFAULT NULL,
  published_url varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY year (year)
) $c;";

		$tables[] = "CREATE TABLE {$p}sport_contracts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL,
  role varchar(30) NOT NULL,
  role_detail varchar(120) NOT NULL DEFAULT '',
  starts_on date NOT NULL,
  ends_on date DEFAULT NULL,
  fee_note varchar(255) NOT NULL DEFAULT '',
  communicated_on date DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}sport_payments (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contract_id bigint(20) unsigned NOT NULL,
  person_id bigint(20) unsigned NOT NULL,
  paid_on date NOT NULL,
  gross_cents bigint(20) NOT NULL,
  notes varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY contract_id (contract_id),
  KEY person_paid (person_id,paid_on)
) $c;";

		$tables[] = "CREATE TABLE {$p}sport_other_income (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  year smallint(5) unsigned NOT NULL,
  other_cents bigint(20) NOT NULL DEFAULT 0,
  declared_on date NOT NULL,
  signed_on date NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY person_year (person_id,year)
) $c;";

		$tables[] = "CREATE TABLE {$p}expense_vat (
  tx_id bigint(20) unsigned NOT NULL,
  deductible_bp smallint(5) unsigned DEFAULT NULL,
  reverse_charge tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (tx_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}woo_links (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(12) NOT NULL,
  ref_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY kind_ref (kind,ref_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}push_subs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  endpoint text NOT NULL,
  endpoint_hash char(40) NOT NULL,
  p256dh varchar(140) NOT NULL,
  auth varchar(40) NOT NULL,
  ua varchar(190) DEFAULT NULL,
  failures int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  last_ok_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY endpoint_hash (endpoint_hash),
  KEY user_id (user_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}attendance (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  activity_id bigint(20) unsigned NOT NULL,
  lesson_date date NOT NULL,
  person_id bigint(20) unsigned NOT NULL,
  present tinyint(1) NOT NULL DEFAULT 1,
  marked_by bigint(20) unsigned DEFAULT NULL,
  marked_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY lesson_person (activity_id,lesson_date,person_id),
  KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}resources (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(160) NOT NULL,
  category varchar(12) NOT NULL DEFAULT 'other',
  mode varchar(8) NOT NULL DEFAULT 'slot',
  parent_id bigint(20) unsigned DEFAULT NULL,
  description text,
  rules text,
  rates text,
  pay_mode varchar(8) NOT NULL DEFAULT 'desk',
  credit_cost int(11) NOT NULL DEFAULT 0,
  fund_id bigint(20) unsigned DEFAULT NULL,
  fund_mode varchar(8) NOT NULL DEFAULT '',
  fund_value bigint(20) NOT NULL DEFAULT 0,
  setup_before_min int(11) NOT NULL DEFAULT 0,
  setup_after_min int(11) NOT NULL DEFAULT 0,
  category_id bigint(20) unsigned DEFAULT NULL,
  remind_hours smallint(5) unsigned NOT NULL DEFAULT 0,
  entry_qr tinyint(1) NOT NULL DEFAULT 0,
  open_time char(5) DEFAULT NULL,
  close_time char(5) DEFAULT NULL,
  slot_minutes smallint(5) unsigned NOT NULL DEFAULT 60,
  min_slots smallint(5) unsigned NOT NULL DEFAULT 1,
  max_slots smallint(5) unsigned NOT NULL DEFAULT 1,
  advance_days smallint(5) unsigned NOT NULL DEFAULT 0,
  max_per_person smallint(5) unsigned NOT NULL DEFAULT 0,
  fee_cents bigint(20) NOT NULL DEFAULT 0,
  guests_max smallint(5) unsigned NOT NULL DEFAULT 0,
  guest_fee_cents bigint(20) NOT NULL DEFAULT 0,
  cancellable tinyint(1) NOT NULL DEFAULT 0,
  cancel_policy varchar(4) DEFAULT NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id)
) $c;";

		$tables[] = "CREATE TABLE {$p}reservations (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  resource_id bigint(20) unsigned NOT NULL,
  person_id bigint(20) unsigned DEFAULT NULL,
  kind varchar(8) NOT NULL DEFAULT 'slot',
  starts_at datetime NOT NULL,
  ends_at datetime DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'booked',
  fee_due_cents bigint(20) NOT NULL DEFAULT 0,
  note varchar(255) DEFAULT NULL,
  series_id bigint(20) unsigned DEFAULT NULL,
  hold_until datetime DEFAULT NULL,
  credits_paid int(11) NOT NULL DEFAULT 0,
  checked_in_at datetime DEFAULT NULL,
  checked_in_by bigint(20) unsigned DEFAULT NULL,
  session_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  cancelled_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY resource_time (resource_id,starts_at),
  KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}credit_entries (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  delta int(11) NOT NULL,
  kind varchar(8) NOT NULL,
  label varchar(190) NOT NULL DEFAULT '',
  ref_type varchar(16) DEFAULT NULL,
  ref_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}credit_charges (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code char(24) NOT NULL,
  credits int(11) NOT NULL,
  label varchar(190) NOT NULL DEFAULT '',
  activity_id bigint(20) unsigned DEFAULT NULL,
  staff_person_id bigint(20) unsigned NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'pending',
  payer_person_id bigint(20) unsigned DEFAULT NULL,
  entry_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  paid_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code (code),
  KEY staff_person_id (staff_person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}resource_waitlist (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  resource_id bigint(20) unsigned NOT NULL,
  person_id bigint(20) unsigned NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'waiting',
  created_at datetime NOT NULL,
  resolved_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY resource_status (resource_id,status),
  KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}reservation_guests (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  reservation_id bigint(20) unsigned NOT NULL,
  name varchar(120) NOT NULL,
  PRIMARY KEY  (id),
  KEY reservation_id (reservation_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}broadcasts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subject varchar(190) NOT NULL,
  body text NOT NULL,
  audience varchar(40) NOT NULL,
  audience_ref bigint(20) unsigned DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'sending',
  total int(10) unsigned NOT NULL DEFAULT 0,
  sent int(10) unsigned NOT NULL DEFAULT 0,
  failed int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) $c;";

		$tables[] = "CREATE TABLE {$p}broadcast_rcpt (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  broadcast_id bigint(20) unsigned NOT NULL,
  person_id bigint(20) unsigned DEFAULT NULL,
  email varchar(190) NOT NULL,
  name varchar(120) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'queued',
  sent_at datetime DEFAULT NULL,
  error varchar(190) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY broadcast_status (broadcast_id,status)
) $c;";

		$tables[] = "CREATE TABLE {$p}receipts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  receipt_key varchar(40) NOT NULL,
  year smallint(5) unsigned NOT NULL,
  number int(10) unsigned NOT NULL,
  issued_at datetime NOT NULL,
  issued_by bigint(20) unsigned DEFAULT NULL,
  data longtext,
  content_hash char(64) DEFAULT NULL,
  voided_at datetime DEFAULT NULL,
  voided_by bigint(20) unsigned DEFAULT NULL,
  void_reason varchar(255) DEFAULT NULL,
  replaces_id bigint(20) unsigned DEFAULT NULL,
  pdf_path varchar(80) DEFAULT NULL,
  pdf_sha256 char(64) DEFAULT NULL,
  pdf_at datetime DEFAULT NULL,
  void_pdf_path varchar(80) DEFAULT NULL,
  void_pdf_sha256 char(64) DEFAULT NULL,
  void_pdf_at datetime DEFAULT NULL,
  pdf_enc_ver tinyint(3) unsigned DEFAULT NULL,
  void_pdf_enc_ver tinyint(3) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY receipt_key (receipt_key),
  UNIQUE KEY replaces_id (replaces_id),
  UNIQUE KEY year_number (year,number)
) $c;";

		$tables[] = "CREATE TABLE {$p}payments (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  public_id varchar(40) NOT NULL,
  provider varchar(12) NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'created',
  amount_cents bigint(20) NOT NULL,
  currency char(3) NOT NULL DEFAULT 'EUR',
  payer_person_id bigint(20) unsigned NOT NULL,
  payer_user_id bigint(20) unsigned NOT NULL,
  items longtext NOT NULL,
  provider_ref varchar(120) DEFAULT NULL,
  provider_payment_id varchar(120) DEFAULT NULL,
  allocated_cents bigint(20) NOT NULL DEFAULT 0,
  review tinyint(1) NOT NULL DEFAULT 0,
  refund_due tinyint(1) NOT NULL DEFAULT 0,
  refunded_cents bigint(20) NOT NULL DEFAULT 0,
  refund_pending_cents bigint(20) NOT NULL DEFAULT 0,
  refund_pending_at datetime DEFAULT NULL,
  refund_id varchar(120) DEFAULT NULL,
  refunded_at datetime DEFAULT NULL,
  error varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  paid_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY public_id (public_id),
  KEY provider_ref (provider_ref),
  KEY status (status),
  KEY payer_person_id (payer_person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}medical_certs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  kind varchar(16) NOT NULL,
  issued_on date NOT NULL,
  expires_on date NOT NULL,
  doctor text,
  file_name text,
  file_stored varchar(80) DEFAULT NULL,
  file_sha256 char(64) DEFAULT NULL,
  enc_ver tinyint(3) unsigned DEFAULT NULL,
  file_size bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY person_id (person_id),
  KEY expires_on (expires_on)
) $c;";

		$tables[] = "CREATE TABLE {$p}cert_activities (
  activity_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (activity_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}affiliations (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  body varchar(12) NOT NULL,
  body_label varchar(80) DEFAULT NULL,
  code varchar(60) NOT NULL,
  disciplines varchar(190) DEFAULT NULL,
  season varchar(12) NOT NULL,
  expires_on date DEFAULT NULL,
  cost_cents bigint(20) DEFAULT NULL,
  created_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY body_season (body,season)
) $c;";

		$tables[] = "CREATE TABLE {$p}body_cards (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  body varchar(12) NOT NULL,
  body_label varchar(80) DEFAULT NULL,
  card_number varchar(60) DEFAULT NULL,
  card_type varchar(60) DEFAULT NULL,
  season varchar(12) NOT NULL,
  issued_on date DEFAULT NULL,
  expires_on date DEFAULT NULL,
  cost_cents bigint(20) DEFAULT NULL,
  created_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY person_id (person_id),
  KEY body_season (body,season)
) $c;";

		$tables[] = "CREATE TABLE {$p}budgets (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  year smallint(5) unsigned NOT NULL,
  title varchar(190) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'draft',
  approved_on date DEFAULT NULL,
  assembly_id bigint(20) unsigned DEFAULT NULL,
  notes text,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY year (year)
) $c;";

		$tables[] = "CREATE TABLE {$p}budget_lines (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  budget_id bigint(20) unsigned NOT NULL,
  category_id bigint(20) unsigned NOT NULL,
  type varchar(8) NOT NULL,
  planned_cents bigint(20) NOT NULL DEFAULT 0,
  notes varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY budget_category (budget_id,category_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}refunds (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  kind varchar(12) NOT NULL DEFAULT 'documented',
  expense_date date NOT NULL,
  description varchar(255) NOT NULL DEFAULT '',
  activity_id bigint(20) unsigned DEFAULT NULL,
  km int(11) DEFAULT NULL,
  amount_cents bigint(20) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'requested',
  file_name varchar(190) DEFAULT NULL,
  file_stored varchar(64) DEFAULT NULL,
  file_sha256 char(64) DEFAULT NULL,
  enc_ver tinyint(3) unsigned DEFAULT NULL,
  decided_by bigint(20) unsigned DEFAULT NULL,
  decided_on date DEFAULT NULL,
  reject_reason varchar(255) DEFAULT NULL,
  paid_on date DEFAULT NULL,
  paid_by bigint(20) unsigned DEFAULT NULL,
  account_id bigint(20) unsigned DEFAULT NULL,
  tx_id bigint(20) unsigned DEFAULT NULL,
  requested_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY person_id (person_id),
  KEY status (status),
  KEY expense_date (expense_date)
) $c;";

		$tables[] = "CREATE TABLE {$p}assemblies (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(15) NOT NULL DEFAULT 'ordinary',
  title varchar(190) NOT NULL,
  first_call_at datetime NOT NULL,
  second_call_at datetime DEFAULT NULL,
  place varchar(190) NOT NULL DEFAULT '',
  agenda text,
  quorum_first tinyint(3) unsigned NOT NULL DEFAULT 50,
  quorum_second tinyint(3) unsigned NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'draft',
  convened_on date DEFAULT NULL,
  call_held tinyint(1) unsigned NOT NULL DEFAULT 0,
  eligible_at_close int(11) DEFAULT NULL,
  minutes_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY first_call_at (first_call_at)
) $c;";

		$tables[] = "CREATE TABLE {$p}assembly_attendees (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  assembly_id bigint(20) unsigned NOT NULL,
  person_id bigint(20) unsigned NOT NULL,
  marked_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY assembly_person (assembly_id,person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}assembly_proxies (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  assembly_id bigint(20) unsigned NOT NULL,
  delegator_id bigint(20) unsigned NOT NULL,
  delegate_id bigint(20) unsigned NOT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY assembly_delegator (assembly_id,delegator_id),
  KEY delegate_id (delegate_id)
) $c;";

		// Blocco E: consensi a SMS e newsletter, coda e registro degli SMS, sincronizzazione della newsletter.
		$tables[] = "CREATE TABLE {$p}consents (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  channel varchar(12) NOT NULL,
  granted_at datetime DEFAULT NULL,
  revoked_at datetime DEFAULT NULL,
  source varchar(12) DEFAULT NULL,
  updated_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY person_channel (person_id,channel)
) $c;";

		$tables[] = "CREATE TABLE {$p}sms_queue (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  broadcast_id bigint(20) unsigned DEFAULT NULL,
  person_id bigint(20) unsigned DEFAULT NULL,
  kind varchar(12) NOT NULL,
  phone varchar(20) NOT NULL,
  name varchar(120) DEFAULT NULL,
  body text NOT NULL,
  status varchar(12) NOT NULL,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  next_try_at datetime DEFAULT NULL,
  provider varchar(12) DEFAULT NULL,
  provider_ref varchar(80) DEFAULT NULL,
  parts smallint(5) unsigned NOT NULL DEFAULT 0,
  error varchar(250) DEFAULT NULL,
  created_at datetime NOT NULL,
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status_try (status,next_try_at),
  KEY broadcast_id (broadcast_id),
  KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}newsletter_sync (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  provider varchar(12) NOT NULL,
  list_id varchar(60) NOT NULL,
  email varchar(190) NOT NULL,
  status varchar(12) NOT NULL,
  hash char(32) DEFAULT NULL,
  error varchar(250) DEFAULT NULL,
  synced_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY person_target (person_id,provider,list_id),
  KEY status (status)
) $c;";


		// Pro Fiscale: spese attribuite ai fondi (fondo 0 = «nessun fondo») e istantanee mensili del bilancio.
		$tables[] = "CREATE TABLE {$p}expense_funds (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  tx_id bigint(20) unsigned NOT NULL,
  fund_id bigint(20) unsigned NOT NULL DEFAULT 0,
  cents bigint(20) NOT NULL DEFAULT 0,
  source varchar(8) NOT NULL DEFAULT 'auto',
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  undone_at datetime DEFAULT NULL,
  undone_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY tx_id (tx_id),
  KEY fund_id (fund_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}balance_snaps (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  fiscal_year smallint(5) unsigned NOT NULL,
  month char(7) NOT NULL,
  month_income_cents bigint(20) NOT NULL DEFAULT 0,
  month_expense_cents bigint(20) NOT NULL DEFAULT 0,
  ytd_income_cents bigint(20) NOT NULL DEFAULT 0,
  ytd_expense_cents bigint(20) NOT NULL DEFAULT 0,
  planned_income_cents bigint(20) DEFAULT NULL,
  planned_expense_cents bigint(20) DEFAULT NULL,
  source varchar(8) NOT NULL DEFAULT 'monthly',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY fiscal_month (fiscal_year,month)
) $c;";


		// Pro Fiscale: discrepanze di fine anno approvate a mano per portarle al nuovo anno.
		$tables[] = "CREATE TABLE {$p}discrepancy_approvals (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(24) NOT NULL,
  ref varchar(40) NOT NULL,
  cents bigint(20) NOT NULL DEFAULT 0,
  fiscal_year smallint(5) unsigned NOT NULL,
  note varchar(255) NOT NULL DEFAULT '',
  approved_by bigint(20) unsigned DEFAULT NULL,
  approved_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY kind_ref (kind,ref)
) $c;";

		// Rendiconto fotografato alla chiusura di un esercizio, con il PDF emesso (numero e data). Una riga per chiusura; non si cancella mai
		// (nemmeno con la riapertura: la chiusura riaperta resta come versione precedente) e il ripristino dei dati la lascia.
		$tables[] = "CREATE TABLE {$p}statement_snapshot (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  closure_id bigint(20) unsigned NOT NULL,
  year smallint(5) unsigned NOT NULL,
  number int(10) unsigned NOT NULL,
  issued_at datetime NOT NULL,
  issued_by bigint(20) unsigned DEFAULT NULL,
  retroactive tinyint(1) NOT NULL DEFAULT 0,
  payload longtext NOT NULL,
  payload_sha256 char(64) NOT NULL,
  pdf_b64 longtext NOT NULL,
  pdf_sha256 char(64) NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY closure_id (closure_id),
  UNIQUE KEY year_number (year,number)
) $c;";

		// Attestati di partecipazione: impostazioni di ogni attività, una firma per persona (file cifrato nella cartella riservata) e registro di quelli
		// rilasciati. Stessa attività, persona e periodo = stesso attestato (stesso numero); il numero è progressivo per anno.
		$tables[] = "CREATE TABLE {$p}attestato_activities (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  activity_id bigint(20) unsigned NOT NULL,
  enabled tinyint(1) NOT NULL DEFAULT 0,
  signers varchar(10) NOT NULL DEFAULT 'president',
  signer_person_id bigint(20) unsigned DEFAULT NULL,
  min_pct tinyint(3) unsigned NOT NULL DEFAULT 75,
  custom_text text,
  updated_by bigint(20) unsigned DEFAULT NULL,
  updated_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY activity_id (activity_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}signatures (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  person_id bigint(20) unsigned NOT NULL,
  file_stored varchar(80) NOT NULL DEFAULT '',
  file_sha256 char(64) DEFAULT NULL,
  enc_ver tinyint(3) unsigned DEFAULT NULL,
  uploaded_by varchar(20) DEFAULT NULL,
  uploaded_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY person_id (person_id)
) $c;";

		$tables[] = "CREATE TABLE {$p}attestati (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  year smallint(5) unsigned NOT NULL,
  numero int(10) unsigned NOT NULL,
  activity_id bigint(20) unsigned NOT NULL,
  person_id bigint(20) unsigned NOT NULL,
  period_from date NOT NULL,
  period_to date NOT NULL,
  presenze int(10) unsigned NOT NULL DEFAULT 0,
  totale int(10) unsigned NOT NULL DEFAULT 0,
  minuti int(10) unsigned DEFAULT NULL,
  firmatari varchar(190) NOT NULL DEFAULT '',
  issued_at datetime NOT NULL,
  issued_by varchar(20) DEFAULT NULL,
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY year_numero (year,numero),
  UNIQUE KEY activity_person_period (activity_id,person_id,period_from,period_to),
  KEY person_id (person_id)
) $c;";

		return $tables;
	}
}
