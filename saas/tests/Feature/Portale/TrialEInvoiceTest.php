<?php

declare(strict_types=1);

use App\Modules\Core\Models\Org;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Fattura elettronica all'associazione di prova «PROVA – non cliente» per la prova del ponte (3/12/2026), e a nessun'altra.
 */

beforeEach(function (): void {
    Notification::fake();
});

it('dà e toglie Fattura elettronica solo all\'associazione di prova, lasciando Area soci, e lo scrive nel registro', function (): void {
    $this->artisan('saas:org:create', ['name' => 'PROVA – non cliente', 'slug' => 'prova-non-cliente', 'owner-email' => 'prova@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $this->artisan('saas:org:create', ['name' => 'Altra', 'slug' => 'altra-circolo', 'owner-email' => 'altra@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $prova = Org::query()->where('slug', 'prova-non-cliente')->sole();
    $altra = Org::query()->where('slug', 'altra-circolo')->sole();
    $this->artisan('saas:org:prova-area-soci')->assertSuccessful();

    $this->artisan('saas:org:prova-fatture')->assertSuccessful();
    $rights = app(Entitlements::class)->for($prova->id);
    expect($rights->has(Package::EInvoice))->toBeTrue()
        ->and($rights->limit(Package::EInvoice, 'yearly'))->toBe(5)
        ->and($rights->has(Package::MemberArea))->toBeTrue()
        ->and(app(Entitlements::class)->for($altra->id)->has(Package::EInvoice))->toBeFalse();

    // Una seconda volta non scrive nulla.
    $this->artisan('saas:org:prova-fatture')->assertSuccessful();
    expect(DB::table('core.platform_audit')->where('action', 'org.trial_package_granted')->where('subject', $prova->id)->count())->toBe(2);

    $this->artisan('saas:org:prova-fatture', ['--togli' => true])->assertSuccessful();
    $rights = app(Entitlements::class)->for($prova->id);
    expect($rights->has(Package::EInvoice))->toBeFalse()
        ->and($rights->has(Package::MemberArea))->toBeTrue()
        ->and(DB::table('core.platform_audit')->where('action', 'org.trial_package_removed')->count())->toBe(1);
});

it('non tocca diritti del portale', function (): void {
    $this->artisan('saas:org:create', ['name' => 'PROVA – non cliente', 'slug' => 'prova-non-cliente', 'owner-email' => 'prova@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $prova = Org::query()->where('slug', 'prova-non-cliente')->sole();
    DB::connection('pgsql')->table('core.org_entitlements')->insert([
        'org_id' => $prova->id, 'rev' => 3, 'status' => 'active', 'until' => '2027-12-31',
        'claims' => json_encode(['sub' => $prova->id, 'ref' => 'sub_x', 'rev' => 3, 'status' => 'active', 'until' => '2027-12-31', 'trial_ends' => null, 'members' => 50, 'operators' => 2, 'storage_gb' => 1, 'partner' => null, 'packages' => []]),
        'token' => 'x', 'received_at' => now(),
    ]);

    $this->artisan('saas:org:prova-fatture')->assertFailed();
    expect(DB::table('core.org_entitlements')->where('org_id', $prova->id)->value('rev'))->toBe(3);
});
