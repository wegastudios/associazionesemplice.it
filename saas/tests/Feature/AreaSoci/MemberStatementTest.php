<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Inertia\Testing\AssertableInertia as Assert;

// Attestazione annuale dei versamenti dall'area soci: dati inventati.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('APS Attestazioni');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
});

it('il socio scarica solo la propria attestazione, per gli anni con versamenti', function (): void {
    $anna = $this->orgContext()->run($this->org->id, function (): string {
        $id = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'type' => 'ordinary'])->id;
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $fee = Category::query()->where('kind', CategoryKind::Membership)->sole()->id;
        app(Ledger::class)->recordIncome(new Income('2026-01-15', $cash, [new IncomeLine($fee, 3000, 'Quota 2026')], personId: $id, receipt: false));

        return $id;
    });
    $host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $link = (string) $this->actingAs($this->owner)->postJson("/gestionale/soci/{$anna}/area-soci/link")->json('link');
    $cookie = (string) $this->post($host.substr($link, strlen(StaffLinkController::baseUrl($this->org->slug))))->getCookie('as_socio', false)?->getValue();
    $me = fn () => $this->withUnencryptedCookie('as_socio', $cookie);

    $me()->get($host.'/area/quote')->assertOk()->assertInertia(fn (Assert $p) => $p->where('statementYears', [2026]));
    $pdf = $me()->get($host.'/area/attestazione/2026.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
    expect((string) $pdf)->toStartWith('%PDF')->toContain('Anna Verdi');
    $me()->get($host.'/area/attestazione/2025.pdf')->assertNotFound();
});
