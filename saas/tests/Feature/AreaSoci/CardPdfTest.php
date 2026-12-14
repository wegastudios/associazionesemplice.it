<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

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
    $guest = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Ugo', 'last_name' => 'Tutore', 'type' => 'guardian']));
    $this->actingAs($this->owner)->getJson('/gestionale/soci/'.$guest->id.'/tessera')->assertNotFound();
});

it('colore, logo e sfondo scelti dall\'associazione finiscono nella tessera', function (): void {
    Storage::fake('org_files');
    $page = '/gestionale/area-soci/tessera';
    $this->actingAs($this->owner)->get($page)->assertOk()->assertInertia(fn (Assert $p) => $p->component('AreaSoci/AspettoTessera')->where('color', '#2e2a6e')->where('hasLogo', false));
    $this->actingAs($this->owner)->post($page, ['color' => 'rosso'])->assertSessionHasErrors('color');
    $this->actingAs($this->owner)->post($page, ['color' => '#006633', 'logo' => UploadedFile::fake()->create('logo.png', 10)])->assertSessionHasErrors('logo');

    $this->actingAs($this->owner)->post($page, ['color' => '#006633', 'logo' => UploadedFile::fake()->image('logo.png', 900, 300), 'background' => UploadedFile::fake()->image('sfondo.jpg', 800, 800)])->assertSessionHasNoErrors();
    Storage::disk('org_files')->assertExists([$this->org->id.'/tessera/logo.png', $this->org->id.'/tessera/background.png']);
    $pdf = (string) $this->actingAs($this->owner)->get('/gestionale/soci/'.$this->anna->id.'/tessera/pdf')->assertOk()->getContent();
    expect($pdf)->toContain('/DCTDecode')->toContain('/Im2 Do')->toContain('0.000 0.400 0.200 rg')
        ->and((string) $this->actingAs($this->owner)->get($page.'/anteprima')->assertOk()->getContent())->toStartWith('%PDF')->toContain('/Im1 Do');

    $this->actingAs($this->owner)->post($page, ['color' => '#006633', 'remove_logo' => true, 'remove_background' => true])->assertSessionHasNoErrors();
    Storage::disk('org_files')->assertMissing($this->org->id.'/tessera/logo.png');
});
