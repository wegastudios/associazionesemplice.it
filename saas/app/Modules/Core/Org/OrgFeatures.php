<?php

declare(strict_types=1);

namespace App\Modules\Core\Org;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use stdClass;

/**
 * Vedi Features. Le impostazioni stanno nel database condiviso (core.org_features), mai in quello dell'associazione:
 * l'associazione non le può cambiare. Servizio «scoped»: una lettura per associazione e per richiesta (o lavoro), in
 * memoria con la chiave dell'associazione; nessuna copia condivisa tra richieste.
 */
final class OrgFeatures implements Features
{
    /** @var array<string, array<string, FeatureSetting>> */
    private array $memo = [];

    /** Tutte le righe lette (allSettings): chi non è in $memo non ha impostazioni. */
    private bool $allLoaded = false;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly OrgContext $context,
        private readonly Repository $config,
        private readonly Container $app,
    ) {}

    public function enabled(Feature $feature, ?string $orgId = null): bool
    {
        $orgId ??= $this->context->current()?->id;
        foreach ($feature->requires() as $required) {
            if (! $this->enabled($required, $orgId)) {
                return false;
            }
        }
        $setting = $orgId === null ? null : ($this->settings($orgId)[$feature->value] ?? null);

        return $setting === null ? $this->globalDefault($feature) : $setting->isOn();
    }

    public function ignoresPlan(Feature $feature, ?string $orgId = null): bool
    {
        $orgId ??= $this->context->current()?->id;

        return $orgId !== null && ($this->settings($orgId)[$feature->value] ?? null) === FeatureSetting::OnAnyPlan && $this->enabled($feature, $orgId);
    }

    public function globalDefault(Feature $feature): bool
    {
        return $this->config->get($feature->configKey()) === true;
    }

    public function settings(string $orgId): array
    {
        if (! Str::isUuid($orgId)) {
            return [];
        }

        if ($this->allLoaded) {
            return $this->memo[$orgId] ?? [];
        }

        return $this->memo[$orgId] ??= self::rows($this->central()->table('core.org_features')->where('org_id', $orgId)->orderBy('feature')->get(['org_id', 'feature', 'value']))[$orgId] ?? [];
    }

    public function allSettings(): array
    {
        // Con tutte le righe in mano, le domande successive (l'esportazione, una riga per associazione) non rileggono.
        $this->memo = self::rows($this->central()->table('core.org_features')->orderBy('org_id')->orderBy('feature')->get(['org_id', 'feature', 'value']));
        $this->allLoaded = true;

        return $this->memo;
    }

    /** Dimentica le letture: a ogni richiesta, lavoro in coda e comando (CoreServiceProvider). */
    public function flush(): void
    {
        $this->memo = [];
        $this->allLoaded = false;
    }

    public function set(string $orgId, Feature $feature, ?FeatureSetting $setting, ?string $staffId): void
    {
        $table = $this->central()->table('core.org_features');
        if ($setting === null) {
            $table->where('org_id', $orgId)->where('feature', $feature->value)->delete();
        } else {
            $table->upsert([[
                'org_id' => $orgId, 'feature' => $feature->value, 'value' => $setting->value, 'updated_by' => $staffId, 'updated_at' => now(),
            ]], ['org_id', 'feature'], ['value', 'updated_by', 'updated_at']);
        }
        unset($this->memo[$orgId]);
        $this->allLoaded = false;
    }

    public function dataCounts(string $orgId): array
    {
        return $this->context->run($orgId, function (): array {
            $out = [];
            foreach ($this->app->tagged(FeatureData::TAG) as $data) {
                if ($data instanceof FeatureData) {
                    $out = $data->counts() + $out;
                }
            }

            return $out;
        });
    }

    /**
     * @param  iterable<stdClass>  $rows
     * @return array<string, array<string, FeatureSetting>>
     */
    private static function rows(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $org = $row->org_id ?? null;
            $feature = Feature::tryFrom(is_string($row->feature ?? null) ? $row->feature : '');
            $setting = FeatureSetting::tryFrom(is_string($row->value ?? null) ? $row->value : '');
            // Una funzione tolta dall'enum (riga rimasta) non vale più: si ignora.
            if (is_string($org) && $feature !== null && $setting !== null) {
                $out[$org][$feature->value] = $setting;
            }
        }

        return $out;
    }

    private function central(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }
}
