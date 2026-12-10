<?php

namespace App\Http\Middleware;

use App\Support\Seo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Intestazioni di sicurezza su ogni risposta: niente framing, niente sniffing, referrer ridotto, CSP restrittiva. */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        // Stili in linea usati dalle pagine; nessuno script; font e immagini solo dal sito stesso.
        // Solo le pagine pubbliche che hanno il banner delle statistiche (nonce) aprono GA4, mai l'amministrazione.
        $nonce = $request->attributes->get('analytics_nonce');
        if (is_string($nonce) && $nonce !== '') {
            $csp = "default-src 'none'; script-src 'nonce-{$nonce}' https://www.googletagmanager.com; connect-src https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com; img-src 'self' data: https://*.google-analytics.com https://*.googletagmanager.com; style-src 'self' 'unsafe-inline'; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";
        } else {
            $csp = "default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";
        }
        $response->headers->set('Content-Security-Policy', $csp);
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        // Si indicizzano solo home, argomenti e guide pubbliche; ticket, accesso, ricerca, amministrazione ed errori mai.
        if (! $request->is('sitemap.xml') && ($response->getStatusCode() !== 200 || Seo::canonical($request) === null)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
        $response->headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        return $response;
    }
}
