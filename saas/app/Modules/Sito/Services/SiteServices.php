<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Consent\ServiceCatalog;
use App\Modules\Sito\Consent\ServiceCategory;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteServiceLog;
use App\Modules\Sito\Models\SiteServiceSetting;
use Illuminate\Database\DatabaseManager;

/**
 * Servizi del catalogo collegati a un sito: accensione (con presa visione del testo di responsabilità), spegnimento ed
 * elenco. Ogni cambio lascia una riga nel registro. Qui non si carica nulla sul sito: lo fa il generatore.
 */
final readonly class SiteServices
{
    public function __construct(private DatabaseManager $db) {}

    /**
     * Accende (o aggiorna) un servizio del catalogo.
     *
     * @param  array<array-key, mixed>  $values  valori inseriti dall'ente
     * @param  int|null  $acceptedVersion  versione del testo di responsabilità che l'utente ha accettato
     *
     * @throws SiteError
     */
    public function enable(Site $site, string $code, array $values, ?int $acceptedVersion, string $userId): void
    {
        $service = ServiceCatalog::find($code) ?? throw new SiteError('Servizio sconosciuto.');
        if ($acceptedVersion !== Responsibility::VERSION) {
            throw new SiteError('Per collegare un servizio devi leggere e accettare le condizioni.');
        }
        $checked = $service->check($values);
        if ($checked['errors'] !== []) {
            throw new SiteError(implode(' ', $checked['errors']));
        }

        $this->db->connection($site->getConnectionName())->transaction(function () use ($site, $code, $checked, $userId): void {
            $setting = SiteServiceSetting::query()->where('site_id', $site->id)->where('code', $code)->lockForUpdate()->first()
                ?? new SiteServiceSetting(['site_id' => $site->id, 'code' => $code]);
            $setting->fill(['active' => true, 'params' => $checked['values'], 'updated_at' => now()])->save();
            $this->log($site, $code, 'on', $checked['values'], $userId, Responsibility::VERSION);
        });
    }

    /** Spegne un servizio; se è già spento (o non c'è) non fa niente. */
    public function disable(Site $site, string $code, string $userId): void
    {
        $this->db->connection($site->getConnectionName())->transaction(function () use ($site, $code, $userId): void {
            $setting = SiteServiceSetting::query()->where('site_id', $site->id)->where('code', $code)->lockForUpdate()->first();
            if ($setting === null || ! $setting->active) {
                return;
            }
            $setting->fill(['active' => false, 'updated_at' => now()])->save();
            $this->log($site, $code, 'off', $setting->params, $userId, null);
        });
    }

    /**
     * I servizi accesi di un sito, con i valori già controllati: un codice che non è più in catalogo, o un valore che non
     * passa più il controllo, resta fuori.
     *
     * @return array<string, array<string, string>>
     */
    public function active(Site $site): array
    {
        $out = [];
        foreach (SiteServiceSetting::query()->where('site_id', $site->id)->where('active', true)->orderBy('code')->get() as $setting) {
            $checked = ServiceCatalog::find($setting->code)?->check($setting->params);
            if ($checked !== null && $checked['errors'] === []) {
                $out[$setting->code] = $checked['values'];
            }
        }

        return $out;
    }

    /** @param  array<string, string>  $params */
    private function log(Site $site, string $code, string $action, array $params, string $userId, ?int $ackVersion): void
    {
        SiteServiceLog::query()->create(['site_id' => $site->id, 'code' => $code, 'action' => $action, 'params' => $params, 'user_id' => $userId, 'ack_version' => $ackVersion]);
    }

    /**
     * I dati della scheda «Servizi e cookie». Mappe e video restano fuori finché il sito non ha la sezione che li mostra.
     *
     * @return array{version: int, text: string, items: list<array{code: string, name: string, vendor: string, category: string, consent: bool, purpose: string, active: bool, params: list<array{key: string, label: string, value: string}>}>}
     */
    public function panel(Site $site): array
    {
        $settings = SiteServiceSetting::query()->where('site_id', $site->id)->get()->keyBy('code');
        $items = [];
        foreach (ServiceCatalog::all() as $service) {
            if ($service->category === ServiceCategory::Media) {
                continue;
            }
            $setting = $settings->get($service->code);
            $params = [];
            foreach ($service->params as $param) {
                $params[] = ['key' => $param->key, 'label' => $param->label, 'value' => $setting->params[$param->key] ?? $param->default ?? ''];
            }
            $items[] = [
                'code' => $service->code, 'name' => $service->name, 'vendor' => $service->vendor, 'category' => $service->category->label(),
                'consent' => $service->category->requiresConsent(), 'purpose' => $service->purpose, 'active' => $setting !== null && $setting->active, 'params' => $params,
            ];
        }

        return ['version' => Responsibility::VERSION, 'text' => Responsibility::TEXT, 'items' => $items];
    }
}
