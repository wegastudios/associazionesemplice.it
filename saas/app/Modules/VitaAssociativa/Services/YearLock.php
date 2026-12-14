<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * L'anno fiscale chiuso è chiuso, assemblee e verbali compresi (docs/ANNUALITA_CHIUSE.md): una riunione o una
 * votazione con la data in un esercizio chiuso non si crea, non si modifica, non si cancella. Come per le lezioni
 * di Attività si legge lo stato dell'esercizio da app.fiscal_years.
 */
final readonly class YearLock
{
    public function __construct(private OrgContext $context, private DatabaseManager $db) {}

    /** @throws InvalidArgumentException */
    public function assertOpen(string $date): void
    {
        $year = $this->connection()->table('app.fiscal_years')->where('status', 'closed')
            ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->value('year');
        if (is_numeric($year)) {
            throw new InvalidArgumentException('L\'anno fiscale '.$year.' è chiuso: ciò che porta una data di quel periodo non si cambia più. Per correggerlo riapri l\'anno dal Rendiconto.');
        }
    }

    public function isClosed(string $date): bool
    {
        return $this->connection()->table('app.fiscal_years')->where('status', 'closed')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists();
    }

    /** L'anno fiscale che contiene la data; senza esercizio registrato, l'anno solare. */
    public function yearOf(string $date): int
    {
        $year = $this->connection()->table('app.fiscal_years')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->value('year');

        return is_numeric($year) ? (int) $year : (int) substr($date, 0, 4);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
