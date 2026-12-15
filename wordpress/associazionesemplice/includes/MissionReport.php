<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Relazione di missione (Mod. C del D.M. 5/3/2020, modelli di bilancio degli ETS), come nel gestionale. Pro, funzione «fiscal», spenta di partenza.
 * Un testo per ogni punto del modello e per anno fiscale; i numeri restano nel rendiconto, a cui i suggerimenti rimandano. Con l'anno chiuso
 * non si cambia. Titoli e ordine dei punti DA FAR CONTROLLARE AI CONSULENTI. I testi stanno nell'opzione OPTION (anno => punto => testo),
 * non caricata a ogni pagina e compresa nelle copie di sicurezza.
 */
final class MissionReport {

	const OPTION     = 'asem_mission_report';
	const MAX_LENGTH = 20000;

	/** Punto => [titolo, suggerimento]. */
	const SECTIONS = array(
		'generali' => array( '1. Informazioni generali sull\'ente', 'Missione, attività di interesse generale svolte, sezione del RUNTS, regime fiscale, sedi e luoghi delle attività.' ),
		'associati' => array( '2. Associati e loro partecipazione alla vita dell\'ente', 'Numero degli associati, attività svolte nei loro confronti, partecipazione alle assemblee.' ),
		'criteri' => array( '3. Criteri di valutazione', 'Criteri applicati nella valutazione delle voci del bilancio e nelle rettifiche di valore.' ),
		'immobilizzazioni' => array( '4. Movimenti delle immobilizzazioni', 'Costo, ammortamenti, acquisti, dismissioni dell\'anno: vedi l\'Inventario.' ),
		'impianto' => array( '5. Costi di impianto, di ampliamento e di sviluppo', 'Composizione e motivi dell\'iscrizione, se presenti.' ),
		'crediti_debiti' => array( '6. Crediti e debiti oltre cinque anni', 'Crediti e debiti con durata residua oltre cinque anni e debiti con garanzie reali.' ),
		'ratei_fondi' => array( '7. Ratei, risconti e altri fondi', 'Composizione delle voci «ratei e risconti» e «altri fondi».' ),
		'patrimonio' => array( '8. Patrimonio netto', 'Movimenti delle voci del patrimonio netto, origine, possibilità di utilizzo e destinazione.' ),
		'impegni' => array( '9. Impegni su fondi con finalità specifiche', 'Impegni di spesa o di reinvestimento di fondi o contributi ricevuti per una finalità: vedi Conti e fondi.' ),
		'liberali_condizionate' => array( '10. Debiti per erogazioni liberali condizionate', 'Erogazioni ricevute con una condizione non ancora avverata.' ),
		'rendiconto' => array( '11. Analisi del rendiconto gestionale', 'Principali componenti del rendiconto gestionale, per area di attività.' ),
		'erogazioni' => array( '12. Erogazioni liberali ricevute', 'Erogazioni liberali dell\'anno, anche in natura (beni ricevuti in dono).' ),
		'personale' => array( '13. Dipendenti e volontari', 'Numero medio dei dipendenti per categoria e dei volontari iscritti nel registro che operano in modo non occasionale.' ),
		'compensi' => array( '14. Compensi agli organi', 'Compensi all\'organo esecutivo, all\'organo di controllo e a chi fa la revisione legale.' ),
		'patrimoni_destinati' => array( '15. Patrimoni destinati a uno specifico affare', 'Elementi patrimoniali, finanziari ed economici, se presenti.' ),
		'parti_correlate' => array( '16. Operazioni con parti correlate', 'Operazioni con parti correlate non concluse a condizioni di mercato.' ),
		'avanzo' => array( '17. Destinazione dell\'avanzo o copertura del disavanzo', 'Proposta all\'assemblea: vedi il risultato nel rendiconto.' ),
		'andamento' => array( '18. Situazione dell\'ente e andamento della gestione', 'Andamento dell\'anno, risorse e loro impiego.' ),
		'evoluzione' => array( '19. Evoluzione prevedibile della gestione', 'Previsioni e mantenimento degli equilibri economici e finanziari.' ),
		'finalita' => array( '20. Modalità di perseguimento delle finalità statutarie', 'Come le attività dell\'anno hanno perseguito le finalità dello statuto.' ),
		'attivita_diverse' => array( '21. Contributo delle attività diverse', 'Contributo alla missione e carattere secondario e strumentale delle attività diverse.' ),
		'figurativi' => array( '22. Costi e proventi figurativi', 'Prospetto dei costi e proventi figurativi, se indicati in calce al rendiconto.' ),
		'retribuzioni' => array( '23. Differenza retributiva tra dipendenti', 'Rapporto tra la retribuzione annua lorda massima e minima dei dipendenti.' ),
		'raccolta_fondi' => array( '24. Raccolte fondi', 'Descrizione delle raccolte pubbliche di fondi dell\'anno e del loro rendiconto.' ),
	);

	public static function enabled(): bool {
		return Edition::has( 'fiscal' ) && ! empty( Settings::get( 'mission_report_on' ) );
	}

	/** @return array<string,string> punto => testo (vuoto se non scritto) */
	public static function texts( int $year ): array {
		$all  = get_option( self::OPTION, array() );
		$mine = is_array( $all ) && isset( $all[ $year ] ) && is_array( $all[ $year ] ) ? $all[ $year ] : array();
		$out  = array();
		foreach ( self::SECTIONS as $k => $_ ) {
			$out[ $k ] = isset( $mine[ $k ] ) ? (string) $mine[ $k ] : '';
		}
		return $out;
	}

	public static function closed( int $year ): bool {
		$fy = FiscalYears::get( $year );
		return $fy && 'closed' === (string) $fy['status'];
	}

	/**
	 * Salva i testi dei punti dati; un testo vuoto toglie il punto.
	 *
	 * @param array<string,string> $texts
	 * @throws \InvalidArgumentException
	 */
	public static function save( int $year, array $texts ): void {
		if ( self::closed( $year ) ) {
			throw new \InvalidArgumentException( Texts::t( 'L\'anno fiscale {anno} è chiuso: la relazione di missione non si cambia.', array( 'anno' => FiscalYears::label( $year ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		if ( $year < 2000 || $year > FiscalYears::current() ) {
			throw new \InvalidArgumentException( Texts::t( 'Anno non valido.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
		}
		$all     = get_option( self::OPTION, array() );
		$all     = is_array( $all ) ? $all : array();
		$mine    = isset( $all[ $year ] ) && is_array( $all[ $year ] ) ? $all[ $year ] : array();
		$changed = 0;
		foreach ( $texts as $k => $body ) {
			if ( ! isset( self::SECTIONS[ $k ] ) ) {
				continue;
			}
			$body = trim( sanitize_textarea_field( (string) $body ) );
			if ( mb_strlen( $body ) > self::MAX_LENGTH ) {
				throw new \InvalidArgumentException( Texts::t( 'Il punto «{punto}» è troppo lungo.', array( 'punto' => self::SECTIONS[ $k ][0] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno
			}
			if ( ( $mine[ $k ] ?? '' ) === $body ) {
				continue;
			}
			++$changed;
			if ( '' === $body ) {
				unset( $mine[ $k ] );
			} else {
				$mine[ $k ] = $body;
			}
		}
		if ( $mine ) {
			$all[ $year ] = $mine;
		} else {
			unset( $all[ $year ] );
		}
		update_option( self::OPTION, $all, false );
		Audit::log( 'mission_report.saved', 'fiscal_year', $year, array( 'year' => $year, 'sections' => $changed ) );
	}
}
