<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Catalogo;

use App\Modules\Piattaforma\Contracts\AddonNotAllowed;
use App\Modules\Piattaforma\Contracts\Catalog;
use App\Modules\Piattaforma\Contracts\PlanLimits;
use App\Modules\Piattaforma\Contracts\PublishedCatalog;
use App\Modules\Piattaforma\Contracts\UnknownAddon;
use App\Modules\Piattaforma\Contracts\UnknownPlan;

/**
 * - operatori = quelli del piano + Σ operatori concessi dagli addon × quantità;
 * - spazio = max(minimo, soci × MB per socio) arrotondato ai GB per eccesso + Σ GB degli addon × quantità;
 * - pacchetti = quelli del piano + quelli degli addon (`package`, `domain`, `dedicated_db`), con i loro limiti.
 */
final readonly class CatalogPlanLimits implements PlanLimits
{
    public function __construct(private Catalog $catalog) {}

    public function resolve(string $plan, int $version, array $addons, int $members): array
    {
        $found = $this->catalog->plan($plan, $version) ?? throw new UnknownPlan("{$plan}@{$version}");
        $limits = is_array($found['limits'] ?? null) ? $found['limits'] : [];

        $operators = self::int($limits['operators'] ?? null);
        // Tetto di soci: quello del piano più i pacchetti di soci comprati (null = senza tetto, il prezzo cresce a scaglioni).
        $membersLimit = is_int($limits['members'] ?? null) ? $limits['members'] : null;
        $storageMb = max(self::int($limits['storage_mb_min'] ?? null), $members * self::int($limits['storage_mb_per_member'] ?? null));
        $storageGb = intdiv($storageMb + 1023, 1024);
        $packages = [];
        foreach (is_array($limits['packages'] ?? null) ? $limits['packages'] : [] as $code => $packageLimits) {
            $packages[(string) $code] = self::map($packageLimits);
        }

        $resolved = [];
        $requires = [];
        foreach ($addons as $requested) {
            // Con la versione (foto del cliente) vale quella, anche se il catalogo è cambiato; senza, quella in vendita.
            $version = $requested['version'] ?? null;
            $addon = (is_int($version) ? $this->catalog->addon($requested['code'], $version) : $this->catalog->published()->addon($requested['code']))
                ?? throw new UnknownAddon($requested['code']);
            $resolved[] = ['code' => $requested['code'], 'qty' => $requested['qty'], 'version' => PublishedCatalog::addonVersion($addon)];
            foreach (is_array($addon['requires'] ?? null) ? $addon['requires'] : [] as $needed) {
                if (is_string($needed)) {
                    $requires[$needed] = $requested['code'];
                }
            }
            // Un catalogo vecchio senza `plans` ammette il pacchetto su ogni piano.
            if (is_array($addon['plans'] ?? null) && ! in_array($plan, $addon['plans'], true)) {
                throw new AddonNotAllowed($requested['code'], $plan);
            }
            $grants = is_array($addon['grants'] ?? null) ? $addon['grants'] : [];
            $operators += self::int($grants['operators'] ?? null) * $requested['qty'];
            $storageGb += self::int($grants['storage_gb'] ?? null) * $requested['qty'];
            if ($membersLimit !== null) {
                $membersLimit += self::int($grants['members'] ?? null) * $requested['qty'];
            }

            $package = match ($addon['kind'] ?? null) {
                'package' => is_string($grants['package'] ?? null) ? $grants['package'] : null,
                'domain' => 'custom_domain',
                'dedicated_db' => 'dedicated_db',
                default => null,
            };
            if ($package !== null) {
                $sites = self::int($packages[$package]['sites'] ?? null);
                $packages[$package] = self::map(array_replace_recursive($packages[$package] ?? [], self::map($grants['limits'] ?? null)));
                // Sito: ogni sito è un add-on (decisione del titolare 2/12/2026), quindi i siti sono la quantità comprata.
                if ($package === 'site') {
                    $packages[$package]['sites'] = $sites + $requested['qty'];
                }
            }
        }

        // Dipendenze: un addon che ne richiede un altro (AssoCrediti senza area soci) non si vende da solo.
        foreach ($requires as $needed => $by) {
            if (! array_key_exists($needed, $packages)) {
                throw new AddonNotAllowed($by, $plan);
            }
        }

        return ['operators' => $operators, 'storage_gb' => $storageGb, 'packages' => $packages, 'members_limit' => $membersLimit, 'addons' => $resolved];
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
