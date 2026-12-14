<?php

declare(strict_types=1);

use App\Modules\Core\Http\Middleware\DemoFileBarrier;
use App\Modules\Core\Http\Middleware\UseCookieSession;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteInstance;
use Illuminate\Support\Facades\Route;

/*
 * Moduli aperti a chiunque (adesione, donazione, area soci): limiti di frequenza su ogni invio, nessun file in arrivo,
 * nessuna scrittura che sopravviva all'azzeramento notturno (il database si ricrea, la cartella dei file si svuota).
 */

it('ogni invio dei moduli pubblici ha un limite di frequenza o uno proprio nel codice dell\'accesso', function (): void {
    // L'accesso dell'area soci (codice, link) conta i tentativi nel controller e nel servizio (RateLimiter).
    $ownLimiter = ['member.login.request', 'member.login.code', 'member.login.link.enter', 'member.switch', 'member.logout', 'member.logout.all', 'member.login.demo'];
    $unlimited = [];
    $seen = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array(UseCookieSession::MARKER, $route->gatherMiddleware(), true) || array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
            continue;
        }
        $seen++;
        $name = (string) $route->getName();
        $limited = collect($route->gatherMiddleware())->contains(static fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:'));
        $name = (string) preg_replace('/^custom\./', '', $name);
        if (! $limited && ! in_array($name, $ownLimiter, true)) {
            $unlimited[] = $route->uri();
        }
    }

    expect($seen)->toBeGreaterThan(8)->and($unlimited)->toBe([]);
});

it('nessuna rotta dei moduli pubblici ha un controllo che riceve file', function (): void {
    $sources = '';
    foreach (['AreaSoci', 'Soci'] as $module) {
        foreach (glob(base_path("app/Modules/$module/Http/Controllers/Public*.php")) ?: [] as $file) {
            $sources .= (string) file_get_contents($file);
        }
    }
    // Eccezione: lo scontrino del rimborso spese (E8b, dal plugin) lo carica solo un volontario entrato nell'area soci,
    // cifrato come i certificati; nella demo lo ferma comunque DemoFileBarrier (prova qui sotto) e il controller lo rifiuta.
    // Anche WalletController: i certificati Apple e Google li carica solo chi gestisce l'associazione, con la password di conferma, cifrati; nella demo li ferma DemoFileBarrier.
    // E CardDesignController: logo e sfondo della tessera li carica solo chi gestisce l'associazione; nella demo li ferma DemoFileBarrier.
    $uploads = ['MemberRefundsController.php', 'WalletController.php', 'CardDesignController.php'];
    foreach (glob(base_path('app/Modules/AreaSoci/Http/Controllers/*.php')) ?: [] as $file) {
        if (! in_array(basename($file), $uploads, true)) {
            $sources .= (string) file_get_contents($file);
        }
    }

    expect($sources)->not->toContain('request->file(')->not->toContain('hasFile(')->not->toContain('allFiles')->not->toContain('UploadedFile');
});

it('nella demo un file in arrivo su una rotta pubblica è rifiutato, anche se il controller lo ignorerebbe', function (): void {
    demoOn();
    $route = Route::getRoutes()->getByName('application.submit');
    expect($route)->toBeInstanceOf(RouteInstance::class);

    $request = Request::create('/adesione/demo', 'POST', [], [], ['allegato' => UploadedFile::fake()->create('carta.pdf', 10)]);
    $request->setRouteResolver(static fn () => $route);
    $response = (new DemoFileBarrier)->handle($request, static fn () => response('ok'));

    expect($response->getStatusCode())->toBe(422)->and(json_decode((string) $response->getContent(), true)['message'] ?? null)->toBe('Nella demo il caricamento dei file è spento.');
});

it('fuori dalla demo lo stesso invio non è fermato dal guardiano', function (): void {
    config(['saas.demo.enabled' => false]);
    $route = Route::getRoutes()->getByName('application.submit');
    $request = Request::create('/adesione/demo', 'POST', [], [], ['allegato' => UploadedFile::fake()->create('carta.pdf', 10)]);
    $request->setRouteResolver(static fn () => $route);

    expect((new DemoFileBarrier)->handle($request, static fn () => response('ok'))->getContent())->toBe('ok');
});
