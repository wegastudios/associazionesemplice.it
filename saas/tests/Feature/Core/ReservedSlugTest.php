<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgDirectory;

it('non lascia prendere a un\'associazione vera un nome riservato', function (): void {
    $orgs = app(OrgDirectory::class);

    // Con il jolly *.associazionesemplice.it anche i sottodomini espliciti di cPanel e dell'hosting (piano del 1/12/2026).
    foreach (['demosaas', 'app', 'app-demo', 'DemoSaaS', 'webmail', 'cpanel', 'autodiscover', 'portale', 'staging', 'test', 'supporto'] as $slug) {
        expect($orgs->slugTaken($slug))->toBeTrue();
    }
    expect($orgs->slugTaken('associazione-esempio-libera'))->toBeFalse();
    expect($orgs->slugTaken('prova-non-cliente'))->toBeFalse();
});
