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

    public function put(string $siteId, string $orgId, string $subdomain): void
    {
        $this->forget($siteId);
        $this->table()->upsert([['site_id' => $siteId, 'org_id' => $orgId, 'subdomain' => $subdomain, 'published_at' => now()]], ['site_id'], ['subdomain', 'published_at']);
        Cache::forget(PublishedSiteHosts::key($subdomain));
    }

    public function rename(string $siteId, string $subdomain): void
    {
        $this->forget($siteId);
        $this->table()->where('site_id', $siteId)->update(['subdomain' => $subdomain]);
        Cache::forget(PublishedSiteHosts::key($subdomain));
    }

    public function remove(string $siteId): void
    {
        $this->forget($siteId);
        $this->table()->where('site_id', $siteId)->delete();
    }

    /** Toglie dalla cache degli indirizzi quello attuale del sito (prima che cambi o sparisca). */
    private function forget(string $siteId): void
    {
        $current = $this->table()->where('site_id', $siteId)->value('subdomain');
        if (is_string($current)) {
            Cache::forget(PublishedSiteHosts::key($current));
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
