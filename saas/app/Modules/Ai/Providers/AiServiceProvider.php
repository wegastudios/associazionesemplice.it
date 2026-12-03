<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

use App\Modules\Ai\Contracts\ImageGeneration;
use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Ai\Menu\AiMenu;
use App\Modules\Ai\Services\ByokImage;
use App\Modules\Ai\Services\ByokText;
use App\Modules\Core\Contracts\MenuSection;
use Illuminate\Support\ServiceProvider;

/**
 * Livello AI condiviso (saas/docs/AI.md): fornitori, chiave dell'associazione cifrata, tetti mensili per scopo. Gli altri
 * moduli lo usano solo dai contratti (TextGeneration). Oggi solo con la chiave propria (pacchetto gratuito ai_byok).
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TextGeneration::class, ByokText::class);
        $this->app->scoped(ImageGeneration::class, ByokImage::class);
        $this->app->tag([AiMenu::class], MenuSection::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
