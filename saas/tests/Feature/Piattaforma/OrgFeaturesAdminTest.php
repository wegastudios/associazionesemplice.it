<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/StaffHelpers.php';

/*
 * Sezione «Funzioni» nella scheda dell'associazione in /saas/admin: chi può cambiare, «accesa anche fuori piano» solo il
 * super amministratore, registro con prima e dopo, avviso dei dati che restano, elenco CSV. Dati inventati.
 */

function makeSuperAdmin(string $email): void
{
    $id = (string) Str::uuid7();
    DB::table('core.staff_people')->insert(['id' => $id, 'email' => $email, 'name' => 'Titolare di prova', 'active' => true]);
    DB::table('core.staff_super_admins')->insert(['person_id' => $id]);
}

beforeEach(function (): void {
    config(['saas.funds.enabled' => false, 'saas.person_delete.enabled' => true]);
    $this->org = $this->createOrg('Polisportiva Alfa');
});

it('mostra le funzioni dell\'associazione con il valore globale e quello di adesso', function (): void {
    loginStaff($this, makeStaff());

    $this->get('/saas/admin/associazioni')->assertOk()->assertSee('Polisportiva Alfa');
    $this->get('/saas/admin/associazioni/'.$this->org->id)->assertOk()
        ->assertSee('Funzioni')->assertSee('Fondi per i rimborsi')->assertSee('Segue il globale (ora: spenta)')
        ->assertSee('Segue il globale (ora: accesa)')->assertDontSee('Accesa anche fuori piano</option>', false);
    $this->get('/saas/admin/associazioni/0190e5d4-0000-7000-8000-000000000000')->assertNotFound();
});

it('salva le scelte, una riga per funzione, e il registro ha chi, l\'associazione, la funzione, prima e dopo', function (): void {
    $staff = makeStaff();
    loginStaff($this, $staff);

    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['funds' => 'on', 'person_delete' => 'global', 'credits' => 'off']])
        ->assertRedirect('/saas/admin/associazioni/'.$this->org->id);

    expect(app(Features::class)->settings($this->org->id))->toBe(['credits' => FeatureSetting::Off, 'funds' => FeatureSetting::On])
        ->and(app(Features::class)->enabled(Feature::Funds, $this->org->id))->toBeTrue()
        ->and(DB::table('core.org_features')->where('org_id', $this->org->id)->where('feature', 'funds')->value('updated_by'))->toBe($staff->id);
    $rows = DB::table('core.platform_audit')->where('action', 'org_features.changed')->orderByRaw("details->>'feature'")->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->staff_id)->toBe($staff->id)->and($rows[0]->subject)->toBe($this->org->id)
        ->and(json_decode((string) $rows[0]->details, true))->toEqual(['feature' => 'credits', 'before' => 'global', 'after' => 'off'])
        ->and(json_decode((string) $rows[1]->details, true))->toEqual(['feature' => 'funds', 'before' => 'global', 'after' => 'on']);

    // Di nuovo sul globale: la riga si cancella, e il registro lo dice.
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['funds' => 'global']]);
    expect(DB::table('core.org_features')->where('org_id', $this->org->id)->where('feature', 'funds')->exists())->toBeFalse()
        ->and(DB::table('core.platform_audit')->where('action', 'org_features.changed')->where('details->after', 'global')->where('details->before', 'on')->exists())->toBeTrue();
    $this->get('/saas/admin/registro')->assertOk()->assertSee('org_features.changed')->assertSee('funds: on → global');

    // Nulla di cambiato: niente righe nel registro.
    $before = DB::table('core.platform_audit')->where('action', 'org_features.changed')->count();
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['credits' => 'off']])->assertSessionHas('status', 'Nessuna modifica.');
    expect(DB::table('core.platform_audit')->where('action', 'org_features.changed')->count())->toBe($before);
});

