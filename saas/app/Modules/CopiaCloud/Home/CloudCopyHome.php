<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Home;

use App\Modules\CopiaCloud\Models\CloudConnection;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Home: la copia nel cloud è ferma perché il permesso è scaduto o lo spazio è finito. */
final readonly class CloudCopyHome implements HomeWidget
{
    public function __construct(private AddOns $addOns) {}

    public function items(Operator $operator): array
    {
        if (! $operator->can(Ability::ManageSettings) || ! $this->addOns->enabled(Feature::CloudCopy, $operator->orgId)) {
            return [];
        }

        return match (CloudConnection::query()->first()?->state) {
            CloudConnection::RECONNECT => [HomeItem::todo('Copia nel cloud ferma: ricollega l\'account', '/gestionale/copia-nel-cloud', 'warn', 'Il permesso è scaduto o è stato tolto', 45)],
            CloudConnection::FULL => [HomeItem::todo('Copia nel cloud ferma: spazio finito', '/gestionale/copia-nel-cloud', 'warn', 'Libera spazio nel tuo account: riproviamo una volta al giorno', 45)],
            default => [],
        };
    }
}
