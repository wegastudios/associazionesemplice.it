<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Vendors\Providers;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SensitiveParameter;

/**
 * I modelli per fornitore: la lista breve consigliata (config/ai_models.php) e, sotto, «altri modelli» presi dal fornitore
 * con la chiave dell'associazione, filtrati (solo modelli che scrivono testi), tenuti in cache e riaggiornati ogni tanto.
 * Se la chiamata fallisce o il formato cambia, non si ferma nulla: resta la lista breve.
 */
final class ModelCatalog
{
    public function __construct(private readonly OrgContext $context) {}

    /** @return list<string> */
    public static function recommended(string $provider): array
    {
        $list = config("ai_models.recommended.{$provider}");

        return is_array($list) ? array_values(array_filter($list, is_string(...))) : [];
    }

    /** L'unica regola che scarta i modelli non adatti ai testi. */
    public static function usable(string $id): bool
    {
        $rules = config('ai_models.exclude');
        foreach (is_array($rules) ? $rules : [] as $rule) {
            if (is_string($rule) && preg_match($rule, $id) === 1) {
                return false;
            }
        }

        return $id !== '';
    }

    /**
     * Gli altri modelli già in cache per questa chiave (nessuna chiamata di rete).
     *
     * @return list<string>
     */
    public function others(string $provider, #[SensitiveParameter] string $apiKey): array
    {
        $cached = Cache::get($this->key($provider, $apiKey));

        return is_array($cached) ? array_values(array_filter($cached, is_string(...))) : [];
    }

    /**
     * Riprende l'elenco dal fornitore, lo filtra e lo mette in cache. Non lancia mai: se qualcosa non va tiene quello che c'era.
     *
     * @return list<string>
     */
    public function refresh(string $provider, #[SensitiveParameter] string $apiKey): array
    {
        $vendor = Providers::make($provider);
        if ($vendor === null || $apiKey === '') {
            return [];
        }
        try {
            $raw = $vendor->listModels($apiKey);
        } catch (RuntimeException) {
            return $this->others($provider, $apiKey);
        }
        $recommended = self::recommended($provider);
        $others = array_values(array_unique(array_filter($raw, static fn (string $id): bool => self::usable($id) && ! in_array($id, $recommended, true))));
        sort($others);
        $hours = config('ai_models.cache_hours', 24);
        Cache::put($this->key($provider, $apiKey), $others, now()->addHours(is_int($hours) ? max(1, $hours) : 24));

        return $others;
    }

    /** Il modello è nella lista breve o tra gli altri già conosciuti per questa chiave. */
    public function allowed(string $provider, string $model, #[SensitiveParameter] string $apiKey): bool
    {
        return in_array($model, self::recommended($provider), true) || in_array($model, $this->others($provider, $apiKey), true);
    }

    private function key(string $provider, #[SensitiveParameter] string $apiKey): string
    {
        // Per associazione e per chiave, senza mai mettere nella cache condivisa un hash nudo del segreto.
        $appKey = config('app.key');

        return 'ai:models:'.$this->context->require()->id.':'.$provider.':'.hash_hmac('sha256', $apiKey, is_string($appKey) ? $appKey : '');
    }
}
