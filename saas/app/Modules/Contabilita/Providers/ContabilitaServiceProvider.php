<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Providers;

use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Contabilita\Advanced\DoubleEntryAddOnData;
use App\Modules\Contabilita\Advanced\DoubleEntryDataExport;
use App\Modules\Contabilita\Advanced\DoubleEntrySnapshots;
use App\Modules\Contabilita\Advanced\MemberReceivables;
use App\Modules\Contabilita\Advanced\MissionReportAddOnData;
use App\Modules\Contabilita\Advanced\MissionReportDataExport;
use App\Modules\Contabilita\Archive\ArchivedReceipts;
use App\Modules\Contabilita\Archive\ReceiptYearArchive;
use App\Modules\Contabilita\Budget\BudgetAddOnData;
use App\Modules\Contabilita\CloudCopy\LedgerAttachmentsCopy;
use App\Modules\Contabilita\CloudCopy\ReceiptFilesCopy;
use App\Modules\Contabilita\CloudCopy\VolunteerRefundsCopy;
use App\Modules\Contabilita\CloudCopy\YearArchivesCopy;
use App\Modules\Contabilita\Console\FiscalCheckCommand;
use App\Modules\Contabilita\Console\FixReceiptsCommand;
use App\Modules\Contabilita\Console\FundsReopenVoidedCommand;
use App\Modules\Contabilita\Console\FundWatchYearEndMailCommand;
use App\Modules\Contabilita\Console\ProvisionalSnapshotsCommand;
use App\Modules\Contabilita\Console\VerifyArchivesCommand;
use App\Modules\Contabilita\Console\VerifyBalancesCommand;
use App\Modules\Contabilita\Console\VerifyReceiptsCommand;
use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\AttachmentsAdded;
use App\Modules\Contabilita\Contracts\BalanceCheck;
use App\Modules\Contabilita\Contracts\FiscalYearClosed;
use App\Modules\Contabilita\Contracts\FiscalYearReopened;
use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\MemberReceipts;
use App\Modules\Contabilita\Contracts\PublicContributions;
use App\Modules\Contabilita\Contracts\ReceiptIssued;
use App\Modules\Contabilita\Contracts\TransactionVoided;
use App\Modules\Contabilita\Contracts\VolunteerRefunds;
use App\Modules\Contabilita\Contracts\YearCloseConfirm;
use App\Modules\Contabilita\Contracts\YearCloseNote;
use App\Modules\Contabilita\Demo\DemoFiscalYear;
use App\Modules\Contabilita\Demo\DemoLedger;
use App\Modules\Contabilita\Demo\DemoVolunteerRefunds;
use App\Modules\Contabilita\Export\BudgetDataExport;
use App\Modules\Contabilita\Export\ContabilitaDataExport;
use App\Modules\Contabilita\Export\ContabilitaPersonData;
use App\Modules\Contabilita\Export\ContabilitaReadableExport;
use App\Modules\Contabilita\Export\FivePerMilleDataExport;
use App\Modules\Contabilita\Export\L398DataExport;
use App\Modules\Contabilita\Export\ProvisionalDataExport;
use App\Modules\Contabilita\Export\RefundsDataExport;
use App\Modules\Contabilita\Export\VatDataExport;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Fiscal\FivePerMilleAddOnData;
use App\Modules\Contabilita\Fiscal\FivePerMilleHome;
use App\Modules\Contabilita\Fiscal\L398AddOnData;
use App\Modules\Contabilita\Fiscal\L398Home;
use App\Modules\Contabilita\Fiscal\ProvisionalAddOnData;
use App\Modules\Contabilita\Fiscal\ProvisionalHome;
use App\Modules\Contabilita\Fiscal\ReverseChargeYearClose;
use App\Modules\Contabilita\Fiscal\TransparencyAddOnData;
use App\Modules\Contabilita\Fiscal\TransparencyDataExport;
use App\Modules\Contabilita\Fiscal\TransparencyHome;
use App\Modules\Contabilita\Fiscal\TransparencyService;
use App\Modules\Contabilita\Fiscal\VatAddOnData;
use App\Modules\Contabilita\Fiscal\VatHome;
use App\Modules\Contabilita\Home\AccountingHome;
use App\Modules\Contabilita\Home\RefundsHome;
use App\Modules\Contabilita\Http\Middleware\FlashOverdraft;
use App\Modules\Contabilita\Ledger\AccountingFeatureData;
use App\Modules\Contabilita\Ledger\BalanceVerifier;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\FundYearClose;
use App\Modules\Contabilita\Ledger\LedgerService;
use App\Modules\Contabilita\Ledger\OverdraftNotices;
use App\Modules\Contabilita\Ledger\StatementSnapshots;
use App\Modules\Contabilita\Listeners\FixReceiptFile;
use App\Modules\Contabilita\Listeners\SeedAccounting;
use App\Modules\Contabilita\Menu\FiscalMenu;
use App\Modules\Contabilita\Menu\TreasuryMenu;
use App\Modules\Contabilita\Metrics\AccountingMetricSource;
use App\Modules\Contabilita\Payments\DonationDues;
use App\Modules\Contabilita\Payments\ProcessingFeeDues;
use App\Modules\Contabilita\Receipts\AnnualStatementService;
use App\Modules\Contabilita\Receipts\MemberReceiptsService;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Retention\FiscalYearDates;
use App\Modules\Contabilita\Retention\LedgerAttachmentsRetention;
use App\Modules\Contabilita\Retention\ReceiptFilesRetention;
use App\Modules\Contabilita\Retention\VolunteerRefundsRetention;
use App\Modules\Contabilita\Retention\YearArchivesRetention;
use App\Modules\Contabilita\Setup\AccountsStep;
use App\Modules\Contabilita\Setup\EntityStep;
use App\Modules\Contabilita\Setup\FiscalYearStep;
use App\Modules\Contabilita\Watch\ExpenseFundService;
use App\Modules\Contabilita\Watch\FundWatchHome;
use App\Modules\Contabilita\Watch\FundWatchYearClose;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\CopyableDocuments;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\FiscalRuleSet;
use App\Modules\Core\Contracts\FiscalYearCalendar;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\OrgCreated;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Core\Contracts\PersonDataExport;
use App\Modules\Core\Contracts\ReadableExport;
use App\Modules\Core\Contracts\SetupStep;
use App\Modules\Core\Contracts\YearArchives;
use App\Modules\Soci\Contracts\MemberSuspended;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ContabilitaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([AccountingHome::class, RefundsHome::class, FundWatchHome::class, FivePerMilleHome::class, ProvisionalHome::class, VatHome::class, L398Home::class, TransparencyHome::class], HomeWidget::TAG);
        $this->app->tag([FundYearClose::class, FundWatchYearClose::class, ReverseChargeYearClose::class], YearCloseNote::TAG);
        $this->app->tag([FundWatchYearClose::class], YearCloseConfirm::CONFIRM_TAG);
        $this->app->tag([DonationDues::class], PayableDues::TAG);
        $this->app->tag([ProcessingFeeDues::class], PayableDues::TAG);
        $this->app->tag([ContabilitaPersonData::class], PersonDataExport::TAG);
        $this->app->tag([ContabilitaDataExport::class, RefundsDataExport::class, BudgetDataExport::class, FivePerMilleDataExport::class, ProvisionalDataExport::class, VatDataExport::class, L398DataExport::class, TransparencyDataExport::class, DoubleEntryDataExport::class, MissionReportDataExport::class], DataExport::TAG);
        $this->app->tag([BudgetAddOnData::class, FivePerMilleAddOnData::class, ProvisionalAddOnData::class, VatAddOnData::class, L398AddOnData::class, TransparencyAddOnData::class, DoubleEntryAddOnData::class, MissionReportAddOnData::class], AddOnData::TAG);
        $this->app->tag([TreasuryMenu::class, FiscalMenu::class], MenuSection::TAG);
        $this->app->tag([ContabilitaFiscalRules::class], FiscalRuleSet::TAG);
        $this->app->tag([AccountingMetricSource::class], MetricSource::TAG);
        $this->app->tag([AccountingFeatureData::class], FeatureData::TAG);
        $this->app->tag([ContabilitaReadableExport::class], ReadableExport::TAG);
        $this->app->tag([DemoFiscalYear::class, DemoLedger::class, DemoVolunteerRefunds::class], DemoSeeder::TAG);
        $this->app->tag([FiscalYearStep::class, EntityStep::class, AccountsStep::class], SetupStep::TAG);
        $this->app->bind(Ledger::class, LedgerService::class);
        $this->app->bind(Funds::class, FundService::class);
        $this->app->bind(VolunteerRefunds::class, VolunteerRefundService::class);
        $this->app->bind(PublicContributions::class, TransparencyService::class);
        $this->app->scoped(ArchivedReceipts::class);
        $this->app->scoped(OverdraftNotices::class);
        $this->app->bind(YearArchives::class, ReceiptYearArchive::class);
        // Documenti a fine conservazione (9/12/2026): gli anni fiscali per le scadenze e i file che scadono.
        $this->app->bind(FiscalYearCalendar::class, FiscalYearDates::class);
        $this->app->tag([LedgerAttachmentsRetention::class, VolunteerRefundsRetention::class, ReceiptFilesRetention::class, YearArchivesRetention::class], DocumentRetention::TAG);
        // Copia nel cloud dell'associazione (docs/COPIA_CLOUD.md), spenta di partenza.
        $this->app->tag([LedgerAttachmentsCopy::class, VolunteerRefundsCopy::class, ReceiptFilesCopy::class, YearArchivesCopy::class], CopyableDocuments::TAG);
        $this->app->bind(MemberReceipts::class, MemberReceiptsService::class);
        $this->app->bind(AnnualStatements::class, AnnualStatementService::class);
        $this->app->bind(BalanceCheck::class, BalanceVerifier::class);
    }

    public function boot(): void
    {
        // Conto sotto zero dopo un'uscita: solo un avviso dopo il salvataggio (titolare, 1/12/2026), da qualunque modulo.
        // Dal kernel, non dal router: il kernel riscrive i gruppi del router quando lo si crea (nei test, dopo l'avvio).
        $kernel = $this->app->make(HttpKernel::class);
        if ($kernel instanceof FoundationKernel) {
            $kernel->appendMiddlewareToGroup('web', FlashOverdraft::class);
        }
        Event::listen(OrgCreated::class, SeedAccounting::class);
        Event::listen(ReceiptIssued::class, FixReceiptFile::class);
        // Fondi (E4): prima il blocco con fondi da rimborsare, poi la fotografia; il rendiconto li conta già.
        Event::listen(FiscalYearClosed::class, [FundYearClose::class, 'take']);
        Event::listen(FiscalYearReopened::class, [FundYearClose::class, 'supersede']);
        Event::listen(FiscalYearClosed::class, [StatementSnapshots::class, 'take']);
        Event::listen(FiscalYearReopened::class, [StatementSnapshots::class, 'supersede']);
        // Partita doppia (Contabilità avanzata): l'anno chiuso si fotografa, quello riaperto si ricalcola.
        Event::listen(FiscalYearClosed::class, [DoubleEntrySnapshots::class, 'take']);
        Event::listen(FiscalYearReopened::class, [DoubleEntrySnapshots::class, 'supersede']);
        // Rimborsi ai volontari (E8a): stornato il movimento del pagamento, il rimborso torna da pagare.
        Event::listen(TransactionVoided::class, [VolunteerRefundService::class, 'onVoided']);
        // Regola dei fondi del plugin (1A): annullato il pagamento di un rimborso, il fondo si riapre.
        Event::listen(TransactionVoided::class, [FundService::class, 'onVoided']);
        // Socio sospeso da solo: il credito della quota non pagata si chiude come perdita (passo F, 4/12/2026).
        Event::listen(MemberSuspended::class, [MemberReceivables::class, 'onSuspended']);
        // Spese ai fondi (E9b-E9c): documenti arrivati, attribuzione automatica; alla chiusura, rimborsi non documentati.
        Event::listen(AttachmentsAdded::class, [ExpenseFundService::class, 'onAttachments']);
        Event::listen(FiscalYearClosed::class, [FundWatchYearClose::class, 'take']);
        // Persona eliminata: il suo nome esce dal nome dei fondi a lei intestati.
        Event::listen(PersonDeleted::class, [FundService::class, 'onPersonDeleted']);
        if ($this->app->runningInConsole()) {
            $this->commands([FixReceiptsCommand::class, VerifyArchivesCommand::class, VerifyReceiptsCommand::class, VerifyBalancesCommand::class, FundWatchYearEndMailCommand::class, ProvisionalSnapshotsCommand::class, FundsReopenVoidedCommand::class, FiscalCheckCommand::class]);
            // Le ricevute emesse prima delle ricevute definitive si fissano a lotti, un lotto per associazione a ogni giro.
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('saas:receipts:fix')->hourlyAt(23)->withoutOverlapping(50);
                // Promemoria delle verifiche di fine anno dei fondi (spento di partenza in ogni associazione).
                $schedule->command('saas:fund-watch:yearend-mail')->dailyAt('10:53')->withoutOverlapping(30);
                // Situazione di fine mese del rendiconto provvisorio (solo dove l'add-on è acceso).
                $schedule->command('saas:provisional:snapshots')->dailyAt('04:47')->withoutOverlapping(30);
                // Verifica dei PDF (un blocco per associazione), dei saldi e, la domenica, degli archivi: dentro
                // `saas:night` (Core), uno dopo l'altro.
            });
        }
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
