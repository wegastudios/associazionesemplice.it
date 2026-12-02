<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\SubdomainNameSource;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Registro centrale degli indirizzi dei siti (core.site_names): risponde «preso» per i siti attivi e per quelli
 * cancellati da meno di 12 mesi. Il controllo unico del nome libero resta OrgDirectory::slugTaken(), che chiede anche a
 * questa fonte.
 */
final readonly class SiteNames implements SubdomainNameSource
{
    /** Mesi in cui il nome di un sito cancellato resta bloccato; e mesi tra un cambio di nome e il successivo. */
    public const BLOCK_MONTHS = 12;

    public function __construct(private DatabaseManager $db, private OrgDirectory $directory) {}

    public function taken(string $name): bool
    {
        return $this->central()->table('core.site_names')->where('name', $name)
            ->where(static fn (Builder $q) => $q->whereNull('released_at')->orWhere('released_at', '>', now()->subMonths(self::BLOCK_MONTHS)))
            ->exists();
    }

    /**
     * Prende il nome per un sito dell'associazione. Il nome dell'associazione stessa è ammesso (a un solo sito); ogni altro
     * dev'essere libero per tutto il jolly.
     *
     * @throws SiteError
     */
    public function reserve(string $name, string $orgId, string $siteId): void
    {
        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $name) !== 1 || strlen($name) < 3) {
            throw new SiteError('Il nome dell\'indirizzo può avere da 3 a 63 lettere minuscole, numeri e trattini, e non può cominciare o finire con un trattino.');
        }
        $table = $this->central()->table('core.site_names');
        // Un vecchio nome bloccato da più di 12 mesi si può riprendere.
        $table->clone()->where('name', $name)->where('released_at', '<=', now()->subMonths(self::BLOCK_MONTHS))->delete();

        if ($name !== $this->directory->slug($orgId) && $this->directory->slugTaken($name)) {
            throw new SiteError('Questo nome non è disponibile.');
        }
        try {
            $table->clone()->insert(['name' => $name, 'org_id' => $orgId, 'site_id' => $siteId]);
        } catch (UniqueConstraintViolationException) {
            throw new SiteError('Questo nome non è disponibile.');
        }
    }

    /** Il vecchio nome dopo un cambio si libera subito. */
    public function free(string $name, string $siteId): void
    {
        $this->central()->table('core.site_names')->where('name', $name)->where('site_id', $siteId)->delete();
    }

    /** Un sito cancellato: il nome resta bloccato 12 mesi. */
    public function release(string $name, string $siteId): void
    {
        $this->central()->table('core.site_names')->where('name', $name)->where('site_id', $siteId)->update(['released_at' => now()]);
    }

    private function central(): ConnectionInterface
    {
        return $this->db->connection('pgsql');
    }
}
