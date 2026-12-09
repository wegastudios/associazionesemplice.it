<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Contabilita\Fiscal\AccountingViews;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Controllo di sola lettura dopo l'accensione di competenza e fondi (9/12/2026), lanciato a mano dalle azioni ops. Per ogni
 * associazione e anno fiscale aperto: il raccordo cassa/competenza torna con l'avanzo del rendiconto, i fondi sotto zero o
 * chiusi con un saldo, le voci di registro della regola dei fondi e della sospensione. Le righe per associazione hanno
 * importi e vanno solo nel file riservato; le righe «RIEPILOGO:» hanno solo conteggi e possono andare nel log pubblico.
 * Non scrive niente.
 */
#[AsCommand(name: 'saas:fiscal:check')]
final class FiscalCheckCommand extends Command
{
    protected $signature = 'saas:fiscal:check {org? : Identificativo dell\'associazione (vuoto = tutte)} {--since= : Voci di registro da questo giorno (AAAA-MM-GG)}';

    protected $description = 'Controllo di sola lettura di competenza, raccordo e fondi (riepilogo senza importi)';

    public function handle(OrgContext $context, DatabaseManager $db, OrgBatch $pace): int
    {
        $org = $this->argument('org');
        $since = $this->option('since');
        $since = is_string($since) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) === 1 ? $since : null;
        $ids = is_string($org)
            ? [$org]
            : $db->connection('pgsql')->table('core.orgs')->where('status', 'active')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();

        $sum = ['orgs' => 0, 'years' => 0, 'mismatch' => 0, 'below' => 0, 'closed' => 0, 'reopen' => 0, 'suspended' => 0, 'errors' => 0];
        foreach ($pace->paced($ids) as $id) {
            if (! is_string($id)) {
                continue;
            }
            try {
                $r = $context->run($id, fn (): array => $this->check($id, $since));
                $sum['orgs']++;
                foreach (['years', 'mismatch', 'below', 'closed', 'reopen', 'suspended'] as $k) {
                    $sum[$k] += $r[$k];
                }
            } catch (Throwable $e) {
                $sum['errors']++;
                report($e);
                $this->line("{$id}: errore ".$e::class);
            }
        }

        $this->line("RIEPILOGO: enti controllati {$sum['orgs']}; anni aperti {$sum['years']}; raccordo che non torna {$sum['mismatch']}; errori {$sum['errors']}");
        $this->line("RIEPILOGO: fondi sotto zero {$sum['below']}; fondi chiusi con saldo diverso da zero {$sum['closed']}");
        $this->line("RIEPILOGO: registro".($since === null ? '' : " dal {$since}").": fund.reopen {$sum['reopen']}, person.suspended_auto {$sum['suspended']}");

        return $sum['errors'] === 0 && $sum['mismatch'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{years: int, mismatch: int, below: int, closed: int, reopen: int, suspended: int} */
    private function check(string $id, ?string $since): array
    {
        $c = app(DatabaseManager::class)->connection(app(OrgContext::class)->require()->connection);
        $out = ['years' => 0, 'mismatch' => 0, 'below' => 0, 'closed' => 0, 'reopen' => 0, 'suspended' => 0];
        $views = app(AccountingViews::class);
        $statements = app(StatementService::class);
        foreach ($c->table('app.fiscal_years')->where('status', 'open')->orderBy('year')->pluck('year') as $year) {
            if (! is_numeric($year)) {
                continue;
            }
            $year = (int) $year;
            $out['years']++;
            $shown = $statements->forYear($year, false)['totals']['result'];
            $line = "{$id} {$year}: avanzo per competenza {$shown}";
            if ($views->enabled()) {
                $r = $views->reconciliation($year);
                $lines = array_sum(array_column($r['lines'], 'cents'));
                $ok = $r['cash'] + $lines === $r['accrual'] && $r['accrual'] === $shown;
                $line .= "; cassa {$r['cash']}; raccordo {$lines}; competenza {$r['accrual']}".($ok ? '' : ' NON TORNA');
                $out['mismatch'] += $ok ? 0 : 1;
            }
            $this->line($line);
        }

        $funds = app(FundService::class);
        if ($funds->enabled()) {
            foreach ($funds->all(true) as $f) {
                $out['below'] += $f['cents'] < 0 ? 1 : 0;
                $out['closed'] += $f['closed_at'] !== null && $f['cents'] !== 0 ? 1 : 0;
            }
            $this->line("{$id}: fondi aperti {$funds->total()}; vincolati oggi {$funds->boundAt(now()->toDateString())}; sotto zero {$out['below']}; chiusi con saldo {$out['closed']}");
        }

        $log = static function (string $like) use ($c, $since): int {
            $q = $c->table('audit.log')->where('action', 'like', $like);
            if ($since !== null) {
                $q->where('occurred_at', '>=', $since);
            }

            return $q->count();
        };
        $out['reopen'] = $log('fund.reopen%');
        $out['suspended'] = $log('person.suspended_auto');

        return $out;
    }
}
