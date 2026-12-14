<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Services\DonationCampaigns;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Inertia\Testing\AssertableInertia as Assert;

// Raccolte di donazioni: dati inventati.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Raccolte');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
});

it('la segreteria crea, modifica ed elimina una raccolta; i numeri non si riusano', function (): void {
    $url = '/gestionale/pagamenti-online/raccolte';
    $this->actingAs($this->owner)->post($url, ['name' => '', 'active' => true])->assertSessionHasErrors('name');
    $this->actingAs($this->owner)->post($url, ['name' => 'Il tetto', 'amounts' => '5; 10,50; boh; 5', 'active' => true])->assertSessionHas('status');
    $this->actingAs($this->owner)->post($url, ['id' => 1, 'name' => 'Il tetto nuovo', 'active' => false])->assertSessionHas('status');
    $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->component('AreaSoci/Raccolte')->has('campaigns', 1)->where('campaigns.0.name', 'Il tetto nuovo')->where('campaigns.0.active', false));

    expect(DonationCampaigns::parseAmounts('5; 10,50; boh; 5'))->toBe([500, 1050]);

    $this->actingAs($this->owner)->delete($url.'/1')->assertSessionHas('status');
    $this->actingAs($this->owner)->post($url, ['name' => 'Seconda', 'active' => true])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(array_keys(app(DonationCampaigns::class)->all()))->toBe([2])
        ->and(app(DonationCampaigns::class)->open(1))->toBeNull()
        ->and(app(DonationCampaigns::class)->open(2))->not->toBeNull());
});
