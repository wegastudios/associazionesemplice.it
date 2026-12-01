<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Feature;

/*
 * Interruttori per associazione (piano del 1/12/2026, punto 1): gli interruttori si leggono solo da Core\Contracts\Features.
 * Nessun file dell'applicazione legge direttamente la configurazione saas.<funzione>.enabled o la variabile d'ambiente:
 * altrimenti l'impostazione della singola associazione non varrebbe.
 */

/** @return list<string> i file (relativi a saas/) che leggono gli interruttori senza passare da Features */
function directFeatureReads(): array
{
    $base = dirname(__DIR__, 2);
    $names = implode('|', array_map(static fn (Feature $f): string => preg_quote($f->value, '/'), Feature::cases()));
    $envs = implode('|', array_map(static fn (Feature $f): string => 'SAAS_'.strtoupper($f->value), Feature::cases()));
    $allowed = ['app/Modules/Core/Org/OrgFeatures.php', 'app/Modules/Core/Contracts/Feature.php'];
    $found = [];

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$base}/app", FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
        if (in_array($relative, $allowed, true)) {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        if (preg_match('/saas\.('.$names.')\.enabled|[\'"]saas\.('.$names.')[\'"]|env\(\s*[\'"]('.$envs.')[\'"]/', $source) === 1) {
            $found[] = $relative;
        }
    }
    sort($found);

    return $found;
}

it('nessun file legge gli interruttori delle funzioni senza passare da Features', function (): void {
    expect(directFeatureReads())->toBe([]);
});

it('ogni interruttore ha il suo valore globale nella configurazione', function (): void {
    $config = require dirname(__DIR__, 2).'/config/saas.php';
    expect($config)->toBeArray();

    foreach (Feature::cases() as $feature) {
        expect($config[$feature->value] ?? null)->toBeArray()
            ->and($config[$feature->value]['enabled'] ?? null)->toBeBool();
    }
});
