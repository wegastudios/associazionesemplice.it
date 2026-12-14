<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Consent\ServiceCategory;
use App\Modules\Sito\Contracts\ModerationError;
use App\Modules\Sito\Contracts\SiteModuleReview;
use Illuminate\Database\DatabaseManager;

/** La revisione dello staff sopra SiteModules, con il nome dell'associazione e la versione che verrebbe sostituita. */
final readonly class CentralSiteModuleReview implements SiteModuleReview
{
    public function __construct(private SiteModules $modules, private DatabaseManager $db) {}

    public function pending(): array
    {
        $db = $this->db->connection('pgsql');
        $out = [];
        foreach ($this->modules->pending() as $m) {
            $org = $db->table('core.orgs')->where('id', $m['org_id'])->value('name');
            $sub = $db->table('core.published_sites')->where('site_id', $m['site_id'])->value('subdomain');
            $at = $db->table('core.site_modules')->where('id', $m['id'])->value('submitted_at');
            $previous = null;
            if ($m['replaces_id'] !== null) {
                foreach ($this->modules->forSite($m['org_id'], $m['site_id']) as $old) {
                    if ($old['id'] === $m['replaces_id'] && $old['status'] === 'approved') {
                        $previous = ['category' => self::label($old['category']), 'code' => $old['code'], 'sources' => $old['sources'], 'hosts' => $old['hosts']];
                    }
                }
            }
            $out[] = [
                'id' => $m['id'], 'org_id' => $m['org_id'], 'org_name' => is_string($org) ? $org : '', 'site_id' => $m['site_id'], 'subdomain' => is_string($sub) ? $sub : null,
                'name' => $m['name'], 'category' => self::label($m['category']), 'code' => $m['code'], 'sources' => $m['sources'], 'hosts' => $m['hosts'],
                'submitted_at' => is_string($at) ? $at : '', 'previous' => $previous,
            ];
        }

        return $out;
    }

    public function activeCounts(): array
    {
        $out = [];
        foreach ($this->db->connection('pgsql')->table('core.site_modules')->where('status', 'approved')->where('active', true)->pluck('site_id')->all() as $siteId) {
            if (is_string($siteId)) {
                $out[$siteId] = ($out[$siteId] ?? 0) + 1;
            }
        }

        return $out;
    }

    public function approve(string $id, string $staffId): void
    {
        try {
            $this->modules->approve($id, $staffId);
        } catch (SiteError $e) {
            throw new ModerationError($e->getMessage(), 0, $e);
        }
    }

    public function reject(string $id, string $staffId, string $reason): void
    {
        try {
            $this->modules->reject($id, $staffId, $reason);
        } catch (SiteError $e) {
            throw new ModerationError($e->getMessage(), 0, $e);
        }
    }

    public function disableAll(string $orgId, string $siteId, string $staffId): int
    {
        return $this->modules->disableAll($orgId, $siteId, $staffId);
    }

    private static function label(string $category): string
    {
        return ServiceCategory::tryFrom($category)?->label() ?? $category;
    }
}
