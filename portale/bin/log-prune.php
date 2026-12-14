<?php
// Toglie dai registri del portale le righe più vecchie di 90 giorni. In PROVA di default (non scrive nulla); `--apply` per farlo davvero.
// Uso: php ~/portale/bin/log-prune.php [--apply] [--days=90]
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
require __DIR__ . '/../src/LogPrune.php';
$apply = in_array( '--apply', $argv, true );
$days  = Portale\LogPrune::DAYS;
foreach ( $argv as $a ) {
	if ( 1 === preg_match( '/^--days=(\d{1,4})$/', $a, $m ) && (int) $m[1] >= 1 ) {
		$days = (int) $m[1];
	}
}
$home  = rtrim( (string) getenv( 'HOME' ), '/' );
$files = array(
	$home . '/logs/portale-cron.log', $home . '/logs/portale-mail-outbox.log', $home . '/logs/portale-saas-outbox.log',
	$home . '/logs/demo-reset.log', $home . '/portale/error_log', $home . '/portale/data/error_log',
);
echo $apply ? "APPLICO\n" : "PROVA (nessuna scrittura)\n";
foreach ( $files as $f ) {
	echo basename( dirname( $f ) ) . '/' . basename( $f ) . ': ' . Portale\LogPrune::file( $f, time(), $apply, $days ) . ' righe ' . ( $apply ? 'tolte' : 'da togliere' ) . "\n";
}
