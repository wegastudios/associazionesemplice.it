<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Regolamento da accettare nell'area soci, con versione e blocco delle prenotazioni.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Regole');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->anna = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'type' => 'ordinary']));
});

function rulSettings(object $test, string $version): void
{
    $test->actingAs($test->owner)->post('/gestionale/domande/impostazioni', [
        'applications_enabled' => false, 'applications_rules' => false, 'reminders_enabled' => false, 'reminders_days' => 30,
        'rules_text' => 'Si rispettano gli orari.', 'rules_version' => $version, 'rules_block' => true,
    ])->assertSessionHas('status');
}

it('il socio accetta il regolamento, senza non prenota, e a una versione nuova lo riaccetta', function (): void {
    rulSettings($this, '1');
    $gestionale = rtrim((string) config('app.url'), '/');
    $link = (string) $this->actingAs($this->owner)->postJson("/gestionale/soci/{$this->anna->id}/area-soci/link")->json('link');
    $cookie = (string) $this->post($this->host.substr($link, strlen(StaffLinkController::baseUrl($this->org->slug))))->getCookie('as_socio', false)?->getValue();
    $me = fn () => $this->withUnencryptedCookie('as_socio', $cookie);

    $me()->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('rules.version', '1')->where('rules.blocks', true));
    $me()->post($this->host.'/area/eventi/'.Str::uuid7().'/prenota')->assertSessionHasErrors('ledger');
    $me()->post($this->host.'/area/regolamento')->assertSessionHas('status', 'Regolamento accettato.');
    $me()->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('rules', null));

    $this->travel(1)->minutes();
    $this->actingAs($this->owner)->post($gestionale.'/gestionale/domande/impostazioni', [
        'applications_enabled' => false, 'applications_rules' => false, 'reminders_enabled' => false, 'reminders_days' => 30,
        'rules_text' => 'Si rispettano gli orari.', 'rules_version' => '2', 'rules_block' => false,
    ])->assertSessionHas('status');
    $fake = app(Entitlements::class);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, $fake);
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController(); // i controller già costruiti tengono le istanze di prima
    }
    $me()->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('rules.version', '2')->where('rules.blocks', false));
});
