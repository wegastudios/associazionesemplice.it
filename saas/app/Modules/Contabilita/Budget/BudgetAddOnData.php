<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Budget;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/**
 * I preventivi dell'associazione corrente, per il ritiro della Tesoreria (saas/docs/ADDON.md): 12 mesi dopo il ritiro si
 * cancellano, anche quelli degli anni fiscali chiusi (la guardia lo permette solo con app.addon_purge). La prima nota resta.
 */
final readonly class BudgetAddOnData implements AddOnData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function feature(): Feature
    {
        return Feature::Budget;
    }

    public function count(): int
    {
        return $this->db->connection($this->context->require()->connection)->table('app.budgets')->count();
    }

    public function purge(): int
    {
        $org = $this->context->require();
        $c = $this->db->connection($org->connection);

        return $c->transaction(static function () use ($c, $org): int {
            $c->select("SELECT set_config('app.addon_purge', ?, true)", [$org->id.':budget']);
            $lines = $c->table('app.budget_lines')->delete();

            return $lines + $c->table('app.budgets')->delete();
        });
    }
}
