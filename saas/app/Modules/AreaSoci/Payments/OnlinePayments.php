<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Payments;

use App\Modules\AreaSoci\Jobs\SendPaymentMail;
use App\Modules\AreaSoci\Jobs\SettleOnlinePayment;
use App\Modules\AreaSoci\Mail\DonationReceiptMail;
use App\Modules\AreaSoci\Mail\PaymentRefunded;
use App\Modules\AreaSoci\Models\PaymentSettings;
use App\Modules\AreaSoci\Services\MemberAccessError;
use App\Modules\AreaSoci\Services\ProcessingFees;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\MemberReceipts;
use App\Modules\Contabilita\Contracts\ReceiptHold;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDonations;
use App\Modules\Core\Contracts\PayableChoices;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Soci\Contracts\ApplicationQuota;
use App\Modules\Soci\Contracts\MemberProfiles;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Pagamenti online dei soci (dal PaymentService del plugin). Il socio sceglie le voci dovute (ricalcolate qui), paga su
 * Stripe o PayPal con il conto dell'associazione; all'incasso confermato (ritorno dal pagamento o webhook di Stripe)
 * ogni voce si registra in prima nota con la sua ricevuta, una volta sola. Se qualcosa non torna (importo diverso, voce
 * non più dovuta) il pagamento resta «da controllare» per la segreteria.
 *
 * @phpstan-import-type Due from PayableDues
 *
 * @phpstan-type Payment array{id: string, person_id: string, application_id: string|null, provider: string, status: string, amount_cents: int, paid_cents: int|null, items: list<Due>, receipts: list<string>, held: list<list<string>>, provider_ref: string|null, error: string|null, refunded_cents: int, created_at: string}
 */
