<?php
/** Copia completa leggibile di un anno fiscale: ZIP con prima nota, allegati, documenti, verbali (e, con il Pro, rendiconto e ricevute), file in chiaro. Si carica da smoke.php. */

use AssociazioneSemplice\Db;
use AssociazioneSemplice\FiscalYears;
use AssociazioneSemplice\Minutes;
use AssociazioneSemplice\YearArchive;

$ca_year = FiscalYears::year_of( Db::today() );
$ca_min  = Minutes::save( 0, array( 'kind' => Minutes::ASSEMBLY, 'meeting_date' => Db::today(), 'title' => 'Assemblea per la copia dell\'anno', 'body' => 'Testo di prova.' ), get_current_user_id() );
$ca_p    = YearArchive::parts( $ca_year );
$ca_names = array_column( $ca_p['files'], 'name' );
asem_ok( in_array( 'prima-nota-' . $ca_year . '.csv', $ca_names, true ), 'copia anno: c\'è la prima nota in CSV' );
asem_ok( (bool) preg_grep( '#^verbali/verbale-.*\.pdf$#', $ca_names ), 'copia anno: ci sono i verbali dell\'anno in PDF' );
asem_ok( false === strpos( YearArchive::safe( 'a/b\\c:d.pdf' ), '/' ) && 'file' === YearArchive::safe( '///' ), 'copia anno: i nomi dei file sono sicuri dentro lo ZIP' );
if ( class_exists( '\ZipArchive' ) ) {
	$ca_z   = YearArchive::build( $ca_year );
	$ca_zip = new \ZipArchive();
	$ca_ok  = true === $ca_zip->open( $ca_z['path'] );
	$ca_rd  = $ca_ok ? (string) $ca_zip->getFromName( 'LEGGIMI.txt' ) : '';
	$ca_csv = $ca_ok ? (string) $ca_zip->getFromName( 'prima-nota-' . $ca_year . '.csv' ) : '';
	if ( $ca_ok ) {
		$ca_zip->close();
	}
	wp_delete_file( $ca_z['path'] );
	asem_ok( $ca_ok && $ca_z['count'] >= 2 && false !== strpos( $ca_rd, (string) $ca_year ) && false !== strpos( $ca_csv, 'Data' ), 'copia anno: lo ZIP si apre, ha il LEGGIMI e la prima nota leggibile' );
	asem_ok( ! is_file( $ca_z['path'] ), 'copia anno: il file temporaneo si cancella' );
}
asem_ok( null !== asem_throws( function () { try { YearArchive::build( 1901 ); } catch ( \RuntimeException $e ) { throw new \InvalidArgumentException( $e->getMessage() ); } } ), 'copia anno: un anno che non esiste non si esporta' );
asem_ok( false !== strpos( YearArchive::url( $ca_year ), '_wpnonce=' ), 'copia anno: il link ha il nonce' );
Minutes::delete( $ca_min );
unset( $ca_year, $ca_min, $ca_p, $ca_names, $ca_z, $ca_zip, $ca_ok, $ca_rd, $ca_csv );
