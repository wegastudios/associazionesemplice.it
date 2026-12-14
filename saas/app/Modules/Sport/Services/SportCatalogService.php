<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use App\Modules\Attivita\Contracts\SportList;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Sport\Rules\SportCatalog;

/**
 * L'elenco degli sport dell'associazione corrente: finché non lo modifica è quello di base del CONI; poi è il suo
 * (salvato come testo, uno per riga, nell'impostazione «sport.disciplines»).
 */
final readonly class SportCatalogService implements SportList
{
    private const KEY = 'sport.disciplines';

    public function __construct(private OrgSettings $settings) {}

    /** @return list<string> */
    public function sports(): array
    {
        $saved = $this->settings->get(self::KEY);

        return is_string($saved) ? SportCatalog::normalize(SportCatalog::parse($saved)) : SportCatalog::defaults();
    }

    /** L'associazione non ha modificato l'elenco? */
    public function isDefault(): bool
    {
        return ! is_string($this->settings->get(self::KEY));
    }

    /** Aggiunge sport (uno per riga). Restituisce quanti sono nuovi. */
    public function add(string $text): int
    {
        $before = $this->sports();
        $after = SportCatalog::add($before, $text);
        $this->save($after);

        return max(0, count($after) - count($before));
    }

    public function remove(string $sport): void
    {
        $this->save(SportCatalog::remove($this->sports(), $sport));
    }

    /** Torna all'elenco di base. */
    public function reset(): void
    {
        $this->settings->set(self::KEY, null);
    }

    /** @param  list<string>  $list */
    private function save(array $list): void
    {
        $this->settings->set(self::KEY, implode("\n", $list));
    }
}