final readonly class OnlinePayments
{
    public const MIN_CENTS = 50;

    /** Perché una quota pagata con la domanda resta «da controllare». */
    public const APPLICATION_REFUND = 'Domanda non accolta: la quota pagata va restituita a chi ha fatto la domanda.';

    /** Dopo «rimborsa e storna»: la voce non sparisce, torna da pagare. Frasi mostrate in gestionale (conferma ed esito). */
    public const STAYS_RESERVATION = 'La prenotazione resta valida e torna da pagare: se non serve più, annullala dalla scheda della risorsa.';

    public const STAYS_ENROLLMENT = "L'iscrizione resta e il contributo torna da pagare: se non serve più, chiudi l'iscrizione dalla scheda dell'attività.";

    /** Frasi dell'email al socio, in coda al rimborso. */
    public const MAIL_RESERVATION = 'La tua prenotazione resta attiva e risulta da pagare: se non ti serve più, avvisa la segreteria.';

    public const MAIL_ENROLLMENT = 'La tua iscrizione resta attiva e il contributo risulta da pagare: se non ti serve più, avvisa la segreteria.';

    public const MAX_PER_HOUR = 10;

    /** Secondi tra due richieste al servizio di pagamento per lo stesso pagamento ancora in attesa. */
    public const CHECK_SECONDS = 15;

    /** Stati da cui un pagamento si può ancora registrare (incasso confermato dal ritorno o dal webhook). */
    private const SETTLEABLE = ['created', 'pending', 'cancelled', 'failed'];

    public function __construct(
        private Cache $cache,
        private DatabaseManager $db,
        private OrgContext $context,
        private Container $app,
        private StripeGateway $stripe,
        private PayPalGateway $paypal,
        private SatispayGateway $satispay,
        private SumUpGateway $sumup,
        private AuditLog $audit,
        private Ledger $ledger,
        private MemberProfiles $profiles,
        private OrgDonations $donations,
        private AddOns $addOns,
        private ProcessingFees $fees,
    ) {}

    /** Il nome del metodo: per il socio la carta è «Carta», in gestionale «Stripe». */
    public static function label(string $provider, bool $staff): string
    {
        return match ($provider) {
            'stripe' => $staff ? 'Stripe' : 'Carta',
            'paypal' => 'PayPal',
            'satispay' => 'Satispay',
            'sumup' => 'SumUp',
            default => $provider,
        };
    }

    public function settings(): ?PaymentSettings
    {
        return PaymentSettings::query()->first();
    }

    /** @return list<string> */
    public function providers(): array
    {
        return $this->offered($this->settings());
    }

    /**
     * I metodi pronti che si possono offrire: SumUp solo con il suo interruttore acceso. I pagamenti già avviati si
     * confermano comunque (avviso e passata di SumUp non guardano l'interruttore).
     *
     * @return list<string>
     */
    private function offered(?PaymentSettings $settings): array
    {
        $providers = $settings?->providers() ?? [];

        return $this->addOns->enabled(Feature::SumUp) ? $providers : array_values(array_diff($providers, ['sumup']));
    }

    /**
     * Le voci da scegliere (non dovute: per esempio i pacchetti della moneta interna), da tutti i moduli.
     *
     * @param  list<string>  $personIds
     * @return list<Due>
     */
    public function choices(array $personIds): array
    {
        $out = [];
        foreach ($this->app->tagged(PayableChoices::CHOICES_TAG) as $m) {
            if ($m instanceof PayableChoices) {
                array_push($out, ...$m->choices($personIds));
            }
        }

        return $out;
    }

    /**
     * Le voci dovute ora, da tutti i moduli.
     *
     * @param  list<string>  $personIds
     * @return list<Due>
     */
    public function dues(array $personIds): array
    {
        $out = [];
        foreach ($this->modules() as $m) {
            array_push($out, ...$m->dues($personIds));
        }

        return $out;
    }

    /**
     * Crea il pagamento e restituisce la pagina del servizio di pagamento a cui mandare il socio.
     *
     * @param  list<string>  $personIds  le schede che il socio può pagare (la sua e quelle dei figli)
     * @param  list<string>  $keys
     */
    public function checkout(string $payerId, array $personIds, array $keys, string $provider, ?string $email, string $baseUrl, string $brand, int $donationCents = 0, ?string $publicSlug = null, string $donationFor = ''): string
    {
        $settings = $this->settings();
        if ($settings === null || ! in_array($provider, $this->offered($settings), true)) {
            throw new MemberAccessError('Questo metodo di pagamento non è attivo.');
        }
        if ($provider === 'satispay') {
            // Satispay conferma con un avviso al nostro indirizzo: dal vero serve https.
            $check = SatispayRules::validate(['satispay_mode' => $settings->satispay_live ? 'live' : 'sandbox', 'satispay_key_id' => $settings->satispay_key_id,
                'satispay_private_key' => $settings->satispay_private_key, 'site_https' => str_starts_with($baseUrl, 'https://')]);
            if ($check['errors'] !== []) {
                throw new MemberAccessError($check['errors'][0]);
            }
        }
        $recent = $this->table()->where('person_id', $payerId)->where('created_at', '>', now()->subHour())->count();
        if ($recent >= self::MAX_PER_HOUR) {
            throw new MemberAccessError('Hai avviato molti pagamenti in poco tempo: riprova tra qualche minuto.');
        }
        $dues = [];
        foreach ([...$this->dues($personIds), ...$this->choices($personIds)] as $d) {
            $dues[$d['key']] = $d;
        }
        $items = [];
        foreach (array_unique($keys) as $k) {
            if (isset($dues[$k])) {
                $items[] = $dues[$k];
            }
        }
        if ($donationCents > 0) {
            // «Aggiungi X € per una donazione»: importo scelto da chi paga, voce a parte (erogazione liberale, senza commissioni a suo carico).
            if (! $this->donations->checkout()) {
                throw new MemberAccessError('La donazione non è attiva.');
            }
            if ($donationCents < OrgDonations::MIN_CENTS || $donationCents > OrgDonations::MAX_CENTS) {
                throw new MemberAccessError('La donazione può andare da 1 € a 1.000 €.');
            }
            $items[] = ['key' => 'd:'.$payerId, 'person_id' => $payerId, 'group' => 'Donazione', 'label' => 'Donazione a '.$brand.($donationFor === '' ? '' : ' · '.$donationFor), 'amount_cents' => $donationCents, 'donation' => true, 'public' => $publicSlug !== null];
        }
        if ($items === []) {
            throw new MemberAccessError('Scegli almeno una voce da pagare.');
        }
        // Commissione di incasso a carico di chi paga: solo se il metodo è impostato così (spento di partenza), mai sulla donazione.
        $items = $this->fees->add($items, $provider, $payerId);
        $total = (int) array_sum(array_column($items, 'amount_cents'));
        if ($total < self::MIN_CENTS) {
            throw new MemberAccessError('L\'importo minimo per pagare online è 0,50 €.');
        }

        $id = Str::uuid7()->toString();
        $this->table()->insert(['org_id' => $this->context->require()->id, 'id' => $id, 'person_id' => $payerId, 'provider' => $provider,
            'amount_cents' => $total, 'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        // Dalla pagina pubblica di donazione chi paga non ha l'area soci: torna a una pagina pubblica.
        $prefix = $publicSlug === null ? '/area/pagamenti/'.$id : '/dona/'.$publicSlug.'/'.$id;

        return $this->open($settings, $id, $provider, $items, $email, rtrim($baseUrl, '/'), $prefix, $brand, $total);
    }

    /**
     * Quota associativa con la domanda di adesione: chi la fa non ha ancora una scheda, quindi il pagamento nasce senza persona e
     * porta la domanda. Resta trattenuto finché la segreteria decide (accolta: prima nota; respinta: da restituire).
     *
     * @param  string  $returnPath  la pagina pubblica a cui si torna (senza indirizzo e senza il pagamento)
     */
    public function applicationCheckout(string $applicationId, int $cents, string $name, string $provider, ?string $email, string $baseUrl, string $returnPath, string $brand): string
    {
        $settings = $this->settings();
        if ($settings === null || ! in_array($provider, $this->offered($settings), true)) {
            throw new MemberAccessError('Questo metodo di pagamento non è attivo.');
        }
        if ($provider === 'satispay') {
            $check = SatispayRules::validate(['satispay_mode' => $settings->satispay_live ? 'live' : 'sandbox', 'satispay_key_id' => $settings->satispay_key_id,
                'satispay_private_key' => $settings->satispay_private_key, 'site_https' => str_starts_with($baseUrl, 'https://')]);
            if ($check['errors'] !== []) {
                throw new MemberAccessError($check['errors'][0]);
            }
        }
        if ($cents < self::MIN_CENTS) {
            throw new MemberAccessError('L\'importo minimo per pagare online è 0,50 €.');
        }
        if ($this->table()->where('application_id', $applicationId)->whereIn('status', ['held', 'settled'])->exists()) {
            throw new MemberAccessError('La quota di questa domanda risulta già pagata.');
        }
        if ($this->table()->where('application_id', $applicationId)->where('created_at', '>', now()->subHour())->count() >= self::MAX_PER_HOUR) {
            throw new MemberAccessError('Hai avviato molti pagamenti in poco tempo: riprova tra qualche minuto.');
        }
        $items = [['key' => 'a:'.$applicationId, 'person_id' => $applicationId, 'group' => 'Quota associativa', 'label' => 'Quota associativa · '.$name,
            'amount_cents' => $cents, 'donation' => false, 'public' => true]];
        $id = Str::uuid7()->toString();
        $this->table()->insert(['org_id' => $this->context->require()->id, 'id' => $id, 'person_id' => null, 'application_id' => $applicationId, 'provider' => $provider,
            'amount_cents' => $cents, 'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        return $this->open($settings, $id, $provider, $items, $email, rtrim($baseUrl, '/'), rtrim($returnPath, '/').'/'.$id, $brand, $cents);
    }

    /**
     * Apre il pagamento presso il servizio scelto e restituisce la pagina a cui mandare chi paga.
     *
     * @param  list<Due>  $items
     */
    private function open(PaymentSettings $settings, string $id, string $provider, array $items, ?string $email, string $baseUrl, string $prefix, string $brand, int $total): string
    {
        $success = $baseUrl.$prefix.'/esito';
        $cancel = $baseUrl.$prefix.'/annullato';
        $lines = array_map(static fn (array $i): array => ['label' => $i['label'], 'amount_cents' => $i['amount_cents'], 'donation' => $i['donation'] ?? false], $items);
        try {
            if ($provider === 'stripe') {
                $res = $this->stripe->createSession((string) $settings->stripe_secret, StripeGateway::checkoutParams($lines, $id, $email, $success.'?session_id={CHECKOUT_SESSION_ID}', $cancel), $id);
            } elseif ($provider === 'satispay') {
                $payload = SatispayRules::paymentPayload($lines, $id, SatispayRules::callbackUrl(rtrim($baseUrl, '/').'/area/webhook/satispay'), $success, $brand);
                $res = $this->satispay->createPayment($settings->satispay_live, (string) $settings->satispay_key_id, (string) $settings->satispay_private_key, $payload, $id);
            } elseif ($provider === 'sumup') {
                $res = $this->sumup->createCheckout((string) $settings->sumup_api_key, SumUpGateway::checkoutPayload($lines, $id, (string) $settings->sumup_merchant_code, $success, $brand, rtrim($baseUrl, '/').'/area/webhook/sumup'));
            } else {
                $res = $this->paypal->createOrder($settings->paypal_live, (string) $settings->paypal_client_id, (string) $settings->paypal_secret, PayPalGateway::orderPayload($lines, $id, $success, $cancel, $brand), $id);
            }
        } catch (RuntimeException $e) {
            $this->table()->where('id', $id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);
            $this->audit->record('payment.failed', 'app.online_payments', $id, ['provider' => $provider]);
            throw new MemberAccessError('Il servizio di pagamento non risponde in questo momento. Riprova più tardi.');
        }
        $this->table()->where('id', $id)->update(['status' => 'pending', 'provider_ref' => $res['id'], 'updated_at' => now()]);
        $this->audit->record('payment.created', 'app.online_payments', $id, ['provider' => $provider, 'cents' => $total, 'items' => count($items)]);

        return $res['url'];
    }

    /**
     * Il socio torna dal pagamento: si chiede al servizio se è andato a buon fine e, se sì, si registra. Un pagamento già
     * definitivo si legge solo dal database; uno ancora in attesa si chiede al servizio al massimo ogni 15 secondi
     * (aperture ravvicinate della pagina mostrano lo stato di prima).
     *
     * @return Payment|null
     */
    public function confirm(string $paymentId, ?string $personId): ?array
    {
        $p = $this->find($paymentId);
        if ($p === null || ($personId !== null && $p['person_id'] !== $personId)) {
            return null;
        }
        if ($p['status'] !== 'pending' || $p['provider_ref'] === null) {
            return $p;
        }
        if (! $this->cache->add('online-payment-check|'.$p['id'], true, self::CHECK_SECONDS)) {
            return $p;
        }
        $settings = $this->settings();
        if ($settings === null) {
            return $p;
        }
        try {
            if ($p['provider'] === 'stripe') {
                $session = $this->stripe->retrieveSession((string) $settings->stripe_secret, $p['provider_ref']);
                if (StripeGateway::isPaid($session)) {
                    $this->settle($p['id'], StripeGateway::paidCents($session));
                }
            } elseif ($p['provider'] === 'satispay') {
                $payment = $this->satispay->retrievePayment($settings->satispay_live, (string) $settings->satispay_key_id, (string) $settings->satispay_private_key, $p['provider_ref']);
                if (SatispayRules::isAccepted($payment)) {
                    $this->settle($p['id'], SatispayRules::paidEurCents($payment));
                } elseif (SatispayRules::isFailed($payment)) {
                    $this->table()->where('id', $p['id'])->update(['status' => 'failed', 'error' => 'Satispay: pagamento annullato o scaduto.', 'updated_at' => now()]);
                }
            } elseif ($p['provider'] === 'sumup') {
                $checkout = $this->sumup->retrieveCheckout((string) $settings->sumup_api_key, $p['provider_ref']);
                if (SumUpGateway::isPaid($checkout)) {
                    $this->settle($p['id'], SumUpGateway::paidEurCents($checkout));
                } elseif (SumUpGateway::isFailed($checkout)) {
                    $this->table()->where('id', $p['id'])->update(['status' => 'failed', 'error' => 'SumUp: pagamento non riuscito o scaduto.', 'updated_at' => now()]);
                }
            } else {
                $order = $this->paypal->capture($settings->paypal_live, (string) $settings->paypal_client_id, (string) $settings->paypal_secret, $p['provider_ref'], 'capture-'.$p['id']);
                if (PayPalGateway::isCompleted($order)) {
                    $this->settle($p['id'], PayPalGateway::capturedCents($order));
                }
            }
        } catch (RuntimeException|ConnectionException $e) {
            $this->table()->where('id', $p['id'])->update(['error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);
        }

        return $this->find($paymentId);
    }

    /** Il socio ha rinunciato sulla pagina del servizio. */
    public function cancel(string $paymentId, string $personId): void
    {
        $this->table()->where('id', $paymentId)->where('person_id', $personId)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    /**
     * Webhook di Stripe (H14): firma verificata con il segreto dell'associazione, evento di un nostro pagamento salvato una
     * volta sola (per il suo id) e incasso registrato in coda (SettleOnlinePayment). Risponde subito; gli eventi non
     * pagati o di sessioni non nostre si ignorano. Stessa sessione con eventi diversi: settle registra una volta sola.
     *
     * @return int codice HTTP: 200 ricevuto, 400 firma non valida, 503 coda non disponibile (Stripe riprova)
     */
    public function stripeWebhook(string $payload, string $signature): int
    {
        $secret = $this->settings()?->stripe_webhook;
        if ($secret === null || ! StripeWebhook::verify($payload, $signature, $secret, time())) {
            return 400;
        }
        $event = json_decode($payload, true);
        $session = is_array($event) && is_array($event['data'] ?? null) && is_array($event['data']['object'] ?? null) ? $event['data']['object'] : null;
        $type = is_array($event) ? ($event['type'] ?? '') : '';
        /** @var array<string, mixed>|null $session */
        if ($session === null || ! in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true) || ! StripeGateway::isPaid($session)) {
            return 200;
        }
        $ref = is_string($session['id'] ?? null) ? $session['id'] : '';
        // Solo i nostri pagamenti ancora da registrare: per uno già registrato o da controllare non serve un lavoro.
        $id = $this->table()->where('provider', 'stripe')->where('provider_ref', $ref)->whereIn('status', self::SETTLEABLE)->value('id');
        if (! is_string($id)) {
            return 200;
        }
        // Stripe dà sempre un id all'evento; senza, vale l'impronta del contenuto firmato.
        $given = is_array($event) ? ($event['id'] ?? null) : null;
        $eventId = is_string($given) && $given !== '' ? mb_substr($given, 0, 255) : 'sha256:'.hash('sha256', $payload);

        return $this->queueSettlement('stripe', $eventId, $id, StripeGateway::paidCents($session)) ? 200 : 503;
    }

    /**
     * Avviso di Satispay («il pagamento X è cambiato»): non si crede all'avviso, si rilegge il pagamento da Satispay con la
     * nostra firma. Solo un nostro pagamento ancora da registrare, ed è accettato per l'importo giusto, va in coda
     * (SettleOnlinePayment). Una richiesta ogni CHECK_SECONDS per pagamento: chi non è Satispay non ci fa chiamare a vuoto.
     *
     * @return int codice HTTP: 200 ricevuto, 503 Satispay o la coda non rispondono (Satispay riprova)
     */
    public function satispayCallback(string $satispayId): int
    {
        $ref = SatispayRules::cleanId($satispayId);
        $settings = $this->settings();
        if ($ref === '' || $settings === null || $settings->satispay_key_id === null || $settings->satispay_private_key === null) {
            return 200;
        }
        $id = $this->table()->where('provider', 'satispay')->where('provider_ref', $ref)->whereIn('status', self::SETTLEABLE)->value('id');
        if (! is_string($id) || ! $this->cache->add('online-payment-check|'.$id, true, self::CHECK_SECONDS)) {
            return 200;
        }
        try {
            $payment = $this->satispay->retrievePayment($settings->satispay_live, $settings->satispay_key_id, $settings->satispay_private_key, $ref);
        } catch (RuntimeException) {
            $this->cache->forget('online-payment-check|'.$id);

            return 503;
        }
        if (! SatispayRules::isAccepted($payment)) {
            return 200;
        }

        return $this->queueSettlement('satispay', 'satispay:'.$ref, $id, SatispayRules::paidEurCents($payment)) ? 200 : 503;
    }

    /**
     * Avviso di SumUp (cambio di stato del pagamento): conta solo l'identificativo, che si rilegge da SumUp con la nostra
     * chiave; il contenuto dell'avviso non si crede. Una richiesta ogni CHECK_SECONDS per pagamento.
     *
     * @return int codice HTTP: 200 ricevuto, 503 SumUp o la coda non rispondono (SumUp riprova)
     */
    public function sumupCallback(string $checkoutId): int
    {
        $ref = SatispayRules::cleanId($checkoutId);
        $key = $this->settings()?->sumup_api_key;
        if ($ref === '' || $key === null || $key === '') {
            return 200;
        }
        $id = $this->table()->where('provider', 'sumup')->where('provider_ref', $ref)->whereIn('status', self::SETTLEABLE)->value('id');
        if (! is_string($id) || ! $this->cache->add('online-payment-check|'.$id, true, self::CHECK_SECONDS)) {
            return 200;
        }
        try {
            $checkout = $this->sumup->retrieveCheckout($key, $ref);
        } catch (RuntimeException|ConnectionException) {
            $this->cache->forget('online-payment-check|'.$id);

            return 503;
        }
        if (! SumUpGateway::isPaid($checkout)) {
            return 200;
        }

        return $this->queueSettlement('sumup', 'sumup:'.$ref, $id, SumUpGateway::paidEurCents($checkout)) ? 200 : 503;
    }

    /**
     * Passata pianificata (ogni 15 minuti): i pagamenti SumUp rimasti «in attesa» da più di 10 minuti e da meno di 48 ore
     * si rileggono da SumUp. Chi ha pagato e ha chiuso la pagina prima del ritorno viene registrato lo stesso.
     *
     * @return int pagamenti riletti
     */
    public function recheckSumUp(): int
    {
        if (($this->settings()->sumup_api_key ?? '') === '') {
            return 0;
        }
        $ids = $this->table()->where('provider', 'sumup')->where('status', 'pending')->whereNotNull('provider_ref')
            ->where('created_at', '<', now()->subMinutes(10))->where('created_at', '>', now()->subHours(48))->orderBy('created_at')->limit(200)->pluck('id');
        $n = 0;
        foreach ($ids as $id) {
            if (is_string($id)) {
                $this->confirm($id, null);
                $n++;
            }
        }

        return $n;
    }

    /**
     * Salva l'evento (una volta sola) e mette in coda la registrazione. Un evento già ricevuto non rifà nulla, salvo che
     * il suo lavoro sia fallito del tutto: allora torna in coda. false = la coda non risponde (il gestore riproverà).
     */
    private function queueSettlement(string $provider, string $eventId, string $paymentId, int $cents): bool
    {
        $orgId = $this->context->require()->id;
        $rowId = Str::uuid7()->toString();
        $new = $this->events()->insertOrIgnore(['org_id' => $orgId, 'id' => $rowId, 'provider' => $provider, 'event_id' => $eventId,
            'payment_id' => $paymentId, 'paid_cents' => $cents]);
        if ($new === 0) {
            $revived = $this->connection()->selectOne("UPDATE app.payment_webhook_events SET status = 'queued' WHERE provider = ? AND event_id = ? AND status = 'failed' RETURNING id", [$provider, $eventId]);
            $failed = is_object($revived) ? ($revived->id ?? null) : null;
            if (! is_string($failed)) {
                return true;
            }
            $rowId = $failed;
        }
        try {
            Bus::dispatch(new SettleOnlinePayment($orgId, $rowId));
        } catch (Throwable) {
            $this->events()->where('id', $rowId)->update(['status' => 'failed']);

            return false;
        }

        return true;
    }

    /**
     * Dal lavoro in coda (anche rilanciato a mano dopo «failed»): registra l'incasso dell'evento e lo segna fatto. Un
     * evento già fatto non rifà nulla.
     */
    public function settleEvent(string $eventId): void
    {
        $e = $this->events()->where('id', $eventId)->first(['payment_id', 'paid_cents', 'status']);
        $paymentId = $e->payment_id ?? null;
        $cents = $e->paid_cents ?? null;
        if (! in_array($e->status ?? null, ['queued', 'failed'], true) || ! is_string($paymentId) || ! is_numeric($cents)) {
            return;
        }
        $this->settle($paymentId, (int) $cents);
        $this->events()->where('id', $eventId)->update(['status' => 'done', 'processed_at' => now()]);
    }

    /**
     * Passata pianificata: gli eventi ancora «queued» da più di $afterMinutes senza un lavoro in coda (perso tra il
     * salvataggio e la coda) tornano in coda; settle è una volta sola, quindi un doppione non registra due volte.
     *
     * @return array{requeued: int, stale: int} stale = eventi in coda da più di $alertMinutes
     */
    public function requeueStaleEvents(int $afterMinutes, int $alertMinutes): array
    {
        $orgId = $this->context->require()->id;
        $queued = fn (): \Illuminate\Database\Query\Builder => $this->events()->where('status', 'queued');
        $requeued = 0;
        foreach ($queued()->where('received_at', '<', now()->subMinutes($afterMinutes))->orderBy('received_at')->limit(100)->pluck('id') as $id) {
            if (is_string($id) && ! $this->jobWaiting($id)) {
                Bus::dispatch(new SettleOnlinePayment($orgId, $id));
                $requeued++;
            }
        }

        return ['requeued' => $requeued, 'stale' => $queued()->where('received_at', '<', now()->subMinutes($alertMinutes))->count()];
    }

    /** C'è già un lavoro in coda (anche in attesa di un nuovo tentativo) per l'evento? Solo con la coda sul database. */
    private function jobWaiting(string $eventId): bool
    {
        if (config('queue.default') !== 'database') {
            return false;
        }
        $connection = config('queue.connections.database.connection');
        $table = config('queue.connections.database.table');

        return $this->db->connection(is_string($connection) && $connection !== '' ? $connection : null)
            ->table(is_string($table) && $table !== '' ? $table : 'core.jobs')
            ->where('payload', 'like', '%'.$eventId.'%')->exists();
    }

    /** Il lavoro si è arreso: l'evento resta «failed» e il registro azioni lo dice. */
    public function eventFailed(string $eventId): void
    {
        $row = $this->connection()->selectOne("UPDATE app.payment_webhook_events SET status = 'failed' WHERE id = ? AND status = 'queued' RETURNING payment_id", [$eventId]);
        $paymentId = is_object($row) ? ($row->payment_id ?? null) : null;
        if (is_string($paymentId)) {
            $this->audit->record('payment.webhook_failed', 'app.online_payments', $paymentId, []);
        }
    }

    /**
     * Registra l'incasso, una volta sola: ogni voce in prima nota con la sua ricevuta.
     */
    public function settle(string $paymentId, int $paidCents): void
    {
        $mailTo = null;
        $this->connection()->transaction(function () use ($paymentId, $paidCents, &$mailTo): void {
            $this->table()->where('id', $paymentId)->lockForUpdate()->first(['id']);
            $p = $this->find($paymentId);
            if ($p === null || ! in_array($p['status'], self::SETTLEABLE, true)) {
                return;
            }
            if ($p['application_id'] !== null) {
                // La quota di una domanda di adesione non ha ancora una scheda: si trattiene finché la segreteria decide.
                $this->holdApplication($p, $paidCents);

                return;
            }
            $settings = $this->settings();
            $errors = [];
            $receipts = [];
            $held = [];
            $already = [];
            $gone = [];
            if ($paidCents !== $p['amount_cents']) {
                $errors[] = 'Incassati '.self::euro($paidCents).' invece di '.self::euro($p['amount_cents']).': da controllare.';
            } elseif ($settings?->account_id === null) {
                $errors[] = 'Manca il conto degli incassi online nelle impostazioni.';
            } else {
                foreach ($p['items'] as $item) {
                    $module = $this->owner($item['key']);
                    try {
                        // Ogni voce nella sua transazione: una voce che non si registra non annulla le altre.
                        if ($module === null) {
                            throw new InvalidArgumentException('Voce non riconosciuta.');
                        }
                        // I soldi sono già arrivati sul conto del gestore: ogni voce si registra SEMPRE in prima nota (cassa e conto devono tornare).
                        // Se nel frattempo era già pagata o annullata (controllo solo per quota, mese di corso e prenotazione a evento) si segnala:
                        // il pagamento va da controllare e la segreteria decide se restituire.
                        // Chi paga un mese di corso e non risulta più iscritto: i soldi vanno comunque in prima nota sul contributo del corso.
                        $course = $module->notEnrolled($item['key']);
                        if ($course !== null) {
                            $gone[] = $course;
                            $this->audit->record('payment.item_not_enrolled', 'app.online_payments', $paymentId, ['key' => $item['key'], 'cents' => $item['amount_cents']]);
                        } elseif (preg_match('/^[qmb]:/', $item['key']) === 1 && ! self::stillDue($module, $item)) {
                            $already[$item['person_id']][] = $item['label'];
                            $this->audit->record('payment.item_already_paid', 'app.online_payments', $paymentId, ['key' => $item['key'], 'cents' => $item['amount_cents']]);
                        }
                        // Il movimento entra subito in prima nota, la ricevuta si emette dopo: subito se il pagamento è in ordine, altrimenti
                        // quando la segreteria lo segna «controllato».
                        // La donazione dalla pagina pubblica resta com'era: ricevuta subito, senza attendere il controllo.
                        $now = now('Europe/Rome')->toDateString();
                        $anyway = ! str_starts_with($item['key'], 'd:');
                        if ($item['public'] ?? false) {
                            $receipt = $this->connection()->transaction(fn (): ?string => $module->settle($item['key'], $item['amount_cents'], (string) $settings->account_id, $now, $p['provider'], $anyway));
                            if ($receipt !== null) {
                                $receipts[] = $receipt;
                            }
                        } else {
                            $ids = $this->connection()->transaction(fn (): array => ReceiptHold::run(fn (): ?string => $module->settle($item['key'], $item['amount_cents'], (string) $settings->account_id, $now, $p['provider'], $anyway)));
                            if ($ids !== []) {
                                $held[] = $ids;
                            }
                        }
                    } catch (Throwable $e) {
                        $errors[] = $item['label'].': '.($e instanceof InvalidArgumentException ? $e->getMessage() : 'non registrata');
                    }
                }
            }
            // Il testo elenca le voci già pagate del primo gruppo (per persona) che ne ha; gli altri gruppi non aggiungono voci, ma il pagamento resta da controllare.
            $first = array_values($already)[0] ?? [];
            $notes = $errors;
            if ($gone !== []) {
                $courses = array_values(array_unique($gone));
                $notes[] = (count($courses) === 1 ? 'Iscrizione terminata: ' : 'Iscrizioni terminate: ').implode(', ', $courses).'. L\'incasso è stato registrato comunque: controlla se va restituito.';
            }
            if ($first !== []) {
                $notes[] = (count($first) === 1 ? 'Già pagata: ' : 'Già pagate: ').implode(', ', $first).'. L\'incasso è stato registrato comunque: controlla se va restituito.';
            }
            // Pagamento in ordine: le ricevute si emettono subito. Da controllare: i movimenti restano in prima nota senza ricevuta
            // e la ricevuta nasce quando la segreteria segna il pagamento «controllato».
            if ($notes === [] && $held !== []) {
                [$issued, $left, $failure] = $this->issueReceipts($held);
                $receipts = [...$receipts, ...$issued];
                $held = $left;
                if ($failure !== null) {
                    $notes[] = 'Ricevuta non emessa: '.$failure;
                }
            }
            $this->table()->where('id', $paymentId)->update([
                'status' => $notes === [] ? 'settled' : 'review', 'paid_cents' => $paidCents, 'paid_at' => now(), 'updated_at' => now(),
                'receipts' => json_encode(array_values(array_unique($receipts)), JSON_THROW_ON_ERROR), 'error' => $notes === [] ? null : mb_substr(implode(' ', $notes), 0, 1000),
                'held_transactions' => json_encode($held, JSON_THROW_ON_ERROR),
            ]);
            $this->audit->record($notes === [] ? 'payment.settled' : 'payment.review', 'app.online_payments', $paymentId, ['cents' => $paidCents, 'receipts' => count($receipts)]);
            // Chi ha donato dalla pagina pubblica non ha l'area soci: la ricevuta gli arriva per email (come prima: contano solo gli errori veri).
            if ($errors === [] && $receipts !== [] && in_array(true, array_column($p['items'], 'public'), true)) {
                $mailTo = [$p['person_id'], array_values(array_unique($receipts))];
            }
        });
        if ($mailTo !== null) {
            $this->mailDonationReceipts($paymentId, $mailTo[0], $mailTo[1], $paidCents);
        }
    }

    /**
     * L'incasso della quota di una domanda è arrivato: si trattiene (held) finché la segreteria decide. Se nel frattempo la
     * domanda è stata accolta la quota entra subito in prima nota; se è stata respinta (o non c'è più) o l'importo non torna,
     * il pagamento passa «da controllare» e si restituisce.
     *
     * @param  Payment  $p
     */
    private function holdApplication(array $p, int $paidCents): void
    {
        $applicationId = (string) $p['application_id'];
        $info = $this->app->make(ApplicationQuota::class)->quotaInfo($applicationId);
        $error = null;
        if ($paidCents !== $p['amount_cents']) {
            $error = 'Incassati '.self::euro($paidCents).' invece di '.self::euro($p['amount_cents']).': da controllare.';
        } elseif ($info === null || $info['status'] === 'rejected') {
            $error = self::APPLICATION_REFUND;
        }
        $this->table()->where('id', $p['id'])->update([
            'status' => $error === null ? 'held' : 'review', 'paid_cents' => $paidCents, 'paid_at' => now(), 'updated_at' => now(), 'error' => $error,
        ]);
        $this->audit->record($error === null ? 'payment.held' : 'payment.review', 'app.online_payments', $p['id'], ['cents' => $paidCents]);
        if ($error === null && $info !== null && $info['status'] === 'approved' && $info['person_id'] !== null) {
            $held = $this->find($p['id']);
            if ($held !== null) {
                $this->bookApplication($held, $info['person_id']);
            }
        }
    }

    /**
     * Domanda accolta: la quota trattenuta entra in prima nota sulla scheda nuova, come se la segreteria l'avesse incassata, e
     * il pagamento diventa quello normale della persona. Se non si può (quota non più dovuta, importo diverso, conto mancante) il
     * pagamento resta «da controllare», con il motivo.
     *
     * @return string|null il numero di ricevuta
     */
    public function settleApplication(string $applicationId, string $personId): ?string
    {
        $receipt = null;
        foreach ($this->table()->where('application_id', $applicationId)->where('status', 'held')->pluck('id') as $id) {
            if (! is_string($id)) {
                continue;
            }
            $receipt = $this->connection()->transaction(function () use ($id, $personId, $receipt): ?string {
                $this->table()->where('id', $id)->lockForUpdate()->first(['id']);
                $p = $this->find($id);

                return $p !== null && $p['status'] === 'held' ? ($this->bookApplication($p, $personId) ?? $receipt) : $receipt;
            });
        }

        return $receipt;
    }

    /**
     * @param  Payment  $p  trattenuto (held), con la quota già incassata dal gestore
     * @return string|null il numero di ricevuta
     */
    private function bookApplication(array $p, string $personId): ?string
    {
        $accountId = $this->settings()?->account_id;
        $paid = $p['paid_cents'] ?? 0;
        $due = null;
        foreach ($this->dues([$personId]) as $d) {
            if (str_starts_with($d['key'], 'q:')) {
                $due = $d;
                break;
            }
        }
        $module = $due === null ? null : $this->owner($due['key']);
        $problem = null;
        if ($accountId === null) {
            $problem = 'Manca il conto degli incassi online nelle impostazioni.';
        } elseif ($due === null || $module === null) {
            $problem = 'La quota non risulta più dovuta (già pagata o non prevista): controlla e, se serve, restituiscila.';
        } elseif ($due['amount_cents'] !== $paid) {
            $problem = 'Pagati '.self::euro($paid).' con la domanda, ma la quota è di '.self::euro($due['amount_cents']).': da controllare.';
        }
        $receipt = null;
        if ($problem === null && $due !== null && $module !== null) {
            try {
                $receipt = $this->connection()->transaction(fn (): ?string => $module->settle($due['key'], $paid, (string) $accountId, now('Europe/Rome')->toDateString(), $p['provider'], true));
            } catch (Throwable $e) {
                $problem = 'Quota della domanda non registrata: '.($e instanceof InvalidArgumentException ? $e->getMessage() : 'errore imprevisto').'.';
            }
        }
        if ($problem !== null || $due === null) {
            $this->table()->where('id', $p['id'])->update(['status' => 'review', 'person_id' => $personId, 'error' => mb_substr($problem ?? 'Quota non registrata.', 0, 1000), 'updated_at' => now()]);
            $this->audit->record('payment.review', 'app.online_payments', $p['id'], ['cents' => $paid]);

            return null;
        }
        $item = ['key' => $due['key'], 'person_id' => $personId, 'group' => $due['group'], 'label' => $due['label'], 'amount_cents' => $paid, 'donation' => false, 'public' => false];
        $this->table()->where('id', $p['id'])->update([
            'status' => 'settled', 'person_id' => $personId, 'updated_at' => now(), 'error' => null,
            'items' => json_encode([$item], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'receipts' => json_encode($receipt === null ? [] : [$receipt], JSON_THROW_ON_ERROR),
        ]);
        $this->audit->record('payment.settled', 'app.online_payments', $p['id'], ['cents' => $paid, 'receipts' => $receipt === null ? 0 : 1, 'application' => true]);

        return $receipt;
    }

    /**
     * Domanda respinta: i pagamenti trattenuti passano «da controllare», da restituire a chi li ha fatti (dalla pagina dei
     * pagamenti online, con «rimborsa»). @return int quanti
     */
    public function refundDueApplication(string $applicationId): int
    {
        $n = $this->table()->where('application_id', $applicationId)->where('status', 'held')->update(['status' => 'review', 'error' => self::APPLICATION_REFUND, 'updated_at' => now()]);
        if ($n > 0) {
            $this->audit->record('payment.refund_due', 'app.applications', $applicationId, ['payments' => $n]);
        }

        return $n;
    }

    /**
     * L'ultimo pagamento già incassato della quota di una domanda.
     *
     * @return array{cents: int, status: string, provider: string}|null
     */
    public function applicationPaid(string $applicationId): ?array
    {
        $r = $this->table()->where('application_id', $applicationId)->whereIn('status', ['held', 'settled', 'review'])->whereNotNull('paid_cents')->orderByDesc('paid_at')->first(['paid_cents', 'status', 'provider']);

        return $r !== null && is_numeric($r->paid_cents ?? null) && is_string($r->status ?? null) && is_string($r->provider ?? null)
            ? ['cents' => (int) $r->paid_cents, 'status' => $r->status, 'provider' => $r->provider] : null;
    }

    /**
     * Pagina pubblica di ritorno dalla quota: si chiede al servizio com'è andata.
     *
     * @return Payment|null
     */
    public function confirmApplication(string $paymentId, string $applicationId): ?array
    {
        $p = Str::isUuid($paymentId) ? $this->find($paymentId) : null;
        if ($p === null || $p['application_id'] !== $applicationId) {
            return null;
        }

        return $this->confirm($paymentId, null);
    }

    /** Chi ha fatto domanda ha rinunciato sulla pagina del servizio. */
    public function cancelApplication(string $paymentId, string $applicationId): void
    {
        if (Str::isUuid($paymentId)) {
            $this->table()->where('id', $paymentId)->where('application_id', $applicationId)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
        }
    }

    /**
     * Emette le ricevute dei movimenti in attesa, una per gruppo (una per voce). Si ferma al primo errore.
     *
     * @param  list<list<string>>  $groups
     * @return array{0: list<string>, 1: list<list<string>>, 2: string|null} ricevute emesse, gruppi ancora in attesa, errore
     */
    private function issueReceipts(array $groups): array
    {
        $issued = [];
        foreach ($groups as $i => $group) {
            try {
                $label = $this->ledger->issueReceipt($group);
            } catch (LedgerError $e) {
                return [$issued, array_values(array_slice($groups, $i)), $e->getMessage()];
            }
            if ($label !== null) {
                $issued[] = $label;
            }
        }

        return [$issued, [], null];
    }

    /**
     * La ricevuta della donazione pubblica in PDF, a chi ha donato: in coda come posta massiva (SendPaymentMail), così oltre
     * il limite orario aspetta invece di perdersi. Se l'email non c'è o alla fine non parte resta nel registro azioni: la
     * segreteria la manda a mano dalla ricevuta.
     *
     * @param  list<string>  $numbers  «numero/anno»
     */
    private function mailDonationReceipts(string $paymentId, string $personId, array $numbers, int $cents): void
    {
        $this->queueMail(SendPaymentMail::receipts($this->context->require()->id, $paymentId, $personId, $cents, $numbers), 'receipt');
    }

    /**
     * Manda la ricevuta della donazione (dal lavoro in coda). Senza email lo scrive nel registro; un errore torna al lavoro,
     * che riprova.
     *
     * @param  list<string>  $numbers  «numero/anno»
     */
    public function deliverDonationReceipts(string $paymentId, string $personId, array $numbers, int $cents): void
    {
        $email = $this->emailOf($personId);
        if ($email === null) {
            $this->audit->record('payment.receipt_mail_skipped', 'app.online_payments', $paymentId, ['why' => 'no_email']);

            return;
        }
        $files = [];
        foreach ($numbers as $label) {
            if (preg_match('#^(\d+)/(\d{4})$#', $label, $m) !== 1) {
                continue;
            }
            $id = $this->connection()->table('app.receipts')->where('number', (int) $m[1])->where('year', (int) $m[2])->value('id');
            $pdf = is_string($id) ? $this->app->make(MemberReceipts::class)->pdf($id, [$personId]) : null;
            if ($pdf !== null) {
                $files[] = $pdf;
            }
        }
        if ($files === []) {
            throw new RuntimeException('Ricevuta non trovata.');
        }
        $contacts = $this->app->make(OrgContacts::class)->all();
        $org = $this->connection()->table('app.orgs')->value('name');
        $this->app->make(Mailer::class)->to($email)->send(new DonationReceiptMail(is_string($org) ? $org : '', $this->profiles->card($personId)['first_name'] ?? '', self::euro($cents), implode(', ', $numbers), $files, $contacts['email'] ?? null, $contacts['phone'] ?? null));
        $this->audit->record('payment.receipt_mail_sent', 'app.online_payments', $paymentId, []);
    }

    /** Mette in coda un'email del pagamento; se nemmeno la coda risponde resta nel registro azioni. true = in coda. */
    private function queueMail(SendPaymentMail $job, string $kind): bool
    {
        if ($this->emailOf($job->personId) === null) {
            $this->audit->record('payment.'.$kind.'_mail_skipped', 'app.online_payments', $job->paymentId, ['why' => 'no_email']);

            return false;
        }
        try {
            Bus::dispatch($job);
        } catch (Throwable) {
            $this->audit->record('payment.'.$kind.'_mail_skipped', 'app.online_payments', $job->paymentId, ['why' => 'queue_failed']);

            return false;
        }

        return true;
    }

    private function emailOf(string $personId): ?string
    {
        $email = $this->profiles->details($personId)['email'] ?? null;
        if (! is_string($email) || $email === '') {
            // Chi ha pagato la quota con la domanda non ha una scheda: l'indirizzo è quello della domanda (l'identificativo è suo).
            $email = $this->app->make(ApplicationQuota::class)->quotaInfo($personId)['email'] ?? null;
        }

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * Pagina pubblica di ritorno dalla donazione: si chiede al servizio com'è andata, come per il socio.
     *
     * @return Payment|null
     */
    public function confirmPublic(string $paymentId): ?array
    {
        $p = Str::isUuid($paymentId) ? $this->find($paymentId) : null;
        if ($p === null || $p['application_id'] !== null || ! in_array(true, array_column($p['items'], 'public'), true)) {
            return null;
        }

        return $this->confirm($paymentId, $p['person_id']);
    }

    /** Il donatore ha rinunciato sulla pagina del servizio. */
    public function cancelPublic(string $paymentId): void
    {
        $p = Str::isUuid($paymentId) ? $this->find($paymentId) : null;
        if ($p !== null && $p['application_id'] === null && in_array(true, array_column($p['items'], 'public'), true)) {
            $this->cancel($paymentId, $p['person_id']);
        }
    }

    /**
     * @param  list<string>|null  $personIds  null = tutti (gestionale)
     * @return list<Payment>
     */
    public function list(?array $personIds, int $limit = 100): array
    {
        $q = $this->table()->orderByDesc('created_at')->limit($limit);
        if ($personIds !== null) {
            $q->whereIn('person_id', $personIds);
        }

        return array_values(array_filter(array_map(fn (object $r): ?array => $this->row($r), $q->get()->all())));
    }

    /**
     * Che cosa resta in piedi dopo uno storno: prenotazioni di risorse («r:») e iscrizioni ad attività o eventi
     * («m:», «e:», «b:»). Le quote associative no: lo storno annulla la tessera.
     *
     * @param  list<Due>  $items
     * @return array{reservation: bool, enrollment: bool}
     */
    public static function stays(array $items): array
    {
        $out = ['reservation' => false, 'enrollment' => false];
        foreach ($items as $i) {
            if (str_starts_with($i['key'], 'r:')) {
                $out['reservation'] = true;
            } elseif (preg_match('/^[meb]:/', $i['key']) === 1) {
                $out['enrollment'] = true;
            }
        }

        return $out;
    }

    /**
     * Le frasi di gestionale per quel pagamento (vuoto se non c'è nulla che resti in piedi).
     *
     * @param  list<Due>  $items
     */
    public static function staysNote(array $items): string
    {
        $s = self::stays($items);

        return trim(($s['reservation'] ? self::STAYS_RESERVATION : '').' '.($s['enrollment'] ? self::STAYS_ENROLLMENT : ''));
    }

    /**
     * Restituisce soldi al socio: l'ordine di rimborso parte verso Stripe o PayPal, resta nel registro e il socio riceve
     * un'email. Con $cents si restituisce una parte dei soldi non registrati di un pagamento «da controllare».
     * Con $cents null è il gesto unico per un pagamento già registrato: si stornano le sue ricevute in prima nota (che
     * annullano anche le tessere) e si restituisce tutto quello che resta; se lo storno non è possibile (anno fiscale
     * chiuso) non si rimborsa nulla, e se il rimborso non riesce anche lo storno viene annullato.
     */
    public function refund(string $paymentId, ?int $cents, string $reason, string $orgName): bool
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new MemberAccessError('Scrivi il motivo del rimborso: lo leggerà il socio.');
        }
        $void = $cents === null;

        // 1. Breve: controlli e promemoria «rimborso in corso» (con la chiave che lo rende ripetibile senza doppioni).
        $plan = $this->connection()->transaction(function () use ($paymentId, $cents, $void): array {
            $row = $this->table()->where('id', $paymentId)->lockForUpdate()->first();
            $p = $row === null ? null : $this->find($paymentId);
            $allowed = $void ? ['settled', 'review'] : ['review'];
            if ($row === null || $p === null || ! in_array($p['status'], $allowed, true) || $p['provider_ref'] === null || $p['paid_cents'] === null) {
                throw new MemberAccessError($void ? 'Si rimborsano solo i pagamenti già incassati.' : 'Si rimborsano solo i pagamenti «da controllare» già incassati.');
            }
            if (! in_array($p['provider'], ['stripe', 'paypal'], true)) {
                throw new MemberAccessError('Questo pagamento è passato da '.(in_array($p['provider'], ['satispay', 'sumup'], true) ? self::label($p['provider'], true) : 'un altro gestore').': il rimborso si fa dall\'app o dal pannello del gestore, poi lo si registra a mano in prima nota.');
            }
            $done = is_numeric($row->refunded_cents ?? null) ? (int) $row->refunded_cents : 0;
            $left = $p['paid_cents'] - $done;
            if ($void && $p['receipts'] === [] && $p['held'] === []) {
                throw new MemberAccessError('Questo pagamento non ha voci registrate: usa «rimborsa» con l\'importo.');
            }
            $amount = $void ? $left : (int) $cents;
            if ($amount < self::MIN_CENTS || $amount > $left) {
                throw new MemberAccessError('Importo non valido: si può restituire da 0,50 € a '.self::euro(max(0, $left)).'.');
            }
            $pending = is_numeric($row->refund_pending_cents ?? null) ? (int) $row->refund_pending_cents : null;
            if ($pending !== null && $pending !== $amount) {
                throw new MemberAccessError('C\'è un rimborso di '.self::euro($pending).' di cui non si sa l\'esito: controlla sul pannello di '.($p['provider'] === 'stripe' ? 'Stripe' : 'PayPal').' e ripeti quello stesso importo, senza cambiarlo.');
            }
            if ($void) {
                $this->assertVoidable($p['receipts'], $p['held']);
            }
            $key = 'refund-'.$paymentId.'-'.$done.'-'.$amount;
            $this->table()->where('id', $paymentId)->update(['refund_pending_cents' => $amount, 'refund_key' => $key, 'updated_at' => now()]);

            return ['p' => $p, 'done' => $done, 'amount' => $amount, 'key' => $key];
        });
        $p = $plan['p'];
        $amount = $plan['amount'];
        $providerRef = (string) $p['provider_ref'];

        // 2. La chiamata al gestore, senza transazione e senza blocchi sui conti.
        $settings = $this->settings() ?? throw new MemberAccessError('Mancano le impostazioni dei pagamenti online.');
        try {
            $refundId = $p['provider'] === 'stripe'
                ? $this->stripe->refund((string) $settings->stripe_secret, $providerRef, $amount, $plan['key'])
                : $this->paypal->refund($settings->paypal_live, (string) $settings->paypal_client_id, (string) $settings->paypal_secret, $providerRef, $amount, $plan['key']);
        } catch (ConnectionException|GatewayUnknown) {
            // Il gestore non ha risposto: il rimborso può essere partito. Non si annulla in silenzio: resta il promemoria, e
            // ripetendo lo stesso importo la chiave identica evita un secondo rimborso.
            $this->table()->where('id', $paymentId)->update(['error' => mb_substr(trim(($p['error'] ?? '').' Rimborso di '.self::euro($amount).': il gestore non ha risposto, esito da verificare.'), 0, 1000), 'updated_at' => now()]);
            $this->audit->record('payment.refund_unknown', 'app.online_payments', $paymentId, ['cents' => $amount, 'provider' => $p['provider']]);
            throw new MemberAccessError('Il gestore dei pagamenti non ha risposto: non si sa se il rimborso di '.self::euro($amount).' è partito, e nulla è stato annullato. Controlla sul pannello di '.($p['provider'] === 'stripe' ? 'Stripe' : 'PayPal').': se non risulta, ripeti il rimborso con lo stesso importo (non viene fatto due volte).');
        } catch (RuntimeException $e) {
            $this->table()->where('id', $paymentId)->update(['refund_pending_cents' => null, 'refund_key' => null, 'updated_at' => now()]);
            throw new MemberAccessError('Rimborso non riuscito: '.$e->getMessage().($void ? ' Nulla è stato annullato: ricevute e tessere sono come prima.' : ''));
        }

        // 3. Registrazione: storno delle ricevute (se richiesto), importo restituito, registro azioni.
        $voidError = null;
        $sent = $this->connection()->transaction(function () use ($paymentId, $plan, $p, $amount, $refundId, $reason, $void, &$voidError): ?array {
            $row = $this->table()->where('id', $paymentId)->lockForUpdate()->first();
            $done = $row !== null && is_numeric($row->refunded_cents ?? null) ? (int) $row->refunded_cents : 0;
            if ($row === null || $done !== $plan['done']) {
                return null; // già registrato da un'altra richiesta identica
            }
            if ($void) {
                try {
                    $this->voidReceipts($p['receipts'], $p['held'], $reason);
                } catch (MemberAccessError $e) {
                    $voidError = $e->getMessage();
                }
            }
            $note = 'Restituiti '.self::euro($amount).' al socio.'.($voidError !== null ? ' L\'annullamento in prima nota non è riuscito: fallo a mano.' : '');
            $update = ['refunded_cents' => $done + $amount, 'refunded_at' => now(), 'updated_at' => now(), 'refund_pending_cents' => null, 'refund_key' => null,
                'error' => mb_substr(trim(($p['error'] ?? '').' '.$note), 0, 1000)];
            if ($p['status'] === 'settled' || $p['receipts'] !== [] || $p['held'] !== []) {
                $update += ['status' => 'settled', 'reviewed_at' => now()];
            }
            if ($void && $voidError === null) {
                $update += ['held_transactions' => '[]']; // i movimenti in attesa di ricevuta sono stati stornati
            }
            $this->table()->where('id', $paymentId)->update($update);
            $this->audit->record('payment.refunded', 'app.online_payments', $paymentId, ['cents' => $amount, 'provider' => $p['provider'], 'refund' => $refundId, 'voided' => $void && $voidError === null]);

            return ['person_id' => $p['person_id'] !== '' ? $p['person_id'] : (string) $p['application_id'], 'cents' => $amount, 'date' => $p['created_at'],
                'stays' => $void && $voidError === null ? self::stays($p['items']) : ['reservation' => false, 'enrollment' => false]];
        });
        if ($sent === null) {
            return false;
        }
        $mailed = $this->tellMember($paymentId, $sent['person_id'], $sent['cents'], $sent['date'], $reason, $orgName, $sent['stays']);
        if ($voidError !== null) {
            throw new MemberAccessError('Il rimborso di '.self::euro($amount).' è stato fatto'.($mailed ? ' e il socio riceverà l\'avviso per email' : '').', ma l\'annullamento in prima nota no: '.$voidError.' Annullalo a mano dalla prima nota.'
                .($mailed ? '' : ' Il socio non ha un\'email o l\'invio non è riuscito: avvisalo tu.'));
        }

        return $mailed;
    }

    /**
     * Prima di toccare il gestore: lo storno delle ricevute deve essere possibile (anno fiscale aperto).
     *
     * @param  list<string>  $receipts
     * @param  list<list<string>>  $held  movimenti ancora senza ricevuta
     */
    private function assertVoidable(array $receipts, array $held): void
    {
        $heldIds = array_merge(...$held);
        if ($heldIds !== []) {
            $closed = $this->connection()->table('app.transactions as t')
                ->join('app.fiscal_years as f', static fn (JoinClause $j) => $j->on('f.org_id', '=', 't.org_id')->on('f.year', '=', 't.fiscal_year'))
                ->whereIn('t.id', $heldIds)->whereNull('t.voided_at')->where('f.status', 'closed')->value('f.year');
            if ($closed !== null) {
                throw new MemberAccessError('Non si può annullare l\'incasso: l\'anno fiscale '.(is_numeric($closed) ? (int) $closed : '').' è chiuso, va riaperto. Il rimborso non è stato fatto.');
            }
        }
        foreach ($receipts as $label) {
            if (preg_match('#^(\d+)/(\d{4})$#', $label, $m) !== 1) {
                continue;
            }
            $receipt = $this->connection()->table('app.receipts')->where('number', (int) $m[1])->where('year', (int) $m[2])->first(['id', 'voided_at']);
            if ($receipt === null || ($receipt->voided_at ?? null) !== null || ! is_string($receipt->id ?? null)) {
                continue;
            }
            $closed = $this->connection()->table('app.transactions as t')
                ->join('app.fiscal_years as f', static fn (JoinClause $j) => $j->on('f.org_id', '=', 't.org_id')->on('f.year', '=', 't.fiscal_year'))
                ->where('t.receipt_id', $receipt->id)->whereNull('t.voided_at')->where('f.status', 'closed')->value('f.year');
            if ($closed !== null) {
                throw new MemberAccessError('Non si può annullare la ricevuta '.$label.': l\'anno fiscale '.(is_numeric($closed) ? (int) $closed : '').' è chiuso, va riaperto. Il rimborso non è stato fatto.');
            }
        }
    }

    /**
     * Storna in prima nota gli incassi delle ricevute indicate («numero/anno»): annullano anche le tessere.
     *
     * @param  list<string>  $receipts
     * @param  list<list<string>>  $held  movimenti ancora senza ricevuta: si stornano anche questi
     */
    private function voidReceipts(array $receipts, array $held, string $reason): void
    {
        foreach (array_merge(...$held) as $txId) {
            if ($this->connection()->table('app.transactions')->where('id', $txId)->whereNull('voided_at')->doesntExist()) {
                continue;
            }
            try {
                $this->ledger->void($txId, mb_substr('Rimborso del pagamento online: '.$reason, 0, 255));
            } catch (LedgerError $e) {
                throw new MemberAccessError('Non si può annullare l\'incasso: '.$e->getMessage().' Il rimborso non è stato fatto.');
            }
        }
        foreach ($receipts as $label) {
            if (preg_match('#^(\d+)/(\d{4})$#', $label, $m) !== 1) {
                continue;
            }
            $receipt = $this->connection()->table('app.receipts')->where('number', (int) $m[1])->where('year', (int) $m[2])->first(['id', 'voided_at']);
            if ($receipt === null || ($receipt->voided_at ?? null) !== null || ! is_string($receipt->id ?? null)) {
                continue;
            }
            // Si annulla ogni riga: annullarne una sola non tocca più le altre righe della stessa ricevuta.
            foreach ($this->connection()->table('app.transactions')->where('receipt_id', $receipt->id)->whereNull('voided_at')->pluck('id') as $tx) {
                if (! is_string($tx)) {
                    continue;
                }
                try {
                    $this->ledger->void($tx, mb_substr('Rimborso del pagamento online: '.$reason, 0, 255));
                } catch (LedgerError $e) {
                    throw new MemberAccessError('Non si può annullare la ricevuta '.$label.': '.$e->getMessage().' Il rimborso non è stato fatto.');
                }
            }
        }
    }

    /**
     * Email al socio: importo, motivo e tempi di accredito, in coda come posta massiva (SendPaymentMail). Se non c'è
     * l'email o alla fine non parte, il rimborso resta valido e si scrive nel registro. true = avviso in partenza.
     *
     * @param  array{reservation: bool, enrollment: bool}  $stays
     */
    private function tellMember(string $paymentId, string $personId, int $cents, string $createdAt, string $reason, string $orgName, array $stays): bool
    {
        $notes = array_values(array_filter([$stays['reservation'] ? self::MAIL_RESERVATION : null, $stays['enrollment'] ? self::MAIL_ENROLLMENT : null]));

        return $this->queueMail(SendPaymentMail::refund($this->context->require()->id, $paymentId, $personId, $cents, date('d/m/Y', (int) strtotime($createdAt)), mb_substr($reason, 0, 200), $orgName, $notes), 'refund');
    }

    /**
     * Manda l'avviso di rimborso (dal lavoro in coda). Senza email lo scrive nel registro; un errore torna al lavoro, che riprova.
     *
     * @param  list<string>  $notes
     */
    public function deliverRefundNotice(string $paymentId, string $personId, int $cents, string $paidOn, string $reason, string $orgName, array $notes): void
    {
        $email = $this->emailOf($personId);
        if ($email === null) {
            $this->audit->record('payment.refund_mail_skipped', 'app.online_payments', $paymentId, ['why' => 'no_email']);

            return;
        }
        // L'avviso è una conseguenza automatica del rimborso: parte sempre; senza i contatti della segreteria esce senza indirizzo di risposta né riga contatti.
        $contacts = $this->app->make(OrgContacts::class)->all();
        $this->app->make(Mailer::class)->to($email)->send(new PaymentRefunded($orgName, self::euro($cents), $paidOn, $reason, $contacts['email'] ?? null, $contacts['phone'] ?? null, $notes));
        $this->audit->record('payment.refund_mail_sent', 'app.online_payments', $paymentId, []);
    }

    /**
     * La segreteria ha controllato un pagamento «da controllare»: nascono le ricevute dei movimenti in attesa (una per voce),
     * una volta sola, ma solo se il pagamento è pagato, non rimborsato e senza un rimborso da fare: se i soldi sono stati
     * restituiti prima la ricevuta non nasce mai. Se non si può emettere (anno fiscale chiuso) il pagamento resta da controllare.
     */
    public function markReviewed(string $paymentId): void
    {
        $this->connection()->transaction(function () use ($paymentId): void {
            $row = $this->table()->where('id', $paymentId)->lockForUpdate()->first();
            $p = $row === null ? null : $this->find($paymentId);
            if ($row === null || $p === null || $p['status'] !== 'review') {
                throw new MemberAccessError('Pagamento non trovato o già controllato.');
            }
            $returned = $p['refunded_cents'] > 0 || ($row->refund_pending_cents ?? null) !== null || $p['paid_cents'] === null || $p['paid_cents'] <= 0;
            [$issued, $left, $failure] = $returned ? [[], [], null] : $this->issueReceipts($p['held']);
            if ($failure !== null) {
                throw new MemberAccessError('La ricevuta non si può emettere: '.$failure);
            }
            $this->table()->where('id', $paymentId)->update([
                'status' => 'settled', 'reviewed_at' => now(), 'updated_at' => now(), 'held_transactions' => json_encode($left, JSON_THROW_ON_ERROR),
                'receipts' => json_encode(array_values(array_unique([...$p['receipts'], ...$issued])), JSON_THROW_ON_ERROR),
            ]);
            $this->audit->record('payment.reviewed', 'app.online_payments', $paymentId, ['receipts' => count($issued), 'returned' => $returned]);
        });
    }

    /** @return Payment|null */
    public function find(string $id): ?array
    {
        $r = Str::isUuid($id) ? $this->table()->where('id', $id)->first() : null;

        return $r === null ? null : $this->row($r);
    }

    /** @return Payment|null */
    private function row(object $r): ?array
    {
        if (! is_string($r->id ?? null) || (! is_string($r->person_id ?? null) && ! is_string($r->application_id ?? null)) || ! is_string($r->items ?? null) || ! is_string($r->receipts ?? null)) {
            return null;
        }
        $items = json_decode($r->items, true);
        $receipts = json_decode($r->receipts, true);
        $heldRaw = json_decode(is_string($r->held_transactions ?? null) ? $r->held_transactions : '[]', true);
        $held = [];
        foreach (is_array($heldRaw) ? $heldRaw : [] as $group) {
            $ids = array_values(array_filter(is_array($group) ? $group : [], is_string(...)));
            if ($ids !== []) {
                $held[] = $ids;
            }
        }
        $clean = [];
        foreach (is_array($items) ? $items : [] as $i) {
            if (is_array($i) && is_string($i['key'] ?? null) && is_string($i['person_id'] ?? null) && is_string($i['label'] ?? null) && is_int($i['amount_cents'] ?? null)) {
                $clean[] = ['key' => $i['key'], 'person_id' => $i['person_id'], 'group' => is_string($i['group'] ?? null) ? $i['group'] : '', 'label' => $i['label'], 'amount_cents' => $i['amount_cents'],
                    'donation' => ($i['donation'] ?? false) === true, 'public' => ($i['public'] ?? false) === true];
            }
        }

        return [
            'id' => $r->id, 'person_id' => is_string($r->person_id ?? null) ? $r->person_id : '', 'application_id' => is_string($r->application_id ?? null) ? $r->application_id : null, 'provider' => is_string($r->provider ?? null) ? $r->provider : '', 'status' => is_string($r->status ?? null) ? $r->status : '',
            'amount_cents' => is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0, 'paid_cents' => is_numeric($r->paid_cents ?? null) ? (int) $r->paid_cents : null,
            'items' => $clean, 'receipts' => array_values(array_filter(is_array($receipts) ? $receipts : [], is_string(...))), 'held' => $held,
            'provider_ref' => is_string($r->provider_ref ?? null) ? $r->provider_ref : null, 'error' => is_string($r->error ?? null) ? $r->error : null,
            'refunded_cents' => is_numeric($r->refunded_cents ?? null) ? (int) $r->refunded_cents : 0,
            'created_at' => is_string($r->created_at ?? null) ? $r->created_at : '',
        ];
    }

    /** @return list<PayableDues> */
    private function modules(): array
    {
        $out = [];
        foreach ($this->app->tagged(PayableDues::TAG) as $m) {
            if ($m instanceof PayableDues) {
                $out[] = $m;
            }
        }

        return $out;
    }

    /**
     * La voce è ancora dovuta, per almeno l'importo pagato?
     *
     * @param  Due  $item
     */
    private static function stillDue(PayableDues $module, array $item): bool
    {
        foreach ($module->dues([$item['person_id']]) as $due) {
            if ($due['key'] === $item['key']) {
                return $due['amount_cents'] >= $item['amount_cents'];
            }
        }

        return false;
    }

    private function owner(string $key): ?PayableDues
    {
        foreach ($this->modules() as $m) {
            if ($m->owns($key)) {
                return $m;
            }
        }

        return null;
    }

    private static function euro(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' €';
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table('app.online_payments');
    }

    private function events(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table('app.payment_webhook_events');
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
