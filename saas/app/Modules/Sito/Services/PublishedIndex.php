<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/** L'indice centrale dei siti pubblicati (core.published_sites): da qui parte il servizio sul sottodominio e l'elenco dello staff. */
final readonly class PublishedIndex
{
    public function __construct(private DatabaseManager $db) {}

    public function put(string $siteId, string $orgId, string $subdomain, ?string $domain = null): void
    {
        $this->forget($siteId);
        $this->table()->upsert([['site_id' => $siteId, 'org_id' => $orgId, 'subdomain' => $subdomain, 'custom_domain' => $domain, 'published_at' => now()]], ['site_id'], ['subdomain', 'custom_domain', 'published_at']);
        Cache::forget(PublishedSiteHosts::key($subdomain));
        if ($domain !== null) {
            Cache::forget(PublishedSiteHosts::domainKey($domain));
        }
    }

    public function rename(string $siteId, string $subdomain): void
    {
        $this->forget($siteId);
        $this->table()->where('site_id', $siteId)->update(['subdomain' => $subdomain]);
        Cache::forget(PublishedSiteHosts::key($subdomain));
    }

    /** Dà o toglie al sito pubblicato l'indirizzo proprio. */
    public function setDomain(string $siteId, ?string $domain): void
    {
        $this->forget($siteId);
        $this->table()->where('site_id', $siteId)->update(['custom_domain' => $domain]);
        if ($domain !== null) {
            Cache::forget(PublishedSiteHosts::domainKey($domain));
        }
    }

    public function remove(string $siteId): void
    {
        $this->forget($siteId);
        $this->table()->where('site_id', $siteId)->delete();
    }

    /** Toglie dalla cache degli indirizzi quelli attuali del sito (prima che cambino o spariscano). */
    private function forget(string $siteId): void
    {
        $row = $this->table()->where('site_id', $siteId)->first(['subdomain', 'custom_domain']);
        if ($row === null) {
            return;
        }
        if (is_string($row->subdomain ?? null)) {
            Cache::forget(PublishedSiteHosts::key($row->subdomain));
        }
        if (is_string($row->custom_domain ?? null)) {
            Cache::forget(PublishedSiteHosts::domainKey($row->custom_domain));
        }
    }

    private function table(): Builder
    {
        return $this->connection()->table('core.published_sites');
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }
}
