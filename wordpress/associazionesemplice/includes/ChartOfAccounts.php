<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Piano dei conti della partita doppia, sulle righe degli schemi di bilancio degli enti del Terzo settore (D.M. Lavoro 5/3/2020, Mod. A e
 * Mod. B; D.Lgs. 117/2017 art. 13; OIC 35), lo stesso del gestionale (codici uguali). DA FAR CONTROLLARE AI CONSULENTI, compreso il conto di
 * partenza delle categorie della prima nota ({@see self::default_for()}). I conti di base non si cambiano: l'ente aggiunge sottoconti
 * («codice.n»). «SP.» stato patrimoniale, «RG.» rendiconto gestionale.
 */
final class ChartOfAccounts {

	const ASSET     = 'asset';
	const LIABILITY = 'liability';
	const COST      = 'cost';
	const REVENUE   = 'revenue';

	const CASH       = 'SP.C.IV.3';
	const BANK       = 'SP.C.IV.1';
	const VAT_CREDIT = 'SP.C.II.9';
	const VAT_DEBT   = 'SP.DB.9';
	const FUNDS      = 'SP.FR.3';
	const ACCRUALS   = 'RG.A.C6';
	const OPENING    = 'SP.PN.III.1';
	const RESULT     = 'SP.PN.IV';

	/** Sezioni degli schemi, nell'ordine di stampa. */
	const SECTIONS = array(
		'SP.A'   => 'A) Quote associative o apporti ancora dovuti',
		'SP.B'   => 'B) Immobilizzazioni',
		'SP.C'   => 'C) Attivo circolante',
		'SP.D'   => 'D) Ratei e risconti attivi',
		'SP.PN'  => 'A) Patrimonio netto',
		'SP.FR'  => 'B) Fondi per rischi e oneri',
		'SP.TFR' => 'C) Trattamento di fine rapporto di lavoro subordinato',
		'SP.DB'  => 'D) Debiti',
		'SP.E'   => 'E) Ratei e risconti passivi',
		'RG.A'   => 'A) Attività di interesse generale',
		'RG.B'   => 'B) Attività diverse',
		'RG.C'   => 'C) Attività di raccolta fondi',
		'RG.D'   => 'D) Attività finanziarie e patrimoniali',
		'RG.E'   => 'E) Supporto generale',
		'RG.I'   => 'Imposte',
	);

