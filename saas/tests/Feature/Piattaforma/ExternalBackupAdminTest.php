<?php

declare(strict_types=1);

use App\Modules\Core\Platform\PlatformConfig;
use App\Modules\Core\Platform\PlatformSettings;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/StaffHelpers.php';

/*
 * Impostazioni → Copia esterna (decisione del titolare del 4/12/2026): destinazione SFTP dei dump, prova, attivazione.
 * Il server SFTP qui è finto: dopo il salvataggio il disco si sostituisce con una cartella locale. Valori inventati.
 */

// Spezzata apposta: nessuno scanner deve scambiarla per una chiave vera.
const EXT_KEY = '-----BEGIN OPENSSH PRIVATE'.' KEY-----'."\nchiave-di-prova-inventata\n".'-----END OPENSSH PRIVATE'.' KEY-----';

function externalLocalDisk(): string
{
    $dir = storage_path('framework/testing/copia-esterna-'.bin2hex(random_bytes(4)));
    config(['filesystems.disks.backups_external' => ['driver' => 'local', 'root' => $dir, 'throw' => true]]);

    return $dir;
}

beforeEach(function (): void {
    loginStaff($this, makeStaff());
});

it('salva la destinazione cifrata, la porta nella configurazione e scrive nel registro solo le chiavi', function (): void {
    $this->get('/saas/admin/impostazioni/copia-esterna')->assertOk()
        ->assertSee('Copia esterna dei backup')->assertSee('non impostata')->assertSee('mai fatta')
        ->assertSee('la loro conservazione è a carico dell\'associazione', false);

    $this->post('/saas/admin/impostazioni/copia-esterna', ['settings' => [
        'external_host' => 'copie.example.test', 'external_port' => '23', 'external_username' => 'u-prova',
        'external_private_key' => EXT_KEY, 'external_fingerprint' => 'SHA256:impronta-inventata', 'external_root' => '/as',
        'external_in_eu' => '1',
    ]])->assertRedirect('/saas/admin/impostazioni/copia-esterna');

    $raw = (string) DB::table('core.platform_settings')->where('key', 'external.private_key')->value('value_enc');
    expect($raw)->not->toContain('chiave-di-prova-inventata');

    app(PlatformConfig::class)->apply();
    expect(config('filesystems.disks.backups_external'))->toMatchArray([
        'driver' => 'sftp', 'host' => 'copie.example.test', 'port' => 23, 'username' => 'u-prova', 'root' => '/as',
        'hostFingerprint' => 'SHA256:impronta-inventata', 'privateKey' => EXT_KEY,
    ])
        // Lo spazio dei backup resta quello di prima: la copia esterna è in aggiunta.
        ->and(config('filesystems.disks.backups.driver'))->toBe('local')
        ->and(config('saas.backup.external.active'))->toBeFalse()
        ->and(config('saas.backup.external.enabled'))->toBeFalse();

    $details = (string) DB::table('core.platform_audit')->where('action', 'backup_external.updated')->value('details');
    expect($details)->toContain('external.host')->not->toContain('copie.example.test')->not->toContain('chiave-di-prova');

    $this->get('/saas/admin/impostazioni/copia-esterna')->assertSee('copie.example.test')->assertSee('impostata')
        ->assertDontSee('chiave-di-prova-inventata');
});

it('senza impronta del server non costruisce la destinazione', function (): void {
    app(PlatformSettings::class)->save(['external.host' => 'copie.example.test', 'external.in_eu' => '1', 'external.active' => '1'], [], null);
    app(PlatformConfig::class)->apply();

    expect(config('filesystems.disks.backups_external'))->toBeNull()->and(config('saas.backup.external.active'))->toBeFalse();
});

it('si attiva solo dopo una prova riuscita e con la conferma UE; cambiare la destinazione la disattiva', function (): void {
    $this->post('/saas/admin/impostazioni/copia-esterna', ['settings' => [
        'external_host' => 'copie.example.test', 'external_fingerprint' => 'SHA256:impronta-inventata',
    ]]);
    app(PlatformConfig::class)->apply();
    $dir = externalLocalDisk();

    // Prima della prova non si attiva.
    $this->post('/saas/admin/impostazioni/copia-esterna/attiva', ['on' => '1'])->assertSessionHas('problem');

    // La prova scrive, rilegge e cancella: nella cartella non resta nulla.
    $this->post('/saas/admin/impostazioni/copia-esterna/prova')->assertSessionHas('status', fn (string $m): bool => str_contains($m, 'riuscito'));
    expect(glob($dir.'/.prova-*') ?: [])->toBe([]);

    // Senza la conferma UE non si attiva neanche dopo la prova.
    $this->post('/saas/admin/impostazioni/copia-esterna/attiva', ['on' => '1'])
        ->assertSessionHas('problem', fn (string $m): bool => str_contains($m, 'Unione europea'));

    app(PlatformSettings::class)->save(['external.in_eu' => '1'], [], null);
    $this->post('/saas/admin/impostazioni/copia-esterna/attiva', ['on' => '1'])->assertSessionHas('status', 'Copia esterna attivata.');
    app(PlatformConfig::class)->apply();
    expect(config('saas.backup.external.active'))->toBeTrue()
        ->and(DB::table('core.platform_audit')->where('action', 'backup_external.activated')->exists())->toBeTrue();

    // Nuova destinazione: la copia si ferma finché non si rifà la prova.
    $this->post('/saas/admin/impostazioni/copia-esterna', ['settings' => [
        'external_host' => 'altre-copie.example.test', 'external_fingerprint' => 'SHA256:impronta-inventata', 'external_in_eu' => '1',
    ]]);
    app(PlatformConfig::class)->apply();
    expect(config('saas.backup.external.active'))->toBeFalse();
});

it('una prova non riuscita lo dice senza credenziali e resta nel registro', function (): void {
    config(['filesystems.disks.backups_external' => ['driver' => 'sftp', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'u',
        'password' => 'password-inventata', 'hostFingerprint' => 'x', 'root' => '/', 'timeout' => 2, 'throw' => true]]);

    $this->post('/saas/admin/impostazioni/copia-esterna/prova')
        ->assertSessionHas('problem', fn (string $m): bool => str_contains($m, 'Collegamento non riuscito') && ! str_contains($m, 'password-inventata'));
    expect((string) DB::table('core.platform_audit')->where('action', 'backup_external.tested')->value('details'))->toContain('false');
});

it('solo l\'amministratore cambia, prova e attiva; gli altri vedono', function (): void {
    $this->post('/saas/admin/esci');
    loginStaff($this, makeStaff('vendita@example.test', 'sales'));

    $this->get('/saas/admin/impostazioni/copia-esterna')->assertOk()->assertSee('sola lettura')->assertDontSee('Prova il collegamento');
    $this->post('/saas/admin/impostazioni/copia-esterna', ['settings' => ['external_host' => 'x.example.test']])->assertForbidden();
    $this->post('/saas/admin/impostazioni/copia-esterna/prova')->assertForbidden();
    $this->post('/saas/admin/impostazioni/copia-esterna/attiva', ['on' => '1'])->assertForbidden();
    expect(DB::table('core.platform_settings')->count())->toBe(0);
});

it('mostra la scheda Copia esterna sotto Impostazioni', function (): void {
    $this->get('/saas/admin/impostazioni')->assertOk()->assertSee('Copia esterna');
});
