<?php

declare(strict_types=1);

namespace App\Modules\Portale\Http\Middleware;

use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rotte di un add-on: `addon:communications`. Funzione spenta o pacchetto non comprato: 404, come una pagina che non c'è
 * (stessa regola delle funzioni spente). Il valore è quello di Feature.
 */
final readonly class RequireAddOn
{
    public function __construct(
        private AddOns $addOns,
        private OrgContext $context,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $org = $this->context->require();

        abort_unless($this->addOns->enabled(Feature::from($feature), $org->id), 404);

        return $next($request);
    }
}
