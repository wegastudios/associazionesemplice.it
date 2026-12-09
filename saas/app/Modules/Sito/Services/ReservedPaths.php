<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

/** Prefissi che non sono mai di un sito: sono dell'applicazione, dell'area soci o dei moduli pubblici. */
final class ReservedPaths
{
    public const PREFIXES = 'area|_assets|gestionale|saas|up|accesso|dona|adesione|account|associazioni|entra|esci|esci-ovunque|verifica-accesso|associazione-sospesa|conferma-password|livewire|build|storage|api|webhook|robots\.txt|favicon\.[a-z]+';

    /** Il vincolo del percorso per la rotta pubblica del sito. */
    public static function routePattern(): string
    {
        return '(?!(?:'.self::PREFIXES.')(?:/|$))[a-z0-9._/-]+';
    }

    /** Il vincolo dell'etichetta del sito: mai quella dell'applicazione o del portale. */
    public static function sitePattern(): string
    {
        return '(?!(?:'.implode('|', array_map(static fn (string $l): string => preg_quote($l, '/'), self::reservedLabels())).')(?![a-z0-9-]))[a-z0-9-]{3,63}';
    }

    /**
     * Le etichette di host che non sono mai di un sito: quelle dell'applicazione (APP_URL) e del portale (SAAS_PUBLIC_URL),
     * se stanno sotto il dominio dei soci. Altrimenti `app.<dominio>` verrebbe preso come il sito «app».
     *
     * @return list<string>
     */
    public static function reservedLabels(): array
    {
        $domain = config('saas.members_domain');
        $domain = is_string($domain) && $domain !== '' ? strtolower($domain) : 'associazionesemplice.it';
        $labels = ['app', 'www'];
        foreach ([config('app.url'), config('saas.public_url')] as $url) {
            $host = is_string($url) && $url !== '' ? parse_url($url, PHP_URL_HOST) : null;
            if (is_string($host) && preg_match('/^([a-z0-9-]+)\.'.preg_quote($domain, '/').'$/', strtolower($host), $m) === 1) {
                $labels[] = $m[1];
            }
        }

        return array_values(array_unique($labels));
    }

    public static function isReservedLabel(string $label): bool
    {
        return in_array(strtolower($label), self::reservedLabels(), true);
    }

    public static function isReserved(string $path): bool
    {
        return preg_match('#^(?:'.self::PREFIXES.')(?:/|$)#', trim($path, '/')) === 1;
    }
}
