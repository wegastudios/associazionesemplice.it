<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\CopiaCloud\Destinations\CloudDestination;
use App\Modules\CopiaCloud\Destinations\CloudException;
use App\Modules\CopiaCloud\Destinations\OAuthDestination;
use App\Modules\CopiaCloud\Models\CloudConnection;
use App\Modules\CopiaCloud\Models\CloudCopy;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Collega e scollega il cloud dell'associazione corrente. Ogni collegamento è una riga nuova con il registro delle copie
 * vuoto: l'account può essere un altro, e le copie che ci sono già la destinazione le riconosce senza caricarle di nuovo.
 */
final readonly class CloudConnector
{
    /**
     * Versione delle tre dichiarazioni della pagina «Collega» (titolare 10/12/2026), scritta nel registro azioni: si alza
     * ogni volta che cambia il loro testo in CopiaCloud/Collega.vue. Versione 2 (10/12/2026, parere del consulente): la terza
     * aggiunge che l'associazione garantisce i tempi di conservazione previsti dalla legge.
     */
    public const DECLARATIONS_VERSION = 2;

    /** Account dell'associazione; dati nell'Unione europea; copie che non seguono le cancellazioni del gestionale. */
    public const DECLARATIONS = ['org_account', 'eu_data', 'own_deletions'];

    public function __construct(private Container $app, private OrgContext $context, private AuditLog $audit) {}

    /** @return list<array{id: string, label: string}> i servizi che si possono collegare: solo quelli con l'app registrata */
    public function available(): array
    {
        $out = [];
        foreach ($this->app->tagged(CloudDestination::TAG) as $d) {
            if ($d instanceof OAuthDestination && $d->configured()) {
                $out[] = ['id' => $d->provider(), 'label' => $d->label()];
            }
        }

        return $out;
    }

    public function destination(string $provider): ?OAuthDestination
    {
        foreach ($this->app->tagged(CloudDestination::TAG) as $d) {
            if ($d instanceof OAuthDestination && $d->provider() === $provider && $d->configured()) {
                return $d;
            }
        }

        return null;
    }

    /** @return array{provider: string, label: string, state: string, last_run: string|null, copied: int, waiting: int}|null */
    public function view(): ?array
    {
        $c = CloudConnection::query()->first();
        if ($c === null) {
            return null;
        }
        $copies = CloudCopy::query()->where('connection_id', $c->id);

        return [
            'provider' => $c->provider,
            'label' => $this->destination($c->provider)?->label() ?? $c->provider,
            'state' => $c->state,
            'last_run' => $c->last_run_at?->setTimezone('Europe/Rome')->format('d/m/Y H:i'),
            'copied' => (clone $copies)->whereNotNull('copied_at')->count(),
            'waiting' => (clone $copies)->whereNull('copied_at')->count(),
        ];
    }

    /** Le dichiarazioni si registrano quando si fanno, anche se poi il collegamento non si completa. Data e utente li mette il registro. */
    public function declared(string $provider): void
    {
        $this->audit->record('cloud.declarations_accepted', 'app.cloud_connections', null, [
            'provider' => $provider, 'declarations' => self::DECLARATIONS, 'version' => self::DECLARATIONS_VERSION,
        ]);
    }

    /** @throws CloudException */
    public function connect(OAuthDestination $destination, #[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier, string $returnUrl): void
    {
        $token = $destination->exchange($code, $verifier, $returnUrl);
        DB::connection($this->context->require()->connection)->transaction(function () use ($destination, $token): void {
            $this->forget();
            $c = new CloudConnection(['provider' => $destination->provider(), 'state' => CloudConnection::ACTIVE, 'include_sensitive' => false]);
            $c->token = $token;
            $c->save();
            $this->audit->record('cloud.connected', 'app.cloud_connections', $c->id, ['provider' => $c->provider]);
        });
    }

    /** Toglie il permesso e il registro delle copie. I file nel cloud restano: sono dell'associazione. */
    public function disconnect(): void
    {
        DB::connection($this->context->require()->connection)->transaction(function (): void {
            $provider = $this->forget();
            if ($provider !== null) {
                $this->audit->record('cloud.disconnected', 'app.cloud_connections', null, ['provider' => $provider]);
            }
        });
    }

    private function forget(): ?string
    {
        $c = CloudConnection::query()->lockForUpdate()->first();
        if ($c === null) {
            return null;
        }
        CloudCopy::query()->where('connection_id', $c->id)->delete();
        $c->delete();

        return $c->provider;
    }
}
