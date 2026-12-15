<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Middleware;

use App\Modules\Contabilita\Ledger\OverdraftNotices;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Models\User;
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
    public function __construct(private OverdraftNotices $notices) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Anche le pagine dello staff passano di qui, con un utente che non è un operatore: il saldo solo a chi ne ha il permesso.
        $user = $request->user();
        $warning = $this->notices->take($user instanceof User && $user->can(Ability::ViewFunds->value));
        if ($warning !== null && $response instanceof RedirectResponse && $request->hasSession()) {
            $request->session()->flash('warning', $warning);
        }

        return $response;
    }
}
