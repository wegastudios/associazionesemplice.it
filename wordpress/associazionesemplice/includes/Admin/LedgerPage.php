<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\Employees;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\Labels;
use AssociazioneSemplice\Modules;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Texts;
use AssociazioneSemplice\Html;

defined( 'ABSPATH' ) || exit;

final class LedgerPage {

	const PER_PAGE = 100; // movimenti per pagina

	/** Allegati di un movimento: elenco con apertura/rimozione e aggiunta di altri file. */
	private static function attachments_cell( int $tx_id, array $list, string $here ): void {
		echo '<details class="asem-attach"><summary>📎 Allegati' . ( $list ? ' (' . count( $list ) . ')' : '' ) . '</summary>';
		if ( $list ) {
			echo '<ul>';
			foreach ( $list as $a ) {
				echo '<li><a href="' . esc_url( Attachments::url( (int) $a['id'] ) ) . '" target="_blank" rel="noopener">' . esc_html( $a['original_name'] ) . '</a> <span class="description">' . esc_html( AttachmentRules::format_size( (int) $a['size_bytes'] ) ) . '</span> ';
				Ui::form_open( 'asem_remove_attachment', $here, false, 'asem-inline' );
				echo wp_kses( Ui::hidden( 'id', $a['id'] ) . '<button class="button-link" data-confirm="Togliere questo allegato dall\'elenco? Resta nel registro azioni.">togli</button>', Html::allowed() );
				Ui::form_close();
				echo '</li>';
			}
			echo '</ul>';
		}
		Ui::form_open( 'asem_add_attachment', $here, true );
		echo wp_kses( Ui::hidden( 'transaction_id', $tx_id )
			. '<input type="file" name="docs[]" class="asem-doc-input" accept="image/*,application/pdf" multiple> '
			. '<label class="button button-small asem-shot">📷 Foto<input type="file" name="shots[]" class="asem-doc-input" accept="image/*" capture="environment" hidden></label> '
			. '<button class="button button-small">Allega</button>', Html::allowed() );
		Ui::form_close();
		echo '</details>';
	}

	/** Si può aprire la prima nota (modulo acceso e permesso Fondi per i dipendenti)? Serve a mostrare o no i collegamenti. */
	public static function reachable(): bool {
		return ! in_array( 'asem-ledger', Modules::off_pages(), true ) && Employees::page_allowed( 'asem-ledger' );
	}

	/** Collegamento ai movimenti di una persona o di un'attività, di tutti gli anni. @param array $filter person o activity */
	public static function url_for( array $filter ): string {
		return Ui::url( 'asem-ledger', array_merge( array( 'year' => 0 ), $filter ) );
	}

