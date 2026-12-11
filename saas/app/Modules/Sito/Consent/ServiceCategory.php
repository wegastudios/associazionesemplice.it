<?php

declare(strict_types=1);

namespace App\Modules\Sito\Consent;

/**
 * Tipologia di un servizio collegato al sito: decide se serve il consenso del visitatore prima di caricarlo.
 * Funzionale e anonimo partono subito (ma compaiono nell'informativa); gli altri solo dopo il consenso per la loro categoria.
 */
enum ServiceCategory: string
{
    /** Necessario al funzionamento del sito: nessun tracciamento. */
    case Functional = 'functional';
    /** Statistiche che non usano cookie né dati che identificano chi visita (Plausible, Umami). */
    case Anonymous = 'anonymous';
    /** Statistiche che usano cookie o identificativi (Google Analytics, Matomo). */
    case Statistics = 'statistics';
    /** Pubblicità e remarketing (Meta Pixel, Google Tag Manager). */
    case Marketing = 'marketing';
    /** Contenuti di terzi incorporati (mappe, video). */
    case Media = 'media';

    public function requiresConsent(): bool
    {
        return match ($this) {
            self::Functional, self::Anonymous => false,
            self::Statistics, self::Marketing, self::Media => true,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Functional => 'Funzionale',
            self::Anonymous => 'Statistiche anonime',
            self::Statistics => 'Statistiche',
            self::Marketing => 'Marketing',
            self::Media => 'Mappe e video',
        };
    }
}
