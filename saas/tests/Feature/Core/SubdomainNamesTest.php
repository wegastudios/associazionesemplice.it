<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\SubdomainNameSource;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

require_once dirname(__DIR__).'/Portale/PortalHelpers.php';

/*
 * Un solo spazio di nomi per il jolly *.associazionesemplice.it (decisioni del titolare del 2/12/2026): nomi riservati,
 * slug delle associazioni e nomi delle altre fonti (i siti) si escludono a vicenda. Il Sito si compra a quantità:
 * i siti ammessi sono la quantità comprata, con i tetti di pagine e spazio nei diritti. Dati inventati.
 */

it('un nome è preso se è riservato, di un\'associazione o di un\'altra fonte registrata', function (): void {
    $this->createOrg('Polisportiva Alfa');
    app()->instance('prova.nomi', new readonly class implements SubdomainNameSource
    {
        public function taken(string $name): bool
        {
            return $name === 'sagra-di-paese';
        }
    });
    app()->tag(['prova.nomi'], SubdomainNameSource::TAG);
    $directory = app(OrgDirectory::class);

    $alfa = DB::table('core.orgs')->where('name', 'Polisportiva Alfa')->value('slug');
    expect($directory->slugTaken((string) $alfa))->toBeTrue()
        ->and($directory->slugTaken('portale'))->toBeTrue()
        ->and($directory->slugTaken('sagra-di-paese'))->toBeTrue()
        ->and($directory->slugTaken('Sagra-Di-Paese'))->toBeTrue()
        ->and($directory->slugTaken('circolo-libero'))->toBeFalse();
});

it('i siti ammessi sono la quantità comprata del pacchetto Sito', function (): void {
    Notification::fake();
    $portal = fakePortal();
    $orgId = (string) $this->postJson('/api/portale/v1/orgs', ['token' => portalToken($portal, 'provision', [
        'ref' => 'sub_123',
        'org' => ['name' => 'Pro loco Beta', 'slug' => 'pro-loco-beta'],
        'owner' => ['email' => 'titolare@example.com', 'name' => 'Anna Rossi'],
    ])])->json('org_id');

    putSubscription($portal, subscriptionClaims($orgId, 1, ['addons' => [['code' => 'site', 'qty' => 3]]]), $orgId)->assertOk();
    app()->forgetScopedInstances();
    expect(app(Entitlements::class)->for($orgId)->limit(Package::Site, 'sites'))->toBe(3);
});
