<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// Controllo di sola lettura dopo l'accensione (9/12/2026): riepilogo senza importi, nessuna scrittura. Dati inventati.

it('il raccordo torna, il riepilogo non ha importi e il comando non scrive niente', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    config(['saas.funds.enabled' => true, 'saas.fund_rule.enabled' => true, 'saas.accounting_views.enabled' => true]);
    $org = $this->createOrg('Circolo Controllo');
    $writes = $this->orgContext()->run($org->id, function (): int {
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        $tx = app(Ledger::class)->recordIncome(new Income('2026-03-10', $cash, [new IncomeLine($donation, 5000)], null, null, false))['transactions'][0];
        $funds = app(FundService::class);
        $funds->shareToFund($funds->create('Rimborso — Gita', null, null, 0, null), 1000, '2026-03-10', $tx, 'Parte del pagamento');

        return DB::table('audit.log')->count() + DB::table('app.fund_entries')->count() + DB::table('app.transactions')->count();
    });

    expect(Artisan::call('saas:fiscal:check', ['org' => $org->id, '--since' => '2026-03-01']))->toBe(0);
    $out = Artisan::output();
    $summary = array_values(array_filter(explode("\n", $out), static fn (string $l): bool => str_starts_with($l, 'RIEPILOGO:')));

    expect($out)->toContain('raccordo -1000')->not->toContain('NON TORNA')
        ->and($summary)->toHaveCount(3)
        ->and($summary[0])->toContain('enti controllati 1')->toContain('raccordo che non torna 0')->toContain('errori 0')
        ->and($summary[1])->toContain('fondi sotto zero 0')
        ->and($summary[2])->toContain('fund.reopen 0')
        ->and(implode("\n", $summary))->not->toContain('5000')->not->toContain('1000')->not->toContain($org->id);

    $after = $this->orgContext()->run($org->id, static fn (): int => DB::table('audit.log')->count() + DB::table('app.fund_entries')->count() + DB::table('app.transactions')->count());
    expect($after)->toBe($writes);
});
