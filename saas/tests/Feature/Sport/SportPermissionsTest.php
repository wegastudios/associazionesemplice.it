<?php

declare(strict_types=1);

use App\Modules\Core\Access\Memberships;
use App\Modules\Core\Access\OrgMembers;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Models\User;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Come nel plugin (EmployeeRules): compensi, rapporti e rimborsi ai volontari li vede solo chi può «Emettere rimborsi». Dati inventati.

beforeEach(function (): void {
    config(['saas.sport.enabled' => true]);
    Notification::fake();
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($this->alfa->id) implements Entitlements
    {
        public function __construct(private string $orgId) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, $orgId === $this->orgId ? ['sport' => []] : [], null, null, 'media');
        }
    });
    $this->employee = function (array $denied): User {
        $members = app(OrgMembers::class);
        $owner = app(Memberships::class)->find($this->anna->id, $this->alfa->id) ?? throw new RuntimeException('manca');
        $user = $members->invite($this->alfa, 'dip'.uniqid().'@example.com', 'Dina Dipendente', OrgRole::Employee, $owner);
        User::query()->whereKey($user->id)->update(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $members->setDeniedAbilities($this->alfa, $user->id, $denied, $owner);

        return $user->fresh() ?? $user;
    };
});

it('senza «Emettere rimborsi» il dipendente non vede lavoro sportivo, rimborsi e relative voci di menu', function (): void {
    $this->actingAs(($this->employee)(['accounting.refund']));
    $this->get('/gestionale/sport/lavoro')->assertForbidden();
    $this->get('/gestionale/sport/lavoro/riepilogo.csv')->assertForbidden();
    $this->get('/gestionale/sport/rimborsi')->assertForbidden();
    $this->post('/gestionale/sport/lavoro/compensi', [])->assertForbidden();
    $this->post('/gestionale/sport/rimborsi', [])->assertForbidden();
    // Le altre pagine Sport restano aperte a chi vede l'anagrafica.
    $this->get('/gestionale/sport/affiliazioni')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('org.menu', fn ($menu): bool => ! str_contains((string) json_encode($menu), 'Lavoro sportivo') && ! str_contains((string) json_encode($menu), 'Rimborsi ai volontari')
            && str_contains((string) json_encode($menu), 'Affiliazioni')));
});

it('con «Emettere rimborsi» il dipendente vede lavoro sportivo e rimborsi', function (): void {
    $this->actingAs(($this->employee)([]));
    $this->get('/gestionale/sport/lavoro')->assertOk();
    $this->get('/gestionale/sport/rimborsi')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEdit', true));
});

it('il Commercialista legge lavoro sportivo e rimborsi e scarica il riepilogo, ma non scrive', function (): void {
    $acc = $this->createUser('commercialista@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $acc, OrgRole::Accountant);
    $this->actingAs($acc);
    $this->get('/gestionale/sport/lavoro')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
    $this->get('/gestionale/sport/rimborsi')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
    $this->get('/gestionale/sport/lavoro/riepilogo.csv')->assertOk();
    // Anche il file dei portali (codice fiscale e recapiti): il Commercialista ha l'esportazione dell'anagrafica.
    $this->get('/gestionale/sport/tessere/portali.csv')->assertOk();
    $this->post('/gestionale/sport/lavoro/compensi', [])->assertForbidden();
    $this->post('/gestionale/sport/rimborsi', [])->assertForbidden();
});

it('senza «Esportare l\'anagrafica» il file dei portali degli enti è negato e il pulsante non compare', function (): void {
    $this->actingAs(($this->employee)(['people.export']));
    $this->get('/gestionale/sport/tessere/portali.csv')->assertForbidden();
    $this->get('/gestionale/sport/tessere')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canExport', false));
});
