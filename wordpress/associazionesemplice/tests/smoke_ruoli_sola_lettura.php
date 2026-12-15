<?php
/** Dipendenti: ruolo pronto per commercialista o revisore (sola lettura), ruoli con nome creati dall'ente, sola lettura personale. Si carica da smoke.php. */

use AssociazioneSemplice\EmployeeRoles;
use AssociazioneSemplice\EmployeeRules;
use AssociazioneSemplice\Employees;

wp_set_current_user( 1 );
$rl_uid = Employees::create( array( 'first_name' => 'Carla', 'last_name' => 'Commercialista', 'email' => 'carla.commercialista@example.test' ) );
asem_ok( ! Employees::is_readonly( $rl_uid ) && null === Employees::role_of( $rl_uid ), 'ruoli: un dipendente nuovo non è in sola lettura e non ha ruolo' );

Employees::set_role( $rl_uid, EmployeeRoles::ACCOUNTANT, false );
Employees::reset_cache();
$rl_den = Employees::denied_for( $rl_uid );
asem_ok( Employees::is_readonly( $rl_uid ) && in_array( EmployeeRules::COURSES, $rl_den, true ) && ! in_array( EmployeeRules::FUNDS, $rl_den, true ) && ! in_array( EmployeeRules::SENSITIVE, $rl_den, true ), 'ruoli: il commercialista è in sola lettura e vede contabilità e dati, non corsi ed eventi' );
asem_ok( EmployeeRoles::read_only_allows( 'asem_export' ) && EmployeeRoles::read_only_allows( 'asem_assembly_csv' ) && ! EmployeeRoles::read_only_allows( 'asem_save_activity' ) && ! EmployeeRoles::read_only_allows( 'asem_add_expense' ), 'ruoli: in sola lettura passano solo scarichi e letture' );
asem_ok( null !== asem_throws( function () { EmployeeRoles::save( EmployeeRoles::ACCOUNTANT, 'Altro', array(), false ); } ), 'ruoli: il ruolo pronto non si cambia' );

$rl_role = EmployeeRoles::save( '', 'Istruttore', array( EmployeeRules::COURSES, EmployeeRules::EVENTS ), false );
Employees::set_role( $rl_uid, $rl_role, false );
Employees::reset_cache();
$rl_a = array_values( array_diff( EmployeeRules::enforced_keys(), array( EmployeeRules::COURSES, EmployeeRules::EVENTS ) ) );
$rl_b = array_values( Employees::denied_for( $rl_uid ) );
sort( $rl_a );
sort( $rl_b );
asem_ok( ! Employees::is_readonly( $rl_uid ) && $rl_a === $rl_b, 'ruoli: il ruolo dell\'ente dà solo le sue aree' );
EmployeeRoles::save( $rl_role, 'Istruttore', array( EmployeeRules::COURSES ), true );
Employees::reset_cache();
asem_ok( Employees::is_readonly( $rl_uid ) && in_array( EmployeeRules::EVENTS, Employees::denied_for( $rl_uid ), true ), 'ruoli: cambiando il ruolo cambia per chi lo ha' );
EmployeeRoles::delete( $rl_role );
Employees::reset_cache();
asem_ok( null === Employees::role_of( $rl_uid ) && ! Employees::is_readonly( $rl_uid ) && ! in_array( EmployeeRules::EVENTS, Employees::denied_for( $rl_uid ), true ), 'ruoli: tolto il ruolo, tornano i permessi della scheda' );

Employees::set_role( $rl_uid, '', true );
Employees::reset_cache();
asem_ok( Employees::is_readonly( $rl_uid ), 'ruoli: la sola lettura si sceglie anche senza ruolo' );
asem_ok( null !== asem_throws( function () use ( $rl_uid ) { Employees::set_role( $rl_uid, 'inesistente', false ); } ), 'ruoli: un ruolo che non c\'è non si assegna' );
$rl_html = asem_render( array( \AssociazioneSemplice\Admin\EmployeesPage::class, 'render' ), 'Ruoli dell', array( 'page' => 'asem-employees' ) );
asem_ok( false !== strpos( $rl_html, 'Commercialista o revisore (sola lettura)' ) && false !== strpos( $rl_html, 'asem_employee_role_save' ), 'ruoli: la pagina dei dipendenti mostra ruoli e sola lettura' );
wp_delete_user( $rl_uid );
Employees::reset_cache();
unset( $rl_a, $rl_b, $rl_uid, $rl_den, $rl_role, $rl_html );
