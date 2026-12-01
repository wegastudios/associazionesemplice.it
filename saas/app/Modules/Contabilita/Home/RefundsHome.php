<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Home;

use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/**
 * Bacheca: richieste di rimborso dei volontari da approvare e rimborsi approvati da pagare (dal plugin,
 * RefundsPage::alert), per chi può emettere rimborsi e con l'interruttore acceso.
 */
final readonly class RefundsHome implements HomeWidget
{
    public function __construct(private VolunteerRefundService $refunds) {}

    public function items(Operator $operator): array
    {
        if (! $this->refunds->enabled() || ! $operator->can(Ability::IssueRefunds)) {
            return [];
        }
        $n = $this->refunds->counts();
        $requested = $n[RefundRules::REQUESTED] ?? 0;
        $approved = $n[RefundRules::APPROVED] ?? 0;
        if ($requested + $approved === 0) {
            return [];
        }

        return [HomeItem::todo('Rimborsi ai volontari: '.$requested.' da approvare e '.$approved.' da pagare.', '/gestionale/rimborsi', 'info', 'Apri i rimborsi', 40)];
    }
}
