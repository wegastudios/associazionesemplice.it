<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Contracts\DemoScale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Intestazioni di sicurezza su ogni risposta. La Content-Security-Policy ammette solo risorse nostre; con il
 * server di sviluppo di Vite acceso non si applica, perché carica gli script da un'altra porta.
 * Una risposta che ne porta già una più stretta (il sito pubblicato, l'anteprima) la tiene.
 */
final class SecurityHeaders
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        // Non si dice a nessuno quale versione di PHP gira sul server.
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        // La demo è pubblica ma non si indicizza: nessun motore di ricerca la mostra (vale anche per le pagine di errore).
        if (DemoScale::restricted()) {
            $headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        }

        if (! Vite::isRunningHot() && ! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data:",
                "font-src 'self'",
                "connect-src 'self'",
                "form-action 'self'",
                "frame-ancestors 'none'",
                "base-uri 'self'",
                "object-src 'none'",
            ]));
        }

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if ($request->user() !== null) {
            // Le pagine con dati personali non restano nella cache del browser né dei proxy.
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
