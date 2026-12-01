<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\AttachmentRules;
use AssociazioneSemplice\Attachments;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\Labels;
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

	public static function render(): void {
		$year   = Ui::get_int( 'year', FiscalYears::current() );
		$acc    = Ui::get_int( 'account' );
		list( $from, $to ) = FiscalYears::range( $year );
		$tot    = Plugin::ledger()->totals( $from, $to, $acc ?: null ); // entrate e uscite dell'intero anno, non della sola pagina
		$income = $tot['income'];
		$expense = $tot['expense'];
		$pages  = max( 1, (int) ceil( $tot['count'] / self::PER_PAGE ) );
		$paged  = max( 1, min( $pages, Ui::get_int( 'paged', 1 ) ) );
		$rows   = Plugin::ledger()->rows( $from, $to, $acc ?: null, false, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$here   = Ui::url( 'asem-ledger', array( 'year' => $year, 'account' => $acc ?: null, 'paged' => $paged > 1 ? $paged : null ) ); // dopo un'azione si torna alla stessa pagina

		Ui::header( 'Prima nota — ' . 'anno fiscale ' . FiscalYears::label( $year ), Exports::link( 'ledger', array( 'from' => $from, 'to' => $to ), 'Scarica per Excel' ) );
		echo wp_kses( '<p><a class="button" href="' . esc_url( Ui::url( 'asem-ledger', array( 'year' => $year - 1, 'account' => $acc ?: null ) ) ) . '">‹ ' . ( $year - 1 ) . '</a> '
			. '<a class="button" href="' . esc_url( Ui::url( 'asem-ledger', array( 'year' => $year + 1, 'account' => $acc ?: null ) ) ) . '">' . ( $year + 1 ) . ' ›</a> ', Html::allowed() );
		$accounts = array();
		foreach ( Plugin::ledger()->accounts() as $a ) {
			$accounts[ $a['id'] ] = $a['name'];
		}
		echo wp_kses( '<form method="get" style="display:inline"><input type="hidden" name="page" value="asem-ledger"><input type="hidden" name="year" value="' . esc_attr( (string) $year ) . '">'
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
			$extra = array_filter( array( $r['activity_name'], $r['competence_month'] ? 'competenza ' . $r['competence_month'] : null, $r['description'], $r['document_ref'] ? 'rif. ' . $r['document_ref'] : null ) );
			$rev   = 'expense' === $r['type'] && in_array( (string) ( $r['category_kind'] ?? '' ), Labels::reversal_kinds(), true ) ? ' <span class="description">storno</span>' : ''; // restituzione di un incasso sulla sua voce d'entrata
			echo wp_kses( '<tr><td>' . Ui::date( $r['tx_date'] ) . '</td><td><strong>' . esc_html( $title ) . '</strong>' . $rev . '<br><span class="description">' . esc_html( implode( ' · ', $extra ) ) . '</span></td>', Html::allowed() );
			echo '<td>' . esc_html( trim( ( $r['person_card'] ? 'n.' . $r['person_card'] . ' ' : '' ) . $r['person_name'] ) ) . ( ! empty( $r['payer_name'] ) ? ' <span class="description">(pagato da ' . esc_html( $r['payer_name'] ) . ')</span>' : '' ) . '</td>';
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
			$nav = array( 'year' => $year, 'account' => $acc ?: null );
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