	/** Codice, nome, natura (a attivo, p passivo, c costo, r ricavo), sezione. */
	const BASE = array(
		array( 'SP.A', 'Quote associative o apporti ancora dovuti', 'a', 'SP.A' ),
		array( 'SP.B.I', 'Immobilizzazioni immateriali', 'a', 'SP.B' ),
		array( 'SP.B.I.F', 'Fondo ammortamento delle immobilizzazioni immateriali (in diminuzione)', 'a', 'SP.B' ),
		array( 'SP.B.II', 'Immobilizzazioni materiali', 'a', 'SP.B' ),
		array( 'SP.B.II.F', 'Fondo ammortamento delle immobilizzazioni materiali (in diminuzione)', 'a', 'SP.B' ),
		array( 'SP.B.III', 'Immobilizzazioni finanziarie', 'a', 'SP.B' ),
		array( 'SP.C.I', 'Rimanenze', 'a', 'SP.C' ),
		array( 'SP.C.II.1', 'Crediti verso utenti e clienti', 'a', 'SP.C' ),
		array( 'SP.C.II.2', 'Crediti verso associati e fondatori', 'a', 'SP.C' ),
		array( 'SP.C.II.3', 'Crediti verso enti pubblici', 'a', 'SP.C' ),
		array( 'SP.C.II.4', 'Crediti verso soggetti privati per contributi', 'a', 'SP.C' ),
		array( 'SP.C.II.9', 'Crediti tributari', 'a', 'SP.C' ),
		array( 'SP.C.II.10', 'Crediti da 5 per mille', 'a', 'SP.C' ),
		array( 'SP.C.II.12', 'Crediti verso altri', 'a', 'SP.C' ),
		array( 'SP.C.III', 'Attività finanziarie che non costituiscono immobilizzazioni', 'a', 'SP.C' ),
		array( 'SP.C.IV.1', 'Depositi bancari e postali', 'a', 'SP.C' ),
		array( 'SP.C.IV.2', 'Assegni', 'a', 'SP.C' ),
		array( 'SP.C.IV.3', 'Danaro e valori in cassa', 'a', 'SP.C' ),
		array( 'SP.D', 'Ratei e risconti attivi', 'a', 'SP.D' ),
		array( 'SP.PN.I', 'Fondo di dotazione dell\'ente', 'p', 'SP.PN' ),
		array( 'SP.PN.II.1', 'Riserve statutarie', 'p', 'SP.PN' ),
		array( 'SP.PN.II.2', 'Riserve vincolate per decisione degli organi istituzionali', 'p', 'SP.PN' ),
		array( 'SP.PN.II.3', 'Riserve vincolate destinate da terzi', 'p', 'SP.PN' ),
		array( 'SP.PN.III.1', 'Riserve di utili o avanzi di gestione', 'p', 'SP.PN' ),
		array( 'SP.PN.III.2', 'Altre riserve', 'p', 'SP.PN' ),
		array( 'SP.PN.IV', 'Avanzo/disavanzo d\'esercizio', 'p', 'SP.PN' ),
		array( 'SP.PN.IV.P', 'Avanzo/disavanzo d\'esercizi precedenti da destinare', 'p', 'SP.PN' ),
		array( 'SP.FR.1', 'Fondi per trattamento di quiescenza e obblighi simili', 'p', 'SP.FR' ),
		array( 'SP.FR.2', 'Fondi per imposte, anche differite', 'p', 'SP.FR' ),
		array( 'SP.FR.3', 'Altri fondi per rischi e oneri', 'p', 'SP.FR' ),
		array( 'SP.TFR', 'Trattamento di fine rapporto di lavoro subordinato', 'p', 'SP.TFR' ),
		array( 'SP.DB.1', 'Debiti verso banche', 'p', 'SP.DB' ),
		array( 'SP.DB.2', 'Debiti verso altri finanziatori', 'p', 'SP.DB' ),
		array( 'SP.DB.3', 'Debiti verso associati e fondatori per finanziamenti', 'p', 'SP.DB' ),
		array( 'SP.DB.5', 'Debiti per erogazioni liberali condizionate', 'p', 'SP.DB' ),
		array( 'SP.DB.6', 'Acconti', 'p', 'SP.DB' ),
		array( 'SP.DB.7', 'Debiti verso fornitori', 'p', 'SP.DB' ),
		array( 'SP.DB.9', 'Debiti tributari', 'p', 'SP.DB' ),
		array( 'SP.DB.10', 'Debiti verso istituti di previdenza e di sicurezza sociale', 'p', 'SP.DB' ),
		array( 'SP.DB.11', 'Debiti verso dipendenti e collaboratori', 'p', 'SP.DB' ),
		array( 'SP.DB.12', 'Altri debiti', 'p', 'SP.DB' ),
		array( 'SP.E', 'Ratei e risconti passivi', 'p', 'SP.E' ),
		array( 'RG.A.C1', 'Materie prime, sussidiarie, di consumo e di merci', 'c', 'RG.A' ),
		array( 'RG.A.C2', 'Servizi', 'c', 'RG.A' ),
		array( 'RG.A.C3', 'Godimento beni di terzi', 'c', 'RG.A' ),
		array( 'RG.A.C4', 'Personale', 'c', 'RG.A' ),
		array( 'RG.A.C5', 'Ammortamenti', 'c', 'RG.A' ),
		array( 'RG.A.C6', 'Accantonamenti per rischi ed oneri', 'c', 'RG.A' ),
		array( 'RG.A.C7', 'Oneri diversi di gestione', 'c', 'RG.A' ),
		array( 'RG.A.R1', 'Proventi da quote associative e apporti dei fondatori', 'r', 'RG.A' ),
		array( 'RG.A.R2', 'Proventi dagli associati per attività mutuali', 'r', 'RG.A' ),
		array( 'RG.A.R3', 'Ricavi per prestazioni e cessioni ad associati e fondatori', 'r', 'RG.A' ),
		array( 'RG.A.R4', 'Erogazioni liberali', 'r', 'RG.A' ),
		array( 'RG.A.R5', 'Proventi del 5 per mille', 'r', 'RG.A' ),
		array( 'RG.A.R6', 'Contributi da soggetti privati', 'r', 'RG.A' ),
		array( 'RG.A.R7', 'Ricavi per prestazioni e cessioni a terzi', 'r', 'RG.A' ),
		array( 'RG.A.R8', 'Contributi da enti pubblici', 'r', 'RG.A' ),
		array( 'RG.A.R9', 'Proventi da contratti con enti pubblici', 'r', 'RG.A' ),
		array( 'RG.A.R10', 'Altri ricavi, rendite e proventi', 'r', 'RG.A' ),
		array( 'RG.B.C1', 'Materie prime, sussidiarie, di consumo e di merci (attività diverse)', 'c', 'RG.B' ),
		array( 'RG.B.C2', 'Servizi (attività diverse)', 'c', 'RG.B' ),
		array( 'RG.B.C7', 'Oneri diversi di gestione (attività diverse)', 'c', 'RG.B' ),
		array( 'RG.B.R1', 'Ricavi per prestazioni e cessioni ad associati e fondatori (attività diverse)', 'r', 'RG.B' ),
		array( 'RG.B.R3', 'Ricavi per prestazioni e cessioni a terzi (attività diverse)', 'r', 'RG.B' ),
		array( 'RG.B.R6', 'Altri ricavi, rendite e proventi (attività diverse)', 'r', 'RG.B' ),
		array( 'RG.C.C1', 'Oneri per raccolte fondi abituali', 'c', 'RG.C' ),
		array( 'RG.C.C2', 'Oneri per raccolte fondi occasionali', 'c', 'RG.C' ),
		array( 'RG.C.R1', 'Proventi da raccolte fondi abituali', 'r', 'RG.C' ),
		array( 'RG.C.R2', 'Proventi da raccolte fondi occasionali', 'r', 'RG.C' ),
		array( 'RG.D.C1', 'Oneri su rapporti bancari', 'c', 'RG.D' ),
		array( 'RG.D.C6', 'Altri oneri finanziari e patrimoniali', 'c', 'RG.D' ),
		array( 'RG.D.R1', 'Proventi da rapporti bancari', 'r', 'RG.D' ),
		array( 'RG.D.R5', 'Altri proventi finanziari e patrimoniali', 'r', 'RG.D' ),
		array( 'RG.E.C1', 'Materie prime, sussidiarie, di consumo e di merci (supporto generale)', 'c', 'RG.E' ),
		array( 'RG.E.C2', 'Servizi (supporto generale)', 'c', 'RG.E' ),
		array( 'RG.E.C3', 'Godimento beni di terzi (supporto generale)', 'c', 'RG.E' ),
		array( 'RG.E.C4', 'Personale (supporto generale)', 'c', 'RG.E' ),
		array( 'RG.E.C5', 'Ammortamenti (supporto generale)', 'c', 'RG.E' ),
		array( 'RG.E.C7', 'Altri oneri (supporto generale)', 'c', 'RG.E' ),
		array( 'RG.E.R2', 'Altri proventi di supporto generale', 'r', 'RG.E' ),
		array( 'RG.I', 'Imposte', 'c', 'RG.I' ),
	);

