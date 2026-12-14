<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/** Quanti dati ha l'associazione corrente per fondi, rimborsi ai volontari, allegati, spese ai fondi e preventivi (vedi FeatureData). */
final readonly class AccountingFeatureData implements FeatureData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function counts(): array
    {
        $c = $this->db->connection($this->context->require()->connection);

        return [
            Feature::Funds->value => $c->table('app.funds')->count(),
            Feature::VolunteerRefunds->value => $c->table('app.volunteer_refunds')->count(),
            Feature::LedgerAttachments->value => $c->table('app.transaction_attachments')->whereNull('removed_at')->count(),
            Feature::FundWatch->value => $c->table('app.expense_funds')->whereNull('undone_at')->count(),
            Feature::Budget->value => $c->table('app.budgets')->count(),
            Feature::FivePerMille->value => $c->table('app.five_per_mille')->count(),
            Feature::ProvisionalStatement->value => $c->table('app.balance_snapshots')->count(),
            Feature::VatRegisters->value => $c->table('app.vat_settlements')->count(),
            Feature::L398->value => $c->table('app.l398_categories')->count() + $c->table('app.l398_years')->count(),
            Feature::Transparency->value => $c->table('app.transparency_categories')->count() + $c->table('app.transparency_years')->count(),
            Feature::DoubleEntry->value => $c->table('app.gl_subaccounts')->count() + $c->table('app.gl_category_accounts')->count() + $c->table('app.gl_entries')->count() + $c->table('app.gl_assets')->count() + $c->table('app.gl_start_lines')->count() + $c->table('app.gl_year_snapshots')->count(),
        ];
    }
}
