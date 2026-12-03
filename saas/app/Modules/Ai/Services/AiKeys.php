<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Models\AiKey;
use App\Modules\Ai\Vendors\AiProvider;
use App\Modules\Ai\Vendors\Providers;
use App\Modules\Audit\Contracts\AuditLog;
use RuntimeException;
use SensitiveParameter;

/**
 * Impostazioni dell'AI con la propria chiave (pacchetto ai_byok): fornitore, modello e chiave cifrata, per tutte le
 * funzioni AI dell'associazione. La chiave non torna mai al browser: le pagine sanno solo se c'è.
 */
final readonly class AiKeys
{
    public function __construct(private ModelCatalog $catalog, private AuditLog $audit) {}

    /**
     * I fornitori con la lista breve consigliata e, per quello della chiave salvata, gli «altri modelli» già in cache.
     *
     * @return list<array{id: string, label: string, models: list<string>, others: list<string>}>
     */
    public function providers(): array
    {
        $current = $this->current();
        $out = [];
        foreach (Providers::all() as $id => $class) {
            $others = $current !== null && $current['id'] === $id ? $this->catalog->others($id, $current['key']) : [];
            $out[] = ['id' => $id, 'label' => $class::label(), 'models' => $class::models(), 'others' => $others];
        }

        return $out;
    }

    /** @return array{provider: string|null, model: string|null, hasKey: bool} */
    public function view(): array
    {
        $k = AiKey::query()->first();

        return ['provider' => $k?->provider, 'model' => $k?->model, 'hasKey' => ($k->config['api_key'] ?? '') !== ''];
    }

    /**
     * Salva fornitore, modello e chiave; una chiave lasciata vuota resta com'era se il fornitore non cambia.
     *
     * @throws AiError
     */
    public function save(string $provider, string $model, #[SensitiveParameter] string $apiKey): void
    {
        $class = Providers::all()[$provider] ?? throw new AiError('Fornitore non valido.');
        $apiKey = trim($apiKey);
        $k = AiKey::query()->first() ?? new AiKey;
        $old = $k->provider === $provider ? ($k->config['api_key'] ?? '') : '';
        $key = $apiKey !== '' ? $apiKey : $old;
        if ($key === '') {
            throw new AiError('Inserisci la chiave del fornitore.');
        }
        // Un modello fuori dalla lista breve vale solo se il fornitore lo offre a questa chiave (elenco preso ora, se serve).
        if (! $this->catalog->allowed($provider, $model, $key)) {
            $this->catalog->refresh($provider, $key);
        }
        if (! $this->catalog->allowed($provider, $model, $key)) {
            throw new AiError('Modello non valido per questo fornitore.');
        }
        $k->provider = $provider;
        $k->model = $model;
        $k->config = ['api_key' => $key];
        $k->save();
        $this->audit->record('ai.key_saved', 'app.ai_keys', $k->id, ['provider' => $provider, 'model' => $model]); // mai la chiave
    }

    public function clear(): void
    {
        $deleted = AiKey::query()->delete();
        if (is_int($deleted) && $deleted > 0) {
            $this->audit->record('ai.key_removed', 'app.ai_keys');
        }
    }

    /**
     * Prova di collegamento: una richiesta minima, senza toccare i contatori.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(): array
    {
        $current = $this->current();
        if ($current === null) {
            return ['ok' => false, 'message' => 'Scegli il fornitore e inserisci la chiave.'];
        }
        try {
            $current['provider']->complete($current['key'], $current['model'], 'Rispondi con una sola parola.', 'Scrivi: ok', false);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        // Alla prova si riprende anche l'elenco degli altri modelli; se non riesce resta la lista breve.
        $this->catalog->refresh($current['id'], $current['key']);

        return ['ok' => true, 'message' => 'Collegamento riuscito.'];
    }

    /**
     * Fornitore, chiave e modello salvati, se completi.
     *
     * @return array{id: string, provider: AiProvider, key: string, model: string}|null
     */
    public function current(): ?array
    {
        $k = AiKey::query()->first();
        $provider = $k === null ? null : Providers::make($k->provider);
        $key = $k->config['api_key'] ?? '';

        return $k === null || $provider === null || $key === '' ? null : ['id' => $k->provider, 'provider' => $provider, 'key' => $key, 'model' => $k->model];
    }
}
