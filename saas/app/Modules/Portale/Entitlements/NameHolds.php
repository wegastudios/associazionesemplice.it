<?php

declare(strict_types=1);

namespace App\Modules\Portale\Entitlements;

use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\SubdomainNameSource;
use App\Modules\Portale\Jwt\EdDsaJwt;
use App\Modules\Portale\PortalConfig;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * «Il nome è libero?» del portale (contratto v3): risponde e, se libero, lo tiene per l'ordine HOLD_MINUTES minuti (come la
 * sessione di pagamento di Stripe). Le riserve contano nel controllo unico del nome libero (SubdomainNameSource): nessuno
 * lo prende nel frattempo. Il provisioning con lo stesso ordine consuma la riserva.
 */
final readonly class NameHolds implements SubdomainNameSource
{
    public const HOLD_MINUTES = 30;

    public const PATTERN = '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/';

    public function __construct(
        private DatabaseManager $db,
        private PortalConfig $config,
        private OrgDirectory $orgs,
    ) {}

    /** @return array{free: true, held_until: string}|array{free: false, reason: string} */
    public function check(string $token): array
    {
        $claims = EdDsaJwt::verify($token, $this->config->portalKeys(), $this->config->portalUrl(), PortalConfig::AUDIENCE, 'name_check', time());
        $name = $claims['name'] ?? null;
        $purpose = $claims['purpose'] ?? null;
        $order = $claims['order'] ?? null;
        if (! in_array($purpose, ['org', 'site'], true) || ! is_string($order) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $order) !== 1) {
            throw new InvalidArgumentException('purpose o order non validi');
        }
        if (! is_string($name) || preg_match(self::PATTERN, $name) !== 1) {
            return ['free' => false, 'reason' => 'invalid'];
        }
        $reserved = config('saas.reserved_slugs');
        if (is_array($reserved) && in_array($name, $reserved, true)) {
            return ['free' => false, 'reason' => 'reserved'];
        }

        return $this->connection()->transaction(function () use ($name, $purpose, $order): array {
            $this->connection()->table('core.name_holds')->where('held_until', '<', now())->delete();
            $hold = $this->connection()->table('core.name_holds')->where('name', $name)->lockForUpdate()->first(['order_ref']);
            if ($hold !== null && ($hold->order_ref ?? null) !== $order) {
                return ['free' => false, 'reason' => 'taken'];
            }
            // La propria riserva non conta: si toglie, si controlla il resto, si rimette rinnovata.
            $this->connection()->table('core.name_holds')->where('name', $name)->delete();
            if ($this->orgs->slugTaken($name)) {
                return ['free' => false, 'reason' => 'taken'];
            }
            $until = now()->addMinutes(self::HOLD_MINUTES);
            $this->connection()->table('core.name_holds')->insert(['name' => $name, 'order_ref' => $order, 'purpose' => $purpose, 'held_until' => $until]);

            return ['free' => true, 'held_until' => $until->toIso8601String()];
        });
    }

    /** Il provisioning dell'ordine prende il nome: la riserva di quell'ordine non serve più (e non deve bloccarlo). */
    public function release(string $name, string $order): void
    {
        $this->connection()->table('core.name_holds')->where('name', $name)->where('order_ref', $order)->delete();
    }

    public function taken(string $name): bool
    {
        return $this->connection()->table('core.name_holds')->where('name', $name)->where('held_until', '>=', now())->exists();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }
}
