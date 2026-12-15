<?php

declare(strict_types=1);

namespace App\Modules\Core\Auth;

use App\Modules\Core\Http\Middleware\ConfirmPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Fortify;

/** Password confermata: se aveva interrotto un salvataggio, la pagina dice che va rifatto (niente è stato salvato). */
final class PasswordConfirmedReply implements PasswordConfirmedResponse
{
    public const string RETRY = 'Password confermata. Non abbiamo ancora salvato nulla: ripeti l\'operazione, non ti chiederemo di nuovo la password per 15 minuti.';

    /** @param  Request  $request */
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        $interrupted = $request->session()->pull(ConfirmPassword::INTERRUPTED) === true;
        if ($request->wantsJson()) {
            return new JsonResponse('', 201);
        }
        $response = redirect()->intended(Fortify::redirects('password-confirmation'));

        return $interrupted ? $response->with('warning', self::RETRY) : $response;
    }
}
