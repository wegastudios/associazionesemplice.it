<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Contracts\ModerationError;
use App\Modules\Sito\Contracts\SiteModeration;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/** Moderazione sulle tabelle centrali (core.published_sites, core.site_suspensions, core.site_reports), fuori dall'RLS. */
final readonly class CentralSiteModeration implements SiteModeration
{
    public function __construct(private DatabaseManager $db) {}

    public function sites(): array
    {
        $suspensions = $this->activeSuspensions();
        $reports = [];
        foreach ($this->db()->table('core.site_reports')->whereNull('handled_at')->selectRaw('site_id, count(*) as n')->groupBy('site_id')->get() as $row) {
            $r = (array) $row;
            $reports[self::str($r['site_id'] ?? null)] = is_numeric($r['n'] ?? null) ? (int) $r['n'] : 0;
        }
        $domain = self::domain();
        $out = [];
        $rows = $this->db()->table('core.published_sites as p')->join('core.orgs as o', 'o.id', '=', 'p.org_id')
            ->orderBy('o.name')->orderBy('p.subdomain')->get(['p.site_id', 'p.org_id', 'p.subdomain', 'p.published_at', 'o.name as org_name']);
        foreach ($rows as $row) {
            $r = (array) $row;
            $siteId = self::str($r['site_id'] ?? null);
            $orgId = self::str($r['org_id'] ?? null);
            $s = $suspensions[$orgId.'|'.$siteId] ?? $suspensions[$orgId.'|'] ?? null;
            $subdomain = self::str($r['subdomain'] ?? null);
            $out[] = [
                'site_id' => $siteId,
                'org_id' => $orgId,
                'org_name' => self::str($r['org_name'] ?? null),
                'subdomain' => $subdomain,
                'url' => "https://{$subdomain}.{$domain}",
                'published_at' => self::date($r['published_at'] ?? null),
                'suspended' => $s !== null,
                'suspended_at' => $s['at'] ?? null,
                'reason' => $s['reason'] ?? null,
                'reports' => $reports[$siteId] ?? 0,
            ];
        }

        return $out;
    }

    public function reports(): array
    {
        $out = [];
        foreach ($this->db()->table('core.site_reports')->whereNull('handled_at')->orderByDesc('reported_at')->limit(500)->get() as $row) {
            $r = (array) $row;
            $out[] = [
                'id' => self::str($r['id'] ?? null),
                'org_id' => self::str($r['org_id'] ?? null),
                'site_id' => self::str($r['site_id'] ?? null),
                'url' => self::str($r['url'] ?? null),
                'title' => self::str($r['title'] ?? null),
                'note' => self::str($r['note'] ?? null),
                'reported_at' => self::date($r['reported_at'] ?? null) ?? '',
            ];
        }

        return $out;
    }

    public function suspend(string $orgId, ?string $siteId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ModerationError('Scrivi il motivo della sospensione (al massimo 500 caratteri).');
        }
        $this->assertTarget($orgId, $siteId);
        if ($this->active($orgId, $siteId)->exists()) {
            throw new ModerationError('È già sospeso.');
        }
        $this->db()->table('core.site_suspensions')->insert(['id' => Str::uuid7()->toString(), 'org_id' => $orgId, 'site_id' => $siteId, 'reason' => $reason, 'suspended_at' => now()]);
    }

    public function resume(string $orgId, ?string $siteId): void
    {
        $this->assertTarget($orgId, $siteId);
        if ($this->active($orgId, $siteId)->update(['resumed_at' => now()]) === 0) {
            throw new ModerationError('Non è sospeso.');
        }
    }

    public function markHandled(string $reportId): void
    {
        if (! Str::isUuid($reportId)) {
            throw new ModerationError('Segnalazione non trovata.');
        }
        if ($this->db()->table('core.site_reports')->where('id', $reportId)->whereNull('handled_at')->update(['handled_at' => now()]) === 0) {
            throw new ModerationError('Questa segnalazione non esiste o è già gestita.');
        }
    }

    public function isSuspended(string $orgId, ?string $siteId = null): bool
    {
        $q = $this->db()->table('core.site_suspensions')->where('org_id', $orgId)->whereNull('resumed_at');
        if ($siteId !== null) {
            $q->where(static fn (Builder $w) => $w->whereNull('site_id')->orWhere('site_id', $siteId));
        }

        return $q->exists();
    }

    /** @throws ModerationError */
    private function assertTarget(string $orgId, ?string $siteId): void
    {
        if (! Str::isUuid($orgId) || ($siteId !== null && ! Str::isUuid($siteId))) {
            throw new ModerationError('Sito non trovato.');
        }
        $known = $siteId === null
            ? $this->db()->table('core.orgs')->where('id', $orgId)->exists()
            : $this->db()->table('core.published_sites')->where('org_id', $orgId)->where('site_id', $siteId)->exists();
        if (! $known) {
            throw new ModerationError('Sito non trovato.');
        }
    }

    /** La sospensione attiva proprio di questo bersaglio (sito o associazione intera). */
    private function active(string $orgId, ?string $siteId): Builder
    {
        $q = $this->db()->table('core.site_suspensions')->where('org_id', $orgId)->whereNull('resumed_at');

        return $siteId === null ? $q->whereNull('site_id') : $q->where('site_id', $siteId);
    }

    /** @return array<string, array{at: string|null, reason: string}> chiave «org|sito» (sito vuoto = tutta l'associazione) */
    private function activeSuspensions(): array
    {
        $out = [];
        foreach ($this->db()->table('core.site_suspensions')->whereNull('resumed_at')->get() as $row) {
            $r = (array) $row;
            $out[self::str($r['org_id'] ?? null).'|'.self::str($r['site_id'] ?? null)] = ['at' => self::date($r['suspended_at'] ?? null), 'reason' => self::str($r['reason'] ?? null)];
        }

        return $out;
    }

    private function db(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }

    private static function domain(): string
    {
        $d = config('saas.members_domain', 'associazionesemplice.it');

        return is_string($d) && $d !== '' ? $d : 'associazionesemplice.it';
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function date(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? CarbonImmutable::parse($v)->toIso8601String() : null;
    }
}
