<?php

declare(strict_types=1);

use App\Modules\Backup\Contracts\ExternalCopy;
use App\Modules\Backup\ExternalAlertNotification;
use App\Modules\Backup\ExternalState;
use App\Modules\Backup\ExternalSync;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * Copia esterna dei dump (decisione del titolare del 4/12/2026): invio dei file già cifrati, pulizia a 30 giorni sulla
 * destinazione, avvisi una volta per guasto. La destinazione qui è una cartella locale; i dump sono finti.
 */

function externalDir(): string
{
    return storage_path('framework/testing/copia-esterna-invio');
}

function fakeDump(CarbonImmutable $at, bool $withJson = true): string
{
    $path = sprintf('testing/shared/%s/shared-%s.dump.enc', $at->format('Y/m'), $at->format('Ymd\THis\Z'));
    Storage::disk('backups')->put($path, 'dump-cifrato-finto-'.$at->format('YmdHis'));
    if ($withJson) {
        Storage::disk('backups')->put($path.'.json', '{"database":"shared"}');
    }

    return $path;
}

beforeEach(function (): void {
    Storage::disk('backups')->deleteDirectory('testing');
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory(externalDir());
    config([
        'filesystems.disks.backups_external' => ['driver' => 'local', 'root' => externalDir(), 'throw' => true],
        'saas.backup.external.enabled' => true,
        'saas.backup.external.active' => true,
        'saas.staff_issuer.super_admins' => 'admin@example.test',
    ]);
    Cache::forget('saas:backup:external:stato');
    Notification::fake();
});

afterEach(function (): void {
    Storage::disk('backups')->deleteDirectory('testing');
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory(externalDir());
});

it('manda i dump completi così come sono, salta quelli ancora in scrittura e non li rimanda', function (): void {
    $now = CarbonImmutable::parse('2026-12-04 12:00:00', 'UTC');
    $a = fakeDump($now->subHours(2));
    $b = fakeDump($now->subHour());
    $writing = fakeDump($now, withJson: false);

    $r = app(ExternalSync::class)->run($now);
    expect($r['uploaded'])->toBe(2)
        ->and(file_get_contents(externalDir().'/'.$a))->toBe(Storage::disk('backups')->get($a))
        ->and(is_file(externalDir().'/'.$b.'.json'))->toBeTrue()
        ->and(is_file(externalDir().'/'.$writing))->toBeFalse();

    expect(app(ExternalSync::class)->run($now)['uploaded'])->toBe(0);
});

it('sulla destinazione tiene 48 ore di orari e 30 giorni di giornalieri, come sul server', function (): void {
    $now = CarbonImmutable::parse('2026-12-04 12:00:00', 'UTC');
    $old = fakeDump($now->subDays(31));
    app(ExternalSync::class)->run($now->subDays(31));
    expect(is_file(externalDir().'/'.$old))->toBeTrue();

    Storage::disk('backups')->delete([$old, $old.'.json']);
    $r = app(ExternalSync::class)->run($now);
    expect($r['deleted'])->toBe(1)->and(is_file(externalDir().'/'.$old))->toBeFalse();
});

it('non fa nulla se la copia non è accesa o non è attivata dal pannello', function (): void {
    fakeDump(CarbonImmutable::now()->subHour());
    config(['saas.backup.external.enabled' => false]);
    $this->artisan('saas:backup:external')->expectsOutputToContain('non attiva')->assertSuccessful();
    config(['saas.backup.external.enabled' => true, 'saas.backup.external.active' => false]);
    $this->artisan('saas:backup:external')->assertSuccessful();

    expect(is_dir(externalDir().'/testing'))->toBeFalse()->and(app(ExternalCopy::class)->problem())->toBeNull();
});

it('se l\'invio non riesce avvisa una volta sola, lo segnala alla salute, e avvisa quando riparte', function (): void {
    fakeDump(CarbonImmutable::now()->subHour());
    // Destinazione rotta: la cartella è un file.
    @mkdir(dirname(externalDir()), 0777, true);
    file_put_contents(externalDir(), 'non una cartella');

    $this->artisan('saas:backup:external')->assertFailed();
    $this->artisan('saas:backup:external')->assertFailed();
    Notification::assertSentOnDemandTimes(ExternalAlertNotification::class, 1);
    expect(app(ExternalCopy::class)->problem())->toContain('invio non riuscito')
        ->and(app(ExternalState::class)->get()['reason'])->not->toContain(externalDir());

    unlink(externalDir());
    $this->artisan('saas:backup:external')->expectsOutputToContain('1 dump mandati')->assertSuccessful();
    Notification::assertSentOnDemandTimes(ExternalAlertNotification::class, 2);
    expect(app(ExternalCopy::class)->problem())->toBeNull();
});

it('la salute avvisa se da più di 3 ore non c\'è un invio riuscito', function (): void {
    app(ExternalState::class)->succeeded(CarbonImmutable::now()->subHours(4));
    expect(app(ExternalCopy::class)->problem())->toBe('nessun invio riuscito nelle ultime 3 ore');
});
