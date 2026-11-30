<?php
/**
 * Dati per la prova nel browser degli attestati di partecipazione (workflow «Prove in sandbox», passo «Attestati nel browser»).
 * Crea in wp-env (nessun dato vero) un corso dell'anno delle attività passato con l'attestato acceso (firmano presidente e istruttore), una socia
 * sempre presente, l'istruttore (volontario) che caricherà la firma dall'area soci e il presidente con la firma già caricata. Stampa una riga JSON
 * con gli accessi di prova e l'immagine della firma da caricare (il passo toglie il file prima di caricare l'artefatto).
 */
use AssociazioneSemplice\Attestati;
use AssociazioneSemplice\Db;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\Regulation;
use AssociazioneSemplice\Settings;
use AssociazioneSemplice\Signatures;

wp_set_current_user( 1 );
$peo  = Plugin::people();
$acts = Plugin::activities();

/** Una firma finta: tratti scuri su un foglio chiaro, come una foto dal telefono. */
$jpeg = function ( int $seed ): string {
	$im = imagecreatetruecolor( 1000, 650 );
	imagefill( $im, 0, 0, imagecolorallocate( $im, 236, 234, 228 ) );
	$c = imagecolorallocate( $im, 18, 18, 40 );
	imagesetthickness( $im, 5 );
	for ( $k = 0; $k < 7; $k++ ) {
		imagearc( $im, 230 + $k * 52, 300 + ( $seed * $k ) % 18, 64, 56, 180, 360, $c );
		imagearc( $im, 256 + $k * 52, 300, 64, 56, 0, 180, $c );
	}
	imageline( $im, 200, 350, 620, 330, $c );
	ob_start();
	imagejpeg( $im, null, 88 );
	imagedestroy( $im );
	return (string) ob_get_clean();
};

$pw   = array( 'mem' => wp_generate_password( 20, false ), 'ins' => wp_generate_password( 20, false ) );
$user = function ( string $login, string $pass, int $pid ) use ( $peo ) {
	$uid = (int) wp_insert_user( array( 'user_login' => $login, 'user_email' => $login . '@example.com', 'user_pass' => $pass, 'role' => Plugin::ROLE_MEMBER ) ); // come i veri soci: niente barra di WordPress
	Db::db()->update( Db::t( 'people' ), array( 'wp_user_id' => $uid, 'privacy_consent_at' => Db::now() ), array( 'id' => $pid ) );
	Regulation::accept( $pid );
};
$man = function ( string $first, string $last, array $extra = array() ) use ( $peo ): int {
	$id = (int) $peo->create( $extra + array( 'type' => 'ordinary', 'first_name' => $first, 'last_name' => $last, 'email' => strtolower( $first . '.' . $last ) . '@example.com' ) );
	$peo->set_membership( $id, Settings::membership_year()->label(), true );
	return $id;
};

$ins = $man( 'Ivo', 'Istruttoreprova', array( 'type' => 'volunteer', 'email' => 'attestati.istruttore@example.com' ) );
$mem = $man( 'Marta', 'Partecipante', array( 'email' => 'attestati.socia@example.com' ) );
$user( 'attestati.istruttore', $pw['ins'], $ins );
$user( 'attestati.socia', $pw['mem'], $mem );
$pres = Attestati::president();
if ( ! $pres ) {
	$pid = $man( 'Paola', 'Presidenteprova' );
	$peo->set_board_role( $pid, 'president' );
	$pres = Attestati::president();
}
Signatures::save_png( (int) $pres['id'], Signatures::process( $jpeg( 3 ) )['png'] );

$sy    = Settings::social_year()->previous();
$start = $sy->start()->format( 'Y-m-d' );
$slots = array();
for ( $d = 1; $d <= 7; $d++ ) {
	$slots[] = array( 'type' => 'weekly', 'day' => $d, 'start' => '18:00', 'end' => '19:30' );
}
$c = (int) $acts->create( array( 'name' => 'Acquerello e tecniche miste per principianti: «Città d\'arte» e paesaggi della Valle d\'Aosta (prova)', 'social_year' => $sy->label(), 'instructor_person_id' => $ins, 'monthly_fee_cents' => 1000, 'lesson_slots' => $slots ) );
Db::db()->insert( Db::t( 'enrollments' ), array( 'activity_id' => $c, 'person_id' => $mem, 'start_month' => substr( $start, 0, 7 ), 'created_at' => Db::now() ) );
foreach ( array( 7, 8, 9, 10, 11 ) as $n ) {
	Db::db()->insert( Db::t( 'attendance' ), array( 'activity_id' => $c, 'lesson_date' => gmdate( 'Y-m-d', strtotime( $start . ' +' . $n . ' days' ) ), 'person_id' => $mem, 'present' => 1, 'marked_by' => 1, 'marked_at' => Db::now() ) );
}
Attestati::set_settings( $c, array( 'enabled' => 1, 'signers' => 'both', 'min_pct' => 75 ) );

echo wp_json_encode(
	array(
		'area'      => \AssociazioneSemplice\Gatekeeper::area_url(),
		'mem'       => array( 'login' => 'attestati.socia', 'pass' => $pw['mem'] ),
		'ins'       => array( 'login' => 'attestati.istruttore', 'pass' => $pw['ins'] ),
		'course'    => $c,
		'signature' => base64_encode( $jpeg( 5 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- immagine di prova da caricare dal browser
	)
) . "\n";
