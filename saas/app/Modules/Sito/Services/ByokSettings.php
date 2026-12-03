<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Sito\Byok\ByokSiteWriter;
use App\Modules\Sito\Byok\Providers;
use App\Modules\Sito\Models\SiteAiKey;
use RuntimeException;

/**
 * Impostazioni dell'AI con la propria chiave (pacchetto site_byok): fornitore, modello e chiave cifrata. La chiave non
 * torna mai al browser: le pagine sanno solo se c'è.
 */
final readonly class ByokSettings
{
    public function __construct(private OrgContext $context, private Entitlements $entitlements) {}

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
        $k = SiteAiKey::query()->first();

        return ['provider' => $k?->provider, 'model' => $k?->model, 'hasKey' => ($k->config['api_key'] ?? '') !== ''];
    }

    /**
     * Salva fornitore, modello e chiave; una chiave lasciata vuota resta com'era se il fornitore non cambia.
     *
     * @throws SiteError
     */
    public function save(string $provider, string $model, string $apiKey): void
    {
        $class = Providers::all()[$provider] ?? throw new SiteError('Fornitore non valido.');
        if (! in_array($model, $class::models(), true)) {
            throw new SiteError('Modello non valido per questo fornitore.');
        }
        $apiKey = trim($apiKey);
        $k = SiteAiKey::query()->first() ?? new SiteAiKey;
        $old = $k->provider === $provider ? ($k->config['api_key'] ?? '') : '';
        $key = $apiKey !== '' ? $apiKey : $old;
        if ($key === '') {
            throw new SiteError('Inserisci la chiave del fornitore.');
        }
        $k->provider = $provider;
        $k->model = $model;
        $k->config = ['api_key' => $key];
        $k->save();
    }

    public function clear(): void
    {
        SiteAiKey::query()->delete();
    }

    /**
     * Prova di collegamento: una richiesta minima, senza toccare il sito né il contatore.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(): array
    {
        $k = SiteAiKey::query()->first();
        $provider = $k === null ? null : Providers::make($k->provider);
        $key = $k->config['api_key'] ?? '';
        if ($k === null || $provider === null || $key === '') {
            return ['ok' => false, 'message' => 'Scegli il fornitore e inserisci la chiave.'];
        }
        try {
            $provider->complete($key, $k->model, 'Rispondi con una sola parola.', 'Scrivi: ok', false);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        return ['ok' => true, 'message' => 'Collegamento riuscito.'];
    }

    /** Lo scrittore con la chiave dell'associazione, se la funzione è compresa e la chiave è impostata. */
    public function writer(): ?ByokSiteWriter
    {
        if (! config('saas.site_byok.enabled') || ! $this->entitlements->for($this->context->require()->id)->has(Package::SiteByok)) {
            return null;
        }
        $k = SiteAiKey::query()->first();
        $provider = $k === null ? null : Providers::make($k->provider);
        $key = $k->config['api_key'] ?? '';

        return $k === null || $provider === null || $key === '' ? null : new ByokSiteWriter($provider, $key, $k->model);
    }
}
