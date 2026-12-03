<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/** L'indice centrale dei siti pubblicati (core.published_sites): da qui parte il servizio sul sottodominio e l'elenco dello staff. */
final readonly class PublishedIndex
{
    public function __construct(private DatabaseManager $db) {}

    public function put(string $siteId, string $orgId, string $subdomain): void
    {
        $this->table()->upsert([['site_id' => $siteId, 'org_id' => $orgId, 'subdomain' => $subdomain, 'published_at' => now()]], ['site_id'], ['subdomain', 'published_at']);
    }

    public function rename(string $siteId, string $subdomain): void
    {
        $this->table()->where('site_id', $siteId)->update(['subdomain' => $subdomain]);
    }

    public function remove(string $siteId): void
    {
        $this->table()->where('site_id', $siteId)->delete();
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table('core.published_sites');
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }
}
