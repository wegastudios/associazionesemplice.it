<?php

declare(strict_types=1);

use App\Modules\Sito\Consent\ServiceCatalog;
use App\Modules\Sito\Consent\ServiceCategory;

it('il catalogo ha i servizi del primo giro e le categorie giuste', function (): void {
    $all = ServiceCatalog::all();

    expect(array_keys($all))->toBe(['ga4', 'matomo', 'plausible', 'umami', 'meta_pixel', 'gtm', 'google_maps', 'youtube', 'vimeo'])
        ->and($all['plausible']->category)->toBe(ServiceCategory::Anonymous)
        ->and($all['umami']->category->requiresConsent())->toBeFalse()
        ->and($all['ga4']->category->requiresConsent())->toBeTrue()
        ->and($all['meta_pixel']->category)->toBe(ServiceCategory::Marketing)
        ->and($all['gtm']->category)->toBe(ServiceCategory::Marketing)
        ->and($all['youtube']->category)->toBe(ServiceCategory::Media)
        ->and(ServiceCatalog::find('non-esiste'))->toBeNull();
});

it('ogni host fisso è un nome host semplice, mai un indirizzo o un carattere speciale', function (): void {
    foreach (ServiceCatalog::all() as $service) {
        foreach ($service->hosts as $host) {
            expect($host)->toMatch('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/');
        }
        expect($service->privacyUrl)->toStartWith('https://')->and($service->name)->not->toBe('')->and($service->purpose)->not->toBe('');
    }
});

it('valida gli ID e rifiuta valori fuori formato', function (): void {
    $ga = ServiceCatalog::find('ga4');
    $matomo = ServiceCatalog::find('matomo');
    $maps = ServiceCatalog::find('google_maps');

    expect($ga?->check(['id' => 'G-ABC123XYZ9'])['errors'])->toBe([])
        ->and($ga?->check(['id' => 'UA-1234-1'])['errors'])->toHaveKey('id')
        ->and($ga?->check(['id' => "G-ABC123\"><script>"])['errors'])->toHaveKey('id')
        ->and($ga?->check([])['errors'])->toHaveKey('id')
        ->and($matomo?->check(['host' => 'stat.example.org', 'id' => '3'])['errors'])->toBe([])
        ->and($matomo?->check(['host' => 'https://stat.example.org', 'id' => '3'])['errors'])->toHaveKey('host')
        ->and($matomo?->check(['host' => '127.0.0.1', 'id' => '3'])['errors'])->toHaveKey('host')
        ->and($matomo?->check(['host' => 'localhost', 'id' => '3'])['errors'])->toHaveKey('host')
        ->and($matomo?->check(['host' => 'stat.example.org/x', 'id' => '3'])['errors'])->toHaveKey('host')
        ->and($maps?->check(['embed' => 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d1'])['errors'])->toBe([])
        ->and($maps?->check(['embed' => 'https://evil.example/maps/embed?pb=!1m18!1m12!1m3'])['errors'])->toHaveKey('embed')
        ->and($maps?->check(['embed' => 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3'."\n".'x'])['errors'])->toHaveKey('embed');
});

it('usa il valore predefinito di Umami e apre solo gli host indicati', function (): void {
    $umami = ServiceCatalog::find('umami');
    $checked = $umami?->check(['id' => '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0']);
    $matomo = ServiceCatalog::find('matomo');

    expect($checked['errors'] ?? null)->toBe([])
        ->and($checked['values']['host'] ?? null)->toBe('cloud.umami.is')
        ->and($umami?->hostsFor($checked['values'] ?? []))->toBe(['cloud.umami.is'])
        ->and($matomo?->hostsFor(['host' => 'stat.example.org', 'id' => '3']))->toBe(['stat.example.org'])
        ->and(ServiceCatalog::find('ga4')?->hostsFor(['id' => 'G-ABC123XYZ9']))->toContain('www.googletagmanager.com');
});
