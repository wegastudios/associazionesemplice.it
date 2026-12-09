<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/**
 * Moderazione dei siti per lo staff (pagina «Moderazione siti» in Piattaforma). Legge e agisce su tutte le associazioni,
 * fuori dall'RLS: chi la usa deve essere staff. Un'associazione può avere più siti: la sospensione vale per un sito, o per
 * tutti i siti dell'associazione se $siteId è null. Le pagine pubbliche di un sito sospeso rispondono «sito sospeso».
 */
interface SiteModeration
{
    /**
     * Siti pubblicati di tutte le associazioni, con lo stato di sospensione e le segnalazioni aperte.
     *
     * @return list<array{site_id: string, org_id: string, org_name: string, subdomain: string, url: string, published_at: string|null, suspended: bool, suspended_at: string|null, reason: string|null, reports: int}>
     */
    public function sites(): array;

    /**
     * Contenuti segnalati non ancora gestiti, i più recenti per primi.
     *
     * @return list<array{id: string, org_id: string, site_id: string, url: string, title: string, note: string, reported_at: string}>
     */
    public function reports(): array;

    /**
     * Sospende un sito (o tutti i siti dell'associazione se $siteId è null). Il motivo è obbligatorio (1-500 caratteri).
     *
     * @throws ModerationError
     */
    public function suspend(string $orgId, ?string $siteId, string $reason): void;

    /**
     * Toglie la sospensione di un sito (o di tutti i siti dell'associazione se $siteId è null).
     *
     * @throws ModerationError
     */
    public function resume(string $orgId, ?string $siteId): void;

    /**
     * Segna una segnalazione come gestita: sparisce dall'elenco delle aperte. Il motivo e chi l'ha gestita stanno nel registro dello staff.
     *
     * @throws ModerationError
     */
    public function markHandled(string $reportId): void;

    /** Il sito è sospeso (anche perché lo sono tutti i siti dell'associazione); senza $siteId: almeno uno lo è. */
    public function isSuspended(string $orgId, ?string $siteId = null): bool;
}
