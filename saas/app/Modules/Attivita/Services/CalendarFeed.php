<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Rules\Ics;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Support\Facades\Cache;

/**
 * Calendario abbonabile (dal Calendar del plugin): lezioni dei corsi e date degli eventi in un indirizzo segreto da
 * aggiungere a Google Calendar, Apple Calendar o Outlook, che si aggiornano da soli. Spento di partenza: lo accende
 * l'associazione; rigenerando il codice il vecchio indirizzo smette di funzionare.
 */
final readonly class CalendarFeed
{
    public const ENABLED = 'attivita.ical_enabled';

    private const SALT = 'attivita.ical_salt';

    /** Secondi in cui il file resta ricordato (come il plugin: un'ora). */
    private const TTL = 3600;

    public function __construct(
        private OrgSettings $settings,
        private OrgContext $context,
        private OrgDirectory $directory,
        private AttendanceService $attendance,
        private AuditLog $audit,
    ) {}

    public function enabled(): bool
    {
        return filter_var($this->settings->get(self::ENABLED, false), FILTER_VALIDATE_BOOLEAN);
    }

    public function setEnabled(bool $on): void
    {
        $this->settings->set(self::ENABLED, $on);
        $this->audit->record($on ? 'calendar.feed_enabled' : 'calendar.feed_disabled');
    }

    /** Il codice segreto dell'indirizzo: dal sale dell'associazione e dalla chiave dell'applicazione. */
    public function token(): string
    {
        $salt = $this->settings->get(self::SALT);
        if (! is_string($salt) || $salt === '') {
            $salt = bin2hex(random_bytes(16));
            $this->settings->set(self::SALT, $salt);
        }
        $key = config('app.key');

        return substr(hash_hmac('sha256', 'ical|'.$this->context->require()->id.'|'.$salt, is_string($key) ? $key : ''), 0, 32);
    }

    public function regenerate(): void
    {
        $this->settings->set(self::SALT, bin2hex(random_bytes(16)));
        Cache::forget($this->cacheKey());
        $this->audit->record('calendar.token_regenerated');
    }

    /** Indirizzo https del calendario (null se l'associazione non ha un indirizzo pubblico). */
    public function url(): ?string
    {
        $slug = $this->directory->slug($this->context->require()->id);

        return $slug === null ? null : route('activities.ical', ['slug' => $slug, 'token' => $this->token()]);
    }

    public function matches(string $token): bool
    {
        return $this->enabled() && hash_equals($this->token(), $token);
    }

    /** Il calendario in formato iCalendar: da 30 giorni fa a 13 mesi avanti (come il plugin). */
    public function ics(string $orgName): string
    {
        return Cache::remember($this->cacheKey(), self::TTL, function () use ($orgName): string {
            $today = now('Europe/Rome');
            $appUrl = config('app.url');
            $host = parse_url(is_string($appUrl) ? $appUrl : '', PHP_URL_HOST);
            $events = [];
            foreach ($this->attendance->calendar($today->subDays(30)->toDateString(), $today->addMonths(13)->toDateString()) as $o) {
                $events[] = [
                    'uid' => 'asem-'.($o['session_id'] !== null ? 's'.$o['session_id'] : 'a'.$o['activity_id'].'-'.$o['date']).'@'.(is_string($host) ? $host : 'associazionesemplice.it'),
                    'summary' => $o['title'], 'date' => $o['date'], 'start' => $o['start'], 'end' => $o['end'], 'location' => $o['location'],
                ];
            }

            return Ics::calendar(($orgName !== '' ? $orgName.' — ' : '').'Corsi ed eventi', $events, 'Europe/Rome', gmdate('Ymd\THis\Z'));
        });
    }

    private function cacheKey(): string
    {
        return 'ical:'.$this->context->require()->id.':'.now('Europe/Rome')->toDateString();
    }
}
