<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Contabilita\Contracts\FiscalYearClosed;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\YearCloseConfirm;
use App\Modules\Contabilita\Contracts\YearCloseNote;
use App\Modules\Contabilita\Rules\FundWatchRules;

/**
 * Chiusura dell'anno con rimborsi non documentati (dal plugin, FundReconciliation::blockers/confirm e FiscalYears::close,
 * passo E9c), secondo l'impostazione `watch_close_mode`: 3 si ferma con l'elenco, 2 chiede la conferma, 1 solo un avviso,
 * 0 nessun controllo. Le discrepanze approvate non contano.
 */
final readonly class FundWatchYearClose implements YearCloseConfirm, YearCloseNote
{
    public function __construct(private FundReconciliation $reconciliation) {}

    public function notes(int $year, string $startsOn, string $endsOn): array
    {
        $warn = $this->reconciliation->warning($year);

        return $warn === null ? [] : [$warn];
    }

    public function blockers(int $year): array
    {
        $why = $this->reconciliation->blocker($year);

        return $why === null ? [] : [$why];
    }

    public function confirmations(int $year): array
    {
        return $this->reconciliation->confirmations($year);
    }

    public function confirmLabel(): string
    {
        return 'Chiudo anche se qualcuno ha rimborsi non documentati.';
    }

    /** Alla chiusura: «blocca» la ferma; «chiedi conferma» la ferma senza la spunta. */
    public function take(FiscalYearClosed $event): void
    {
        $mode = $this->reconciliation->mode();
        if ($mode === FundWatchRules::MODE_BLOCK) {
            $why = $this->reconciliation->blocker($event->year);
            if ($why !== null) {
                throw new LedgerError($why);
            }
        }
        if ($mode === FundWatchRules::MODE_CONFIRM && ! $event->confirmed) {
            $items = $this->reconciliation->confirmations($event->year);
            if ($items !== []) {
                throw new LedgerError('L\'anno fiscale '.$event->year.' si chiude solo con la tua conferma: '.implode('; ', $items).'. Spunta la conferma accanto a «Emetti il rendiconto definitivo» se vuoi chiuderlo comunque.');
            }
        }
    }
}
