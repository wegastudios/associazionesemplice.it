<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Consent\ServiceCategory;
use App\Modules\Sito\Contracts\SiteSupportTickets;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Ciclo di un modulo script personalizzato: l'ente lo invia (con presa visione), lo staff lo approva o lo rifiuta, solo
 * ciò che è approvato e acceso va sul sito. Una modifica è un invio nuovo: il modulo approvato resta attivo finché il
 * nuovo non è approvato. Ogni passaggio lascia una riga nel registro. Qui non si scrive nulla nel sito.
 *
 * @phpstan-type Module array{id: string, site_id: string, org_id: string, name: string, category: string, code: string, sources: list<string>, hosts: list<string>, status: string, active: bool, hash: string, replaces_id: string|null, reason: string|null}
 */
final readonly class SiteModules
{
    public const MAX_PER_SITE = 8;

    public const MAX_BYTES = 20480;

    private const HOST = '#^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$#D';

    public function __construct(private DatabaseManager $db, private SiteSupportTickets $tickets, private ExceptionHandler $errors, private SiteModuleNotices $notices) {}

    /**
     * @param  array<array-key, mixed>  $sources  indirizzi https di script esterni, caricati prima del codice
     * @param  array<array-key, mixed>  $hosts  altri host che lo script contatta
     * @return string l'identificativo del modulo
     *
     * @throws SiteError
     */
    public function submit(string $orgId, string $siteId, string $name, string $category, string $code, array $sources, array $hosts, ?int $acceptedVersion, string $userId, ?string $replacesId = null): string
    {
        if ($acceptedVersion !== Responsibility::VERSION) {
            throw new SiteError('Per inviare un modulo devi leggere e accettare le condizioni.');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new SiteError('Dai un nome al modulo (al massimo 80 caratteri).');
        }
        $type = ServiceCategory::tryFrom($category);
        if ($type === null || ! in_array($type, [ServiceCategory::Functional, ServiceCategory::Statistics, ServiceCategory::Marketing], true)) {
            throw new SiteError('Scegli la tipologia del modulo.');
        }
        $code = trim($code);
        if (str_starts_with($code, '<')) {
            throw new SiteError('Incolla solo il codice JavaScript, senza i tag <script>: per uno script esterno indica il suo indirizzo.');
        }
        if (strlen($code) > self::MAX_BYTES) {
            throw new SiteError('Il codice è troppo lungo (al massimo 20 KB).');
        }
        $urls = [];
        $allHosts = [];
        foreach ($sources as $url) {
            $url = is_string($url) ? trim($url) : '';
            if ($url === '') {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST);
            if (preg_match('#^https://[^\s"\'<>\\\\]{4,500}$#D', $url) !== 1 || ! is_string($host) || preg_match(self::HOST, strtolower($host)) !== 1) {
                throw new SiteError('Indirizzo dello script non valido: serve un indirizzo https di un dominio pubblico.');
            }
            $urls[] = $url;
            $allHosts[strtolower($host)] = true;
        }
        foreach ($hosts as $host) {
            $host = is_string($host) ? strtolower(trim($host)) : '';
            if ($host === '') {
                continue;
            }
            if (preg_match(self::HOST, $host) !== 1) {
                throw new SiteError('Host non valido: scrivi solo il nome, per esempio cdn.example.org.');
            }
            $allHosts[$host] = true;
        }
        if ($code === '' && $urls === []) {
            throw new SiteError('Scrivi il codice o indica l\'indirizzo di uno script.');
        }
        if (count($urls) > 5 || count($allHosts) > 10) {
            throw new SiteError('Troppi indirizzi: al massimo 5 script esterni e 10 host.');
        }

        $id = (string) Str::uuid7();
        $request = (string) Str::uuid();
        $hash = hash('sha256', (string) json_encode([$code, $urls, array_keys($allHosts), $type->value]));

        $this->db()->transaction(function () use ($orgId, $siteId, $name, $type, $code, $urls, $allHosts, $hash, $request, $id, $userId, $replacesId): void {
            $this->db()->statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$siteId]);
            if ($replacesId !== null && ($this->row($orgId, $replacesId, ['approved'])->site_id ?? null) !== $siteId) {
                throw new SiteError('Il modulo da modificare non è più quello approvato.');
            }
            $open = $this->db()->table('core.site_modules')->where('org_id', $orgId)->where('site_id', $siteId)->whereIn('status', ['pending', 'approved'])->count();
            if ($open - ($replacesId === null ? 0 : 1) >= self::MAX_PER_SITE) {
                throw new SiteError('Hai già '.self::MAX_PER_SITE.' moduli su questo sito: toglierne uno prima di aggiungerne altri.');
            }
            if ($replacesId !== null && $this->db()->table('core.site_modules')->where('replaces_id', $replacesId)->where('status', 'pending')->exists()) {
                throw new SiteError('C\'è già una modifica in attesa per questo modulo: ritirala prima di inviarne un\'altra.');
            }
            $this->db()->table('core.site_modules')->insert([
                'id' => $id, 'org_id' => $orgId, 'site_id' => $siteId, 'name' => $name, 'category' => $type->value, 'code' => $code,
                'sources' => (string) json_encode($urls), 'hosts' => (string) json_encode(array_keys($allHosts)), 'status' => 'pending', 'active' => false,
                'hash' => $hash, 'replaces_id' => $replacesId, 'request_uuid' => $request, 'submitted_by' => $userId,
            ]);
            $this->log($orgId, $siteId, $id, 'submitted', $hash, $userId, false, Responsibility::VERSION);
        });

        $this->safely(fn () => $this->tickets->open($request, $orgId, $siteId, $id, $name));
        $this->notify($orgId, 'submitted', $name);

        return $id;
    }

    /** Lo staff approva: da adesso il modulo (e solo questo contenuto) è sul sito; l'eventuale versione di prima esce. */
    public function approve(string $id, string $staffId): void
    {
        [$request, $orgId, $name] = $this->db()->transaction(function () use ($id, $staffId): array {
            $row = $this->pendingRow($id);
            $this->db()->table('core.site_modules')->where('id', $id)->update(['status' => 'approved', 'active' => true, 'decided_by' => $staffId, 'decided_at' => now()]);
            if (is_string($row->replaces_id)) {
                $this->db()->table('core.site_modules')->where('id', $row->replaces_id)->where('status', 'approved')->update(['status' => 'replaced', 'active' => false]);
            }
            $this->log(self::str($row->org_id ?? null), self::str($row->site_id ?? null), $id, 'approved', self::str($row->hash ?? null), $staffId, true, null);

            return [self::str($row->request_uuid ?? null), self::str($row->org_id ?? null), self::str($row->name ?? null)];
        });
        $this->safely(fn () => $this->tickets->close($request, 'Modulo approvato.'));
        $this->notify($orgId, 'approved', $name);
    }

    /** @throws SiteError */
    public function reject(string $id, string $staffId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new SiteError('Scrivi il motivo del rifiuto (al massimo 500 caratteri).');
        }
        [$request, $orgId, $name] = $this->db()->transaction(function () use ($id, $staffId, $reason): array {
            $row = $this->pendingRow($id);
            $this->db()->table('core.site_modules')->where('id', $id)->update(['status' => 'rejected', 'decided_by' => $staffId, 'decided_at' => now(), 'reason' => $reason]);
            $this->log(self::str($row->org_id ?? null), self::str($row->site_id ?? null), $id, 'rejected', self::str($row->hash ?? null), $staffId, true, null);

            return [self::str($row->request_uuid ?? null), self::str($row->org_id ?? null), self::str($row->name ?? null)];
        });
        $this->safely(fn () => $this->tickets->close($request, 'Modulo rifiutato.'));
        $this->notify($orgId, 'rejected', $name, $reason);
    }

    /** L'ente ritira una richiesta ancora in attesa. */
    public function withdraw(string $orgId, string $id, string $userId): void
    {
        $withdrawn = $this->db()->transaction(function () use ($orgId, $id, $userId): ?array {
            $row = $this->row($orgId, $id, ['pending']);
            if ($row === null) {
                return null;
            }
            $this->db()->table('core.site_modules')->where('id', $id)->update(['status' => 'withdrawn', 'decided_at' => now()]);
            $this->log($orgId, self::str($row->site_id ?? null), $id, 'withdrawn', self::str($row->hash ?? null), $userId, false, null);

            return [self::str($row->request_uuid ?? null), self::str($row->name ?? null)];
        });
        if ($withdrawn !== null) {
            [$request, $name] = $withdrawn;
            $this->safely(fn () => $this->tickets->close($request, 'Richiesta ritirata dall\'associazione.'));
            $this->notify($orgId, 'withdrawn', $name);
        }
    }

    /** Accende o spegne un modulo già approvato (spegnere non richiede lo staff). */
    public function setActive(string $orgId, string $id, bool $active, string $userId): void
    {
        $name = $this->db()->transaction(function () use ($orgId, $id, $active, $userId): ?string {
            $row = $this->row($orgId, $id, ['approved']);
            if ($row === null || ($row->active === true) === $active) {
                return null;
            }
            $this->db()->table('core.site_modules')->where('id', $id)->update(['active' => $active]);
            $this->log($orgId, self::str($row->site_id ?? null), $id, $active ? 'enabled' : 'disabled', self::str($row->hash ?? null), $userId, false, null);

            return self::str($row->name ?? null);
        });
        if ($name !== null) {
            $this->notify($orgId, $active ? 'enabled' : 'disabled', $name);
        }
    }

    /** Lo staff spegne tutti i moduli di un sito. */
    public function disableAll(string $orgId, string $siteId, string $staffId): int
    {
        $names = $this->db()->transaction(function () use ($orgId, $siteId, $staffId): array {
            $rows = $this->db()->table('core.site_modules')->where('org_id', $orgId)->where('site_id', $siteId)->where('active', true)->lockForUpdate()->get(['id', 'hash', 'name']);
            foreach ($rows as $row) {
                $this->db()->table('core.site_modules')->where('id', $row->id)->update(['active' => false]);
                $this->log($orgId, $siteId, self::str($row->id ?? null), 'disabled', self::str($row->hash ?? null), $staffId, true, null);
            }

            return $rows->map(fn (stdClass $row): string => self::str($row->name ?? null))->values()->all();
        });
        foreach ($names as $name) {
            $this->notify($orgId, 'disabled_by_staff', $name);
        }

        return count($names);
    }

    /** I moduli che vanno sul sito: approvati e accesi.
     *
     * @return list<Module>
     */
    public function active(string $orgId, string $siteId): array
    {
        return $this->list($this->db()->table('core.site_modules')->where('org_id', $orgId)->where('site_id', $siteId)->where('status', 'approved')->where('active', true)->orderBy('submitted_at')->get()->all());
    }

    /**
     * Per la scheda dell'ente: tutto ciò che non è chiuso, più gli ultimi rifiuti.
     *
     * @return list<Module>
     */
    public function forSite(string $orgId, string $siteId): array
    {
        return $this->list($this->db()->table('core.site_modules')->where('org_id', $orgId)->where('site_id', $siteId)->whereIn('status', ['pending', 'approved', 'rejected'])->orderByDesc('submitted_at')->limit(30)->get()->all());
    }

    /**
     * I dati della scheda dell'ente.
     *
     * @return array{text: string, version: int, max: int, categories: list<array{value: string, label: string}>, items: list<array{id: string, name: string, category: string, label: string, code: string, sources: list<string>, hosts: list<string>, status: string, active: bool, replaces: string|null, reason: string|null}>}
     */
    public function panel(string $orgId, string $siteId): array
    {
        $items = [];
        foreach ($this->forSite($orgId, $siteId) as $m) {
            $items[] = [
                'id' => $m['id'], 'name' => $m['name'], 'category' => $m['category'], 'label' => ServiceCategory::tryFrom($m['category'])?->label() ?? '',
                'code' => $m['code'], 'sources' => $m['sources'], 'hosts' => $m['hosts'], 'status' => $m['status'], 'active' => $m['active'],
                'replaces' => $m['replaces_id'], 'reason' => $m['reason'],
            ];
        }
        $categories = [];
        foreach ([ServiceCategory::Functional, ServiceCategory::Statistics, ServiceCategory::Marketing] as $c) {
            $categories[] = ['value' => $c->value, 'label' => $c->label()];
        }

        return ['text' => Responsibility::TEXT, 'version' => Responsibility::VERSION, 'max' => self::MAX_PER_SITE, 'categories' => $categories, 'items' => $items];
    }

    /** @return list<Module> le richieste che aspettano lo staff, dalla più vecchia */
    public function pending(): array
    {
        return $this->list($this->db()->table('core.site_modules')->where('status', 'pending')->orderBy('submitted_at')->limit(200)->get()->all());
    }

    /** Cancella i moduli di un sito (sito o add-on tolti); il registro resta. */
    public function purgeSite(string $orgId, string $siteId): void
    {
        $this->db()->table('core.site_modules')->where('org_id', $orgId)->where('site_id', $siteId)->delete();
    }

    private function pendingRow(string $id): stdClass
    {
        $row = $this->db()->table('core.site_modules')->where('id', $id)->where('status', 'pending')->lockForUpdate()->first();

        return $row instanceof stdClass ? $row : throw new SiteError('Questa richiesta non è più in attesa.');
    }

    /** @param  list<string>  $statuses */
    private function row(string $orgId, string $id, array $statuses): ?stdClass
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $row = $this->db()->table('core.site_modules')->where('org_id', $orgId)->where('id', $id)->whereIn('status', $statuses)->lockForUpdate()->first();

        return $row instanceof stdClass ? $row : null;
    }

    private function log(string $orgId, string $siteId, string $moduleId, string $action, string $hash, string $userId, bool $staff, ?int $ackVersion): void
    {
        $this->db()->table('core.site_module_log')->insert([
            'id' => (string) Str::uuid7(), 'org_id' => $orgId, 'site_id' => $siteId, 'module_id' => $moduleId, 'action' => $action,
            'hash' => $hash, 'user_id' => $userId, 'by_staff' => $staff, 'ack_version' => $ackVersion,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<Module>
     */
    private function list(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $out[] = [
                'id' => self::str($r['id'] ?? null), 'site_id' => self::str($r['site_id'] ?? null), 'org_id' => self::str($r['org_id'] ?? null),
                'name' => self::str($r['name'] ?? null), 'category' => self::str($r['category'] ?? null), 'code' => self::str($r['code'] ?? null),
                'sources' => self::strings($r['sources'] ?? null), 'hosts' => self::strings($r['hosts'] ?? null), 'status' => self::str($r['status'] ?? null),
                'active' => (bool) ($r['active'] ?? false), 'hash' => self::str($r['hash'] ?? null),
                'replaces_id' => is_string($r['replaces_id'] ?? null) ? $r['replaces_id'] : null,
                'reason' => is_string($r['reason'] ?? null) ? $r['reason'] : null,
            ];
        }

        return $out;
    }

    /** @return list<string> */
    private static function strings(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : null;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** L'avviso per email non ferma l'operazione. */
    private function notify(string $orgId, string $action, string $name, ?string $reason = null): void
    {
        $this->safely(fn () => $this->notices->send($orgId, $action, $name, $reason));
    }

    /**
     * Il supporto che non risponde non ferma la richiesta: resta nella coda della moderazione.
     *
     * @param  Closure(): void  $call
     */
    private function safely(Closure $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            $this->errors->report($e);
        }
    }

    private function db(): Connection
    {
        return $this->db->connection('pgsql');
    }
}
