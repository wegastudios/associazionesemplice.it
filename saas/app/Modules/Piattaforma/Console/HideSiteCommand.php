<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Console;

use App\Modules\Piattaforma\Catalogo\CatalogPublisher;
use App\Modules\Piattaforma\Catalogo\CatalogValidator;
use App\Modules\Piattaforma\Contracts\PublishedCatalog;
use App\Modules\Piattaforma\Models\PlatformStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Nel catalogo pubblicato nasconde il pacchetto «Sito» a prezzo 0 (= da decidere) e include 1 sito nella Grande, con una
 * versione nuova di entrambi: quelle già pubblicate non si toccano. Nient'altro cambia. Senza `--publish` mostra soltanto
 * le differenze e non salva niente.
 */
final class HideSiteCommand extends Command
{
    protected $signature = 'saas:catalog:hide-site {--publish : pubblica davvero; senza, mostra solo le differenze}';

    protected $description = 'Nasconde il pacchetto Sito nel catalogo e include 1 sito nella Grande';

    public function handle(CatalogPublisher $publisher): int
    {
        if ($publisher->hasDraft()) {
            $this->error('C\'è già una bozza del catalogo: pubblicala o scartala prima, per non pubblicare altre modifiche.');

            return self::FAILURE;
        }

        $before = $publisher->draft();
        try {
            $after = self::changed($before);
            CatalogValidator::validate($after);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach (['plans' => 'piano', 'addons' => 'pacchetto'] as $key => $label) {
            foreach (self::rows($after[$key] ?? null) as $row) {
                if (! in_array($row, self::rows($before[$key] ?? null), true)) {
                    $this->line("CATALOGO cambia {$label}: ".json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
            }
        }

        if ($this->option('publish') !== true) {
            $this->line('CATALOGO prova a vuoto: niente salvato.');

            return self::SUCCESS;
        }

        $staff = PlatformStaff::query()->where('role', 'admin')->whereNull('disabled_at')->orderBy('created_at')->first();
        if ($staff === null) {
            $this->error('Nessuna persona admin nello staff.');

            return self::FAILURE;
        }
        $publisher->saveDraft($after, $staff->id);
        $this->line('CATALOGO pubblicata la revisione '.$publisher->publish($staff->id, 'Sito nascosto e senza prezzo, 1 sito incluso nella Grande'));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private static function changed(array $document): array
    {
        $plans = self::rows($document['plans'] ?? null);
        $at = null;
        $version = 0;
        foreach ($plans as $i => $plan) {
            $v = $plan['plan_version'] ?? null;
            if (($plan['code'] ?? null) === 'grande' && is_int($v) && $v > $version) {
                $at = $i;
                $version = $v;
            }
        }
        $addons = self::rows($document['addons'] ?? null);
        $index = array_search('site', array_column($addons, 'code'), true);
        if ($at === null || ! is_int($index)) {
            throw new InvalidArgumentException('Piano Grande o pacchetto Sito non trovato nel catalogo.');
        }

        $grande = $plans[$at];
        $limits = is_array($grande['limits'] ?? null) ? $grande['limits'] : [];
        $packages = is_array($limits['packages'] ?? null) ? $limits['packages'] : [];
        $site = $addons[$index];
        if (isset($packages['site']) || ($site['visible'] ?? null) !== true) {
            throw new InvalidArgumentException('Il catalogo è già cambiato: il Sito è nascosto o già incluso nella Grande.');
        }

        $packages['site'] = ['sites' => 1];
        $limits['packages'] = $packages;
        $features = is_array($grande['features'] ?? null) ? $grande['features'] : [];
        $features['site'] = ['state' => 'limit', 'text' => '1 sito incluso'];
        // La versione nuova prende il posto della vecchia, che resta nelle revisioni di prima per chi l'ha comprata (CONTRATTO_PORTALE §2).
        $plans[$at] = array_replace($grande, ['plan_version' => $version + 1, 'limits' => $limits, 'features' => $features]);

        $prices = [];
        foreach (self::rows($site['prices'] ?? null) as $price) {
            $prices[] = array_replace($price, ['amount_cents' => 0]);
        }
        $addons[$index] = array_replace($site, ['addon_version' => PublishedCatalog::addonVersion($site) + 1, 'visible' => false, 'prices' => $prices]);

        return array_replace($document, ['plans' => $plans, 'addons' => $addons]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        $rows = [];
        foreach (is_array($value) ? $value : [] as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
