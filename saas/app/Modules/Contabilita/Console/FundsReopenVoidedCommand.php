<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Regola dei fondi del plugin (1A, casi di prima): riapre una volta sola i fondi chiusi con un rimborso annullato e il
 * saldo di nuovo positivo, con la voce di registro «fund.reopened_payout_voided_past». Si può rilanciare: un'associazione
 * già fatta si salta, e comunque tocca solo i fondi chiusi con saldo positivo.
 */
#[AsCommand(name: 'saas:funds:reopen-voided')]
final class FundsReopenVoidedCommand extends Command
{
    public const DONE_KEY = 'contabilita.funds_voided_reopened';

    protected $signature = 'saas:funds:reopen-voided {org? : Identificativo dell\'associazione (vuoto = tutte)}';

    protected $description = 'Riapre una volta sola i fondi chiusi con un rimborso annullato (regola dei fondi)';

    public function handle(OrgContext $context, DatabaseManager $db, OrgBatch $pace): int
    {
        $org = $this->argument('org');
        $ids = is_string($org)
            ? [$org]
            : $db->connection('pgsql')->table('core.orgs')->where('status', 'active')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();

        $failed = 0;
        foreach ($pace->paced($ids) as $id) {
            if (! is_string($id)) {
                continue;
            }
            try {
                $n = $context->run($id, static function (): ?int {
                    $settings = app(OrgSettings::class);
                    // Con la regola spenta non si segna niente: si farà quando la regola si accende.
                    if ($settings->get(self::DONE_KEY) !== null || ! app(FundService::class)->rule()) {
                        return null;
                    }
                    $n = app(FundService::class)->reopenVoidedPayouts(true);
                    $settings->set(self::DONE_KEY, now()->toDateString());

                    return $n;
                });
                if ($n !== null && $n > 0) {
                    $this->line("{$id}: {$n} fondi riaperti");
                }
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$id}: {$e->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
