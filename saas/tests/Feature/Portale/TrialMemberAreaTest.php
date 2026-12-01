<?php

declare(strict_types=1);

use App\Modules\Core\Models\Org;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Area soci all'associazione di prova «PROVA – non cliente» (1/12/2026), e a nessun'altra.
 */

beforeEach(function (): void {
    Notification::fake();
});

it('dà Area soci solo all\'associazione di prova e lo scrive nel registro', function (): void {
    $this->artisan('saas:org:create', ['name' => 'PROVA – non cliente', 'slug' => 'prova-non-cliente', 'owner-email' => 'prova@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $this->artisan('saas:org:create', ['name' => 'Altra', 'slug' => 'altra-circolo', 'owner-email' => 'altra@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $prova = Org::query()->where('slug', 'prova-non-cliente')->sole();
    $altra = Org::query()->where('slug', 'altra-circolo')->sole();
    expect(app(Entitlements::class)->for($prova->id)->has(Package::MemberArea))->toBeFalse();

    $this->artisan('saas:org:prova-area-soci')->assertSuccessful();

    $rights = app(Entitlements::class)->for($prova->id);
    expect($rights->has(Package::MemberArea))->toBeTrue()
        ->and($rights->operators)->toBe(1)
        ->and($rights->membersLimit)->toBeNull()
        ->and(app(Entitlements::class)->for($altra->id)->has(Package::MemberArea))->toBeFalse()
        ->and(DB::table('core.platform_audit')->where('action', 'org.trial_package_granted')->where('subject', $prova->id)->count())->toBe(1);

    // Una seconda volta non scrive nulla.
    $this->artisan('saas:org:prova-area-soci')->assertSuccessful();
    expect(DB::table('core.platform_audit')->where('action', 'org.trial_package_granted')->count())->toBe(1);
});

it('non tocca diritti che non vengono dal comando, e senza associazione di prova si ferma', function (): void {
    $this->artisan('saas:org:prova-area-soci')->assertFailed();

    $this->artisan('saas:org:create', ['name' => 'PROVA – non cliente', 'slug' => 'prova-non-cliente', 'owner-email' => 'prova@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $prova = Org::query()->where('slug', 'prova-non-cliente')->sole();
    DB::connection('pgsql')->table('core.org_entitlements')->insert([
        'org_id' => $prova->id, 'rev' => 3, 'status' => 'active', 'until' => '2027-12-31',
        'claims' => json_encode(['sub' => $prova->id, 'ref' => 'sub_x', 'rev' => 3, 'status' => 'active', 'until' => '2027-12-31', 'trial_ends' => null, 'members' => 50, 'operators' => 2, 'storage_gb' => 1, 'partner' => null, 'packages' => []]),
        'token' => 'x', 'received_at' => now(),
    ]);

    $this->artisan('saas:org:prova-area-soci')->assertFailed();
    expect(DB::table('core.org_entitlements')->where('org_id', $prova->id)->value('rev'))->toBe(3);
});
