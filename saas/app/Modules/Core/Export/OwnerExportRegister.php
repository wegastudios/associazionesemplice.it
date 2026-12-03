<?php

declare(strict_types=1);

namespace App\Modules\Core\Export;

use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Il registro dello staff delle copie complete per i titolari (core.owner_exports e core.owner_export_batches, nel
 * database condiviso): lo scrivono la richiesta e il lavoro della copia, lo legge la pagina della piattaforma. Lo stato
 * vero della copia resta in app.full_exports dell'associazione; qui se ne tiene una copia a ogni cambio. Niente dati dei
 * soci: id, stato, date e numeri.
 *
 * @phpstan-import-type Batch from \App\Modules\Core\Contracts\OwnerExports
 * @phpstan-import-type Copy from \App\Modules\Core\Contracts\OwnerExports
 */
final readonly class OwnerExportRegister
{
    public function __construct(private DatabaseManager $db) {}

    public function queued(string $orgId, string $exportId, ?string $batchId, int $days, ?string $staffId): void
    {
        $this->db()->table('core.owner_exports')->insert(['id' => (string) Str::uuid7(), 'org_id' => $orgId, 'export_id' => $exportId, 'batch_id' => $batchId,
            'days' => $days, 'requested_by_staff' => $staffId, 'status' => 'queued']);
    }

    public function notPrepared(string $orgId, ?string $batchId, int $days, ?string $staffId, string $reason): void
    {
        $this->db()->table('core.owner_exports')->insert(['id' => (string) Str::uuid7(), 'org_id' => $orgId, 'batch_id' => $batchId,
            'days' => $days, 'requested_by_staff' => $staffId, 'status' => 'not_prepared', 'reason' => mb_substr($reason, 0, 500), 'finished_at' => now()]);
    }

    /**
     * Copia lo stato della copia dell'associazione. Una copia che non è nel registro (chiesta dall'operatore, non dalla
     * piattaforma) non cambia nulla.
     *
     * @param  list<string>  $exportIds
     */
    public function mark(array $exportIds, string $status, ?DateTimeInterface $expiresAt = null): void
    {
        if ($exportIds === []) {
            return;
        }
        $values = ['status' => $status];
        if ($status === 'running') {
            $values['started_at'] = now();
        } else {
            $values['finished_at'] = now();
            $values['expires_at'] = $expiresAt;
        }
        $this->db()->table('core.owner_exports')->whereIn('export_id', $exportIds)->update($values);
    }

    public function newBatch(int $days, ?string $staffId): string
    {
        $id = (string) Str::uuid7();
        $this->db()->table('core.owner_export_batches')->insert(['id' => $id, 'days' => $days, 'requested_by_staff' => $staffId]);

        return $id;
    }

    /**
     * Il lavoro prende la richiesta una volta sola: null se l'ha già presa un altro giro.
     *
     * @return array{days: int, staff: string|null}|null
     */
    public function startBatch(string $batchId): ?array
    {
        if ($this->db()->table('core.owner_export_batches')->where('id', $batchId)->where('status', 'queued')->update(['status' => 'running']) !== 1) {
            return null;
        }
        $row = $this->db()->table('core.owner_export_batches')->where('id', $batchId)->first(['days', 'requested_by_staff']);

        return ['days' => self::int($row->days ?? null) ?? 30, 'staff' => self::str($row->requested_by_staff ?? null)];
    }

    public function finishBatch(string $batchId, int $orgs, int $queued, int $notPrepared, bool $failed = false): void
    {
        $this->db()->table('core.owner_export_batches')->where('id', $batchId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => $failed ? 'failed' : 'done', 'orgs' => $orgs, 'queued' => $queued, 'not_prepared' => $notPrepared, 'finished_at' => now()]);
    }

    /** @return list<Batch> */
    public function batches(int $limit): array
    {
        $out = [];
        foreach ($this->db()->table('core.owner_export_batches as b')->leftJoin('core.platform_staff as s', 's.id', '=', 'b.requested_by_staff')
            ->orderByDesc('b.created_at')->orderByDesc('b.id')->limit(max(1, $limit))
            ->get(['b.id', 'b.days', 'b.status', 'b.orgs', 'b.queued', 'b.not_prepared', 'b.created_at', 'b.finished_at', 's.name as staff']) as $r) {
            $out[] = [
                'id' => self::str($r->id ?? null) ?? '',
                'days' => self::int($r->days ?? null) ?? 0,
                'staff' => self::str($r->staff ?? null),
                'status' => self::str($r->status ?? null) ?? 'failed',
                'orgs' => self::int($r->orgs ?? null) ?? 0,
                'queued' => self::int($r->queued ?? null) ?? 0,
                'not_prepared' => self::int($r->not_prepared ?? null) ?? 0,
                'created_at' => self::iso($r->created_at ?? null) ?? '',
                'finished_at' => self::iso($r->finished_at ?? null),
            ];
        }

        return $out;
    }

    /** @return list<Copy> */
    public function copies(?string $batchId, int $limit): array
    {
        $query = $this->db()->table('core.owner_exports as e')->join('core.orgs as o', 'o.id', '=', 'e.org_id')
            ->leftJoin('core.platform_staff as s', 's.id', '=', 'e.requested_by_staff');
        if ($batchId !== null) {
            $query->where('e.batch_id', $batchId);
        }
        $stale = now()->subSeconds(FullExports::STALE_AFTER);
        $out = [];
        foreach ($query->orderByDesc('e.created_at')->orderByDesc('e.id')->limit(max(1, $limit))
            ->get(['e.id', 'e.org_id', 'o.name as org_name', 'e.batch_id', 'e.days', 's.name as staff', 'e.status', 'e.reason', 'e.created_at', 'e.started_at', 'e.finished_at', 'e.expires_at']) as $r) {
            $status = self::str($r->status ?? null) ?? 'failed';
            $started = self::str($r->started_at ?? null);
            $expires = self::iso($r->expires_at ?? null);
            // Un lavoro interrotto non aggiorna più la riga: oltre il tempo massimo risulta non riuscito, come nella
            // pagina dell'associazione. Una copia pronta oltre la scadenza non si scarica più.
            if ($status === 'running' && $started !== null && Carbon::parse($started)->lt($stale)) {
                $status = 'failed';
            } elseif ($status === 'ready' && $expires !== null && now()->gte($expires)) {
                $status = 'expired';
            }
            $out[] = [
                'id' => self::str($r->id ?? null) ?? '',
                'org_id' => self::str($r->org_id ?? null) ?? '',
                'org_name' => self::str($r->org_name ?? null) ?? '',
                'batch_id' => self::str($r->batch_id ?? null),
                'days' => self::int($r->days ?? null) ?? 0,
                'staff' => self::str($r->staff ?? null),
                'status' => $status,
                'reason' => self::str($r->reason ?? null),
                'created_at' => self::iso($r->created_at ?? null) ?? '',
                'finished_at' => self::iso($r->finished_at ?? null),
                'expires_at' => $expires,
            ];
        }

        return $out;
    }

    private function db(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function iso(mixed $value): ?string
    {
        return is_string($value) ? Carbon::parse($value)->toIso8601String() : null;
    }
}
