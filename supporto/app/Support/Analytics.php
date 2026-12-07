<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Statistiche (GA4) del sito pubblico di supporto, solo dopo il consenso «analytics».
 * Gli eventi non contengono mai dati personali, ID di ticket o token: solo nomi di guide, argomenti e metodi di accesso.
 */
class Analytics
{
    private const SESSION_KEY = 'analytics_events';

    public static function enabled(): bool
    {
        return trim((string) config('support.analytics.id')) !== '';
    }

    /** Evento da inviare nella pagina che si sta generando. */
    public static function push(Request $request, string $name, array $params = []): void
    {
        $events = $request->attributes->get('analytics_events', []);
        $events[] = ['name' => $name, 'params' => $params];
        $request->attributes->set('analytics_events', $events);
    }

    /** Evento da inviare alla pagina successiva (dopo un reindirizzamento): una volta sola. */
    public static function flash(Request $request, string $name, array $params = []): void
    {
        $events = $request->session()->get(self::SESSION_KEY, []);
        $events[] = ['name' => $name, 'params' => $params];
        $request->session()->flash(self::SESSION_KEY, $events);
    }

    /** Gli eventi della richiesta e quelli lasciati dalla pagina precedente. */
    public static function events(Request $request): array
    {
        $own = $request->attributes->get('analytics_events', []);
        $flashed = $request->hasSession() ? (array) $request->session()->get(self::SESSION_KEY, []) : [];

        return array_values(array_merge($flashed, $own));
    }

    /** Nonce dello script in linea, lo stesso per la pagina e per la CSP. */
    public static function nonce(Request $request): string
    {
        $nonce = $request->attributes->get('analytics_nonce');
        if (! is_string($nonce)) {
            $nonce = base64_encode(random_bytes(16));
            $request->attributes->set('analytics_nonce', $nonce);
        }

        return $nonce;
    }

    /** L'indirizzo della pagina senza ID dei ticket e senza parametri (nei link dei clienti ci sono firme). */
    public static function location(Request $request): string
    {
        $path = preg_replace('#/ticket/\d+#', '/ticket', $request->getPathInfo()) ?: '/';

        return $request->getSchemeAndHttpHost().$path;
    }

    /** Il titolo da inviare: nelle pagine dei ticket non quello vero, che può contenere l'oggetto. */
    public static function title(Request $request): ?string
    {
        return $request->is('ticket', 'ticket/*', 'i-miei-ticket', 'i-miei-ticket/*') ? 'Richiesta' : null;
    }

    /** Il termine cercato si invia solo se è breve e non sembra un dato personale. */
    public static function searchTerm(string $term): ?string
    {
        $term = trim($term);
        if ($term === '' || mb_strlen($term) > 40 || Str::contains($term, '@') || preg_match('/\d{5,}/', $term) || preg_match('#https?://|www\.#i', $term)) {
            return null;
        }

        return $term;
    }
}
