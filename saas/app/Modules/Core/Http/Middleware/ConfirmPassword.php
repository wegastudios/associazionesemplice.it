<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * «password.confirm»: come quello di Laravel, ma un salvataggio fatto da una pagina non la abbandona. Quello di Laravel
 * manda alla pagina della password e poi torna al modulo vuoto: sembra salvato e non lo è (15/12/2026, segnalato dal
 * titolare). Qui la pagina riceve un errore riconoscibile, chiede la password in una finestra e ripete da sola la richiesta
 * (resources/js/components/ConfermaPassword.vue). I dati scritti restano nel browser: mai nella sessione, spesso sono chiavi.
 */
final class ConfirmPassword extends RequirePassword
{
    /** La chiave dell'errore: la stessa in ConfermaPassword.vue. */
    public const string ERROR = 'password_confirm';

    /**
     * @param  Request  $request
     * @param  Closure(Request): mixed  $next
     * @param  string|null  $redirectToRoute
     * @param  string|int|null  $passwordTimeoutSeconds
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null): mixed
    {
        if (! $request->isMethodSafe() && $request->hasHeader('X-Inertia') && $this->shouldConfirmPassword($request, $passwordTimeoutSeconds === null ? null : (int) $passwordTimeoutSeconds)) {
            return back()->withErrors([self::ERROR => 'Serve la tua password: l\'operazione non è ancora stata fatta.']);
        }

        return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