it('«accesa anche fuori piano» la sceglie solo il super amministratore, e si vede in rosso', function (): void {
    loginStaff($this, makeStaff());
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['credits' => 'on_any_plan', 'funds' => 'on']])->assertForbidden();
    expect(DB::table('core.org_features')->where('org_id', $this->org->id)->exists())->toBeFalse()
        ->and(DB::table('core.platform_audit')->where('action', 'org_features.changed')->exists())->toBeFalse();
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['credits' => 'acceso']])->assertSessionHasErrors('features.credits');

    $this->post('/saas/admin/esci');
    makeSuperAdmin('titolare@example.test');
    loginStaff($this, makeStaff('titolare@example.test'));
    $this->get('/saas/admin/associazioni/'.$this->org->id)->assertOk()->assertSee('Accesa anche fuori piano</option>', false);
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['credits' => 'on_any_plan']])->assertRedirect();
    expect(app(Features::class)->settings($this->org->id))->toBe(['credits' => FeatureSetting::OnAnyPlan])
        ->and(json_decode((string) DB::table('core.platform_audit')->where('action', 'org_features.changed')->value('details'), true))->toEqual(['feature' => 'credits', 'before' => 'global', 'after' => 'on_any_plan']);
    $this->get('/saas/admin/associazioni/'.$this->org->id)->assertSee('Accesa anche fuori piano.');
    $this->get('/saas/admin/associazioni')->assertSee('color:var(--danger)', false);

    // Lo staff senza il ruolo più alto non la toglie per sbaglio salvando le altre: la scelta resta com'è.
    $this->post('/saas/admin/esci');
    loginStaff($this, makeStaff('vendita@example.test', 'sales'));
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['credits' => 'on_any_plan', 'funds' => 'on']])->assertRedirect();
    expect(app(Features::class)->settings($this->org->id))->toBe(['credits' => FeatureSetting::OnAnyPlan, 'funds' => FeatureSetting::On]);
});

it('la sola lettura vede le funzioni ma non le cambia', function (): void {
    loginStaff($this, makeStaff('lettura@example.test', 'readonly'));

    $this->get('/saas/admin/associazioni/'.$this->org->id)->assertOk()->assertSee('Il tuo ruolo è di sola lettura.');
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['funds' => 'on']])->assertForbidden();
    expect(DB::table('core.org_features')->exists())->toBeFalse();
});

it('spegnendo una funzione con dati avvisa che i dati restano', function (): void {
    loginStaff($this, makeStaff());
    $this->orgContext()->run($this->org->id, function (): void {
        Person::create(['first_name' => 'Carla', 'last_name' => 'Rossi'])->delete();
        Person::create(['first_name' => 'Dario', 'last_name' => 'Bianchi'])->delete();
    });

    $this->get('/saas/admin/associazioni/'.$this->org->id)->assertSee('Se la spegni: Ci sono 2 dati: restano, ma la funzione non lavora.');
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['person_delete' => 'off']])
        ->assertSessionHas('warnings', ['Elimina persona e conservazione dei certificati: Ci sono 2 dati: restano, ma la funzione non lavora.']);
    $this->get('/saas/admin/associazioni/'.$this->org->id)->assertSee('Ci sono 2 dati: restano, ma la funzione non lavora.');

    // Riaccesa: nessun avviso; i dati sono ancora lì.
    $this->post('/saas/admin/associazioni/'.$this->org->id.'/funzioni', ['features' => ['person_delete' => 'on']])->assertSessionHas('warnings', []);
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.people')->whereNotNull('deleted_at')->whereNull('anonymized_at')->count())->toBe(2));
});

it('esporta l\'elenco associazione → funzioni per lo staff', function (): void {
    $beta = $this->createOrg('Circolo Beta');
    app(Features::class)->set($beta->id, Feature::Funds, FeatureSetting::On, null);
    loginStaff($this, makeStaff('lettura@example.test', 'readonly'));

    $csv = $this->get('/saas/admin/associazioni/funzioni.csv')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->getContent();
    expect($csv)->toContain('Fondi per i rimborsi')
        ->and($csv)->toContain('Polisportiva Alfa')->and($csv)->toContain('Circolo Beta')
        ->and($csv)->toContain('accesa (associazione)')->and($csv)->toContain('spenta (globale)')->and($csv)->toContain('accesa (globale)');
});
