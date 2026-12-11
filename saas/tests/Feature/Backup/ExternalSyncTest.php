<?php

declare(strict_types=1);

use App\Modules\Backup\Contracts\ExternalCopy;
use App\Modules\Backup\ExternalAlertNotification;
use App\Modules\Backup\ExternalState;
use App\Modules\Backup\ExternalSync;
use App\Modules\Piattaforma\Contracts\UsageArchive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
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

/** Archivio dei conteggi d'uso finto: mese => CSV. */
function fakeUsage(array $months): void
{
    app()->instance(UsageArchive::class, new class($months) implements UsageArchive
    {
        public function __construct(private array $months) {}

        public function months(): array
        {
            return array_keys($this->months);
        }

        public function read(string $month): ?string
        {
            return $this->months[$month] ?? null;
        }
    });
    $pair = sodium_crypto_box_keypair();
    config(['saas.backup.public_key' => base64_encode(sodium_crypto_box_publickey($pair)), 'saas.backup.secret_key' => base64_encode($pair)]);
}

it('manda i conteggi d\'uso cifrati in una cartella loro, una volta sola, e si riaprono con la chiave dei backup', function (): void {
    $now = CarbonImmutable::parse('2030-06-15 12:00:00', 'UTC');
    $csv = "giorno;evento;dettaglio;conteggio\r\n\"2028-05-03\";\"login\";\"\";\"7\"\r\n";
    fakeUsage(['2028-05' => $csv]);
    $file = externalDir().'/testing/conteggi-uso/conteggi-2028-05.csv.enc';

    expect(app(ExternalSync::class)->run($now)['usage'])->toBe(['uploaded' => 1, 'deleted' => 0])
        ->and((string) file_get_contents($file))->not->toContain('login')
        ->and(app(ExternalSync::class)->run($now)['usage'])->toBe(['uploaded' => 0, 'deleted' => 0]);

    expect(Artisan::call('saas:backup:usage-open', ['mese' => '2028-05', '--ambiente' => 'testing']))->toBe(0)
        ->and(Artisan::output())->toBe($csv);

    // Un invio interrotto a metà si rifà.
    file_put_contents($file, 'troncato');
    expect(app(ExternalSync::class)->run($now)['usage']['uploaded'])->toBe(1);
});

it('i conteggi d\'uso restano fuori 48 mesi, anche se sul server non ci sono più; i dump sempre 30 giorni', function (): void {
    fakeUsage(['2026-06' => 'a', '2026-05' => 'b']);
    $dump = fakeDump(CarbonImmutable::parse('2030-05-01 12:00:00', 'UTC'));
    app(ExternalSync::class)->run(CarbonImmutable::parse('2030-05-01 12:00:00', 'UTC'));
    Storage::disk('backups')->delete([$dump, $dump.'.json']);
    fakeUsage([]);

    $r = app(ExternalSync::class)->run(CarbonImmutable::parse('2030-06-15 12:00:00', 'UTC'));
    expect($r['deleted'])->toBe(1)->and($r['usage'])->toBe(['uploaded' => 0, 'deleted' => 1])
        ->and(is_file(externalDir().'/testing/conteggi-uso/conteggi-2026-06.csv.enc'))->toBeTrue()
        ->and(is_file(externalDir().'/testing/conteggi-uso/conteggi-2026-05.csv.enc'))->toBeFalse();
});
