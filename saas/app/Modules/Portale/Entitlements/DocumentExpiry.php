<?php

declare(strict_types=1);

namespace App\Modules\Portale\Entitlements;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\FiscalYearCalendar;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\RetainedDocument;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Portale\Notifications\DocumentExpiryNotice;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Documenti scaduti (decisioni del titolare del 9/12/2026, piano «conservazione documenti»). Ogni notte, per le
 * associazioni con il servizio attivo, si calcola la scadenza di ogni file ({@see DocumentRetention}):
 *  - Archivio documenti attivo e pagato → fine dell'anno fiscale + 10 anni;
 *  - Archivio disdetto (c'era e il periodo pagato è finito, quindi il pacchetto non c'è più) → anno chiuso come
 *    sotto; documenti senza chiusura d'anno → caricamento + 12 mesi;
 *  - anno fiscale chiuso → la più tarda tra fine anno e chiusura, + 12 mesi;
 *  - anno mai chiuso → fine anno + 24 mesi (l'avviso dice di chiuderlo);
 *  - senza anno fiscale → caricamento + 12 mesi.
 * Gli avvisi vanno per lotti: il primo quando la prima scadenza è entro 60 giorni, e il lotto prende le scadenze dei 30
 * giorni dopo; la cancellazione è il giorno dell'ultima del lotto, mai prima di 7 giorni dal primo avviso. Altri avvisi a
 * 30 e a 7 giorni. Si cancellano solo i file del lotto che c'erano già al primo avviso e che risultano ancora scaduti quel
 * giorno (se nel frattempo torna l'Archivio, non si cancella niente). A servizio finito non si cancella nessun
 * file e il lotto già avvisato si azzera: l'ente ha 12 mesi per riattivare senza perdere i dati (decisione del titolare del
 * 10/12/2026); dopo la riattivazione gli avvisi ripartono da capo. Avvisi e cancellazione solo con
 * `saas.addons.purge_enabled` acceso; la prova a vuoto conta e basta, senza scrivere niente.
 *
 * @phpstan-type Item array{source: int, doc: RetainedDocument, expires: CarbonImmutable, unclosed: bool}
 * @phpstan-type Totals array{orgs: int, documents: int, expired: int, soon: int, bytes: int, unclosed: int, notified: int, purged: int, errors: int, lines: list<string>}
 */
final readonly class DocumentExpiry
{
    public const KEEP_MONTHS = 12;

    public const UNCLOSED_MONTHS = 24;

    public const ARCHIVE_YEARS = 10;

    public const FIRST_NOTICE_DAYS = 60;

    public const MIN_NOTICE_DAYS = 7;

    public const WINDOW_DAYS = 30;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Entitlements $entitlements,
        private AuditLog $audit,
        private Container $app,
    ) {}

    /** @return Totals */
    public function run(?CarbonImmutable $today = null, bool $dryRun = false): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $out = ['orgs' => 0, 'documents' => 0, 'expired' => 0, 'soon' => 0, 'bytes' => 0, 'unclosed' => 0, 'notified' => 0, 'purged' => 0, 'errors' => 0, 'lines' => []];
        if (! $dryRun && config('saas.addons.purge_enabled') !== true) {
            return $out;
        }
        /** @var list<DocumentRetention> $sources */
        $sources = [];
        foreach ($this->app->tagged(DocumentRetention::TAG) as $s) {
            if ($s instanceof DocumentRetention) {
                $sources[] = $s;
            }
        }
        if ($sources === []) {
            return $out;
        }

        $orgs = $this->central()->table('core.org_entitlements as e')->join('core.orgs as o', 'o.id', '=', 'e.org_id')
            ->whereNull('o.deleted_at')->where('o.status', '<>', 'closed')->where('e.rev', '>', 0)->orderBy('e.org_id')->get(['e.org_id', 'e.until', 'o.status']);
        foreach ($orgs as $row) {
            $orgId = $row->org_id ?? null;
            if (! is_string($orgId)) {
                continue;
            }
            $until = $row->until ?? null;
            if (($row->status ?? null) !== 'active' || (is_string($until) && CarbonImmutable::parse($until)->startOfDay()->lt($today))) {
                if (! $dryRun) {
                    $this->central()->table('core.document_expiry')->where('org_id', $orgId)->whereNotNull('purge_on')
                        ->update(['purge_on' => null, 'noticed_at' => null, 'notified_30' => null, 'notified_7' => null]);
                }

                continue;
            }
            try {
                $this->org($orgId, $sources, $today, $dryRun, $out);
            } catch (Throwable $e) {
                $out['errors']++;
                $out['lines'][] = "ENTE {$orgId}: errore ".$e::class;
                report($e);
            }
        }

        return $out;
    }

    /**
     * La scadenza di un documento con le regole del 9/12/2026.
     *
     * @param  list<array{starts: CarbonImmutable, ends: CarbonImmutable, closed: ?CarbonImmutable}>  $years
     * @return array{0: CarbonImmutable, 1: bool} scadenza e «l'anno non è chiuso»
     */
    public static function expiry(RetainedDocument $doc, array $years, bool $archive, bool $archiveStopped, ?CarbonImmutable $archiveEnds = null): array
    {
        if ($archive && $archiveEnds !== null) {
            // Archivio pagato ma già disdetto: fino al giorno dopo la fine del periodo pagato vale l'Archivio, poi la regola
            // della disdetta (caricamento + 12 mesi). Così gli avvisi 60/30/7 partono prima della fine, non dopo.
            [$kept] = self::expiry($doc, $years, true, false);
            [$after] = self::expiry($doc, $years, false, true);
            $from = $archiveEnds->startOfDay()->addDay();

            return [$kept->lt($from) ? $kept : ($after->gt($from) ? $after : $from), false];
        }
        $year = null;
        $day = $doc->date->startOfDay();
        foreach ($years as $y) {
            if ($day->gte($y['starts']->startOfDay()) && $day->lte($y['ends']->startOfDay())) {
                $year = $y;
                break;
            }
        }
        $stored = $doc->storedAt->startOfDay();
        if ($archive) {
            return [($year['ends'] ?? $stored)->startOfDay()->addYearsNoOverflow(self::ARCHIVE_YEARS), false];
        }
        // Archivio disdetto (risposta di Luca del 9/12/2026, «dalla chiusura»): gli anni chiusi contano dalla chiusura come
        // sempre; solo i documenti senza chiusura d'anno (anno aperto o senza anno) contano 12 mesi dal caricamento.
        if ($year === null || ($archiveStopped && $year['closed'] === null)) {
            return [$stored->addMonthsNoOverflow(self::KEEP_MONTHS), false];
        }
        $ends = $year['ends']->startOfDay();
        if ($year['closed'] === null) {
            return [$ends->addMonthsNoOverflow(self::UNCLOSED_MONTHS), true];
        }
        $closed = $year['closed']->startOfDay();

        return [($closed->gt($ends) ? $closed : $ends)->addMonthsNoOverflow(self::KEEP_MONTHS), false];
    }

    /**
     * @param  list<DocumentRetention>  $sources
     * @param  Totals  $out
     */
    private function org(string $orgId, array $sources, CarbonImmutable $today, bool $dryRun, array &$out): void
    {
        $archive = $this->entitlements->for($orgId)->has(Package::DocumentsArchive);
        $state = $this->central()->table('core.document_expiry')->where('org_id', $orgId)->first();
        $v = $state === null ? [] : get_object_vars($state);
        if (! $dryRun && $archive && ($v['archive_seen_on'] ?? null) !== $today->toDateString()) {
            $this->central()->table('core.document_expiry')->upsert([['org_id' => $orgId, 'archive_seen_on' => $today->toDateString()]], ['org_id'], ['archive_seen_on']);
        }
        $stopped = ! $archive && is_string($v['archive_seen_on'] ?? null);

        $ends = $archive ? $this->archiveEnds($orgId) : null;
        /** @var list<Item> $items */
        $items = $this->context->run($orgId, fn (): array => $this->collect($sources, $archive, $stopped, $ends));
        $expired = array_filter($items, static fn (array $i): bool => $i['expires']->lte($today));
        $soon = array_filter($items, static fn (array $i): bool => $i['expires']->gt($today) && $i['expires']->lte($today->addDays(self::FIRST_NOTICE_DAYS)));
        $out['orgs']++;
        $out['documents'] += count($items);
        $out['expired'] += count($expired);
        $out['soon'] += count($soon);
        $out['bytes'] += array_sum(array_map(static fn (array $i): int => $i['doc']->bytes, $expired));
        $out['unclosed'] += count(array_filter([...$expired, ...$soon], static fn (array $i): bool => $i['unclosed']));
        if ($dryRun) {
            $out['lines'][] = sprintf('ENTE %s: documenti %d; già scaduti %d; in scadenza entro %d giorni %d; MB già scaduti %.1f; Archivio %s%s',
                $orgId, count($items), count($expired), self::FIRST_NOTICE_DAYS, count($soon),
                array_sum(array_map(static fn (array $i): int => $i['doc']->bytes, $expired)) / 1048576,
                $archive ? 'sì' : ($stopped ? 'disdetto' : 'no'),
                count(array_filter([...$expired, ...$soon], static fn (array $i): bool => $i['unclosed'])) > 0 ? '; con anni mai chiusi' : '');

            return;
        }

        $purgeOn = is_string($v['purge_on'] ?? null) ? CarbonImmutable::parse($v['purge_on'])->startOfDay() : null;
        $noticedAt = is_string($v['noticed_at'] ?? null) ? CarbonImmutable::parse($v['noticed_at']) : null;
        if ($purgeOn === null || $noticedAt === null) {
            $this->startBatch($orgId, $items, $today, $out);

            return;
        }

        // Lotto avvisato: solo i file che c'erano già al primo avviso e che sono ancora scaduti entro quel giorno.
        $batch = array_values(array_filter($items, static fn (array $i): bool => $i['expires']->lte($purgeOn) && $i['doc']->storedAt->lte($noticedAt)));
        if ($batch === []) {
            $this->setState($orgId, ['purge_on' => null, 'noticed_at' => null, 'notified_30' => null, 'notified_7' => null]);

            return;
        }
        $daysLeft = (int) $today->diffInDays($purgeOn, false);
        if ($daysLeft <= 0) {
            $removed = 0;
            foreach ($sources as $index => $source) {
                $ids = array_values(array_map(static fn (array $i): string => $i['doc']->id, array_filter($batch, static fn (array $i): bool => $i['source'] === $index)));
                if ($ids !== []) {
                    $n = $this->context->run($orgId, static fn (): int => $source->forget($ids));
                    $removed += is_int($n) ? $n : 0;
                }
            }
            $this->context->run($orgId, fn () => $this->audit->record('documents.expired', null, null, ['files' => $removed, 'purge_on' => $purgeOn->toDateString()]));
            $this->setState($orgId, ['purge_on' => null, 'noticed_at' => null, 'notified_30' => null, 'notified_7' => null, 'purged_at' => now()]);
            $out['purged'] += $removed;
        } elseif ($daysLeft <= self::MIN_NOTICE_DAYS && ($v['notified_7'] ?? null) === null) {
            $this->notify($orgId, $batch, $purgeOn);
            $this->setState($orgId, ['notified_7' => now(), 'notified_30' => $v['notified_30'] ?? now()]);
            $out['notified']++;
        } elseif ($daysLeft <= self::WINDOW_DAYS && ($v['notified_30'] ?? null) === null) {
            $this->notify($orgId, $batch, $purgeOn);
            $this->setState($orgId, ['notified_30' => now()]);
            $out['notified']++;
        }
    }

    /**
     * Primo avviso di un lotto: la prima scadenza è entro 60 giorni; il lotto prende le scadenze dei 30 giorni dopo e si
     * cancella il giorno dell'ultima, mai prima di 7 giorni da oggi.
     *
     * @param  list<Item>  $items
     * @param  Totals  $out
     */
    private function startBatch(string $orgId, array $items, CarbonImmutable $today, array &$out): void
    {
        $pending = array_filter($items, static fn (array $i): bool => $i['expires']->lte($today->addDays(self::FIRST_NOTICE_DAYS)));
        if ($pending === []) {
            return;
        }
        $first = null;
        foreach ($pending as $i) {
            if ($first === null || $i['expires']->lt($first)) {
                $first = $i['expires'];
            }
        }
        if ($first === null) {
            return;
        }
        $window = $first->addDays(self::WINDOW_DAYS);
        $purgeOn = $first;
        foreach ($items as $i) {
            if ($i['expires']->lte($window) && $i['expires']->gt($purgeOn)) {
                $purgeOn = $i['expires'];
            }
        }
        if ($purgeOn->lt($today->addDays(self::MIN_NOTICE_DAYS))) {
            $purgeOn = $today->addDays(self::MIN_NOTICE_DAYS);
        }
        $batch = array_values(array_filter($items, static fn (array $i): bool => $i['expires']->lte($purgeOn)));
        $this->notify($orgId, $batch, $purgeOn);
        $daysLeft = (int) $today->diffInDays($purgeOn, false);
        $this->setState($orgId, [
            'purge_on' => $purgeOn->toDateString(), 'noticed_at' => now(),
            'notified_30' => $daysLeft <= self::WINDOW_DAYS ? now() : null,
            'notified_7' => $daysLeft <= self::MIN_NOTICE_DAYS ? now() : null,
        ]);
        $out['notified']++;
    }

    /**
     * @param  list<DocumentRetention>  $sources
     * @return list<Item>
     */
    private function collect(array $sources, bool $archive, bool $stopped, ?CarbonImmutable $ends): array
    {
        $years = $this->app->bound(FiscalYearCalendar::class) ? $this->app->make(FiscalYearCalendar::class)->years() : [];
        $items = [];
        foreach ($sources as $index => $source) {
            foreach ($source->documents() as $doc) {
                [$expires, $unclosed] = self::expiry($doc, $years, $archive, $stopped, $ends);
                $items[] = ['source' => $index, 'doc' => $doc, 'expires' => $expires, 'unclosed' => $unclosed];
            }
        }

        return $items;
    }

    /**
     * Ultimo giorno coperto dall'Archivio quando il cliente l'ha tolto, o null se si rinnova: contratto v3 con tutte le
     * righe dell'Archivio tolte → l'ultimo `retired_on`. Una riga che si rinnova (senza `retired_on`) non dà una fine: i suoi
     * `ends_on` si spostano a ogni rinnovo e non devono far partire avvisi. Nemmeno la disdetta dell'intero servizio o un
     * pagamento in ritardo la danno: a servizio finito i file restano per i 12 mesi in cui si può riattivare.
     */
    public function archiveEnds(string $orgId): ?CarbonImmutable
    {
        $raw = $this->central()->table('core.org_entitlements')->where('org_id', $orgId)->value('claims');
        $claims = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($claims)) {
            return null;
        }
        $subscription = is_array($claims['subscription'] ?? null) ? $claims['subscription'] : [];
        if (($subscription['v'] ?? null) === 3 && is_array($subscription['lines'] ?? null)) {
            $codes = [Package::DocumentsArchive->value, Package::EInvoiceArchive->value];
            $retired = [];
            $open = false;
            foreach ($subscription['lines'] as $line) {
                if (! is_array($line) || ($line['kind'] ?? null) !== 'addon' || ! in_array($line['code'] ?? null, $codes, true)) {
                    continue;
                }
                if (is_string($line['retired_on'] ?? null)) {
                    $retired[] = CarbonImmutable::parse($line['retired_on'])->startOfDay();
                } else {
                    $open = true;
                }
            }
            if (! $open && $retired !== []) {
                $last = $retired[0];
                foreach ($retired as $day) {
                    $last = $day->gt($last) ? $day : $last;
                }

                return $last;
            }
        }

        return null;
    }

    /** @param  list<Item>  $batch */
    private function notify(string $orgId, array $batch, CarbonImmutable $purgeOn): void
    {
        $owner = $this->central()->table('core.org_users as m')->join('core.users as u', 'u.id', '=', 'm.user_id')
            ->where('m.org_id', $orgId)->where('m.role', OrgRole::Owner->value)->orderBy('m.created_at')->first(['u.email', 'u.name']);
        $org = $this->central()->table('core.orgs')->where('id', $orgId)->value('name');
        $email = $owner === null ? null : ($owner->email ?? null);
        $name = $owner === null ? null : ($owner->name ?? null);
        $unclosed = array_filter($batch, static fn (array $i): bool => $i['unclosed']) !== [];
        if (is_string($email) && is_string($org)) {
            Notification::route('mail', $email)->notify(new DocumentExpiryNotice(is_string($name) ? $name : '', $org, count($batch), $purgeOn->format('d/m/Y'), $unclosed));
        }
        $this->context->run($orgId, fn () => $this->audit->record('documents.expiry_notice', null, null, ['files' => count($batch), 'purge_on' => $purgeOn->toDateString(), 'unclosed_year' => $unclosed]));
    }

    /** @param  array<string, mixed>  $values */
    private function setState(string $orgId, array $values): void
    {
        $this->central()->table('core.document_expiry')->upsert([['org_id' => $orgId] + $values], ['org_id'], array_keys($values));
    }

    private function central(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }
}
