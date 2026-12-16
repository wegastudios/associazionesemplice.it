<?php
namespace AssociazioneSemplice;

defined( 'ABSPATH' ) || exit;

/**
 * Il tesserato sportivo: partecipa alle attività senza essere socio. Non entra nel libro soci, non vota, non ha cariche e non conta nei dati per il RUNTS.
 * La sua tessera vale una stagione sportiva (dal mese scelto in Impostazioni, di partenza settembre) e si rinnova con una quota propria, incassata su una
 * voce di entrata separata dalle quote associative.
 *
 * Chi passa da socio a tesserato resta nel libro soci con la data di uscita (people.ex_member_on, ex_member_type, ex_member_reason).
 */
final class Athletes {

	const CATEGORY_OPTION = 'asem_athlete_category'; // id della voce «Quota di tesseramento sportivo»: nasce al primo incasso
	const CATEGORY_NAME   = 'Quota di tesseramento sportivo';
	const SEASON_MONTH    = 9; // la stessa partenza proposta per le tessere degli enti sportivi ({@see AffiliationRules::default_season()})

	const EX_LEFT  = 'left';  // era socio: nel libro soci resta la riga, con l'uscita
	const EX_ERROR = 'error'; // era registrato come socio per errore: la riga esce dal libro soci

	/** Mese di inizio della stagione sportiva. */
	public static function start_month(): int {
		return max( 1, min( 12, (int) Settings::get( 'athlete_season_month' ) ) );
	}

	/** La stagione sportiva di una data (oggi se manca). */
	public static function season( ?string $date = null ): SocialYear {
		return SocialYear::for_date( $date ?? Db::today(), self::start_month() );
	}

	/** Mese di inizio della tessera di questo tipo di persona. */
	public static function card_start_month( string $type ): int {
		return MemberType::ATHLETE === $type ? self::start_month() : Settings::membership_start_month();
	}

	/** Anno della tessera di questo tipo di persona: la stagione per il tesserato, l'anno della tessera associativa per gli altri. */
	public static function card_year( string $type, ?string $date = null ): SocialYear {
		return MemberType::ATHLETE === $type ? self::season( $date ) : Settings::membership_year( $date );
	}

	/** Nome della quota di questo tipo di persona. */
	public static function fee_name( string $type ): string {
		return MemberType::ATHLETE === $type ? 'Quota di tesseramento' : 'Quota associativa';
	}

