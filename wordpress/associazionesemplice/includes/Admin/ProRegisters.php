<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\AssocPolicies;
use AssociazioneSemplice\Attendance;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Docs;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\Insurance;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Statement;

defined( 'ABSPATH' ) || exit;

/** Registri delle funzioni aggiuntive (assicurazioni, presenze, rendiconto) e opzioni contabili. */
final class ProRegisters {

	public static function render_volunteers(): void {
		Ui::header( 'Assicurazioni' );
		$assoc = (bool) Settings::get( 'insurance_association' );
		$vols  = (bool) Settings::get( 'insurance_volunteers' );
		if ( ! $assoc && ! $vols ) {
			echo '<p>Le assicurazioni sono spente. Attivale da ' . Ui::page_link( 'asem-settings', 'Impostazioni' ) . ' (voce «Assicurazioni»): polizze dell\'associazione e registro delle assicurazioni dei volontari.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link già protetto da Ui::page_link
			Ui::footer();
			return;
		}
		if ( $assoc ) {
			self::policies_section();
		}
		if ( $vols ) {
			self::volunteers_section();
		}
		Ui::footer();
	}

	/** Polizze dell'associazione: responsabilità civile, infortuni dei soci, altre coperture. */
	private static function policies_section(): void {
		$statuses = AssocPolicies::statuses();
		$labels   = Insurance::status_labels();
		$kinds    = AssocPolicies::kinds();
		$cls      = array( Insurance::VALID => '', Insurance::EXPIRING => 'asem-warn', Insurance::EXPIRED => 'asem-neg', Insurance::NONE => 'asem-neg' );
		echo '<h2>Polizze dell\'associazione</h2><p class="description">La polizza generale dell\'associazione, a copertura dei soci e della responsabilità civile verso terzi per le attività svolte. '
			. 'Registra compagnia, numero, periodo di copertura, premio e massimale: la Bacheca ti avvisa se la responsabilità civile è scoperta o scade entro ' . (int) Insurance::SOON . ' giorni.</p>';
		echo '<table class="widefat striped"><thead><tr><th>Copertura</th><th>Polizza</th><th>Fino al</th><th>Stato</th></tr></thead><tbody>';
		foreach ( $statuses as $k => $st ) {
			$pol = $st['policy'];
			echo '<tr><td>' . esc_html( $kinds[ $k ] ) . '</td><td>' . ( $pol ? esc_html( $pol['company'] . ( '' !== (string) $pol['policy_no'] ? ' · n. ' . $pol['policy_no'] : '' ) . ( '' !== (string) $pol['coverage'] ? ' · ' . $pol['coverage'] : '' ) ) : '—' )
				. '</td><td>' . ( $pol ? RegistersPage::date( $pol['valid_to'] ) : '—' ) . '</td><td><span class="' . esc_attr( $cls[ $st['status'] ] ) . '">' . esc_html( $labels[ $st['status'] ] ) . '</span></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
		Ui::form_open( 'asem_policy_add', Ui::url( 'asem-volunteers' ) );
		echo '<h3>Registra una polizza dell\'associazione</h3><p><select name="kind">' . Ui::options( $kinds, AssocPolicies::RC ) . '</select> <input type="text" name="company" placeholder="Compagnia" required> <input type="text" name="policy_no" placeholder="N. polizza" size="14"> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper o numeri interi
			. 'dal <input type="date" name="valid_from" value="' . esc_attr( Db::today() ) . '" required> al <input type="date" name="valid_to" required></p>'
			. '<p><input type="text" name="premium" placeholder="Premio € (facoltativo)" size="18" inputmode="decimal"> <input type="text" name="coverage" placeholder="Massimale / descrizione (facoltativo)" class="regular-text" maxlength="255"> <button class="button button-primary">Registra la polizza</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		Ui::form_close();
		$all = AssocPolicies::all();
		if ( $all ) {
			echo '<details><summary>Tutte le polizze registrate (' . count( $all ) . ')</summary><table class="widefat striped"><thead><tr><th>Tipo</th><th>Compagnia</th><th>N.</th><th>Periodo</th><th>Premio</th><th>Massimale</th><th></th></tr></thead><tbody>';
			foreach ( $all as $x ) {
				echo '<tr><td>' . esc_html( $kinds[ $x['kind'] ] ?? $x['kind'] ) . '</td><td>' . esc_html( $x['company'] ) . '</td><td>' . esc_html( (string) $x['policy_no'] ) . '</td><td>' . RegistersPage::date( $x['valid_from'] ) . ' – ' . RegistersPage::date( $x['valid_to'] ) // phpcs:ignore WordPress.Security.EscapeOutput
					. '</td><td>' . ( null === $x['premium_cents'] ? '—' : esc_html( Money::format( (int) $x['premium_cents'] ) ) ) . '</td><td>' . esc_html( (string) $x['coverage'] ) . '</td><td>';
				Ui::form_open( 'asem_policy_delete', Ui::url( 'asem-volunteers' ), false, 'asem-inline' );
				echo Ui::hidden( 'id', $x['id'] ) . '<button class="button-link-delete" data-confirm="Eliminare questa polizza?">elimina</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
				Ui::form_close();
				echo '</td></tr>';
			}
			echo '</tbody></table></details>';
		}
	}

	private static function volunteers_section(): void {
		echo '<h2>Volontari</h2>';
		$rows   = Insurance::register();
		$labels = Insurance::status_labels();
		$cls    = array( Insurance::VALID => '', Insurance::EXPIRING => 'asem-warn', Insurance::EXPIRED => 'asem-neg', Insurance::NONE => 'asem-neg' );
		echo '<p class="description">I soci volontari con la loro assicurazione: chi svolge attività in modo continuativo deve essere coperto. '
			. 'Registra qui la polizza (compagnia, numero e periodo di copertura): il registro segnala chi è senza copertura o in scadenza entro ' . (int) Insurance::SOON . ' giorni.</p>';
		echo '<p>' . RegistersPage::downloads( 'volunteers', array() ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<table class="widefat striped"><thead><tr><th>Volontario</th><th>Polizza</th><th>Copertura fino al</th><th>Stato</th><th>Registra una polizza</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5">Nessun volontario.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$p   = $r['person'];
			$pol = $r['policy'];
			echo '<tr><td><a href="' . esc_url( Ui::url( 'asem-person', array( 'id' => (int) $p['id'] ) ) ) . '">' . esc_html( trim( $p['last_name'] . ' ' . $p['first_name'] ) ) . '</a></td>'
				. '<td>' . ( $pol ? esc_html( $pol['company'] . ( '' !== (string) $pol['policy_no'] ? ' · n. ' . $pol['policy_no'] : '' ) ) : '—' ) . '</td>'
				. '<td>' . ( $pol ? RegistersPage::date( $pol['valid_to'] ) : '—' ) . '</td><td><span class="' . esc_attr( $cls[ $r['status'] ] ) . '">' . esc_html( $labels[ $r['status'] ] ) . '</span></td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_open( 'asem_insurance_add', Ui::url( 'asem-volunteers' ), false, 'asem-inline' );
			echo Ui::hidden( 'person_id', $p['id'] ) . '<input type="text" name="company" placeholder="Compagnia" size="14" required> <input type="text" name="policy_no" placeholder="N. polizza" size="10"> dal <input type="date" name="valid_from" value="' . esc_attr( Db::today() ) . '" required> al <input type="date" name="valid_to" required> <button class="button">Aggiungi</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_close();
			$all = Insurance::for_person( (int) $p['id'] );
			if ( count( $all ) > 0 ) {
				echo '<details><summary class="description">Polizze registrate (' . count( $all ) . ')</summary><ul>';
				foreach ( $all as $x ) {
					echo '<li>' . esc_html( $x['company'] . ( '' !== (string) $x['policy_no'] ? ' n. ' . $x['policy_no'] : '' ) ) . ' · ' . RegistersPage::date( $x['valid_from'] ) . ' – ' . RegistersPage::date( $x['valid_to'] ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput
					Ui::form_open( 'asem_insurance_delete', Ui::url( 'asem-volunteers' ), false, 'asem-inline' );
					echo Ui::hidden( 'id', $x['id'] ) . '<button class="button-link-delete" data-confirm="Eliminare questa polizza?">elimina</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
					Ui::form_close();
					echo '</li>';
				}
				echo '</ul></details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	// ---------- Presenze ----------

	/** Presenze del mese a matrice: le persone in verticale, le lezioni in orizzontale, una sola registrazione per tutto il mese. */
	private static function attendance_matrix( array $a, string $ym, string $first, string $last, string $today ): void {
		$m = Attendance::matrix( $a, $first, $last );
		if ( ! $m['dates'] ) {
			echo '<p class="description">In questo mese non ci sono lezioni.</p>';
			return;
		}
		if ( ! $m['people'] ) {
			echo '<p class="description">Nessun iscritto o prenotato in questo mese.</p>';
			return;
		}
		Ui::form_open( 'asem_attendance_matrix_save', Ui::url( 'asem-attendance', array( 'activity' => (int) $a['id'], 'ym' => $ym, 'view' => 'matrix' ) ) );
		echo Ui::hidden( 'activity_id', (int) $a['id'] ) . Ui::hidden( 'ym', $ym ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>Persona</th>';
		foreach ( $m['dates'] as $d ) {
			echo '<th style="text-align:center">' . esc_html( ( new \DateTimeImmutable( $d ) )->format( 'd/m' ) ) . ( $d > $today ? '<br><span class="description">da fare</span>' : Ui::hidden( 'dates[]', $d ) ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tr></thead><tbody>';
		foreach ( $m['people'] as $pid => $name ) {
			echo '<tr><td>' . esc_html( $name ) . ( empty( $m['trial'][ $pid ] ) ? '' : ' <span class="description">(prova)</span>' ) . '</td>';
			foreach ( $m['dates'] as $d ) {
				if ( empty( $m['expected'][ $d ][ $pid ] ) ) {
					echo '<td style="text-align:center">—</td>';
				} elseif ( $d > $today ) {
					echo '<td style="text-align:center"><span class="description">·</span></td>';
				} else {
					echo '<td style="text-align:center"><input type="checkbox" name="present[' . esc_attr( $d ) . '][]" value="' . (int) $pid . '"' . checked( ! empty( $m['marks'][ $d ][ $pid ] ), true, false ) . '></td>';
				}
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><p class="description">Spunta chi era presente. Una lezione mai registrata e lasciata senza spunte resta da compilare.</p><p><button class="button button-primary">Registra le presenze</button></p>';
		Ui::form_close();
	}

	public static function render_attendance(): void {
		$aid   = Ui::get_int( 'activity' );
		$today = Db::today();
		$ym    = preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', Ui::get_str( 'ym' ) ) ? Ui::get_str( 'ym' ) : substr( $today, 0, 7 );
		$date  = Ui::get_str( 'date' );
		Ui::header( 'Registro presenze' );
		$acts = array();
		foreach ( Plugin::activities()->all_for_select() as $a ) {
			$acts[ $a['id'] ] = $a['name'] . ' (' . $a['social_year'] . ')';
		}
		echo '<p class="description">Per ogni lezione di un corso (o data di un evento) segna chi era presente. Il registro si compila a lezione fatta e si stampa per periodo.</p>';
		echo '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-attendance"><select name="activity">' . Ui::options( $acts, $aid ?: null, '— scegli il corso o l\'evento —' ) . '</select> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper o numeri interi
			. '<input type="month" name="ym" value="' . esc_attr( $ym ) . '"> <button class="button">Mostra le lezioni</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
		$a = $aid ? Plugin::activities()->get( $aid ) : null;
		if ( ! $a || ! \AssociazioneSemplice\Employees::only_allowed_kinds( array( $a ) ) ) { // anche con l'indirizzo scritto a mano: solo i tipi che il dipendente può vedere
			Ui::footer();
			return;
		}
		$first = $ym . '-01';
		$last  = ( new \DateTimeImmutable( $first ) )->modify( 'last day of this month' )->format( 'Y-m-d' );
		$dates = Attendance::lesson_dates( $a, $first, $last );
		echo '<h2>' . esc_html( $a['name'] ) . ' — ' . esc_html( Ui::month( $ym ) ) . '</h2>';
		if ( \AssociazioneSemplice\Edition::has( 'attestati' ) && \AssociazioneSemplice\Attestati::enabled( $aid ) ) { // attestati di partecipazione: partecipanti, soglia, scarico e invio per email
			echo '<p><a class="button asem-attestati-link" href="' . esc_url( AttestatiPage::url( $aid ) ) . '">' . esc_html( \AssociazioneSemplice\Texts::t( 'Attestati di partecipazione' ) ) . '</a></p>';
		}
		$view = 'matrix' === Ui::get_str( 'view' ) ? 'matrix' : 'day';
		echo '<p><a class="button' . ( 'day' === $view ? ' button-primary' : '' ) . '" href="' . esc_url( Ui::url( 'asem-attendance', array( 'activity' => $aid, 'ym' => $ym ) ) ) . '">Per giornata</a> '
			. '<a class="button' . ( 'matrix' === $view ? ' button-primary' : '' ) . '" href="' . esc_url( Ui::url( 'asem-attendance', array( 'activity' => $aid, 'ym' => $ym, 'view' => 'matrix' ) ) ) . '">A calendario (date in orizzontale)</a></p>';
		if ( 'matrix' === $view ) {
			self::attendance_matrix( $a, $ym, $first, $last, $today );
			$date = '';
		}
		if ( 'matrix' === $view ) {
			// vista a calendario: sotto
		} elseif ( ! $dates ) {
			echo '<p class="description">In questo mese non ci sono lezioni.</p>';
		} else {
			echo '<p>';
			foreach ( $dates as $d ) {
				$done = (bool) Attendance::marks( $aid, $d );
				echo '<a class="button' . ( $d === $date ? ' button-primary' : '' ) . '" href="' . esc_url( Ui::url( 'asem-attendance', array( 'activity' => $aid, 'ym' => $ym, 'date' => $d ) ) ) . '">' . esc_html( ( new \DateTimeImmutable( $d ) )->format( 'd/m' ) ) . ( $done ? ' ✓' : '' ) . '</a> ';
			}
			echo '</p>';
		}
		if ( $date && in_array( $date, $dates, true ) ) {
			$roster = Attendance::roster( $a, $date );
			$marks  = Attendance::marks( $aid, $date );
			echo '<div class="asem-card"><h3>Lezione del ' . RegistersPage::date( $date ) . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput
			if ( $date > $today ) {
				echo '<p class="description">La lezione non si è ancora tenuta: le presenze si registrano a lezione fatta.</p>';
			} elseif ( ! $roster ) {
				echo '<p class="description">Nessun iscritto o prenotato per questa data.</p>';
			} else {
				Ui::form_open( 'asem_attendance_save', Ui::url( 'asem-attendance', array( 'activity' => $aid, 'ym' => $ym, 'date' => $date ) ) );
				echo Ui::hidden( 'activity_id', $aid ) . Ui::hidden( 'date', $date ) . '<ul>'; // phpcs:ignore WordPress.Security.EscapeOutput
				foreach ( $roster as $r ) {
					$on = $marks ? ! empty( $marks[ (int) $r['id'] ] ) : true; // prima registrazione: tutti presenti, si tolgono gli assenti
					echo '<li><label><input type="checkbox" name="present[]" value="' . (int) $r['id'] . '"' . checked( $on, true, false ) . '> ' . esc_html( trim( $r['last_name'] . ' ' . $r['first_name'] ) ) . ( empty( $r['trial'] ) ? '' : ' <span class="description">(prova)</span>' ) . ( isset( $r['slot'] ) ? ' <span class="description">(' . esc_html( '' !== $r['slot'] ? 'turno ' . $r['slot'] : 'senza turno' ) . ')</span>' : '' ) . '</label></li>';
				}
				echo '</ul><p><button class="button button-primary">Registra le presenze</button></p>';
				Ui::form_close();
			}
			echo '</div>';
		}
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', Ui::get_str( 'from' ) ) ? Ui::get_str( 'from' ) : \AssociazioneSemplice\FiscalYears::range( \AssociazioneSemplice\FiscalYears::current() )[0]; // inizio dell'anno fiscale in corso
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', Ui::get_str( 'to' ) ) ? Ui::get_str( 'to' ) : $today;
		echo '<h2>Riepilogo del periodo</h2>';
		echo '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-attendance"><input type="hidden" name="activity" value="' . (int) $aid . '"><input type="hidden" name="ym" value="' . esc_attr( $ym ) . '">'
			. 'dal <input type="date" name="from" value="' . esc_attr( $from ) . '"> al <input type="date" name="to" value="' . esc_attr( $to ) . '"> <button class="button">Aggiorna</button> '
			. RegistersPage::downloads( 'attendance', array( 'activity' => $aid, 'from' => $from, 'to' => $to ) ) . '</form>'; // phpcs:ignore WordPress.Security.EscapeOutput
		$s = Attendance::summary( $aid, $from, $to );
		echo '<p class="description">' . count( $s['dates'] ) . ' lezioni registrate.</p>';
		echo '<table class="widefat striped"><thead><tr><th>Persona</th><th>Presenze</th><th>Lezioni</th><th>%</th></tr></thead><tbody>';
		if ( ! $s['people'] ) {
			echo '<tr><td colspan="4">Nessuna presenza registrata nel periodo.</td></tr>';
		}
		foreach ( $s['people'] as $p ) {
			echo '<tr><td>' . esc_html( trim( $p['last_name'] . ' ' . $p['first_name'] ) ) . '</td><td>' . (int) $p['presenze'] . '</td><td>' . (int) $p['totale'] . '</td><td>' . ( $p['totale'] ? (int) round( 100 * $p['presenze'] / $p['totale'] ) . '%' : '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		Ui::footer();
	}

	// ---------- Rendiconto ----------

	public static function render_statement(): void {
		if ( Admin::reports_off( 'Rendiconto per cassa' ) ) {
			return;
		}
		$years = Statement::years();
		$year  = Ui::get_int( 'year', $years[0] );
		$year  = in_array( $year, $years, true ) ? $year : $years[0];
		Ui::header( 'Rendiconto per cassa (Mod. D)' );
		echo '<p class="description">Il rendiconto dell\'anno fiscale costruito dalla prima nota: entrate e uscite per area, confronto con l\'anno precedente, avanzo o disavanzo, cassa e conti. '
			. 'Le aree seguono la «voce di rendiconto» di ogni voce. Stampa il PDF, aggiungi la relazione e fai firmare tesoriere e presidente; il commercialista può verificarlo prima dell\'approvazione.</p>';
		$labels  = array();
		foreach ( $years as $y ) {
			$labels[ $y ] = FiscalYears::label( $y );
		}
		$version = Ui::get_int( 'version' );
		$version = $version > 0 && null !== FiscalYears::closure_version( $year, $version ) ? $version : null;
		$s       = Statement::data( $year, $version );
		$snap    = $s['snapshot'] ?? null; // anno fiscale chiuso e fotografato: si legge la fotografia, non si ricalcola
		$cl      = FiscalYears::current_closure( $year );
		$col_cur = $snap ? (string) $snap['label'] : FiscalYears::label( $year );
		$col_prv = $snap ? (string) $snap['prev_label'] : FiscalYears::label( $year - 1 );
		echo '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-statement"><select name="year">' . Ui::options( $labels, $year ) . '</select> <button class="button">Mostra</button> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html già protetto dagli helper o numeri interi
			. '<a class="button button-primary" target="_blank" href="' . esc_url( Docs::url( 'statement', array( 'year' => $year ) + ( $snap ? array( 'version' => (int) $snap['version'] ) : array() ) ) ) . '">' . ( $snap ? 'PDF emesso ' . esc_html( $snap['number_text'] ) : 'PDF del rendiconto (bozza)' ) . '</a></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( $snap ) {
			echo '<p class="description"><strong>' . 'Rendiconto definitivo ' . esc_html( $snap['text'] ) . ' (' . esc_html( $snap['number_text'] ) . ', chiusura n. ' . (int) $snap['version'] . ( $snap['superseded'] ? ', poi riaperta' : '' ) . ').</strong> '
				. ( $snap['retroactive'] ? 'Emesso il ' . esc_html( \AssociazioneSemplice\StatementSnapshot::dmy( (string) $snap['issued_at'] ) ) . ' per un anno già chiuso: i dati sono quelli di quel giorno, non quelli della chiusura; le voci per area sono quelle attuali. ' : 'Emesso e bloccato alla chiusura dell\'anno fiscale ' . esc_html( (string) $snap['label'] ) . ': non cambia più. ' )
				. ( $snap['superseded'] ? 'È una chiusura precedente: l\'anno fiscale è stato riaperto.' : 'Per correggerlo riapri l\'anno fiscale da ' . Ui::page_link( 'asem-years', 'Anni fiscali' ) . ': alla nuova chiusura nasce un nuovo rendiconto e questo resta come versione precedente.' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- i valori passano da esc_html e dagli helper
		} elseif ( $cl ) {
			echo '<p class="description"><strong>Anno chiuso prima che esistessero i documenti definitivi:</strong> i dati qui sotto sono quelli di oggi e possono cambiare. Dalla pagina degli ' . Ui::page_link( 'asem-years', 'anni fiscali' ) . ' puoi emetterli ora.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- indirizzo già protetto
		}
		$others = array();
		foreach ( FiscalYears::closures( $year ) as $c ) {
			if ( ( ! $snap || (int) $c['version'] !== (int) $snap['version'] ) && null !== \AssociazioneSemplice\StatementSnapshot::row_for_closure( (int) $c['id'] ) ) {
				$others[] = '<a href="' . esc_url( Ui::url( 'asem-statement', array( 'year' => $year, 'version' => (int) $c['version'] ) ) ) . '">chiusura n. ' . (int) $c['version'] . ( 'superseded' === $c['status'] ? ' (poi riaperta)' : '' ) . '</a>';
			}
		}
		if ( $others ) {
			echo '<p class="description">Altre versioni del rendiconto di questo anno fiscale, conservate dopo una riapertura: ' . implode( ' · ', $others ) . '.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- indirizzi già protetti
		}
		$show = function ( string $label, array $groups, array $total ) use ( $col_cur, $col_prv ) {
			echo '<h2>' . esc_html( $label ) . '</h2><table class="widefat striped"><thead><tr><th></th><th style="text-align:right">' . esc_html( $col_prv ) . '</th><th style="text-align:right">' . esc_html( $col_cur ) . '</th></tr></thead><tbody>';
			foreach ( $groups as $g ) {
				echo '<tr><td><strong>' . esc_html( $g['group'] ) . '</strong></td><td style="text-align:right"><strong>' . Ui::money( $g['prev'] ) . '</strong></td><td style="text-align:right"><strong>' . Ui::money( $g['cur'] ) . '</strong></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
				foreach ( $g['lines'] as $l ) {
					echo '<tr><td style="padding-left:24px">' . esc_html( $l['name'] ) . '</td><td style="text-align:right">' . Ui::money( $l['prev'] ) . '</td><td style="text-align:right">' . Ui::money( $l['cur'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
			}
			echo '<tr><td><strong>Totale</strong></td><td style="text-align:right"><strong>' . Ui::money( $total['prev'] ) . '</strong></td><td style="text-align:right"><strong>' . Ui::money( $total['cur'] ) . '</strong></td></tr></tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput
		};
		$show( 'Entrate', $s['income'], $s['total_income'] );
		if ( ! empty( $s['net_of_reversals'] ) ) {
			echo '<p class="description">' . esc_html( \AssociazioneSemplice\Texts::t( 'Le entrate sono al netto degli storni: restituzioni di quote e contributi già incassati.' ) ) . '</p>';
		}
		$show( 'Uscite', $s['expenses'], $s['total_expense'] );
		echo '<p><strong>' . ( $s['result']['cur'] >= 0 ? 'Avanzo' : 'Disavanzo' ) . ' di gestione ' . esc_html( $col_cur ) . ':</strong> ' . Ui::money( $s['result']['cur'] ) . ' <span class="description">(' . esc_html( $col_prv ) . ': ' . esc_html( Money::format( $s['result']['prev'] ) ) . ')</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<h2>Cassa e conti</h2><table class="widefat striped asem-fullw"><thead><tr><th></th><th style="text-align:right">Iniziale</th><th style="text-align:right">Finale</th></tr></thead><tbody>';
		foreach ( $s['accounts'] as $a ) {
			echo '<tr><td>' . esc_html( $a['name'] ) . '</td><td style="text-align:right">' . Ui::money( $a['opening'] ) . '</td><td style="text-align:right">' . Ui::money( $a['closing'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<tr><td><strong>Totale</strong></td><td style="text-align:right"><strong>' . Ui::money( $s['opening_total'] ) . '</strong></td><td style="text-align:right"><strong>' . Ui::money( $s['closing_total'] ) . '</strong></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( 0 !== (int) ( $s['funds_total'] ?? 0 ) ) { // a fine anno, la parte dei saldi vincolata nei fondi (sì del titolare, 4/12/2026)
			echo '<tr><td>' . esc_html( \AssociazioneSemplice\Texts::t( 'di cui vincolato nei fondi (rimborsi ai volontari)' ) ) . '</td><td></td><td style="text-align:right">' . Ui::money( (int) $s['funds_total'] ) . '</td></tr><tr><td><strong>' . esc_html( \AssociazioneSemplice\Texts::t( 'Disponibilità reale' ) ) . '</strong></td><td></td><td style="text-align:right"><strong>' . Ui::money( (int) $s['available'] ) . '</strong></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
		echo '<h2>Relazione sull\'andamento della gestione</h2>';
		if ( $cl || $snap ) { // anno fiscale chiuso: la relazione è nella fotografia e non si cambia
			echo '<p>' . ( '' !== trim( (string) $s['notes'] ) ? nl2br( esc_html( (string) $s['notes'] ) ) : '<em>Nessuna relazione scritta.</em>' ) . '</p><p class="description">L\'anno fiscale è chiuso: la relazione è quella emessa alla chiusura. Per cambiarla riapri l\'anno fiscale da ' . Ui::page_link( 'asem-years', 'Anni fiscali' ) . '.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			Ui::form_open( 'asem_statement_notes', Ui::url( 'asem-statement', array( 'year' => $year ) ) );
			echo Ui::hidden( 'year', $year ) . '<p><textarea name="notes" rows="8" class="large-text" maxlength="' . (int) Statement::MAX_NOTES . '">' . esc_textarea( $s['notes'] ) . '</textarea></p><p class="description">Compare in fondo al PDF, prima delle firme.</p><p><button class="button button-primary">Salva la relazione</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_close();
		}
		Ui::footer();
	}

	public static function render_accounting(): void {
		Ui::header( 'Opzioni contabili' );
		Ui::form_open( 'asem_save_acct', Ui::url( 'asem-acct' ) );
		echo '<p><label><input type="checkbox" name="reports_enabled" value="1"' . checked( ! empty( Settings::get( 'reports_enabled' ) ), true, false ) . '> <strong>Report e rendiconto</strong></label><br>'
			. '<span class="description">Mostra le schede «Report» e «Rendiconto» in Contabilità (valutazione dell\'anno delle attività, rendiconto per cassa in PDF). Spegnile se la contabilità la tiene qualcun altro: la prima nota resta.</span></p>';
		if ( method_exists( \AssociazioneSemplice\ReportService::class, 'cash_only' ) ) { // opzione del 4/12/2026: su un gratuito più vecchio non c'è
			echo '<p><input type="hidden" name="cash_basis_shown" value="1"><label><input type="checkbox" name="cash_basis" value="1"' . checked( ! empty( Settings::get( 'cash_basis' ) ), true, false ) . '> <strong>Gestione per cassa pura</strong></label><br>'
				. '<span class="description">Di partenza il rendiconto dell\'associazione è per competenza: gli accantonamenti per i rimborsi ai volontari contano nell\'anno in cui si fanno, e accanto c\'è il rendiconto per cassa per il commercialista. Con questa opzione c\'è solo la vista per cassa: entrate e uscite contano quando i soldi entrano ed escono. I fondi continuano a dire quanto si deve ai volontari.</span></p>';
		}
		echo '<p><button class="button button-primary">Salva</button></p>';
		Ui::form_close();
		echo '<h2>Dove sono le altre impostazioni contabili</h2><ul>'
			. '<li><a href="' . esc_url( Ui::url( 'asem-settings' ) ) . '">Soci e quote</a>: quota associativa, livelli di socio, sconto del nucleo familiare.</li>'
			. '<li><a href="' . esc_url( Ui::url( 'asem-years' ) ) . '">Anni fiscali</a>: apertura e chiusura degli anni fiscali.</li>'
			. '<li><a href="' . esc_url( Ui::url( 'asem-accounts' ) ) . '">Conti e fondi</a>: cassa, banca, POS e fondi per i rimborsi ai volontari.</li>'
			. '<li><a href="' . esc_url( Ui::url( 'asem-comms' ) ) . '">Privacy, regolamento e ricevute</a>: riga in fondo alla ricevuta, promemoria dei pagamenti.</li></ul>';
		Ui::footer();
	}
}
