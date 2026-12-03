<?php

declare(strict_types=1);

namespace App\Modules\Portale\Console;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Decisione del titolare del 3/12/2026: le funzioni pronte ma spente si accendono SOLO all'associazione di prova «PROVA –
 * non cliente» finché la vendita del gestionale non apre. Questo comando mette la funzione indicata «accesa anche fuori
 * piano» per quella sola associazione (con --togli torna a seguire il valore globale), con la riga nel registro della
 * piattaforma. Il valore globale non si tocca.
 */
#[AsCommand(name: 'saas:org:prova-funzione')]
final class TrialFeatureCommand extends Command
{
    protected $signature = 'saas:org:prova-funzione {funzione : valore della funzione, es. five_per_mille} {--togli : torna a seguire il valore globale}';

    protected $description = 'Accende (o rimette a seguire il globale) una funzione per la sola associazione di prova «PROVA – non cliente»';

    public function handle(DatabaseManager $db, Features $features): int
    {
        $raw = $this->argument('funzione');
        $feature = Feature::tryFrom(is_string($raw) ? $raw : '');
        if ($feature === null) {
            $this->error('Funzione sconosciuta.');

            return self::FAILURE;
        }
        $pg = $db->connection('pgsql');
        $org = $pg->table('core.orgs')->where('slug', TrialMemberAreaCommand::SLUG)->whereNull('deleted_at')->first(['id', 'portal_ref']);
        if ($org === null || ! is_string($org->id)) {
            $this->error('L\'associazione di prova ('.TrialMemberAreaCommand::SLUG.') non c\'è.');

            return self::FAILURE;
        }
        if ($org->portal_ref !== null) {
            $this->error('L\'associazione di prova risulta legata al portale: non si tocca.');

            return self::FAILURE;
        }

        $remove = (bool) $this->option('togli');
        $new = $remove ? null : FeatureSetting::OnAnyPlan;
        $old = $features->settings($org->id)[$feature->value] ?? null;
        if ($old !== $new) {
            $pg->transaction(function () use ($pg, $features, $org, $feature, $old, $new): void {
                $features->set((string) $org->id, $feature, $new, null);
                $pg->table('core.platform_audit')->insert([
                    'id' => (string) Str::uuid7(),
                    'staff_id' => null,
                    'action' => 'org_features.changed',
                    'subject' => $org->id,
                    'details' => json_encode([
                        'feature' => $feature->value, 'before' => $old?->value ?? 'global', 'after' => $new?->value ?? 'global',
                        'slug' => TrialMemberAreaCommand::SLUG,
                    ], JSON_THROW_ON_ERROR),
                    'ip' => null,
                    'created_at' => now(),
                ]);
            });
        }

        foreach ([$feature, ...$feature->requires()] as $f) {
            $this->line($f->label().' per l\'associazione di prova: '.($features->enabled($f, (string) $org->id) ? 'accesa' : 'spenta')
                .'; valore globale: '.($features->globalDefault($f) ? 'acceso' : 'spento'));
        }

        return self::SUCCESS;
    }
}
