<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Copia completa dei dati preparata dalla piattaforma per il titolare di un'associazione (risposta dei consulenti del
 * 2/12/2026: se chiudiamo il servizio, preavviso ed esportazione completa per tutti). È la stessa copia di sicurezza che
 * l'associazione si fa da sola (certificati medici compresi), chiesta a nome del titolare: la scarica solo lui, dal
 * gestionale, con la password, per $days giorni; quando è pronta riceve un'email. Resta nel registro chi l'ha chiesta.
 *
 * Ogni copia chiesta così, e ogni associazione che non si è potuta preparare, ha una riga nel registro dello staff
 * (core.owner_exports): la pagina della piattaforma le elenca con stato e scadenza.
 *
 * @phpstan-type Batch array{id: string, days: int, staff: string|null, status: string, orgs: int, queued: int, not_prepared: int, created_at: string, finished_at: string|null}
 * @phpstan-type Copy array{id: string, org_id: string, org_name: string, batch_id: string|null, days: int, staff: string|null, status: string, reason: string|null, created_at: string, finished_at: string|null, expires_at: string|null}
 */
interface OwnerExports
{
    public const MAX_DAYS = 60;

    /** Stati di una copia nel registro dello staff; «expired» si ricava (pronta, ma oltre la scadenza). */
    public const STATUS_LABELS = [
        'queued' => 'In coda',
        'running' => 'In preparazione',
        'ready' => 'Pronta',
        'expired' => 'Scaduta',
        'failed' => 'Non riuscita',
        'not_prepared' => 'Non preparata',
    ];

    /**
     * Mette in coda la copia e ne restituisce l'id. $batchId: la richiesta «per tutte» di cui fa parte.
     *
     * @throws OwnerExportFailed senza titolare attivo, o con un'altra copia già in preparazione
     */
    public function prepareForOwner(string $orgId, int $days, ?string $staffId, ?string $batchId = null): string;

    /**
     * Copia completa per tutte le associazioni attive: mette in coda un lavoro che chiede la copia di ognuna e risponde
     * subito con l'id della richiesta.
     */
    public function prepareForAll(int $days, ?string $staffId): string;

    /**
     * Le richieste «per tutte», le più recenti per prime.
     *
     * @return list<Batch>
     */
    public function batches(int $limit = 20): array;

    /**
     * Le copie del registro dello staff, le più recenti per prime; con $batchId solo quelle di una richiesta.
     *
     * @return list<Copy>
     */
    public function copies(?string $batchId = null, int $limit = 500): array;
}
