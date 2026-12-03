<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Sport\Rules\AffiliationRules;
use App\Modules\Sport\Rules\Expiry;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

/**
 * Promemoria email alla segreteria: un solo messaggio con le affiliazioni e le tessere in scadenza o scadute da poco
 * (dal plugin, Affiliations::run_reminders). Spento di partenza; ogni voce si segnala una sola volta per scadenza.
 */
final readonly class ReminderService
{
    public const ENABLED = 'sport.reminders';

    /** Voci già segnalate («tipo|riferimento», una per riga): restano solo quelle ancora attuali. */
    private const SENT = 'sport.reminders_sent';

    public function __construct(private AffiliationService $affiliations, private OrgSettings $settings, private OrgContacts $contacts) {}

    public function enabled(): bool
    {
        return $this->settings->get(self::ENABLED) === true || $this->settings->get(self::ENABLED) === 1;
    }

    public function setEnabled(bool $on): void
    {
        $this->settings->set(self::ENABLED, $on);
    }

    /**
     * Manda il promemoria se serve. Restituisce quante voci ha segnalato (0 = niente da segnalare o funzione spenta).
     */
    public function run(?string $today = null): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $to = $this->contacts->email();
        if ($to === null) {
            return 0;
        }
        $today ??= AffiliationService::today();
        $sent = $this->sent();
        $current = [];
        $lines = [];
        $fresh = [];
        foreach ($this->affiliations->affiliations('', '', $today) as $a) {
            if ($a['expires_on'] === null) {
                continue;
            }
            $kind = AffiliationRules::reminderKind('aff', $a['status'], Expiry::daysLeft($a['expires_on'], $today));
            if ($kind === '') {
                continue;
            }
            $key = $kind.'|'.$a['id'].':'.$a['expires_on'];
            $current[$key] = true;
            if (! isset($sent[$key])) {
                $fresh[] = $key;
                $lines[] = 'Affiliazione '.$a['body_name'].' '.$a['season'].($a['code'] !== '' ? ' (codice '.$a['code'].')' : '').': '.($a['status'] === Expiry::EXPIRING ? 'scade il ' : 'scaduta il ').Expiry::itDate($a['expires_on']);
            }
        }
        foreach ($this->affiliations->cards([], $today) as $c) {
            if ($c['expires_on'] === null) {
                continue;
            }
            $kind = AffiliationRules::reminderKind('card', $c['status'], Expiry::daysLeft($c['expires_on'], $today));
            if ($kind === '') {
                continue;
            }
            $key = $kind.'|'.$c['id'].':'.$c['expires_on'];
            $current[$key] = true;
            if (! isset($sent[$key])) {
                $fresh[] = $key;
                $lines[] = 'Tessera '.$c['body_name'].' di '.$c['person'].': '.($c['status'] === Expiry::EXPIRING ? 'scade il ' : 'scaduta il ').Expiry::itDate($c['expires_on']);
            }
        }
        // Resta memoria solo delle voci ancora attuali: le altre non servono più.
        $keep = implode("\n", array_keys($current));
        if ($fresh === []) {
            $this->settings->set(self::SENT, $keep);

            return 0;
        }
        $body = "Ciao,\n\nqueste affiliazioni e tessere richiedono attenzione:\n\n- ".implode("\n- ", $lines)."\n\nL'elenco completo è in Sport → Affiliazioni e Sport → Tessere degli enti: ".url('/gestionale/sport/affiliazioni');
        Mail::raw($body, static function (Message $m) use ($to): void {
            $m->to($to)->subject('Affiliazioni e tessere in scadenza');
        });
        $this->settings->set(self::SENT, $keep); // solo a invio riuscito: se la posta fallisce, si riprova domani

        return count($fresh);
    }

    /** @return array<string, true> */
    private function sent(): array
    {
        $raw = $this->settings->get(self::SENT);
        $out = [];
        foreach (is_string($raw) ? explode("\n", $raw) : [] as $k) {
            if ($k !== '') {
                $out[$k] = true;
            }
        }

        return $out;
    }
}
