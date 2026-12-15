<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * IVA delle singole spese (Pro, registri IVA accesi), come nel gestionale. DA FAR CONTROLLARE AI CONSULENTI.
 *
 * - Spesa in uso promiscuo (DPR 633/72 art. 19 c. 4; per gli enti non commerciali art. 19-ter; dal 1/1/2027 TU IVA art. 60, da far controllare): la
 *   percentuale dell'IVA che si detrae (vuota = tutta). Il pro-rata dell'anno si applica dopo; la parte che non si detrae è costo.
 * - Reverse charge: la spesa si registra senza aliquota e senza IVA; i registri la elencano a parte e l'IVA la integra il commercialista.
 *
 * Si salvano solo le spese con uno dei due segni (tabella expense_vat, una riga per movimento). Percentuali in centesimi di punto (10000 = 100%).
 */
final class ExpenseVat {

	/** Quello che il modulo ha chiesto per la spesa che si sta registrando. @var array{bp:?int,reverse:bool}|null */
	private static $pending = null;

	/** @var array<int,array{bp:?int,reverse:bool}>|null */
	private static $map = null;

	public static function forget(): void {
		self::$map = null;
	}

	/** Le spese con un segno: movimento => percentuale e reverse charge. @return array<int,array{bp:?int,reverse:bool}> */
	public static function map(): array {
		if ( null === self::$map ) {
			self::$map = array();
			foreach ( Db::db()->get_results( 'SELECT tx_id, deductible_bp, reverse_charge FROM ' . Db::t( 'expense_vat' ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tabella interna
				self::$map[ (int) $r['tx_id'] ] = array( 'bp' => null === $r['deductible_bp'] ? null : (int) $r['deductible_bp'], 'reverse' => (bool) $r['reverse_charge'] );
			}
		}
		return self::$map;
	}

	/** La percentuale detraibile di una spesa, o null (tutta). */
	public static function bp( int $tx_id ): ?int {
		return self::map()[ $tx_id ]['bp'] ?? null;
	}

	/**
	 * Regola pura: legge la percentuale e il reverse charge scritti nel modulo.
	 *
	 * @param ?int $rate aliquota della spesa (null = senza aliquota)
	 * @return array{bp:?int,reverse:bool}
	 * @throws \InvalidArgumentException
	 */
	public static function parse( ?int $rate, string $percent, bool $reverse ): array {
		if ( $reverse && null !== $rate ) {
			throw new \InvalidArgumentException( Texts::t( 'Il reverse charge non ha un\'aliquota: scegli o l\'aliquota o il reverse charge.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$percent = trim( str_replace( array( '%', ',' ), array( '', '.' ), $percent ) );
		if ( '' === $percent ) {
			return array( 'bp' => null, 'reverse' => $reverse );
		}
		if ( null === $rate ) {
			throw new \InvalidArgumentException( Texts::t( 'La percentuale di IVA detraibile serve solo per una spesa con l\'aliquota.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( ! preg_match( '/^\d{1,3}(\.\d{1,2})?$/', $percent ) || (float) $percent > 100 ) {
			throw new \InvalidArgumentException( Texts::t( 'La percentuale di IVA detraibile deve stare tra 0% e 100%.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$bp = (int) round( (float) $percent * 100 );
		return array( 'bp' => 10000 === $bp ? null : $bp, 'reverse' => false );
	}

	/** Filtro `asem_expense_person`, l'unico che riceve tutto il modulo PRIMA di registrare: un dato non valido ferma la spesa. @param mixed $person */
	public static function read( $person, $p = array() ) {
		self::$pending = null;
		$p             = (array) $p;
		if ( VatRegisters::enabled() && ( ! empty( $p['vat_reverse_charge'] ) || '' !== trim( (string) ( $p['vat_deductible'] ?? '' ) ) ) ) {
			self::$pending = self::parse( Fiscal::vat_applies() ? Fiscal::clean_rate( $p['vat_rate'] ?? null ) : null, (string) ( $p['vat_deductible'] ?? '' ), ! empty( $p['vat_reverse_charge'] ) );
		}
		return $person;
	}

	/** Azione `asem_expense_recorded`: collega alla spesa quello che il modulo ha chiesto. */
	public static function on_recorded( int $tx_id ): void {
		$v             = self::$pending;
		self::$pending = null;
		if ( null !== $v ) {
			self::save( $tx_id, $v['bp'], $v['reverse'] );
		}
	}

	public static function save( int $tx_id, ?int $bp, bool $reverse ): void {
		self::forget();
		if ( null === $bp && ! $reverse ) {
			return;
		}
		$ok = Db::db()->replace( Db::t( 'expense_vat' ), array( 'tx_id' => $tx_id, 'deductible_bp' => $bp, 'reverse_charge' => $reverse ? 1 : 0 ) );
		Audit::log( false === $ok ? 'vat.expense_failed' : 'vat.expense_saved', 'transaction', $tx_id, array( 'bp' => $bp, 'reverse' => $reverse ) );
	}

	/** Il segno di una spesa in parole, o vuoto. */
	public static function label( int $tx_id ): string {
		$v = self::map()[ $tx_id ] ?? null;
		if ( null === $v ) {
			return '';
		}
		return $v['reverse'] ? Texts::t( 'Reverse charge' ) : Texts::t( 'IVA detraibile al {percento}%', array( 'percento' => rtrim( rtrim( number_format( (int) $v['bp'] / 100, 2, ',', '' ), '0' ), ',' ) ) );
	}

	/** Filtro `asem_expense_saved_note`: dopo il salvataggio si rilegge quello che è stato scritto. @param mixed $note */
	public static function saved_note( $note, $tx_id = 0 ): string {
		$l = VatRegisters::enabled() ? self::label( (int) $tx_id ) : '';
		return (string) $note . ( '' === $l ? '' : ' ' . $l . '.' );
	}

	/** Righe del modulo della spesa (azione `asem_expense_form_rows`). */
	public static function form_rows(): void {
		if ( ! VatRegisters::enabled() || ! Fiscal::vat_applies() ) {
			return;
		}
		echo '<tr id="asem-row-vat-ded"><th>' . esc_html( Texts::t( 'IVA detraibile (%)' ) ) . '</th><td><input type="text" name="vat_deductible" inputmode="decimal" size="6" maxlength="8" placeholder="100"><p class="description">'
			. esc_html( Texts::t( 'Solo per una spesa che serve sia all\'attività istituzionale sia a quella commerciale: scrivi la parte commerciale, che si detrae. Vuoto = tutta detraibile. La parte non detraibile diventa costo. Da far controllare al commercialista.' ) ) . '</p></td></tr>';
		echo '<tr id="asem-row-vat-rc"><th>' . esc_html( Texts::t( 'Reverse charge' ) ) . '</th><td><label><input type="checkbox" name="vat_reverse_charge" value="1"> ' . esc_html( Texts::t( 'la fattura è in reverse charge' ) ) . '</label><p class="description">'
			. esc_html( Texts::t( 'La spesa si registra senza aliquota e compare a parte nei registri IVA: la sua IVA la integra il commercialista.' ) ) . '</p></td></tr>';
		Admin\Ui::inline_js( '(function(){var d=document.getElementById("asem-row-vat-ded"),r=document.getElementById("asem-row-vat-rc"),s=d&&d.closest("form")?d.closest("form").querySelector("select[name=vat_rate]"):null;if(!s||!r){return;}function u(){var on=parseInt(s.value,10)>0;d.style.display=on?"":"none";d.querySelector("input").disabled=!on;var n=s.value==="none";r.style.display=n?"":"none";r.querySelector("input").disabled=!n;}s.addEventListener("change",u);u();})();' );
	}

	/** Accanto alla spesa in prima nota (azione `asem_ledger_row_actions`). */
	public static function ledger_row( $r ): void {
		if ( 'expense' !== (string) ( $r['type'] ?? '' ) || ! VatRegisters::enabled() ) {
			return;
		}
		$l = self::label( (int) $r['id'] );
		if ( '' !== $l ) {
			echo '<span class="description">' . esc_html( $l ) . '</span> ';
		}
	}

	/** Le spese in reverse charge tra due date. @return array<int,array{id:int,date:string,ref:string,description:string,total:int}> */
	public static function reverse_charges( string $from, string $to ): array {
		$out = array();
		foreach ( Db::db()->get_results( Db::db()->prepare( 'SELECT t.id, t.tx_date, t.amount_cents, t.document_ref, t.description, c.name AS category FROM ' . Db::t( 'expense_vat' ) . ' v JOIN ' . Db::t( 'transactions' ) . ' t ON t.id = v.tx_id LEFT JOIN ' . Db::t( 'categories' ) . " c ON c.id = t.category_id WHERE v.reverse_charge = 1 AND t.voided_at IS NULL AND t.type = 'expense' AND t.tx_date BETWEEN %s AND %s ORDER BY t.tx_date, t.id", $from, $to ), ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nomi di tabella interni
			$desc  = trim( (string) $r['description'] );
			$out[] = array( 'id' => (int) $r['id'], 'date' => (string) $r['tx_date'], 'ref' => (string) $r['document_ref'], 'description' => '' !== $desc ? $desc : (string) $r['category'], 'total' => (int) $r['amount_cents'] );
		}
		return $out;
	}

	/** Promemoria nel modulo «Chiudi l'anno» (azione `asem_year_close_form`): mai un blocco. */
	public static function close_form( $year ): void {
		if ( ! VatRegisters::enabled() ) {
			return;
		}
		list( $from, $to ) = FiscalYears::range( (int) $year );
		$n                 = count( self::reverse_charges( $from, $to ) );
		if ( $n > 0 ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Spese in reverse charge nell\'anno: {n}. Prima di chiudere registra in prima nota la loro IVA: le trovi nei registri IVA, nell\'elenco «Reverse charge».', array( 'n' => $n ) ) ) . '</p>';
		}
	}
}
