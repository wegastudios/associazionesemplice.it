<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Demo;

use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\AudienceGroup;
use Illuminate\Database\DatabaseManager;

/**
 * Due avvisi di servizio «già mandati» per la demo, sui soci finti. Con la funzione spenta non scrive nulla. Non mette
 * in coda e non manda nessuna email, non salva chiavi di fornitori e non tocca interruttori.
 */
final readonly class DemoBroadcasts implements DemoSeeder
{
    /** Giorni fa, gruppo, oggetto, testo. */
    private const NOTICES = [
        [20, AudienceGroup::Active, 'Assemblea dei soci', "Ciao,\nl'assemblea dei soci si tiene il mese prossimo in sede. Trovi l'ordine del giorno in segreteria.\nA presto!"],
        [6, AudienceGroup::Active, 'Orari della segreteria', "Ciao,\nda questa settimana la segreteria riceve il martedì e il giovedì dalle 17 alle 19.\nA presto!"],
    ];

    public function __construct(
        private AddOns $addOns,
        private BroadcastService $broadcasts,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function order(): int
    {
        return 90; // dopo i soci
    }

    public function seed(string $orgId): void
    {
        if (! $this->addOns->enabled(Feature::Communications, $orgId) || Broadcast::query()->exists()) {
            return;
        }
        $connection = $this->db->connection($this->context->require()->connection);
        foreach (self::NOTICES as [$daysAgo, $group, $subject, $body]) {
            $r = $this->broadcasts->recipients($group->value);
            if ($r['people'] === []) {
                continue;
            }
            $at = now()->subDays($daysAgo);
            $broadcast = Broadcast::query()->forceCreate([
                'subject' => $subject, 'body' => $body, 'audience' => $group->value, 'status' => 'done',
                'total' => count($r['people']), 'sent' => count($r['people']), 'no_email' => $r['no_email'],
                'created_at' => $at, 'finished_at' => $at,
            ]);
            foreach (array_chunk($r['people'], 500) as $chunk) {
                $connection->table('app.broadcast_recipients')->insert(array_map(
                    static fn (array $p): array => ['org_id' => $orgId, 'broadcast_id' => $broadcast->id, 'person_id' => $p['id'], 'status' => 'sent', 'sent_at' => $at],
                    $chunk,
                ));
            }
        }
    }
}
