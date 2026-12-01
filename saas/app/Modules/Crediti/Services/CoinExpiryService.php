<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Rules\CoinYearEnd;
use App\Modules\Soci\Contracts\People;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Moneta a fine anno sociale (dal plugin, CoinExpiry; decisione del titolare 1/12/2026, dettagli di Audit): l'associazione
 * sceglie se la moneta resta valida (di partenza) o se quella non usata scade. Vale per i saldi dei soci e per la parte in
 * moneta dei fondi degli istruttori.
 *  - Mai all'indietro: all'accensione si salva il giorno; scadono solo gli anni sociali che finiscono da quel giorno in poi.
 *  - Scade il saldo che c'era alla fine dell'anno sociale, mai più di quello di adesso: una voce «Scaduti…» per persona (o
 *    fondo) e anno, niente in prima nota né nel rendiconto.
 *  - Una sola email per persona e anno, dal trentesimo giorno prima della fine (al tutore operativo per il minore), anche se
 *    poi il saldo cambia.
 *  - «Riattiva» (segreteria, con motivo, tutto o in parte, una volta sola): CreditService::revive e, per i fondi,
 *    Funds::reviveCoins dalla pagina dei fondi.
 * L'anno sociale è quello della tessera, cioè l'anno fiscale (mese d'inizio di OrgFiscal).
 */
final readonly class CoinExpiryService
{
    /** L'ultima fine d'anno già fatta scadere («AAAA-MM-GG»): il lavoro di ogni giorno non rilegge tutti i saldi. */
    public const DONE = 'crediti.year_end_done';

    /** Tipo del registro dei promemoria (app.reminders): una email per persona e anno (rif. = fine dell'anno sociale). */
    public const NOTICE_KIND = 'coin_expiry';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private OrgFiscal $fiscal,
        private OrgContacts $contacts,
        private CreditService $credits,
        private Funds $funds,
        private People $people,
        private AuditLog $audit,
    ) {}

    public function on(): bool
    {
        return $this->credits->expirySince() !== null;
    }

    /** Accende o spegne la scadenza; all'accensione ricorda il giorno (vale dalla prossima fine dell'anno sociale). */
    public function set(bool $on): void
    {
        if ($on === $this->on()) {
            return;
        }
        if ($on) {
            $this->settings->set(CreditService::YEAR_END_SINCE, $this->today());
        }
        $this->settings->set(CreditService::YEAR_END, $on ? 'expire' : 'keep');
        $this->audit->record('credits.expiry_set', null, null, ['on' => $on]);
    }

    /**
     * Il lavoro di ogni giorno (saas:credits:year-end): l'avviso un mese prima e la scadenza il primo giorno del nuovo anno
     * sociale. Con la moneta spenta per l'associazione non fa nulla.
     *
     * @return array{notified: int, expired: int}
     */
    public function run(string $today): array
    {
        if (! $this->credits->enabled()) {
            return ['notified' => 0, 'expired' => 0];
        }

        return ['notified' => $this->notify($today), 'expired' => $this->expire($today)];
    }

    /** La scadenza dell'anno sociale appena finito, se vale per lui: voci scritte (soci e fondi). */
    public function expire(string $today): int
    {
        $since = $this->credits->expirySince();
        $year = CoinYearEnd::previousOf($today, $this->fiscal->startMonth());
        if ($since === null || $year['end'] < $since || $this->settings->get(self::DONE) === $year['end']) {
            return 0; // spenta, anno finito prima dell'accensione (mai all'indietro) o già fatto
        }
        $label = CoinYearEnd::label($year['label']);
        $n = 0;
        // Il saldo a fine anno: i movimenti fino alla mezzanotte del primo giorno del nuovo anno (fuso dell'applicazione).
        foreach ($this->connection()->table('app.credit_entries')->where('created_at', '<', CoinYearEnd::dayAfter($year['end']).' 00:00:00')
            ->groupBy('person_id')->havingRaw('sum(delta) > 0')->orderBy('person_id')->selectRaw('person_id, sum(delta) AS balance')->get() as $r) {
            $v = get_object_vars($r);
            if (! is_string($v['person_id'] ?? null) || ! is_numeric($v['balance'] ?? null)) {
                continue;
            }
            try {
                $n += $this->credits->expireBalance($v['person_id'], (int) $v['balance'], $label) > 0 ? 1 : 0;
            } catch (CreditError) {
                continue; // non è più socio: il saldo resta com'è
            }
        }
        if ($this->funds->enabled()) {
            $n += $this->funds->expireCoins($year['end'], $today, $label);
        }
        $this->settings->set(self::DONE, $year['end']);
        $this->audit->record('credits.year_end', null, null, ['year' => $year['label'], 'entries' => $n]);

        return $n;
    }

    /** Una sola email per persona e anno, dal trentesimo giorno prima della fine dell'anno sociale. Restituisce le email mandate. */
    public function notify(string $today): int
    {
        if (! $this->on()) {
            return 0;
        }
        $end = CoinYearEnd::yearOf($today, $this->fiscal->startMonth())['end'];
        if ($today < CoinYearEnd::noticeFrom($end)) {
            return 0;
        }
        $org = $this->context->require()->id;
        $n = 0;
        foreach ($this->holders() as $personId => $balance) {
            // Prima si segna (chiave unica): una sola per persona e anno, anche se l'invio non va o se poi il saldo cambia.
            if ($this->connection()->table('app.reminders')->insertOrIgnore(['org_id' => $org, 'person_id' => $personId, 'kind' => self::NOTICE_KIND, 'ref' => $end]) === 0) {
                continue;
            }
            $to = $this->recipient($personId, $today);
            if ($to === null) {
                continue;
            }
            try {
                $this->mail($to, $balance, $end, $org);
                $n++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /**
     * Per la pagina AssoCrediti: la prossima scadenza, quanti soci con un saldo, quanta moneta e il giorno dell'avviso.
     *
     * @return array{end: string, people: int, coins: int, notice: string}|null
     */
    public function summary(string $today): ?array
    {
        if (! $this->on()) {
            return null;
        }
        $end = CoinYearEnd::yearOf($today, $this->fiscal->startMonth())['end'];
        $holders = $this->holders();

        return ['end' => $end, 'people' => count($holders), 'coins' => array_sum($holders), 'notice' => CoinYearEnd::noticeFrom($end)];
    }

    /** @return array<string, int> i soci con un saldo positivo: persona => saldo */
    private function holders(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.credit_entries as e')->join('app.people as p', 'p.id', '=', 'e.person_id')->whereNull('p.deleted_at')
            ->groupBy('e.person_id')->havingRaw('sum(e.delta) > 0')->orderBy('e.person_id')->selectRaw('e.person_id, sum(e.delta) AS balance')->get() as $r) {
            $v = get_object_vars($r);
            if (is_string($v['person_id'] ?? null) && is_numeric($v['balance'] ?? null)) {
                $out[$v['person_id']] = (int) $v['balance'];
            }
        }

        return $out;
    }

    /**
     * A chi scrivere: al socio; per il minore al genitore o tutore operativo, con il nome del minore.
     *
     * @return array{email: string, name: string, about: string|null}|null
     */
    private function recipient(string $personId, string $today): ?array
    {
        $person = $this->people->card($personId);
        if ($person === null) {
            return null;
        }
        $birth = $person['birth_date'];
        if ($birth !== null && $birth > date('Y-m-d', (int) strtotime($today.' -18 years'))) {
            foreach ($this->people->guardians($personId) as $g) {
                if ($g['operative'] && is_string($g['email']) && filter_var($g['email'], FILTER_VALIDATE_EMAIL) !== false) {
                    return ['email' => $g['email'], 'name' => $g['first_name'], 'about' => $person['first_name']];
                }
            }

            return null;
        }
        $email = $person['email'];

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? ['email' => $email, 'name' => $person['first_name'], 'about' => null] : null;
    }

    /** @param  array{email: string, name: string, about: string|null}  $to */
    private function mail(array $to, int $balance, string $end, string $org): void
    {
        $name = $this->credits->coinName();
        $date = date('d/m/Y', (int) strtotime($end));
        // Il nome dell'associazione, come nel plugin (Audit, 1/12/2026).
        $orgName = $this->db->connection('pgsql')->table('core.orgs')->where('id', $org)->value('name');
        $who = is_string($orgName) && $orgName !== '' ? $orgName : 'l\'associazione';
        $lines = [($to['about'] !== null ? 'per '.$to['about'].' ' : '').'hai ancora '.$name->n($balance).' da usare. Come stabilito da '.$who.', '
            .$name->plural.' non usati scadono alla fine dell\'anno sociale, il '.$date.'. Puoi usarli entro quel giorno per corsi, eventi e risorse.'];
        $secretary = $this->contacts->email();
        if ($secretary !== null) {
            $lines[] = 'Per domande scrivi alla segreteria: '.$secretary;
        }
        MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $to['email']), new CoinMail('I tuoi '.$name->plural.' scadono il '.$date, 'Ciao '.$to['name'].',', $lines),
            MailQueue::BULK, now()->addHours(MailQueue::BULK_RETRY_HOURS))->forFeature(Feature::Credits, $org));
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
