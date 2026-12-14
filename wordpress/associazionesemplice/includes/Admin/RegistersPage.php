<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Db;
use AssociazioneSemplice\Docs;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\MemberBook;
use AssociazioneSemplice\Minutes;
use AssociazioneSemplice\MinuteSignRules;
use AssociazioneSemplice\Texts;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Html;

defined( 'ABSPATH' ) || exit;

/** Registri: libro soci e verbali. */
final class RegistersPage {

	const BOOK_PER_PAGE = 100; // soci per pagina nel libro soci (i download PDF e CSV restano interi)

	public static function date( ?string $ymd ): string {
		return $ymd ? esc_html( ( new \DateTimeImmutable( $ymd ) )->format( 'd/m/Y' ) ) : '—';
	}

	public static function downloads( string $what, array $args ): string {
		return '<a class="button" target="_blank" href="' . esc_url( Docs::url( $what, $args ) ) . '">PDF</a> <a class="button" href="' . esc_url( Docs::url( $what, $args, 'csv' ) ) . '">CSV</a>';
	}

	// ---------- Libro soci ----------

	public static function render_book(): void {
		if ( ! \AssociazioneSemplice\Employees::can( \AssociazioneSemplice\EmployeeRules::PEOPLE ) ) { // la pagina «Registri» si apre anche a chi ha solo gli altri registri; il libro soci è anagrafica
			Ui::header( 'Libro soci' );
			echo '<p>' . esc_html( \AssociazioneSemplice\Texts::t( 'Per il libro soci serve il permesso «Anagrafica soci», che non hai. Gli altri registri sono nelle schede qui sopra.' ) ) . '</p>';
			Ui::footer();
			return;
		}
		$filter = Ui::get_str( 'filter' );
		$filter = in_array( $filter, array( MemberBook::IN_FORCE, MemberBook::LEFT ), true ) ? $filter : '';
		$years  = array();
		foreach ( FiscalYears::all() as $fy ) {
			$years[ (int) $fy['year'] ] = 'Anno fiscale ' . FiscalYears::label( (int) $fy['year'] );
		}
		$year    = Ui::get_int( 'year' );
		$year    = isset( $years[ $year ] ) ? $year : FiscalYears::current();
		$version = Ui::get_int( 'version' );
		$version = $version > 0 && null !== FiscalYears::closure_version( $year, $version ) ? $version : null;
		$cap     = MemberBook::caption( $year, $version );
		$snap    = 'snapshot' === $cap['state'];
		Ui::header( $cap['title'] );
		$pg    = MemberBook::page( $filter, $year, $version, Ui::get_int( 'paged', 1 ), self::BOOK_PER_PAGE ); // una pagina alla volta: le schede intere si leggono solo per le righe mostrate
		$rows  = $pg['rows'];
		$total = $pg['total'];
		$pages = max( 1, (int) ceil( $total / self::BOOK_PER_PAGE ) );
		$paged = max( 1, min( $pages, Ui::get_int( 'paged', 1 ) ) );
		if ( $paged !== max( 1, Ui::get_int( 'paged', 1 ) ) ) { // pagina oltre l'ultima: si mostra l'ultima
			$pg   = MemberBook::page( $filter, $year, $version, $paged, self::BOOK_PER_PAGE );
			$rows = $pg['rows'];
		}
		echo '<p class="description">L\'elenco dei soci dell\'anno fiscale, con matricola, data di ingresso e, se c\'è stata, di cessazione (recesso, esclusione, decesso). Entra chi ha avuto una tessera valida per almeno un giorno dell\'anno fiscale (una tessera a cavallo di due anni fiscali compare in entrambi i libri). '
			. 'Il numero di riga riparte da 1 ogni anno fiscale; la matricola invece resta la stessa per sempre. Gli ospiti non sono soci e non compaiono. La cessazione si registra dalla scheda del socio.</p>';
		echo '<p class="description"><strong>' . esc_html( $cap['note'] ) . '</strong></p>';
		$others = array();
		foreach ( FiscalYears::closures( $year ) as $c ) {
			if ( 'complete' === $c['snapshot_state'] && (int) $c['version'] !== (int) ( $cap['closure']['version'] ?? 0 ) ) {
				$others[] = '<a href="' . esc_url( Ui::url( 'asem-book', array( 'year' => $year, 'version' => (int) $c['version'], 'filter' => $filter ) ) ) . '">chiusura n. ' . (int) $c['version'] . ' (' . esc_html( FiscalYears::snapshot_text( $c ) ) . ')</a>';
			}
		}
		if ( $others ) {
			echo wp_kses( '<p class="description">Altre versioni definitive di questo anno fiscale, conservate dopo una riapertura: ' . implode( ' · ', $others ) . '.</p>', Html::allowed() );
		}
		$args = array( 'filter' => $filter, 'year' => $year, 'version' => (int) $version );
		echo wp_kses( '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-book"><select name="year">'
			. Ui::options( $years, $year ) . '</select> <select name="filter">'
			. Ui::options( array( MemberBook::IN_FORCE => 'In carica', MemberBook::LEFT => 'Cessati' ), $filter, 'Tutti' ) . '</select> <button class="button">Filtra</button> '
			. self::downloads( 'book', $args ) . '</form>', Html::allowed() );
		$grid = \AssociazioneSemplice\CardLayout::sheet_grid();
		$per  = Ui::get_int( 'per' );
		$opts = array( 0 => 'il massimo (' . $grid['max'] . ')' );
		foreach ( array( 4, 6, 8, 10, 12, 16 ) as $n ) {
			if ( $n < $grid['max'] ) {
				$opts[ $n ] = (string) $n;
			}
		}
		$n_cards  = count( Docs::card_ids( $filter ) );
		$n_parts  = Docs::card_parts( $n_cards );
		$part     = max( 1, min( $n_parts, Ui::get_int( 'part' ) ) );
		$part_sel = '';
		if ( $n_parts > 1 ) { // con tanti soci le tessere si dividono in più file, da generare una parte per volta
			$popts = array();
			for ( $i = 1; $i <= $n_parts; $i++ ) {
				$popts[ $i ] = 'Parte ' . $i . ' di ' . $n_parts . ' (tessere ' . ( ( $i - 1 ) * Docs::CARDS_PER_FILE + 1 ) . '-' . min( $n_cards, $i * Docs::CARDS_PER_FILE ) . ')';
			}
			$part_sel = ' da generare <select name="part">' . Ui::options( $popts, $part ) . '</select>';
		}
		echo wp_kses( '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-book"><input type="hidden" name="filter" value="' . esc_attr( $filter ) . '">'
			. '<strong>Tessere in PDF</strong> (fogli A4 da stampare e ritagliare; i posti che restano sono modelli vuoti): per foglio <select name="per">' . Ui::options( $opts, isset( $opts[ $per ] ) ? $per : 0 ) . '</select>' . $part_sel . ' <button class="button">Applica</button> '
			. '<a class="button button-primary" target="_blank" href="' . esc_url( Docs::url( 'cards', array( 'filter' => $filter, 'per' => isset( $opts[ $per ] ) ? $per : 0, 'part' => $part ) ) ) . '">Genera le tessere (' . ( '' === $filter ? 'soci in carica' : ( MemberBook::IN_FORCE === $filter ? 'in carica' : 'cessati' ) ) . ')</a></form>', Html::allowed() );
		$hide_cf = \AssociazioneSemplice\Employees::sensitive_hidden(); // senza «Vedere dati riservati ed esportare» il codice fiscale non si mostra
		if ( ! $hide_cf ) {
			\AssociazioneSemplice\Employees::log_sensitive_read( 'book' ); // ogni lettura dei dati riservati è nel registro
		}
		echo '<p class="description">' . (int) $total . ( 1 === $total ? ' socio.</p>' : ' soci.</p>' );
		if ( $snap ) { // la fotografia ha solo i dati minimi: recapiti, domanda, quota e tutore non ci sono
			echo '<table class="widefat striped"><thead><tr><th>N.</th><th>Matricola</th><th>Cognome e nome</th><th>Tipo</th><th>Codice fiscale</th><th>Nascita</th><th>Residenza</th><th>Categoria</th><th>Delibera</th><th>Ingresso</th><th>Cessazione</th></tr></thead><tbody>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>N.</th><th>Matricola</th><th>Cognome e nome</th><th>Tipo</th><th>Codice fiscale</th><th>Nascita</th><th>Residenza e contatti</th><th>Domanda</th><th>Delibera</th><th>Ultima quota</th><th>Tutore</th><th>Categoria</th><th>Ingresso</th><th>Cessazione</th></tr></thead><tbody>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="14">Nessun socio.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$name   = $snap ? esc_html( $r['name'] ) : '<a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => $r['id'] ) ) ) . '">' . esc_html( $r['name'] ) . '</a>';
			$born   = trim( ( '' !== $r['birth_date'] ? self::date( $r['birth_date'] ) : '' ) . ( '' !== $r['birth_place'] ? ' · ' . esc_html( $r['birth_place'] ) : '' ) );
			$left   = $r['left_on'] ? self::date( $r['left_on'] ) . ( '' !== $r['left_reason'] ? ' · ' . esc_html( $r['left_reason'] ) : '' ) : '';
			$matr   = (int) $r['matricola'] > 0 ? (string) (int) $r['matricola'] : '';
			$middle = $snap
				? '<td>' . esc_html( $r['residence'] ) . '</td><td>' . esc_html( $r['level'] ) . '</td><td>' . self::date( $r['approved_on'] ) . '</td><td>' . self::date( $r['joined_on'] ) . '</td>'
				: '<td>' . esc_html( trim( $r['residence'] . ' ' . $r['email'] . ' ' . $r['phone'] ) ) . '</td><td>' . self::date( $r['applied_on'] ) . '</td><td>' . self::date( $r['approved_on'] ) . '</td><td>' . ( $r['fee_cents'] > 0 ? esc_html( \AssociazioneSemplice\Money::format( $r['fee_cents'] ) . ' ' . $r['fee_year'] ) : '' ) . '</td><td>' . esc_html( $r['guardian'] ) . '</td><td>' . esc_html( $r['level'] ) . '</td><td>' . self::date( $r['joined_on'] ) . '</td>';
			echo wp_kses( '<tr><td>' . (int) $r['n'] . '</td><td>' . esc_html( $matr ) . '</td><td>' . $name . '</td><td>' . esc_html( \AssociazioneSemplice\MemberBook::kind_label( (string) $r['kind'] ) ) . '</td><td>' . esc_html( $hide_cf ? '—' : $r['tax_code'] ) . '</td><td>' . $born . '</td>' . $middle . '<td>' . $left . '</td></tr>', Html::allowed() );
		}
		echo '</tbody></table>';
		if ( $pages > 1 ) { // il libro si sfoglia a pagine; l'anno fiscale e il filtro scelti restano
			$nav = array( 'year' => $year, 'filter' => $filter, 'version' => (int) $version );
			echo '<p class="tablenav asem-pager">';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( Ui::url( 'asem-book', array_merge( $nav, array( 'paged' => $paged - 1 ) ) ) ) . '">' . esc_html( \AssociazioneSemplice\Texts::t( '← Precedenti' ) ) . '</a> ';
			}
			echo esc_html( \AssociazioneSemplice\Texts::t( 'Pagina {n} di {tot}', array( 'n' => $paged, 'tot' => $pages ) ) ) . ' ';
			if ( $paged < $pages ) {
				echo '<a class="button" href="' . esc_url( Ui::url( 'asem-book', array_merge( $nav, array( 'paged' => $paged + 1 ) ) ) ) . '">' . esc_html( \AssociazioneSemplice\Texts::t( 'Successive →' ) ) . '</a>';
			}
			echo '</p>';
		}
		Ui::footer();
	}

	/** Riquadro nella scheda del socio: registra la cessazione. */
	public static function panel_left( array $p ): void {
		if ( ! \AssociazioneSemplice\MemberType::is_member( $p['type'] ) ) {
			return;
		}
		echo '<div class="asem-card"><h2>Libro soci</h2>';
		Ui::form_open( 'asem_member_left', Ui::url( 'asem-person', array( 'id' => (int) $p['id'] ) ) );
		echo wp_kses( Ui::hidden( 'id', $p['id'] ), Html::allowed() );
		echo wp_kses( '<p>Ingresso: <strong>' . self::date( (string) $p['joined_on'] ) . '</strong></p>', Html::allowed() );
		echo '<p>Cessazione <input type="date" name="left_on" value="' . esc_attr( (string) $p['left_on'] ) . '"> motivo <input type="text" name="left_reason" value="' . esc_attr( (string) $p['left_reason'] ) . '" placeholder="recesso, esclusione, decesso…" maxlength="190"> <button class="button">Salva</button></p>';
		Ui::form_close();
		echo '<p class="description">Lascia vuota la data per tenere il socio in carica. Il socio cessato resta nel libro soci con le sue date.</p></div>';
	}

	// ---------- Verbali ----------

	public static function render_minutes(): void {
		$view = Ui::get_int( 'view' );
		if ( $view || '1' === Ui::get_str( 'new' ) ) {
			self::minute_form( $view );
			return;
		}
		$kind = Ui::get_str( 'kind' );
		$year = Ui::get_int( 'year' );
		Ui::header( 'Verbali', '<a class="page-title-action" href="' . esc_url( Ui::url( 'asem-minutes', array( 'new' => 1 ) ) ) . '">Nuovo verbale</a>' );
		echo '<p class="description">Il libro dei verbali delle assemblee dei soci e delle riunioni del consiglio direttivo, numerati per tipo e anno. Da ogni verbale si stampa il PDF da firmare.</p>';
		$years = array();
		for ( $y = (int) substr( Db::today(), 0, 4 ); $y >= (int) substr( Db::today(), 0, 4 ) - 10; $y-- ) {
			$years[ $y ] = (string) $y;
		}
		echo wp_kses( '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-minutes"><select name="kind">' . Ui::options( Minutes::kinds(), $kind, 'Tutti i tipi' )
			. '</select> <select name="year">' . Ui::options( $years, $year ?: null, 'Tutti gli anni' ) . '</select> <button class="button">Filtra</button></form>', Html::allowed() );
		$rows  = Minutes::all( $kind ?: null, $year ?: null );
		$kinds = Minutes::kinds();
		echo '<table class="widefat striped"><thead><tr><th>N.</th><th>Data</th><th>Tipo</th><th>Titolo</th><th>Approvato</th><th>' . esc_html( Texts::t( 'Firma' ) ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">Nessun verbale.</td></tr>';
		}
		foreach ( $rows as $m ) {
			echo wp_kses( '<tr><td>' . esc_html( $m['number'] ) . '</td><td>' . self::date( $m['meeting_date'] ) . '</td><td>' . esc_html( $kinds[ $m['kind'] ] )
				. '</td><td><a href="' . esc_url( Ui::url( 'asem-minutes', array( 'view' => (int) $m['id'] ) ) ) . '">' . esc_html( $m['title'] ) . '</a></td><td>' . ( $m['approved_on'] ? self::date( $m['approved_on'] ) : '—' ) . '</td><td>' . esc_html( Texts::t( MinuteSignRules::label( $m['signed_kind'] ?? '' ) ) ) . '</td></tr>', Html::allowed() );
		}
		echo '</tbody></table>';
		Ui::footer();
	}

	private static function minute_form( int $id ): void {
		$m = $id ? Minutes::get( $id ) : null;
		Ui::header( $m ? 'Verbale ' . $m['number'] : 'Nuovo verbale', '<a class="page-title-action" href="' . esc_url( Ui::url( 'asem-minutes' ) ) . '">← Tutti i verbali</a>' );
		if ( $id && ! $m ) {
			echo '<p>Verbale non trovato.</p>';
			Ui::footer();
			return;
		}
		$v = function ( string $k, string $default = '' ) use ( $m ) {
			return $m ? (string) ( $m[ $k ] ?? '' ) : $default;
		};
		if ( $m ) {
			echo '<p><a class="button" target="_blank" href="' . esc_url( Docs::url( 'minute', array( 'id' => $id ) ) ) . '">Stampa il PDF</a></p>';
			self::signed_box( $m );
		}
		Ui::form_open( 'asem_minute_save', Ui::url( 'asem-minutes', $m ? array( 'view' => $id ) : array( 'new' => 1 ) ) );
		echo wp_kses( Ui::hidden( 'id', $id ), Html::allowed() );
		echo '<table class="form-table asem-form"><tbody>';
		echo wp_kses( '<tr><th>Tipo *</th><td><select name="kind">' . Ui::options( Minutes::kinds(), $v( 'kind', Minutes::ASSEMBLY ) ) . '</select></td></tr>', Html::allowed() );
		echo '<tr><th>Data *</th><td><input type="date" name="meeting_date" value="' . esc_attr( $v( 'meeting_date', Db::today() ) ) . '" required></td></tr>';
		echo '<tr><th>Luogo</th><td><input type="text" name="place" value="' . esc_attr( $v( 'place' ) ) . '" class="regular-text" maxlength="190"></td></tr>';
		echo '<tr><th>Titolo *</th><td><input type="text" name="title" value="' . esc_attr( $v( 'title' ) ) . '" class="large-text" maxlength="190" required></td></tr>';
		echo '<tr><th>Presenti</th><td><textarea name="attendees" rows="4" class="large-text">' . esc_textarea( $v( 'attendees' ) ) . '</textarea><p class="description">Nomi dei presenti, deleghe, numero dei soci presenti.</p></td></tr>';
		echo '<tr><th>Ordine del giorno</th><td><textarea name="agenda" rows="4" class="large-text">' . esc_textarea( $v( 'agenda' ) ) . '</textarea></td></tr>';
		echo '<tr><th>Svolgimento e deliberazioni *</th><td><textarea name="body" rows="16" class="large-text" required>' . esc_textarea( $v( 'body' ) ) . '</textarea></td></tr>';
		echo '<tr><th>Approvato il</th><td><input type="date" name="approved_on" value="' . esc_attr( $v( 'approved_on' ) ) . '"><p class="description">La data in cui il verbale è stato letto e approvato (di solito alla riunione successiva).</p></td></tr>';
		echo '</tbody></table>';
		submit_button( $m ? 'Salva' : 'Crea il verbale' );
		Ui::form_close();
		if ( $m ) {
			Ui::form_open( 'asem_minute_delete', Ui::url( 'asem-minutes' ), false, 'asem-confirm' );
			echo wp_kses( Ui::hidden( 'id', $id ) . '<button class="button button-link-delete" data-confirm="Eliminare questo verbale?">Elimina il verbale</button>', Html::allowed() );
			Ui::form_close();
		}
		Ui::footer();
	}

	/** Verbale firmato: stato, file ricaricato con impronta e firma digitale letta dal PDF, caricamento e ritiro. */
	private static function signed_box( array $m ): void {
		$id     = (int) $m['id'];
		$kind   = (string) ( $m['signed_kind'] ?? '' );
		$closed = \AssociazioneSemplice\YearLock::is_closed_date( (string) $m['meeting_date'] );
		echo '<div class="asem-card"><h2>' . esc_html( Texts::t( 'Verbale firmato' ) ) . '</h2>';
		echo '<p><strong>' . esc_html( Texts::t( 'Stato:' ) ) . '</strong> ' . esc_html( Texts::t( MinuteSignRules::label( $kind ) ) ) . '</p>';
		if ( '' === $kind ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Stampa il PDF, fallo firmare a presidente e segretario con lo strumento che avete (firma digitale, firma con la carta d\'identità elettronica, oppure a penna e poi scansione) e ricaricalo qui. Il programma lo conserva con la sua impronta.' ) ) . '</p>';
		} else {
			echo '<p><a class="button" target="_blank" href="' . esc_url( \AssociazioneSemplice\MinuteSignatures::url( $id ) ) . '">' . esc_html( Texts::t( 'Apri il verbale firmato' ) ) . '</a> <span class="description">' . esc_html( (string) $m['signed_name'] ) . ' · ' . esc_html( Texts::t( 'caricato il {date}', array( 'date' => mysql2date( 'd/m/Y H:i', (string) $m['signed_at'] ) ) ) ) . '</span></p>';
			echo '<p class="description">' . esc_html( Texts::t( 'Impronta SHA-256:' ) ) . ' <code>' . esc_html( (string) $m['signed_sha256'] ) . '</code></p>';
			if ( MinuteSignRules::DIGITAL === $kind ) {
				echo '<p>' . esc_html( Texts::t( 'Firma digitale trovata nel PDF:' ) ) . ' ' . esc_html( '' !== (string) $m['signed_info'] ? (string) $m['signed_info'] : Texts::t( 'nome e data non leggibili' ) ) . '</p>';
				echo '<p class="description">' . esc_html( Texts::t( 'Il programma legge nome e data come scritti nel file, ma non controlla la validità legale della firma: per quella apri il file con un servizio di verifica delle firme digitali (per esempio quello di AgID o del tuo fornitore di firma).' ) ) . '</p>';
			}
		}
		if ( '' !== $kind && $closed ) {
			echo '<p class="description">' . esc_html( Texts::t( 'Il verbale è di un anno fiscale chiuso: il file firmato già caricato non si cambia e non si toglie.' ) ) . '</p></div>';
			return;
		}
		Ui::form_open( 'asem_minute_signed_upload', Ui::url( 'asem-minutes', array( 'view' => $id ) ), true );
		echo wp_kses( Ui::hidden( 'id', $id ), Html::allowed() );
		echo '<p><label>' . esc_html( '' === $kind ? Texts::t( 'Carica il verbale firmato' ) : Texts::t( 'Sostituisci con un altro file' ) ) . ' <input type="file" name="signed" accept=".pdf,.jpg,.jpeg,.png" required></label> <button class="button button-primary">' . esc_html( Texts::t( 'Carica' ) ) . '</button></p>';
		echo '<p class="description">' . esc_html( Texts::t( 'PDF firmato digitalmente, oppure la scansione in PDF o la foto (JPG, PNG) del verbale firmato a penna.' ) ) . ( $closed ? ' ' . esc_html( Texts::t( 'L\'anno fiscale è chiuso: una volta caricato, il file non si potrà più cambiare.' ) ) : '' ) . '</p>';
		Ui::form_close();
		if ( '' !== $kind ) {
			Ui::form_open( 'asem_minute_signed_remove', Ui::url( 'asem-minutes', array( 'view' => $id ) ), false, 'asem-confirm' );
			echo wp_kses( Ui::hidden( 'id', $id ) . '<button class="button button-link-delete" data-confirm="' . esc_attr( Texts::t( 'Togliere il file firmato? Il verbale tornerà da firmare.' ) ) . '">' . esc_html( Texts::t( 'Togli il file firmato' ) ) . '</button>', Html::allowed() );
			Ui::form_close();
		}
		echo '</div>';
	}

}
