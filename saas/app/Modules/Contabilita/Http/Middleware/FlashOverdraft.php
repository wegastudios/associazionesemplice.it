<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Middleware;

use App\Modules\Contabilita\Ledger\OverdraftNotices;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\CurrentOperator;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dopo un salvataggio che ha portato un conto sotto zero, l'avviso (flash «warning») sulla pagina successiva. Non blocca
 * nulla: la registrazione è già fatta. Sta nel gruppo «web», quindi vale per ogni modulo che registra uscite.
 */
final readonly class FlashOverdraft
{
    public function __construct(private OverdraftNotices $notices, private CurrentOperator $operator) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Il saldo solo a chi può vedere fondi e conti. Le pagine dello staff passano di qui senza un operatore.
        $warning = $this->notices->take($this->operator->get()?->can(Ability::ViewFunds) ?? false);
        if ($warning !== null && $response instanceof RedirectResponse && $request->hasSession()) {
            $request->session()->flash('warning', $warning);
        }

        return $response;
    }
}
