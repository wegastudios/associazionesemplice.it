<?php

declare(strict_types=1);

namespace App\Modules\Portale\Entitlements;

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Portale\Contracts\Recharges;
use Illuminate\Database\DatabaseManager;

/**
 * Vedi Recharges. Le righe vengono dall'abbonamento v3 salvato (core.org_entitlements, subscription.lines); con il v2 non
 * ci sono ricariche. Il consumo si distribuisce dalla ricarica più vecchia (scadenza più vicina).
 *
 * @phpstan-import-type RechargeLeft from Recharges
 */
final readonly class RechargeLines implements Recharges
{
    public function __construct(
        private DatabaseManager $db,
        private Entitlements $entitlements,
    ) {}

    public function allocate(string $orgId, string $for, int $usedOverQuota): array
    {
        $package = Package::tryFrom($for);
        if (! in_array($for, self::FOR, true) || $package === null || ! $this->entitlements->for($orgId)->has($package)) {
            return [];
        }
        $raw = $this->db->connection('pgsql')->table('core.org_entitlements')->where('org_id', $orgId)->value('claims');
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        $subscription = is_array($stored) && is_array($stored['subscription'] ?? null) ? $stored['subscription'] : [];
        $lines = is_array($subscription['lines'] ?? null) ? $subscription['lines'] : [];

        $valid = [];
        foreach ($lines as $line) {
            if (is_array($line) && ($line['kind'] ?? null) === 'recharge' && ($line['for'] ?? null) === $for
                && is_string($line['id'] ?? null) && is_int($line['qty'] ?? null) && is_string($line['ends_on'] ?? null)
                && is_string($line['starts_on'] ?? null)
                && SubscriptionLines::recharges([self::line($line)], now()->toDateString()) !== []) {
                $valid[] = ['id' => $line['id'], 'qty' => $line['qty'], 'ends_on' => $line['ends_on']];
            }
        }
        usort($valid, static fn (array $a, array $b): int => strcmp($a['ends_on'], $b['ends_on']));

        $rest = max(0, $usedOverQuota);
        $out = [];
        foreach ($valid as $r) {
            $used = min($r['qty'], $rest);
            $rest -= $used;
            $out[] = ['id' => $r['id'], 'qty' => $r['qty'], 'used' => $used, 'left' => $r['qty'] - $used, 'ends_on' => $r['ends_on']];
        }

        return $out;
    }

    public function left(string $orgId, string $for, int $usedOverQuota): int
    {
        return array_sum(array_column($this->allocate($orgId, $for, $usedOverQuota), 'left'));
    }

    /**
     * @param  array<mixed>  $l
     * @return array{id: string, kind: string, code: string, version: int, qty: int, period: string|null, net_cents: int|null, starts_on: string, ends_on: string, retired_on: string|null, for: string|null}
     */
    private static function line(array $l): array
    {
        return [
            'id' => is_string($l['id'] ?? null) ? $l['id'] : '', 'kind' => 'recharge', 'code' => is_string($l['code'] ?? null) ? $l['code'] : '',
            'version' => is_int($l['version'] ?? null) ? $l['version'] : 1, 'qty' => is_int($l['qty'] ?? null) ? $l['qty'] : 0, 'period' => null,
            'net_cents' => null, 'starts_on' => is_string($l['starts_on'] ?? null) ? $l['starts_on'] : '', 'ends_on' => is_string($l['ends_on'] ?? null) ? $l['ends_on'] : '',
            'retired_on' => null, 'for' => is_string($l['for'] ?? null) ? $l['for'] : null,
        ];
    }
}
