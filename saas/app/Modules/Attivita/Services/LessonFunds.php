<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * La quota del referente e le lezioni annullate (dal plugin, CourseCredits + FundService, passo E5). Quando nasce l'importo a
 * favore di chi aveva pagato, dal fondo si riprende la quota di quella lezione: base = quota accantonata sul mese × prezzo
 * della lezione / dovuto del mese, mai oltre il saldo (un fondo già liquidato resta così: la differenza si segna). Se la
 * lezione torna, si recupera o si scala dal rinnovo, quanto ripreso si rimette nel fondo aperto dell'attività. Le note
 * cominciano sempre con «Annullo dell'accantonamento:» quando si riprende.
 */
final readonly class LessonFunds
{
    public const UNDO = 'Annullo dell\'accantonamento: ';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Funds $funds,
        private Ledger $ledger,
    ) {}

    /** Importo a favore appena nato per chi aveva pagato in euro: riprende la quota di quella lezione. */
    public function takeForCredit(string $creditId, string $activityId, string $personId, string $month, int $price): void
    {
        if (! $this->funds->enabled() || $price <= 0) {
            return;
        }
        $ids = [];
        foreach ($this->ledger->activityIncomes($activityId, $personId) as $m) {
            if (($m['month'] ?? substr($m['date'], 0, 7)) === $month) {
                $ids[] = $m['id'];
            }
        }
        $shares = $this->funds->sharesOf($ids);
        if ($shares === []) {
            return;
        }
        arsort($shares);
        $fund = (string) array_key_first($shares);
        $due = $this->connection()->table('app.course_month_dues')->where('activity_id', $activityId)->where('person_id', $personId)->where('month', $month)->value('due_cents');
        $due = max(1, is_numeric($due) ? (int) $due : 0);
        $base = intdiv(array_sum($shares) * $price, $due);
        if ($base <= 0) {
            return;
        }
        $taken = $this->funds->takeBack($fund, $base, $this->today(), self::UNDO.'lezione annullata');
        $this->connection()->table('app.lesson_credits')->where('id', $creditId)->update(['fund_id' => $fund, 'fund_base' => $base, 'fund_released' => $taken]);
    }

    /** Rimette nel fondo aperto dell'attività la parte $cents di quanto ripreso per la riga (lezione tornata, recupero, scalo). */
    public function putBack(string $creditId, string $activityId, int $cents, string $note): void
    {
        $row = $this->connection()->table('app.lesson_credits')->where('id', $creditId)->first(['fund_released']);
        $v = $row === null ? [] : get_object_vars($row);
        $released = is_numeric($v['fund_released'] ?? null) ? (int) $v['fund_released'] : 0;
        $cents = min($cents, $released);
        $open = $this->funds->openId($activityId);
        if ($cents <= 0 || $open === null) {
            return;
        }
        $this->funds->shareToFund($open, $cents, $this->today(), null, $note);
        $this->connection()->table('app.lesson_credits')->where('id', $creditId)->update(['fund_released' => $released - $cents]);
    }

    /** Il recupero tolto: la lezione esce di nuovo dal dovuto, si riprende la quota rimessa. */
    public function takeAgain(string $creditId): void
    {
        $row = $this->connection()->table('app.lesson_credits')->where('id', $creditId)->first(['fund_id', 'fund_base', 'fund_released']);
        $v = $row === null ? [] : get_object_vars($row);
        $fund = is_string($v['fund_id'] ?? null) ? $v['fund_id'] : null;
        $missing = (is_numeric($v['fund_base'] ?? null) ? (int) $v['fund_base'] : 0) - (is_numeric($v['fund_released'] ?? null) ? (int) $v['fund_released'] : 0);
        if ($fund === null || $missing <= 0) {
            return;
        }
        $taken = $this->funds->takeBack($fund, $missing, $this->today(), self::UNDO.'recupero tolto');
        $this->connection()->table('app.lesson_credits')->where('id', $creditId)->increment('fund_released', $taken);
    }

    /**
     * Riprende dai fondi la quota degli incassi restituiti (cancellazioni, passo E5): per ogni incasso la parte restituita
     * (1.0 = tutto). Gli incassi annullati non servono: la loro quota esce da sola dal saldo.
     *
     * @param  array<string, float>  $parts  incasso => parte
     */
    public function takeForIncomes(array $parts, string $note): void
    {
        if (! $this->funds->enabled()) {
            return;
        }
        foreach ($parts as $txId => $ratio) {
            foreach ($this->funds->sharesOf([(string) $txId]) as $fund => $cents) {
                $this->funds->takeBack($fund, (int) round($cents * $ratio), $this->today(), self::UNDO.$note);
            }
        }
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
