<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Illuminate\Http\Request;

/**
 * Chi può servire una richiesta su un indirizzo che non è quello dell'applicazione: oggi il modulo Sito, per i siti
 * pubblicati sul loro sottodominio. RestrictToAppHost lascia passare solo ciò che questo contratto accetta (senza, 404).
 */
interface SiteHosts
{
    /** Vero se questa richiesta è per un sito pubblicato (solo percorsi che non sono dell'area soci o dell'applicazione). */
    public function serves(Request $request): bool;
}