	const NATURES = array(
		'a' => self::ASSET,
		'p' => self::LIABILITY,
		'c' => self::COST,
		'r' => self::REVENUE,
	);

	/** @return array<int,array{code:string,name:string,nature:string,section:string}> i conti di base, nell'ordine degli schemi */
	public static function base(): array {
		$out = array();
		foreach ( self::BASE as $a ) {
			$out[] = array( 'code' => $a[0], 'name' => $a[1], 'nature' => self::NATURES[ $a[2] ], 'section' => $a[3] );
		}
		return $out;
	}

	private static function row( string $code ): ?array {
		foreach ( self::BASE as $a ) {
			if ( $a[0] === $code ) {
				return $a;
			}
		}
		return null;
	}

	public static function exists( string $code ): bool {
		return null !== self::row( $code );
	}

	/** Il conto di base di un codice (anche di un sottoconto «codice.n»), o null. */
	public static function base_of( string $code ): ?string {
		if ( self::exists( $code ) ) {
			return $code;
		}
		$pos = strrpos( $code, '.' );
		if ( false === $pos ) {
			return null;
		}
		$parent = substr( $code, 0, $pos );
		return self::exists( $parent ) && preg_match( '/^\d{1,3}$/', substr( $code, $pos + 1 ) ) ? $parent : null;
	}

	public static function nature( string $code ): ?string {
		$base = self::base_of( $code );
		$row  = null === $base ? null : self::row( $base );
		return $row ? self::NATURES[ $row[2] ] : null;
	}

	public static function section( string $code ): ?string {
		$base = self::base_of( $code );
		$row  = null === $base ? null : self::row( $base );
		return $row ? $row[3] : null;
	}

	/** Conti del rendiconto gestionale (costi e ricavi). */
	public static function is_economic( string $code ): bool {
		return in_array( self::nature( $code ), array( self::COST, self::REVENUE ), true );
	}

	/** Il conto di partenza di una categoria della prima nota, dalla sua natura e dal verso del movimento. Da far controllare ai consulenti. */
	public static function default_for( string $kind, bool $income ): string {
		$map = array(
			'membership'           => 'RG.A.R1',
			'activity_fee'         => 'RG.A.R3',
			'donation'             => 'RG.A.R4',
			'other_income'         => 'RG.A.R10',
			'member_reimbursement' => 'RG.A.C7',
			'activity_cost'        => 'RG.A.C2',
			'general_cost'         => 'RG.E.C2',
		);
		return $map[ $kind ] ?? ( $income ? 'RG.A.R10' : 'RG.A.C7' );
	}

	/**
	 * Conto di partenza di una voce: quello della sua natura, tranne per le quote dei tesserati sportivi, che non essendo associati partono dai
	 * ricavi verso terzi. Da far controllare ai consulenti: l'ente lo cambia nel piano dei conti.
	 */
	public static function default_for_category( int $category_id, string $kind, bool $income ): string {
		if ( $income && 'membership' === $kind && $category_id > 0 && Athletes::category_id() === $category_id ) {
			return 'RG.A.R7';
		}
		return self::default_for( $kind, $income );
	}

	/** Le disponibilità liquide di un conto della prima nota: la cassa in cassa, il resto in banca. */
	public static function financial_for( string $account_type ): string {
		return 'cash' === $account_type ? self::CASH : self::BANK;
	}

	/** Saldo col segno della natura: attivo e costi in dare, passivo e ricavi in avere. */
	public static function balance( string $code, int $debit, int $credit ): int {
		return in_array( self::nature( $code ), array( self::ASSET, self::COST ), true ) ? $debit - $credit : $credit - $debit;
	}
}
