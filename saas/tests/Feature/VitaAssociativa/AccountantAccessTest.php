<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;

// Come nel plugin, il Commercialista non vede inventario e convenzioni, ma vede il resto della vita associativa.

beforeEach(function (): void {
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
});

it('il Commercialista non apre inventario e convenzioni', function (): void {
    $user = $this->createUser('commercialista@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Accountant);

    foreach (['inventario', 'inventario/beni.csv', 'inventario/prestiti.csv', 'convenzioni', 'convenzioni.csv'] as $path) {
        $this->actingAs($user)->get("/gestionale/vita-associativa/{$path}")->assertForbidden();
    }
    foreach (['assemblee', 'votazioni', 'verbali', 'documenti', 'direttivo'] as $path) {
        $this->actingAs($user)->get("/gestionale/vita-associativa/{$path}")->assertOk();
    }
});

it('la segreteria apre inventario e convenzioni', function (): void {
    $user = $this->createUser('segreteria@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Operator);

    $this->actingAs($user)->get('/gestionale/vita-associativa/inventario')->assertOk();
    $this->actingAs($user)->get('/gestionale/vita-associativa/convenzioni')->assertOk();
});
