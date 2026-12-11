<?php

namespace App\Http\Middleware;

use App\Exceptions\SupportException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chiamate firmate dal gestionale (SaaS) al sito di supporto.
 * Intestazioni: X-Timestamp (secondi unix, finestra di 5 minuti) e X-Signature = HMAC-SHA256 esadecimale con il segreto condiviso di
 * "timestamp \n METODO \n percorso \n sha256(corpo)". Senza segreto in configurazione l'accesso e spento.
 */
class VerifySaasSignature
{
    public const WINDOW_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', $timestamp."\n".strtoupper($method)."\n".$path."\n".hash('sha256', $body), $secret);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('support.saas_tickets.secret');
        if (strlen($secret) < 32) {
            throw SupportException::of('DISABLED', 'Funzione non attiva.', 404);
        }

        $timestamp = (string) $request->header('X-Timestamp');
        $signature = (string) $request->header('X-Signature');

        $valid = ctype_digit($timestamp)
            && abs(time() - (int) $timestamp) <= self::WINDOW_SECONDS
            && $signature !== ''
            && hash_equals(self::sign($secret, (int) $timestamp, $request->method(), '/'.$request->path(), $request->getContent()), strtolower($signature));

        if (! $valid) {
            throw SupportException::of('UNAUTHENTICATED', 'Firma non valida.', 401);
        }

        return $next($request);
    }
}
