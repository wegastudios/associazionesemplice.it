<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Demo\DemoBroadcasts;
use App\Modules\Comunicazioni\Jobs\SendBroadcastEmail;
use App\Modules\Comunicazioni\Jobs\SendBroadcastSms;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Demo\DemoEnvironment;
use App\Modules\Soci\Demo\DemoMembers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

// Comunicazioni finte per la demo: niente con la funzione spenta; accesa, due avvisi «già mandati» senza invii.

/** @return array{0: int, 1: int, 2: int} comunicazioni, destinatari, impostazioni dei fornitori */
function demoCounts(string $orgId): array
{
    return app(OrgContext::class)->run($orgId, fn (): array => [
        DB::table('app.broadcasts')->count(),
        DB::table('app.broadcast_recipients')->count(),
        DB::table('app.communication_settings')->count(),
    ]);
}

it('con la funzione spenta il seeder non scrive nulla', function (): void {
    demoOn(['saas.demo.people' => DemoMembers::COUNT, 'saas.communications.enabled' => false]);

    $org = app(DemoEnvironment::class)->seed();

    expect(demoCounts($org->id))->toBe([0, 0, 0]);
});

it('con la funzione accesa crea due avvisi già mandati, una sola volta, senza invii né chiavi', function (): void {
    Queue::fake();
    demoOn(['saas.demo.people' => DemoMembers::COUNT, 'saas.communications.enabled' => true]);

    $org = app(DemoEnvironment::class)->seed();

    [$broadcasts, $recipients, $settings] = demoCounts($org->id);
    expect($broadcasts)->toBe(2)->and($recipients)->toBeGreaterThan(10)->and($settings)->toBe(0)
        ->and(app(OrgContext::class)->run($org->id, fn (): int => DB::table('app.broadcasts')->where('status', 'done')->whereColumn('sent', 'total')->where('created_at', '<', now()->subDays(2))->count()))->toBe(2);

    app(OrgContext::class)->run($org->id, fn () => app(DemoBroadcasts::class)->seed($org->id));
    expect(demoCounts($org->id))->toBe([$broadcasts, $recipients, $settings]);

    Queue::assertNotPushed(SendBroadcastEmail::class);
    Queue::assertNotPushed(SendBroadcastSms::class);
});
