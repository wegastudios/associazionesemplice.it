<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Contabilita\Contracts\FiscalYearClosed;
use App\Modules\Contabilita\Contracts\FiscalYearReopened;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\YearCloseNote;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Importi a favore e chiusura dell'anno fiscale (C6): un avviso informativo prima della chiusura (non la blocca, la
 * chiusura non li tocca) e, alla chiusura, la fotografia degli importi ancora aperti (Q13), con versioni come il libro soci.
 */
final readonly class LessonCreditYear implements YearCloseNote
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
    ) {}

    public function notes(int $year, string $startsOn, string $endsOn): array
    {
        if (! $this->features->enabled(Feature::LessonsBilling)) {
            return [];
        }
        $open = app(LessonCreditService::class)->openUntil($endsOn);
        if ($open === []) {
            return [];
        }
        $n = count($open);
        $sum = array_sum(array_column($open, 'cents'));

        return [($n === 1 ? '1 importo a favore dei corsi a lezioni ('.Money::format($sum).') è ancora aperto' : $n.' importi a favore dei corsi a lezioni ('.Money::format($sum).') sono ancora aperti')
            .': quelli dei soci valgono fino alla fine del primo mese del nuovo anno fiscale, quelli di chi non è socio scadono con l\'ultimo giorno di questo anno. Scaduti, si chiudono dall\'elenco delle attività. La chiusura dell\'anno non li tocca: l\'elenco degli importi aperti entra nella fotografia dell\'anno.'];
    }

    public function blockers(int $year): array
    {
        return []; // gli importi a favore aperti non fermano la chiusura (Q13)
    }

    /** Alla chiusura: fotografa gli importi aperti delle lezioni fino all'ultimo giorno dell'anno (nuova versione). */
    public function take(FiscalYearClosed $event): void
    {
        if (! $this->connection()->table('app.lesson_credits')->exists()) {
            return;
        }
        $rows = app(LessonCreditService::class)->openUntil($event->endsOn);
        $max = $this->connection()->table('app.lesson_credit_snapshots')->where('fiscal_year', $event->year)->max('version');
        $this->connection()->table('app.lesson_credit_snapshots')->insert([
            'org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'fiscal_year' => $event->year,
            'version' => 1 + (is_numeric($max) ? (int) $max : 0), 'rows' => json_encode($rows, JSON_THROW_ON_ERROR),
        ]);
    }

    /** Alla riapertura: la fotografia vigente resta, come versione superata. */
    public function supersede(FiscalYearReopened $event): void
    {
        $this->connection()->table('app.lesson_credit_snapshots')->where('fiscal_year', $event->year)->whereNull('superseded_at')->update(['superseded_at' => now()]);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
