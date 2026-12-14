<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;

// La tessera da stampare, per il socio e per la segreteria.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Tessera');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->anna = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'type' => 'ordinary']));
});

it('la segreteria vede il codice QR, scarica il PDF e rigenera il codice; il socio scarica la sua', function (): void {
    $base = '/gestionale/soci/'.$this->anna->id.'/tessera';
    $before = $this->actingAs($this->owner)->getJson($base)->assertOk()->json('qr');
    expect($before)->toContain('<svg');

    $pdf = $this->actingAs($this->owner)->get($base.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
    expect((string) $pdf)->toStartWith('%PDF')->toContain('Anna Verdi')->toContain('Circolo Tessera');

    $this->actingAs($this->owner)->postJson($base.'/rigenera')->assertOk();
    expect($this->actingAs($this->owner)->getJson($base)->json('qr'))->not->toBe($before);

    $host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $link = (string) $this->actingAs($this->owner)->postJson("/gestionale/soci/{$this->anna->id}/area-soci/link")->json('link');
    $cookie = (string) $this->post($host.substr($link, strlen(StaffLinkController::baseUrl($this->org->slug))))->getCookie('as_socio', false)?->getValue();
    $mine = $this->withUnencryptedCookie('as_socio', $cookie)->get($host.'/area/tessera/pdf')->assertOk()->getContent();
    expect((string) $mine)->toStartWith('%PDF')->toContain('Anna Verdi');
});

it('una persona senza tessera non ne ha una da mostrare', function (): void {
    $guest = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Ugo', 'last_name' => 'Ospite', 'type' => 'guest']));
    $this->actingAs($this->owner)->getJson('/gestionale/soci/'.$guest->id.'/tessera')->assertNotFound();
});
