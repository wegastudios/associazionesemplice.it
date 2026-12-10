<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Conteggi d'uso del gestionale (decisione del titolare del 7/12/2026: niente GA4, niente cookie, niente banner). Solo contatori
 * giornalieri aggregati in core.product_counters: giorno, evento, dettaglio (numero del passo, nome dell'add-on), conteggio.
 * Mai persone, operatori, enti, indirizzi IP, browser o pagine; nessuna chiamata a servizi esterni.
 *
 * Spento finché non si accende SAAS_PRODUCT_COUNTERS (dopo il sì del titolare sul testo dell'informativa); in demo non conta mai.
 * Conservati 24 mesi qui e altri 24 in CSV (saas:usage:archive, titolare 10/12/2026).
 * Un conteggio non blocca né rallenta l'azione: se non riesce, si ignora.
 */
final readonly class ProductCounters
{
    public const LOGIN = 'login';

    public const ONBOARDING_STEP = 'onboarding_step';

    public const ONBOARDING_COMPLETED = 'onboarding_completed';

    public const MODULE_ENABLED = 'module_enabled';

    /** @var list<string> */
    public const EVENTS = [self::LOGIN, self::ONBOARDING_STEP, self::ONBOARDING_COMPLETED, self::MODULE_ENABLED];

    public function __construct(private DatabaseManager $db) {}

    public static function enabled(): bool
    {
        return filter_var(config('saas.product_counters.enabled'), FILTER_VALIDATE_BOOLEAN) && ! DemoScale::active();
    }

    public function count(string $event, string $detail = ''): void
    {
        if (! self::enabled() || ! in_array($event, self::EVENTS, true)) {
            return;
        }
        try {
            $this->db->connection('pgsql')->statement(
                'INSERT INTO core.product_counters (day, event, detail, count) VALUES (?, ?, ?, 1)
                 ON CONFLICT (day, event, detail) DO UPDATE SET count = core.product_counters.count + 1',
                [now('Europe/Rome')->toDateString(), $event, mb_substr($detail, 0, 60)],
            );
        } catch (Throwable) {
            // Un conteggio mancato non deve mai fermare l'accesso, la configurazione o l'acquisto.
        }
    }
}
