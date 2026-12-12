<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/**
 * Gli script personalizzati visti dallo staff (pagina «Script dei siti» in Piattaforma): legge e decide per tutte le
 * associazioni, fuori dall'RLS, quindi chi la usa deve essere staff.
 *
 * @phpstan-type Version array{category: string, code: string, sources: list<string>, hosts: list<string>}
 * @phpstan-type Request array{id: string, org_id: string, org_name: string, site_id: string, subdomain: string|null, name: string, category: string, code: string, sources: list<string>, hosts: list<string>, submitted_at: string, previous: Version|null}
 */
interface SiteModuleReview
{
    /** @return list<Request> in attesa, dalla più vecchia; «previous» è la versione approvata che la richiesta sostituirebbe */
    public function pending(): array;

    /** @return array<string, int> identificativo del sito => quanti script sono accesi */
    public function activeCounts(): array;

    /** @throws ModerationError */
    public function approve(string $id, string $staffId): void;

    /** @throws ModerationError */
    public function reject(string $id, string $staffId, string $reason): void;

    /** Spegne tutti gli script del sito; restituisce quanti erano accesi. */
    public function disableAll(string $orgId, string $siteId, string $staffId): int;
}
