<?php

declare(strict_types=1);

namespace App\Modules\Core\Demo;

use App\Modules\Core\Contracts\DemoScale;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Nella demo girano solo i lavori che lavorano sul suo database e sui suoi file (docs/DEMO.md): niente backup, servizio
 * chiavi, promemoria, ciclo di vita, portale, pagamenti né altro che parli con l'esterno. Elenco dei permessi, non dei
 * divieti: un lavoro nuovo di domani resta spento nella demo finché non lo si mette qui (e la prova sullo schedule lo dice).
 */
final class DemoSchedule
{
    /** Pezzi di comando dei lavori che nella demo girano. */
    public const ALLOWED = [
        'queue:work',                      // lavoratori delle code: solo lavori interni (la posta è scartata, vedi DemoMailGuard)
        'queue:prune-failed',              // pulizia dei lavori falliti
        'saas:tmp:purge',                  // file di lavoro temporanei
        'saas:demo:reset',                 // azzeramento notturno alle 03:30
        'saas:audit:partitions',           // partizioni del registro del suo database
        'saas:audit:prune-security',       // pulizia del registro di sicurezza del suo database
        'saas:receipts:fix',               // ricevute del suo database
        'saas:applications:prune',         // domande di adesione scadute
        'saas:people:purge',               // persone eliminate e certificati scaduti: solo il suo database e i suoi file, dopo l'azzeramento
        'saas:broadcasts:purge',           // testo e destinatari delle comunicazioni a gruppi dopo 12 mesi: solo il suo database
        'saas:ai:purge-questions',         // domande sui dati oltre i giorni di conservazione e conteggi dell'AI oltre i 12 mesi: solo il suo database
        'saas:site:purge-usage',           // conteggi delle rigenerazioni del sito oltre i 12 mesi: solo il suo database
        'saas:member-access:prune',        // link e sessioni scaduti dell'area soci
        'saas:files:usage',                // contatore dello spazio sul suo disco
        'saas:crypt:upgrade-format:prune', // copie d'appoggio interne
        'saas:members:auto-suspend',       // sospensione automatica dei soci (05:13, dopo l'azzeramento): solo il suo database
    ];

    /** Lavori che nella demo NON girano, con il motivo (per DEMO.md e per la prova). */
    public const OFF = [
        'saas:night' => 'controlli notturni e copia delle teste del registro: inutili su dati che si azzerano ogni notte',
        'saas:backup:dump' => 'copie di sicurezza: nessun backup, nessun disco esterno',
        'saas:backup:prune' => 'copie di sicurezza',
        'saas:backup:restore-test' => 'copie di sicurezza',
        'saas:keys:monitor' => 'servizio chiavi: la demo usa la chiave locale',
        'saas:reminders:send' => 'promemoria ai soci: nessuna posta',
        'saas:course-credits:notify' => 'avvisi degli importi a favore in scadenza: nessuna posta',
        'saas:activity-reminders:send' => 'promemoria «domani» di eventi e lezioni: nessuna posta',
        'saas:course-dues:send' => 'promemoria della mensilità dei corsi non pagata: nessuna posta',
        'saas:life-notices:send' => 'avvisi della vita associativa (votazioni, prestiti scaduti): nessuna posta',
        'saas:credits:year-end' => 'moneta a fine anno sociale: avviso per email e scadenza; nessuna posta, e i dati si azzerano ogni notte',
        'saas:fund-watch:yearend-mail' => 'promemoria delle verifiche di fine anno dei fondi: nessuna posta',
        'saas:sport:reminders' => 'promemoria di scadenza di affiliazioni e tessere: nessuna posta',
        'saas:provisional:snapshots' => 'situazione di fine mese del rendiconto provvisorio: inutile su dati che si azzerano ogni notte',
        'saas:payments:requeue-webhooks' => 'pagamenti online: nessun Stripe',
        'saas:sumup:check-pending' => 'pagamenti online: nessun SumUp nella demo',
        'saas:wallet:check' => 'Apple Wallet: nessun certificato nella demo, e l\'email allo staff parte solo in produzione',
        'saas:wallet:reminders' => 'Apple Wallet: promemoria dello staff, solo in produzione',
        'saas:audit:prune' => 'potatura del registro',
        'saas:newsletter:sync' => 'newsletter: nessun fornitore esterno nella demo',
        'saas:einvoice:digest' => 'fattura elettronica: nella demo i dati si azzerano ogni notte, niente da conservare',
        'saas:einvoice:fetch' => 'fattura elettronica: nessun ponte con lo SDI nella demo',
        'saas:communications:revoke-keys' => 'comunicazioni: nessun abbonamento letto dal portale nella demo',
        'saas:member-app:revoke' => 'app dei soci: nessun abbonamento letto dal portale nella demo',
        'saas:portal:usage' => 'portale: nessun collegamento',
        'saas:portal:suspend-expired' => 'ciclo di vita: nessun collegamento col portale',
        'saas:portal:purge-expired' => 'ciclo di vita',
        'saas:portal:lifecycle-notices' => 'ciclo di vita: avvisi',
        'saas:portal:verify-domains' => 'domini personalizzati: verifica verso l\'esterno',
        'saas:portal:refresh-lines' => 'abbonamenti v3 dal portale: nella demo non ce ne sono',
        'saas:addons:retire' => 'add-on tolti: la demo ha tutti i pacchetti e si azzera ogni notte',
        'saas:documents:expire' => 'documenti a fine conservazione: la demo ha l\'Archivio documenti e si azzera ogni notte',
        'saas:cloud:copy' => 'copia nel cloud delle associazioni: nessun collegamento esterno nella demo',
        'saas:usage:archive' => 'conteggi d\'uso: nella demo non si conta',
        'saas:booking-holds:release' => 'posti non pagati: nessuna posta dalla demo',
        'saas:public-requests:run' => 'richieste di posto dal sito: nessuna posta dalla demo, e i dati si azzerano ogni notte',
        'saas:resource-reminders:send' => 'promemoria delle risorse: nessuna posta dalla demo',
    ];

    public static function allowed(?string $command): bool
    {
        if ($command === null) {
            return false;
        }
        foreach (self::ALLOWED as $part) {
            if (str_contains($command, $part)) {
                return true;
            }
        }

        return false;
    }

    /** Spegne ogni lavoro non ammesso (con la demo accesa e fuori dalla produzione); gli altri restano come sono. */
    public static function restrict(Schedule $schedule): void
    {
        if (! DemoScale::restricted()) {
            return;
        }
        foreach ($schedule->events() as $event) {
            if (! self::allowed($event->command)) {
                $event->skip(true);
            }
        }
    }
}
