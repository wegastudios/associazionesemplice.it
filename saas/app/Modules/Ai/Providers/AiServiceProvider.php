<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

use App\Modules\Ai\Console\PurgeQuestionsCommand;
use App\Modules\Ai\Contracts\ImageGeneration;
use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Ai\Menu\AiMenu;
use App\Modules\Ai\Services\AiAddOnData;
use App\Modules\Ai\Services\ByokImage;
use App\Modules\Ai\Services\ByokText;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\MenuSection;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Livello AI condiviso (saas/docs/AI.md): fornitori, chiave dell'associazione cifrata, tetti mensili per scopo, domande
 * sui dati. Gli altri moduli lo usano solo dai contratti (TextGeneration, MetricSource). Oggi solo con la chiave propria.
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TextGeneration::class, ByokText::class);
        $this->app->scoped(ImageGeneration::class, ByokImage::class);
        $this->app->tag([AiMenu::class], MenuSection::TAG);
        $this->app->tag([AiAddOnData::class], AddOnData::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeQuestionsCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Cronologia delle domande: oltre i giorni di conservazione si cancella, ogni notte.
                $schedule->command('saas:ai:purge-questions')->dailyAt('04:53')->withoutOverlapping(60);
            });
        }
    }
}
