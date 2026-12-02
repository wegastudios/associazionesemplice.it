<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Contracts;

/**
 * Il catalogo pubblicato (formato catalogo/v1, CONTRATTO_PORTALE.md §2): è ciò che il portale legge. Il documento è
 * immutabile; cambia solo con una nuova pubblicazione, che aumenta `rev`.
 */
final readonly class PublishedCatalog
{
    /** @param  array<string, mixed>  $document */
    public function __construct(public int $rev, public array $document) {}

    /** I byte esatti che si servono, quindi anche quelli che si firmano: stabili finché la `rev` non cambia. */
    public function json(): string
    {
        return json_encode($this->document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Una versione di un piano, o null se non è mai stata pubblicata.
     *
     * @return array<string, mixed>|null
     */
    public function plan(string $code, int $version): ?array
    {
        foreach (is_array($this->document['plans'] ?? null) ? $this->document['plans'] : [] as $plan) {
            if (is_array($plan) && ($plan['code'] ?? null) === $code && ($plan['plan_version'] ?? null) === $version) {
                /** @var array<string, mixed> $plan */
                return $plan;
            }
        }

        return null;
    }

    /**
     * La versione di un addon (piano add-on del 2/12/2026). I cataloghi di prima non la scrivono: valgono come versione 1.
     *
     * @param  array<string, mixed>  $addon
     */
    public static function addonVersion(array $addon): int
    {
        return is_int($addon['addon_version'] ?? null) ? $addon['addon_version'] : 1;
    }

    /**
     * Ciò che un addon dà e costa: se cambia, è un'altra versione. Nome e visibilità si cambiano senza nuova versione.
     *
     * @param  array<string, mixed>  $addon
     * @return array<string, mixed>
     */
    public static function addonContent(array $addon): array
    {
        return [
            'kind' => $addon['kind'] ?? null,
            'plans' => $addon['plans'] ?? null,
            'grants' => $addon['grants'] ?? null,
            'prices' => $addon['prices'] ?? null,
            'requires' => is_array($addon['requires'] ?? null) ? $addon['requires'] : [],
        ];
    }

    /**
     * L'addon oggi in vendita con quel codice (l'ultima versione), o null.
     *
     * @return array<string, mixed>|null
     */
    public function addon(string $code): ?array
    {
        foreach (is_array($this->document['addons'] ?? null) ? $this->document['addons'] : [] as $addon) {
            if (is_array($addon) && ($addon['code'] ?? null) === $code) {
                /** @var array<string, mixed> $addon */
                return $addon;
            }
        }

        return null;
    }

    /**
     * Versione e codice di ogni piano del catalogo: serve a chi riceve un abbonamento per sapere se la conosce.
     *
     * @return list<array{code: string, plan_version: int}>
     */
    public function planVersions(): array
    {
        $found = [];
        foreach (is_array($this->document['plans'] ?? null) ? $this->document['plans'] : [] as $plan) {
            if (is_array($plan) && is_string($plan['code'] ?? null) && is_int($plan['plan_version'] ?? null)) {
                $found[] = ['code' => $plan['code'], 'plan_version' => $plan['plan_version']];
            }
        }

        return $found;
    }
}
