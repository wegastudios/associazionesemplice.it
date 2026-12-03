<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Models\AiKey;
use App\Modules\Ai\Vendors\AiProvider;
use App\Modules\Ai\Vendors\Providers;
use RuntimeException;

/**
 * Impostazioni dell'AI con la propria chiave (pacchetto ai_byok): fornitore, modello e chiave cifrata, per tutte le
 * funzioni AI dell'associazione. La chiave non torna mai al browser: le pagine sanno solo se c'è.
 */
final readonly class AiKeys
{
    /** @return list<array{id: string, label: string, models: list<string>}> */
    public function providers(): array
    {
        $out = [];
        foreach (Providers::all() as $id => $class) {
            $out[] = ['id' => $id, 'label' => $class::label(), 'models' => $class::models()];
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
    public function save(string $provider, string $model, string $apiKey): void
    {
        $class = Providers::all()[$provider] ?? throw new AiError('Fornitore non valido.');
        if (! in_array($model, $class::models(), true)) {
            throw new AiError('Modello non valido per questo fornitore.');
        }
        $apiKey = trim($apiKey);
        $k = AiKey::query()->first() ?? new AiKey;
        $old = $k->provider === $provider ? ($k->config['api_key'] ?? '') : '';
        $key = $apiKey !== '' ? $apiKey : $old;
        if ($key === '') {
            throw new AiError('Inserisci la chiave del fornitore.');
        }
        $k->provider = $provider;
        $k->model = $model;
        $k->config = ['api_key' => $key];
        $k->save();
    }

    public function clear(): void
    {
        AiKey::query()->delete();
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

        return ['ok' => true, 'message' => 'Collegamento riuscito.'];
    }

    /**
     * Fornitore, chiave e modello salvati, se completi.
     *
     * @return array{provider: AiProvider, key: string, model: string}|null
     */
    public function current(): ?array
    {
        $k = AiKey::query()->first();
        $provider = $k === null ? null : Providers::make($k->provider);
        $key = $k->config['api_key'] ?? '';

        return $k === null || $provider === null || $key === '' ? null : ['provider' => $provider, 'key' => $key, 'model' => $k->model];
    }
}
