<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\RechargeUsage;
use App\Modules\Portale\Contracts\Recharges;
use App\Modules\Portale\Usage\UsageReport;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/PortalHelpers.php';

/*
 * Ricariche (contratto v3, consulenti del 2/12/2026): legate a un add-on, valide 12 mesi dall'acquisto; si consumano
 * dopo la quota, dalla più vecchia; senza l'add-on non valgono. Il resoconto al portale dice usate e rimaste per riga.
 * Dati inventati.
 */

final class FakeSiteRechargeUsage implements RechargeUsage
{
    public static int $used = 0;

    public function for(): string
    {
        return 'site';
    }

    public function usedOverQuota(string $orgId): int
    {
        return self::$used;
    }
}

beforeEach(function (): void {
    Notification::fake();
    $this->portal = fakePortal();
    $this->orgId = (string) $this->postJson('/api/portale/v1/orgs', ['token' => portalToken($this->portal, 'provision', [
        'ref' => 'sub_ric', 'org' => ['name' => 'Circolo Gamma', 'slug' => 'circolo-gamma'], 'owner' => ['email' => 'gamma@example.com', 'name' => 'Gino Bianchi'],
    ])])->json('org_id');
    $line = fn (string $id, string $kind, string $code, array $extra = []): array => $extra + ['id' => $id, 'kind' => $kind, 'code' => $code, 'version' => 1,
        'qty' => 1, 'period' => $kind === 'recharge' ? null : 'month', 'net_cents' => 0, 'starts_on' => now()->subMonths(2)->toDateString(),
        'ends_on' => now()->addDays(20)->toDateString(), 'retired_on' => null, 'for' => $kind === 'recharge' ? 'site' : null];
    $this->lines = [
        $line('plan', 'plan', 'gestionale'),
        $line('addon:site', 'addon', 'site'),
        // Due ricariche: la più vecchia scade prima e si consuma per prima.
        $line('r-vecchia', 'recharge', 'site_regen_20', ['qty' => 20, 'starts_on' => now()->subMonths(10)->toDateString(), 'ends_on' => now()->addMonths(2)->toDateString()]),
        $line('r-nuova', 'recharge', 'site_regen_20', ['qty' => 20, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(11)->toDateString()]),
        // Scaduta: non conta.
        $line('r-scaduta', 'recharge', 'site_regen_20', ['qty' => 20, 'starts_on' => now()->subMonths(14)->toDateString(), 'ends_on' => now()->subMonths(2)->toDateString()]),
    ];
    $this->send = fn (array $lines, int $rev) => $this->putJson("/api/portale/v3/orgs/{$this->orgId}/subscription", ['token' => portalToken($this->portal, 'subscription_v3', [
        'sub' => $this->orgId, 'ref' => 'sub_ric', 'rev' => $rev, 'status' => 'active', 'until' => now()->addMonth()->toDateString(), 'trial_ends' => null,
        'members' => 50, 'partner' => null, 'bundle' => null, 'lines' => $lines,
    ])])->assertOk();
});

it('consuma dalla ricarica più vecchia e dice quante unità restano', function (): void {
    ($this->send)($this->lines, 1);
    $recharges = app(Recharges::class);

    expect($recharges->left($this->orgId, 'site', 0))->toBe(40)
        ->and($recharges->left($this->orgId, 'site', 25))->toBe(15)
        ->and($recharges->left($this->orgId, 'site', 99))->toBe(0);
    $split = $recharges->allocate($this->orgId, 'site', 25);
    expect(array_column($split, 'id'))->toBe(['r-vecchia', 'r-nuova'])
        ->and(array_column($split, 'used'))->toBe([20, 5]);
    expect($recharges->allocate($this->orgId, 'einvoice', 0))->toBe([]);
});

it('senza l\'add-on le ricariche non valgono, e il resoconto al portale le riporta per riga', function (): void {
    ($this->send)($this->lines, 1);
    FakeSiteRechargeUsage::$used = 3;
    app()->tag([FakeSiteRechargeUsage::class], RechargeUsage::TAG);

    $row = collect(app(UsageReport::class)->collect())->firstWhere('org_id', $this->orgId);
    expect($row['recharges'])->toBe([
        ['line_id' => 'r-vecchia', 'for' => 'site', 'used' => 3, 'left' => 17],
        ['line_id' => 'r-nuova', 'for' => 'site', 'used' => 0, 'left' => 20],
    ]);

    // L'add-on tolto (ritirato ieri): le ricariche restanti non si usano più.
    $lines = $this->lines;
    $lines[1]['retired_on'] = now()->subDay()->toDateString();
    ($this->send)($lines, 2);
    app()->forgetScopedInstances();
    expect(app(Recharges::class)->left($this->orgId, 'site', 0))->toBe(0);
});
