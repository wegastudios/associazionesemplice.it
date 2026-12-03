<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Jobs\PrepareAllOwnerExports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/StaffHelpers.php';

/*
 * «Copie per i titolari» in /saas/admin: l'elenco con stato e scadenza per tutto lo staff; la copia per tutte le
 * associazioni solo il super amministratore, con la conferma, in coda e nel registro. Dati inventati.
 */

function ownerExportsSuperAdmin(string $email): void
{
    $id = (string) Str::uuid7();
    DB::table('core.staff_people')->insert(['id' => $id, 'email' => $email, 'name' => 'Titolare di prova', 'active' => true]);
    DB::table('core.staff_super_admins')->insert(['person_id' => $id]);
}

beforeEach(function (): void {
    Queue::fake();
    $this->org = $this->createOrg('Polisportiva Alfa');
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
});

it('la copia della scheda compare nell\'elenco; la richiesta per tutte non è per lo staff normale', function (): void {
    $staff = makeStaff();
    loginStaff($this, $staff);

    $this->post('/saas/admin/associazioni/'.$this->org->id.'/copia-titolare', ['days' => 7])->assertRedirect();
    $this->get('/saas/admin/copie-titolari')->assertOk()
        ->assertSee('Copie per i titolari')->assertSee('Polisportiva Alfa')->assertSee('In coda')->assertSee('Staff di prova')
        ->assertDontSee('Prepara le copie per tutte');
    $this->post('/saas/admin/copie-titolari/tutte', ['days' => 30, 'confirm' => '1'])->assertForbidden();
    Queue::assertNotPushed(PrepareAllOwnerExports::class);
});

it('il super amministratore chiede la copia per tutte: serve la conferma, va in coda, resta nel registro', function (): void {
    ownerExportsSuperAdmin('titolare@example.test');
    $staff = makeStaff('titolare@example.test');
    loginStaff($this, $staff);

    $this->get('/saas/admin/copie-titolari')->assertOk()->assertSee('Prepara le copie per tutte');
    $this->post('/saas/admin/copie-titolari/tutte', ['days' => 30])->assertSessionHasErrors('confirm');
    $this->post('/saas/admin/copie-titolari/tutte', ['days' => 99, 'confirm' => '1'])->assertSessionHasErrors('days');
    Queue::assertNotPushed(PrepareAllOwnerExports::class);

    $this->post('/saas/admin/copie-titolari/tutte', ['days' => 30, 'confirm' => '1'])->assertRedirect();
    Queue::assertPushed(PrepareAllOwnerExports::class, 1);
    $batch = (string) DB::table('core.owner_export_batches')->value('id');
    expect(DB::table('core.platform_audit')->where('action', 'orgs.owner_exports_requested')->where('staff_id', $staff->id)->where('details->batch', $batch)->exists())->toBeTrue();
    $this->get('/saas/admin/copie-titolari?richiesta='.$batch)->assertOk()->assertSee('In coda')->assertSee('Nessuna copia.');
});