	/** Nome che rimanda alla sua scheda, se chi guarda la può aprire. */
	private static function link( string $page, int $id, string $label, array &$can ): string {
		if ( $id <= 0 || '' === trim( $label ) ) {
			return esc_html( $label );
		}
		$can[ $page ] = $can[ $page ] ?? Employees::page_allowed( $page );
		return $can[ $page ] ? '<a href="' . esc_url( Ui::url( $page, array( 'id' => $id ) ) ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
	}

	public static function render(): void {
		$filter = array_filter( array( 'person' => Ui::get_int( 'person' ), 'activity' => Ui::get_int( 'activity' ) ) );
		$year   = Ui::get_int( 'year', FiscalYears::current() );
		$all    = $filter && 0 === $year; // movimenti di una persona o di un'attività: di partenza tutti gli anni
		if ( ! $all && $year < 1900 ) {
			$year = FiscalYears::current();
		}
		$acc    = Ui::get_int( 'account' );
		list( $from, $to ) = $all ? array( '1900-01-01', '2999-12-31' ) : FiscalYears::range( $year );
		$tot    = Plugin::ledger()->totals( $from, $to, $acc ?: null, $filter ); // entrate e uscite dell'intero anno, non della sola pagina
		$income = $tot['income'];
		$expense = $tot['expense'];
		$pages  = max( 1, (int) ceil( $tot['count'] / self::PER_PAGE ) );
		$paged  = max( 1, min( $pages, Ui::get_int( 'paged', 1 ) ) );
		$rows   = Plugin::ledger()->rows( $from, $to, $acc ?: null, false, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE, null, $filter );
		$keep   = array_merge( array( 'account' => $acc ?: null ), $filter ); // conto e filtro restano in tutti i collegamenti della pagina
		$here   = Ui::url( 'asem-ledger', array_merge( $keep, array( 'year' => $all ? 0 : $year, 'paged' => $paged > 1 ? $paged : null ) ) ); // dopo un'azione si torna alla stessa pagina
		$can    = array();

		$who = '';
		if ( ! empty( $filter['person'] ) ) {
			$p   = Plugin::people()->get( (int) $filter['person'] );
			$who = 'Movimenti di ' . self::link( 'asem-person', (int) $filter['person'], $p ? trim( $p['first_name'] . ' ' . $p['last_name'] ) : '#' . (int) $filter['person'], $can ) . ' <span class="description">(anche quelli pagati per altri)</span>';
		}
		if ( ! empty( $filter['activity'] ) ) {
			$a   = Plugin::activities()->get( (int) $filter['activity'] );
			$who = ( '' !== $who ? $who . ' · ' : '' ) . 'Movimenti di ' . self::link( 'asem-activity', (int) $filter['activity'], $a ? (string) $a['name'] : '#' . (int) $filter['activity'], $can );
		}

		Ui::header( 'Prima nota — ' . ( $all ? 'tutti gli anni' : 'anno fiscale ' . FiscalYears::label( $year ) ), $filter ? '' : Exports::link( 'ledger', array( 'from' => $from, 'to' => $to ), 'Scarica per Excel' ) );
		if ( '' !== $who ) {
			echo wp_kses( '<div class="notice notice-info inline"><p>' . $who . ' — <a href="' . esc_url( Ui::url( 'asem-ledger', array( 'year' => $all ? null : $year, 'account' => $acc ?: null ) ) ) . '">mostra tutta la prima nota</a></p></div>', Html::allowed() );
		}
		$cur = $all ? FiscalYears::current() + 1 : $year; // da «tutti gli anni» le frecce portano all'anno in corso e al precedente
		echo wp_kses( '<p><a class="button" href="' . esc_url( Ui::url( 'asem-ledger', array_merge( $keep, array( 'year' => $cur - 1 ) ) ) ) . '">‹ ' . esc_html( FiscalYears::label( $cur - 1 ) ) . '</a> '
			. ( $all ? '' : '<a class="button" href="' . esc_url( Ui::url( 'asem-ledger', array_merge( $keep, array( 'year' => $year + 1 ) ) ) ) . '">' . esc_html( FiscalYears::label( $year + 1 ) ) . ' ›</a> ' )
			. ( $filter && ! $all ? '<a class="button" href="' . esc_url( Ui::url( 'asem-ledger', array_merge( $keep, array( 'year' => 0 ) ) ) ) . '">Tutti gli anni</a> ' : '' ), Html::allowed() );
		$accounts = array();
		foreach ( Plugin::ledger()->accounts() as $a ) {
			$accounts[ $a['id'] ] = $a['name'];
		}
		$hidden = '';
		foreach ( $filter as $k => $v ) {
			$hidden .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . (int) $v . '">';
		}
		echo wp_kses( '<form method="get" style="display:inline"><input type="hidden" name="page" value="asem-ledger"><input type="hidden" name="year" value="' . esc_attr( (string) ( $all ? 0 : $year ) ) . '">' . $hidden
			. '<select name="account" data-asem-autosubmit>' . Ui::options( $accounts, $acc ?: null, 'Tutti i conti' ) . '</select></form></p>', Html::allowed() );
		echo wp_kses( '<p>Entrate <strong>' . Ui::money( $income ) . '</strong> · Uscite <strong>' . Ui::money( $expense ) . '</strong></p>', Html::allowed() );
		echo '<table class="widefat striped asem-ledger asem-more"><thead><tr><th>Data</th><th>Voce</th><th>Persona</th><th>Conto</th><th>Importo</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">Nessun movimento.</td></tr>';
		}
		$att = Attachments::map_for( array_column( $rows, 'id' ) );
		do_action( 'asem_ledger_rows', $rows ); // le estensioni preparano in una volta le letture per riga
		foreach ( $rows as $r ) {
			$sign  = Labels::sign( $r['type'] ) > 0 ? '+' : '−';
			$cls   = Labels::is_transfer( $r['type'] ) ? '' : ( Labels::sign( $r['type'] ) > 0 ? 'asem-ok' : 'asem-neg' );
			$title = Labels::is_transfer( $r['type'] ) ? Labels::tx_types()[ $r['type'] ] : $r['category_name'];
			$extra = array_map( 'esc_html', array_filter( array( $r['competence_month'] ? 'competenza ' . $r['competence_month'] : null, $r['description'], $r['document_ref'] ? 'rif. ' . $r['document_ref'] : null ) ) );
			if ( ! empty( $r['activity_name'] ) ) { // l'evento o il corso: si apre la sua scheda
				array_unshift( $extra, self::link( 'asem-activity', (int) $r['activity_id'], (string) $r['activity_name'], $can ) );
			}
			$rev   = 'expense' === $r['type'] && in_array( (string) ( $r['category_kind'] ?? '' ), Labels::reversal_kinds(), true ) ? ' <span class="description">storno</span>' : ''; // restituzione di un incasso sulla sua voce d'entrata
			echo wp_kses( '<tr><td>' . Ui::date( $r['tx_date'] ) . '</td><td><strong>' . esc_html( $title ) . '</strong>' . $rev . '<br><span class="description">' . implode( ' · ', $extra ) . '</span></td>', Html::allowed() );
			echo wp_kses( '<td>' . self::link( 'asem-person', (int) $r['person_id'], trim( ( $r['person_card'] ? 'n.' . $r['person_card'] . ' ' : '' ) . $r['person_name'] ), $can ) . ( ! empty( $r['payer_name'] ) ? ' <span class="description">(pagato da ' . self::link( 'asem-person', (int) $r['payer_person_id'], (string) $r['payer_name'], $can ) . ')</span>' : '' ) . '</td>', Html::allowed() );
			echo '<td>' . esc_html( $r['account_name'] . ' · ' . ( Labels::methods()[ $r['method'] ] ?? $r['method'] ) ) . '</td>';
			echo '<td class="' . esc_attr( $cls ) . '">' . esc_html( $sign . ' ' . Money::format( (int) $r['amount_cents'] ) ) . ( (int) $r['vat_cents'] > 0 ? '<br><span class="description">di cui IVA ' . (int) $r['vat_rate'] . '%: ' . esc_html( Money::format( (int) $r['vat_cents'] ) ) . '</span>' : '' ) . '</td><td>';
			if ( ! Labels::is_transfer( $r['type'] ) ) {
				self::attachments_cell( (int) $r['id'], $att[ (int) $r['id'] ] ?? array(), $here );
			}
			do_action( 'asem_ledger_row_actions', $r, $here ); // le estensioni aggiungono azioni alla riga
			echo '<details><summary>Annulla</summary>';
			Ui::form_open( 'asem_void_tx', $here, false, 'asem-confirm' );
			echo wp_kses( Ui::hidden( 'id', $r['id'] ), Html::allowed() );
			echo '<input type="text" name="reason" placeholder="Motivo"> <button class="button button-small" data-confirm="Annullare questo movimento? Resta tracciato ma non conta più nei saldi.">Annulla movimento</button>';
			Ui::form_close();
			echo '</details></td></tr>';
		}
		echo '</tbody></table>';
		if ( $pages > 1 ) { // 100 movimenti alla volta: anno e conto scelti restano nei collegamenti
			$nav = array_merge( $keep, array( 'year' => $all ? 0 : $year ) );
			echo '<p class="tablenav asem-pager">';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( Ui::url( 'asem-ledger', array_merge( $nav, array( 'paged' => $paged - 1 ) ) ) ) . '">' . esc_html( Texts::t( '← Precedenti' ) ) . '</a> ';
			}
			echo esc_html( Texts::t( 'Pagina {n} di {tot}', array( 'n' => $paged, 'tot' => $pages ) ) ) . ' ';
			if ( $paged < $pages ) {
				echo '<a class="button" href="' . esc_url( Ui::url( 'asem-ledger', array_merge( $nav, array( 'paged' => $paged + 1 ) ) ) ) . '">' . esc_html( Texts::t( 'Successive →' ) ) . '</a>';
			}
			echo '</p>';
		}
		echo '<p class="description">I movimenti non si modificano: per correggere si annulla e si registra di nuovo. L\'annullamento resta tracciato.</p>';
		Ui::footer();
	}
}
