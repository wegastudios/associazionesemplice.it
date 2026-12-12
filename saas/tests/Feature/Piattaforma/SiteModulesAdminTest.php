<?php

declare(strict_types=1);

use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Services\SiteModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

require_once __DIR__.'/StaffHelpers.php';

/* «Script dei siti» in /saas/admin: lo staff legge, approva, rifiuta e spegne; la sola lettura non agisce. Dati inventati. */

beforeEach(function (): void {
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Alfa');
    $this->site = (string) Str::uuid7();
    $this->modules = app(SiteModules::class);
    $this->id = $this->modules->submit($this->org->id, $this->site, 'Chat', 'marketing', 'window.chat = "<b>";', [], ['api.example.org'], Responsibility::VERSION, (string) Str::uuid7());
});

it('mostra il codice come testo; la sola lettura non può decidere', function (): void {
    loginStaff($this, makeStaff('lettura@example.test', 'readonly'));

    $this->get('/saas/admin/moderazione-siti/script')->assertOk()
        ->assertSee('Polisportiva Alfa')->assertSee('window.chat = "<b>";')->assertDontSee('window.chat = "<b>";', false)->assertSee('api.example.org')
        ->assertDontSee('Approva</button>', false);
    $this->post('/saas/admin/moderazione-siti/script/'.$this->id.'/approva')->assertForbidden();
    expect($this->modules->pending())->toHaveCount(1);
});

it('rifiuta solo con il motivo, approva, poi spegne: tutto nel registro dello staff', function (): void {
    $staff = makeStaff();
    loginStaff($this, $staff);
    $base = '/saas/admin/moderazione-siti/script/';

    $this->post($base.$this->id.'/rifiuta', ['reason' => ' '])->assertSessionHasErrors('reason');
    $this->post($base.Str::uuid7().'/approva')->assertNotFound();
    $this->post($base.$this->id.'/approva')->assertRedirect('/saas/admin/moderazione-siti/script');
    expect($this->modules->active($this->org->id, $this->site))->toHaveCount(1);

    $second = $this->modules->submit($this->org->id, $this->site, 'Chat', 'marketing', 'window.chat = 2;', [], [], Responsibility::VERSION, (string) Str::uuid7(), $this->id);
    $this->get('/saas/admin/moderazione-siti/script')->assertSee('la versione ora sul sito')->assertSee('window.chat = 2;');
    $this->post($base.$second.'/rifiuta', ['reason' => 'Non dichiarato'])->assertSessionHasNoErrors();

    $off = '/saas/admin/moderazione-siti/'.$this->org->id.'/'.$this->site.'/spegni-script';
    $this->post($off, ['reason' => 'Verifica'])->assertRedirect('/saas/admin/moderazione-siti');
    $this->post($off, ['reason' => 'Verifica'])->assertNotFound();

    expect($this->modules->active($this->org->id, $this->site))->toBe([])
        ->and(DB::table('core.platform_audit')->where('staff_id', $staff->id)->where('action', 'like', 'site.module.%')->pluck('action')->sort()->values()->all())
        ->toBe(['site.module.approved', 'site.module.disabled', 'site.module.rejected']);
});
