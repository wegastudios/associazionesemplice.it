<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

/** Prefissi che non sono mai di un sito: sono dell'applicazione, dell'area soci o dei moduli pubblici. */
final class ReservedPaths
{
    public const PREFIXES = 'area|_assets|gestionale|saas|up|accesso|dona|adesione|account|entra|esci|esci-ovunque|verifica-accesso|associazione-sospesa|conferma-password|livewire|build|storage|api|webhook|robots\.txt|favicon\.[a-z]+';

    /** Il vincolo del percorso per la rotta pubblica del sito. */
    public static function routePattern(): string
    {
        return '(?!(?:'.self::PREFIXES.')(?:/|$))[a-z0-9._/-]+';
    }

    public static function isReserved(string $path): bool
    {
        return preg_match('#^(?:'.self::PREFIXES.')(?:/|$)#', trim($path, '/')) === 1;
    }
}
