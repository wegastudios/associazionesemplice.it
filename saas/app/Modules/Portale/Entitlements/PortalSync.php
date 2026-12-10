<?php

declare(strict_types=1);

namespace App\Modules\Portale\Entitlements;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\ProductCounters;
use App\Modules\Piattaforma\Contracts\AddonNotAllowed;
use App\Modules\Piattaforma\Contracts\PlanLimits;
use App\Modules\Piattaforma\Contracts\UnknownAddon;
use App\Modules\Piattaforma\Contracts\UnknownPlan;
use App\Modules\Portale\Jwt\EdDsaJwt;
use App\Modules\Portale\PortalConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Ciò che arriva dal portale: creazione dell'associazione e diritti. Ogni token si verifica (firma, emittente,
 * destinatario, tipo, vita breve) e poi si controllano i dati uno per uno.
 */
final readonly class PortalSync
{
    public function __construct(
        private DatabaseManager $db,
        private PortalConfig $config,
        private OrgDirectory $orgs,
        private OrgContext $context,
        private AuditLog $audit,
        private PlanLimits $limits,
        private EntitlementReader $reader,
        private ProductCounters $counters,
    ) {}

    /**
     * Idempotente sul riferimento dell'abbonamento: ripetere la stessa richiesta restituisce la stessa associazione.
     *
     * @return array{org_id: string, created: bool}
     */
    public function provision(string $token): array
    {
        $raw = $this->verify($token, 'provision');
        $claims = ClaimsValidator::provision($raw);

        $existing = $this->orgs->findByPortalRef($claims['ref']);
        if ($existing !== null) {
            return ['org_id' => $existing, 'created' => false];
        }
        // Contratto v3: il nome tenuto per questo ordine («il nome è libero?») ora lo prende l'associazione.
        if (is_string($raw['order'] ?? null) && $raw['order'] !== '') {
            app(NameHolds::class)->release($claims['org']['slug'], $raw['order']);
        }
        if ($this->orgs->slugTaken($claims['org']['slug'])) {
            throw new SlugTaken;
        }

        $id = $this->orgs->createWithOwner($claims['org']['name'], $claims['org']['slug'], $claims['owner']['email'], $claims['owner']['name'], $claims['ref']);

        return ['org_id' => $id, 'created' => true];
    }

    /**
     * Applica un abbonamento v2: dal piano e dagli addon ricava operatori, spazio e pacchetti, e li salva come i diritti
     * v1 (stessa tabella, stessa serie di revisioni), così il resto del SaaS non cambia. Piano o addon sconosciuti
     * non applicano nulla.
     *
     * @return array{rev: int, plan: string, plan_version: int}
     *
     * @throws UnknownPlan
     * @throws UnknownAddon
     * @throws AddonNotAllowed
     */
    public function applySubscription(string $token, ?string $orgId = null): array
    {
        $raw = $this->verify($token, 'subscription');
        $c = ClaimsValidator::subscription($raw);
        $this->checkOrg($c['sub'], $c['ref'], $orgId);

        $limits = $this->limits->resolve($c['plan'], $c['plan_version'], $this->pinnedAddons($c['sub'], $c['addons']), $c['members']);
        $claims = [
            'sub' => $c['sub'],
            'ref' => $c['ref'],
            'rev' => $c['rev'],
            'status' => $c['status'],
            'until' => $c['until'],
            'trial_ends' => $c['trial_ends'],
            'members' => $c['members'],
            'operators' => max(1, $limits['operators']),
            'storage_gb' => $limits['storage_gb'],
            'packages' => $limits['packages'],
            'partner' => $c['partner'],
        ];
        // Controllo finale con le stesse regole dei diritti v1 (pacchetti e limiti ammessi).
        $checked = ClaimsValidator::entitlements($claims);
        $subscription = ['plan' => $c['plan'], 'plan_version' => $c['plan_version'], 'addons' => $limits['addons'], 'promo' => $c['promo'], 'price_cents' => $c['price_cents']];
        $stored = $claims + ['members_limit' => $limits['members_limit'], 'subscription' => $subscription];
        // Foto di ciò che il cliente ha comprato (piano add-on del 2/12/2026): una riga per ogni abbonamento ricevuto.
        $snapshot = $subscription + ['members' => $c['members'], 'limits' => ['operators' => $claims['operators'], 'storage_gb' => $claims['storage_gb'], 'packages' => $claims['packages'], 'members_limit' => $limits['members_limit']]];

        $this->store($checked, $stored, $token, ['plan' => $c['plan'], 'plan_version' => $c['plan_version']], $snapshot);

        return ['rev' => $c['rev'], 'plan' => $c['plan'], 'plan_version' => $c['plan_version']];
    }

    /**
     * Gli addon chiesti, con la versione già comprata (foto del cliente): un rinnovo o un cambio di quantità non porta il
     * cliente sulla versione nuova di un addon. Se il portale manda la versione, vale quella; per un addon nuovo, nessuna
     * versione (si prende quella in vendita).
     *
     * @param  list<array{code: string, qty: int, version: int|null}>  $requested
     * @return list<array{code: string, qty: int, version: int|null}>
     */
    private function pinnedAddons(string $orgId, array $requested): array
    {
        $raw = $this->db->connection('pgsql')->table('core.org_entitlements')->where('org_id', $orgId)->value('claims');
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        $subscription = is_array($stored) && is_array($stored['subscription'] ?? null) ? $stored['subscription'] : [];
        $owned = [];
        foreach (is_array($subscription['addons'] ?? null) ? $subscription['addons'] : [] as $addon) {
            if (is_array($addon) && is_string($addon['code'] ?? null) && is_int($addon['version'] ?? null)) {
                $owned[$addon['code']] = $addon['version'];
            }
        }

        return array_map(static fn (array $a): array => ['code' => $a['code'], 'qty' => $a['qty'], 'version' => $a['version'] ?? $owned[$a['code']] ?? null], $requested);
    }

    /**
     * Applica un abbonamento v3 (righe): i diritti vengono dalle righe che valgono oggi (SubscriptionLines), le righe
     * intere restano nei diritti salvati e nella foto, così ogni notte refreshLines() toglie gli add-on scaduti o ritirati
     * anche senza un nuovo invio del portale.
     *
     * @return array{rev: int, plan: string, plan_version: int}
     *
     * @throws UnknownPlan
     * @throws UnknownAddon
     * @throws AddonNotAllowed
     */
    public function applySubscriptionV3(string $token, ?string $orgId = null): array
    {
        $c = ClaimsValidator::subscriptionV3($this->verify($token, 'subscription_v3'));
        $this->checkOrg($c['sub'], $c['ref'], $orgId);

        $derived = $this->deriveV3($c['lines'], $c['members']);
        $claims = [
            'sub' => $c['sub'], 'ref' => $c['ref'], 'rev' => $c['rev'], 'status' => $c['status'], 'until' => $c['until'],
            'trial_ends' => $c['trial_ends'], 'members' => $c['members'],
            'operators' => max(1, $derived['limits']['operators']), 'storage_gb' => $derived['limits']['storage_gb'],
            'packages' => $derived['limits']['packages'], 'partner' => $c['partner'],
        ];
        $checked = ClaimsValidator::entitlements($claims);
        $subscription = ['v' => 3, 'plan' => $derived['plan']['code'], 'plan_version' => $derived['plan']['version'], 'addons' => $derived['limits']['addons'],
            'bundle' => $c['bundle'], 'lines' => $c['lines']];
        $stored = $claims + ['members_limit' => $derived['limits']['members_limit'], 'subscription' => $subscription];
        $snapshot = $subscription + ['members' => $c['members'], 'recharges' => $derived['recharges'],
            'limits' => ['operators' => $claims['operators'], 'storage_gb' => $claims['storage_gb'], 'packages' => $claims['packages'], 'members_limit' => $derived['limits']['members_limit']]];

        $this->store($checked, $stored, $token, ['plan' => $derived['plan']['code'], 'plan_version' => $derived['plan']['version'], 'contract' => 3], $snapshot);

        return ['rev' => $c['rev'], 'plan' => $derived['plan']['code'], 'plan_version' => $derived['plan']['version']];
    }

    /**
     * Ogni notte, per le associazioni con l'abbonamento v3: ricalcola i diritti dalle righe salvate (stessa revisione). Se
     * cambiano (una riga scaduta o ritirata, una ricarica finita) li aggiorna e lo scrive nel registro. Ritorna se ha
     * cambiato qualcosa.
     */
    public function refreshLines(string $orgId): bool
    {
        $connection = $this->db->connection('pgsql');

        return $connection->transaction(function () use ($connection, $orgId): bool {
            $row = $connection->table('core.org_entitlements')->where('org_id', $orgId)->lockForUpdate()->first(['claims']);
            $raw = $row === null ? null : ($row->claims ?? null);
            $stored = is_string($raw) ? json_decode($raw, true) : null;
            $subscription = is_array($stored) && is_array($stored['subscription'] ?? null) ? $stored['subscription'] : [];
            if (! is_array($stored) || ($subscription['v'] ?? null) !== 3 || ! is_array($subscription['lines'] ?? null)) {
                return false;
            }
            /** @var list<array{id: string, kind: string, code: string, version: int, qty: int, period: string|null, net_cents: int|null, starts_on: string, ends_on: string, retired_on: string|null, for: string|null}> $lines */
            $lines = $subscription['lines'];
            $derived = $this->deriveV3($lines, is_int($stored['members'] ?? null) ? $stored['members'] : 0);
            $before = is_array($stored['packages'] ?? null) ? array_keys($stored['packages']) : [];
            $after = array_keys($derived['limits']['packages']);
            sort($before);
            sort($after);
            if ($before === $after && ($stored['operators'] ?? null) === max(1, $derived['limits']['operators'])
                && ($stored['storage_gb'] ?? null) === $derived['limits']['storage_gb']) {
                return false;
            }
            $stored['operators'] = max(1, $derived['limits']['operators']);
            $stored['storage_gb'] = $derived['limits']['storage_gb'];
            $stored['packages'] = $derived['limits']['packages'];
            $stored['members_limit'] = $derived['limits']['members_limit'];
            $subscription['addons'] = $derived['limits']['addons'];
            $subscription['plan'] = $derived['plan']['code'];
            $subscription['plan_version'] = $derived['plan']['version'];
            $stored['subscription'] = $subscription;
            $connection->table('core.org_entitlements')->where('org_id', $orgId)
                ->update(['claims' => json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            $this->reader->forget($orgId);
            $this->context->run($orgId, fn () => $this->audit->record('subscription.lines_refreshed', null, null, ['before' => $before, 'after' => $after]));

            return true;
        });
    }

    /**
     * @param  list<array{id: string, kind: string, code: string, version: int, qty: int, period: string|null, net_cents: int|null, starts_on: string, ends_on: string, retired_on: string|null, for: string|null}>  $lines
     * @return array{plan: array{code: string, version: int}, limits: array{operators: int, storage_gb: int, packages: array<string, array<string, mixed>>, members_limit: int|null, addons: list<array{code: string, qty: int, version: int}>}, recharges: list<array{id: string, for: string, qty: int, ends_on: string}>}
     */
    private function deriveV3(array $lines, int $members): array
    {
        $today = now()->toDateString();
        $grace = $this->config->graceDays();
        $plan = SubscriptionLines::plan($lines, $today, $grace);
        $limits = $this->limits->resolve($plan['code'], $plan['version'], SubscriptionLines::addons($lines, $today, $grace), $members);

        return ['plan' => ['code' => $plan['code'], 'version' => $plan['version']], 'limits' => $limits, 'recharges' => SubscriptionLines::recharges($lines, $today)];
    }

    private function checkOrg(string $sub, string $ref, ?string $orgId): void
    {
        if (($orgId !== null && $orgId !== $sub) || $this->orgs->portalRef($sub) !== $ref) {
            throw new UnknownOrg;
        }
    }

    /** Di quanto una revisione può superare l'ultima accettata: un salto enorme bloccherebbe per sempre gli aggiornamenti. */
    public const MAX_REVISION_JUMP = 1000;

    /** Giorni oltre i quali una scadenza che arretra finisce nel registro con «until_back_days». */
    private const UNTIL_BACK_FLAG_DAYS = 30;

    /**
     * @param  array{sub: string, ref: string, rev: int, status: string, until: string, trial_ends: string|null, members: int, operators: int, storage_gb: int, packages: array<string, array<string, mixed>>, partner: string|null}  $claims
     * @param  array<string, mixed>  $raw  ciò che si conserva
     * @param  array<string, int|string>  $auditExtra
     * @param  array<string, mixed>|null  $snapshot  foto dell'abbonamento (solo dai push v2)
     */
    private function store(array $claims, array $raw, string $token, array $auditExtra, ?array $snapshot = null): void
    {
        $connection = $this->db->connection('pgsql');
        $added = [];
        $connection->transaction(function () use ($connection, $claims, $raw, $token, $auditExtra, $snapshot, &$added): void {
            $existing = $connection->table('core.org_entitlements')->where('org_id', $claims['sub'])->lockForUpdate()->first(['rev', 'until', 'claims']);
            // Add-on nuovi rispetto all'abbonamento di prima: per i conteggi d'uso (module_enabled), dopo il salvataggio.
            $before = $existing !== null && is_string($existing->claims ?? null) ? json_decode($existing->claims, true) : null;
            $added = array_values(array_diff(array_keys($claims['packages']), is_array($before) && is_array($before['packages'] ?? null) ? array_map('strval', array_keys($before['packages'])) : []));
            $current = $existing !== null && is_numeric($existing->rev ?? null) ? (int) $existing->rev : 0;
            if ($claims['rev'] <= $current) {
                throw new StaleEntitlements($current);
            }
            if ($claims['rev'] - $current > self::MAX_REVISION_JUMP) {
                throw new RevisionJumpTooLarge;
            }
            // Una scadenza che arretra di molto si segnala nel registro: da sola non basta mai a far cancellare i dati.
            if ($existing !== null && is_string($existing->until ?? null) && $existing->until !== '') {
                $back = (int) CarbonImmutable::parse($claims['until'])->diffInDays(CarbonImmutable::parse($existing->until), false);
                if ($back > self::UNTIL_BACK_FLAG_DAYS) {
                    $auditExtra += ['until_back_days' => $back];
                }
            }

            $connection->table('core.org_entitlements')->upsert([[
                'org_id' => $claims['sub'],
                'rev' => $claims['rev'],
                'status' => $claims['status'],
                'until' => $claims['until'],
                'claims' => json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'token' => $token,
                'received_at' => now(),
            ]], ['org_id'], ['rev', 'status', 'until', 'claims', 'token', 'received_at']);
            if ($snapshot !== null) {
                // Tabella in sola aggiunta: lo storico di ciò che il cliente ha avuto, revisione per revisione.
                $connection->table('core.org_subscriptions')->insert([
                    'org_id' => $claims['sub'],
                    'rev' => $claims['rev'],
                    'status' => $claims['status'],
                    'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'received_at' => now(),
                ]);
            }
            $this->reader->forget($claims['sub']);

            $this->orgs->setStatus($claims['sub'], self::orgStatus($claims['status'], $claims['until'], $this->config->graceDays()));

            $packages = array_keys($claims['packages']);
            sort($packages);
            $this->context->run($claims['sub'], fn () => $this->audit->record('subscription.updated', null, null, [
                'rev' => $claims['rev'],
                'status' => $claims['status'],
                'until' => $claims['until'],
                'operators' => $claims['operators'],
                'packages' => $packages,
            ] + $auditExtra));
        });
        foreach ($added as $code) {
            $this->counters->count(ProductCounters::MODULE_ENABLED, (string) $code);
        }
    }

    /**
     * Sospende le associazioni con l'abbonamento scaduto da più dei giorni di tolleranza, anche se il portale non lo
     * ha comunicato (per esempio perché non raggiungibile).
     *
     * @return list<string> associazioni sospese
     */
    public function suspendExpired(CarbonImmutable $today): array
    {
        $limit = $today->subDays($this->config->graceDays())->toDateString();
        $ids = $this->db->connection('pgsql')->table('core.org_entitlements as e')
            ->join('core.orgs as o', 'o.id', '=', 'e.org_id')
            ->where('o.status', 'active')
            ->where('e.until', '<', $limit)
            ->pluck('e.org_id')->all();

        $suspended = [];
        foreach ($ids as $id) {
            if (is_string($id)) {
                $this->orgs->setStatus($id, 'suspended');
                $suspended[] = $id;
            }
        }

        return $suspended;
    }

    /** @return 'active'|'suspended' chi disdice lavora fino all'ultimo giorno pagato, poi è sospeso come chi non rinnova: riceve gli avvisi e ha 12 mesi per riattivare */
    public static function orgStatus(string $status, string $until, int $graceDays, ?CarbonImmutable $today = null): string
    {
        $today ??= CarbonImmutable::today();

        return $status === 'suspended' || CarbonImmutable::parse($until)->addDays($graceDays)->lt($today) ? 'suspended' : 'active';
    }

    /** @return array<string, mixed> */
    private function verify(string $token, string $type): array
    {
        return EdDsaJwt::verify($token, $this->config->portalKeys(), $this->config->portalUrl(), PortalConfig::AUDIENCE, $type, time());
    }
}
