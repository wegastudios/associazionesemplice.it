<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Contracts;

use App\Modules\Comunicazioni\Models\CommunicationSettings;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Per saas:communications:status: cosa è acceso e cosa manca a email, SMS e newsletter. Sola lettura: non decifra le
 * chiavi e non chiama nessun fornitore (guarda solo se ci sono).
 *
 * @phpstan-type Row array{name: string, on: bool, missing: list<string>, note: string|null}
 */
final class ComunicazioniReadiness
{
    public function __construct(private readonly AddOns $addOns, private readonly Features $features, private readonly Config $config) {}

    /**
     * Senza associazione: interruttore globale e prerequisiti della piattaforma. Con l'associazione corrente impostata
     * (OrgContext) e il suo id: lo stato di quella.
     *
     * @return list<Row>
     */
    public function rows(?string $orgId = null): array
    {
        $on = $orgId === null ? $this->features->globalDefault(Feature::Communications) : $this->addOns->enabled(Feature::Communications, $orgId);
        $mail = in_array($this->config->get('mail.default'), ['log', 'array', null], true) ? ['la posta della piattaforma non è configurata (le email non partono davvero)'] : [];
        $sms = [];
        $news = [];
        if ($orgId !== null) {
            $s = CommunicationSettings::query()->first();
            $raw = $s?->getAttributes() ?? [];
            if (($s->sms_provider ?? null) === null) {
                $sms[] = 'fornitore SMS non scelto';
            }
            if (($raw['sms_config_enc'] ?? null) === null) {
                $sms[] = 'chiave SMS non salvata';
            }
            if (($s->newsletter_provider ?? null) === null) {
                $news[] = 'fornitore newsletter non scelto';
            }
            if (($raw['newsletter_config_enc'] ?? null) === null) {
                $news[] = 'chiave newsletter non salvata';
            }
            if (($s->newsletter_list ?? null) === null) {
                $news[] = 'lista della newsletter non scelta';
            }
        }

        return [
            ['name' => 'Email a gruppi', 'on' => $on, 'missing' => $mail, 'note' => null],
            ['name' => 'SMS', 'on' => $on, 'missing' => $sms, 'note' => $orgId === null ? 'chiavi di ogni associazione' : null],
            ['name' => 'Newsletter', 'on' => $on, 'missing' => $news, 'note' => $orgId === null ? 'chiavi di ogni associazione' : null],
        ];
    }
}
