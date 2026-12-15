<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * «password.confirm»: come quello di Laravel, ma ricorda se la password ha interrotto un salvataggio. In quel caso i dati
 * scritti non si conservano (possono essere chiavi dei fornitori) e dopo la conferma si torna alla pagina: bisogna dirlo,
 * altrimenti sembra salvato (Auth\PasswordConfirmedReply e la pagina Auth/ConfirmPassword).
 */
final class ConfirmPassword extends RequirePassword
{
    public const string INTERRUPTED = 'auth.password_interrupted';

    /**
     * @param  Request  $request
     * @param  string|null  $redirectToRoute
     * @param  string|int|null  $passwordTimeoutSeconds
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null): mixed
    {
        if ($this->shouldConfirmPassword($request, $passwordTimeoutSeconds)) {
            $request->session()->put(self::INTERRUPTED, ! $request->isMethodSafe());
        }

        return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