	/** Id della voce delle quote dei tesserati, 0 se non c'è ancora. */
	public static function category_id(): int {
		$id = (int) get_option( self::CATEGORY_OPTION, 0 );
		if ( $id <= 0 ) {
			return 0;
		}
		if ( RequestMemo::has( 'athlete_category', $id ) ) {
			return (int) RequestMemo::get( 'athlete_category', $id );
		}
		$db    = Db::db();
		$found = (int) $db->get_var( $db->prepare( 'SELECT id FROM ' . Db::t( 'categories' ) . " WHERE id = %d AND kind = 'membership' AND deleted_at IS NULL", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nome tabella interno
		return (int) RequestMemo::put( 'athlete_category', $id, $found, array( Db::t( 'categories' ) ) );
	}

	/** La voce delle quote dei tesserati: creata la prima volta che serve. Il nome e la sezione del rendiconto si cambiano come per le altre voci. */
	public static function ensure_category(): int {
		$id = self::category_id();
		if ( $id > 0 ) {
			return $id;
		}
		$db = Db::db();
		$db->insert( Db::t( 'categories' ), array( 'name' => self::CATEGORY_NAME, 'kind' => 'membership', 'fiscal_group' => 'Entrate da attività di interesse generale' ) );
		$id = (int) $db->insert_id;
		wp_cache_delete( self::CATEGORY_OPTION, 'options' ); // se un incasso precedente è stato annullato dal database, la memoria può ricordare una voce che non esiste
		delete_option( self::CATEGORY_OPTION );
		add_option( self::CATEGORY_OPTION, $id, '', false );
		return $id;
	}

	/**
	 * Conto di partenza della partita doppia per una voce: quello della sua natura, tranne per le quote dei tesserati, che non essendo associati
	 * partono dai ricavi verso terzi. Da far controllare ai consulenti: l'ente lo cambia nel piano dei conti.
	 */
	public static function account_for( int $category_id, string $kind, bool $income ): string {
		if ( $income && 'membership' === $kind && $category_id > 0 && self::category_id() === $category_id ) {
			return 'RG.A.R7';
		}
		return ChartOfAccounts::default_for( $kind, $income );
	}

	/**
	 * Condizione per sommare solo le quote del tipo attuale della persona: un tesserato diventato socio paga la quota associativa per intero,
	 * quanto versato per il tesseramento non conta (e viceversa). `t` sono i movimenti, `c` le voci.
	 */
	public static function fee_where(): string {
		return ' AND (c.id = ' . self::category_id() . ') = EXISTS (SELECT 1 FROM ' . Db::t( 'people' ) . " ath WHERE ath.id = t.person_id AND ath.type = '" . MemberType::ATHLETE . "')";
	}

	/** Tesserati con la tessera valida oggi. */
	public static function count_active(): int {
		$db    = Db::db();
		$today = Db::today();
		return (int) $db->get_var(
			$db->prepare(
				'SELECT COUNT(DISTINCT p.id) FROM ' . Db::t( 'people' ) . ' p JOIN ' . Db::t( 'memberships' ) . ' m ON m.person_id = p.id AND m.deleted_at IS NULL AND m.valid_from <= %s AND m.valid_to >= %s '
				. 'WHERE p.deleted_at IS NULL AND p.application_status IS NULL AND p.suspended_at IS NULL AND p.type = %s',
				$today,
				$today,
				MemberType::ATHLETE
			)
		);
	}

	// ---------- Passaggi tra socio e tesserato ----------

	/** Le colonne dell'uscita dal libro soci per chi da socio diventa tesserato. @throws \InvalidArgumentException */
	public static function leave_fields( array $current, string $how ): array {
		if ( ! empty( $current['board_role'] ) ) {
			throw new \InvalidArgumentException( 'Ha una carica nel consiglio direttivo: toglila prima di farne un tesserato sportivo, che non può avere cariche.' );
		}
		if ( Plugin::people()->guests_of( (int) $current['id'] ) ) {
			throw new \InvalidArgumentException( 'Ha degli ospiti collegati: un tesserato sportivo non può ospitare. Eliminali o spostali prima.' );
		}
		$out = array( 'level_id' => null, 'family_head_id' => null, 'left_on' => null, 'left_reason' => null );
		if ( ! empty( $current['left_on'] ) ) { // aveva già lasciato l'associazione e torna come tesserato: nel libro resta la sua uscita vera
			return $out + array( 'suspended_at' => null, 'ex_member_on' => $current['left_on'], 'ex_member_type' => $current['type'], 'ex_member_reason' => $current['left_reason'] );
		}
		if ( self::EX_ERROR === $how ) {
			return $out + array( 'ex_member_on' => null, 'ex_member_type' => null, 'ex_member_reason' => null );
		}
		YearLock::assert_date_open( Db::today() );
		return $out + array( 'ex_member_on' => Db::today(), 'ex_member_type' => $current['type'], 'ex_member_reason' => 'Passato a tesserato sportivo (non socio)' );
	}

	/** Un tesserato diventa socio: la tessera di stagione non vale come quota associativa, quindi quella ancora valida si chiude (gli incassi restano). */
	public static function end_season_cards( int $person_id ): void {
		$db  = Db::db();
		$tbl = Db::t( 'memberships' );
		foreach ( $db->get_results( $db->prepare( "SELECT id, social_year FROM $tbl WHERE person_id = %d AND deleted_at IS NULL AND valid_to >= %s", $person_id, Db::today() ), ARRAY_A ) ?: array() as $m ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nome tabella interno
			$db->update( $tbl, array( 'deleted_at' => Db::now() ), array( 'id' => (int) $m['id'] ) );
			Audit::log( 'membership.removed', 'person', $person_id, array( 'social_year' => $m['social_year'], 'source' => 'athlete_to_member' ) );
		}
	}

	/**
	 * La riga di un ex socio, oggi tesserato, come la vede il libro soci: con il tipo che aveva da socio e l'uscita. Le altre righe restano uguali.
	 */
	public static function book_row( array $p ): array {
		if ( MemberType::ATHLETE === ( $p['type'] ?? '' ) && ! empty( $p['ex_member_on'] ) ) {
			$p['type']        = MemberType::is_member( (string) $p['ex_member_type'] ) ? (string) $p['ex_member_type'] : MemberType::ORDINARY;
			$p['left_on']     = $p['ex_member_on'];
			$p['left_reason'] = (string) ( $p['ex_member_reason'] ?? '' );
		}
		return $p;
	}
}
