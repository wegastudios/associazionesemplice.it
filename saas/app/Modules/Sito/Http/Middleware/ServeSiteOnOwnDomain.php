<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Middleware;

use App\Modules\Sito\Http\Controllers\PublicSiteController;
use App\Modules\Sito\Services\PublishedSiteHosts;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Risponde col sito pubblicato quando la richiesta arriva sull'indirizzo proprio verificato dell'associazione. Sta prima del
 * routing (nessuna rotta «jolly» sui domini dei clienti): tutto il resto, /area compresa, passa alle rotte di sempre.
 */
final readonly class ServeSiteOnOwnDomain
{
    public function __construct(private PublishedSiteHosts $hosts, private PublicSiteController $site) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->hosts->servesDomain($request)) {
            return $next($request);
        }
        $path = trim($request->path(), '/');

        return $this->site->showOnDomain($request->getHost(), $path === '' ? null : $path);
    }
}
