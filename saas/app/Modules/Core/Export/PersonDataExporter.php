<?php

declare(strict_types=1);

namespace App\Modules\Core\Export;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\PersonDataExport;
use App\Modules\Core\Contracts\PersonDataFile;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;

/** Raccoglie le parti dei moduli nel fascicolo JSON di una persona (vedi PersonDataExport). */
final readonly class PersonDataExporter implements PersonDataFile
{
    public function __construct(
        private Container $container,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    /** @return array<string, mixed> */
    public function export(string $personId): array
    {
        $name = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->value('name');
        $out = ['generato_il' => now('Europe/Rome')->format('Y-m-d H:i'), 'associazione' => is_string($name) ? $name : ''];
        foreach ($this->container->tagged(PersonDataExport::TAG) as $part) {
            if ($part instanceof PersonDataExport) {
                $out += $part->sections($personId);
            }
        }

        return $out;
    }
}
