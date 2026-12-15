<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Models\PaymentSettings;
use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Payments\PayPalGateway;
use App\Modules\AreaSoci\Payments\SatispayGateway;
use App\Modules\AreaSoci\Payments\StripeGateway;
use App\Modules\AreaSoci\Payments\SumUpGateway;
use App\Modules\AreaSoci\Services\MemberAccessError;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\BankTransfer;
use App\Modules\Core\Contracts\DonationInvites;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDonations;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

/** Gestionale: i conti Stripe e PayPal dell'associazione e l'elenco dei pagamenti online dei soci. */
final readonly class PaymentSettingsController
{
    public function __construct(
        private OnlinePayments $payments,
        private Ledger $ledger,
        private StripeGateway $stripe,
        private PayPalGateway $paypal,
        private SatispayGateway $satispay,
        private SumUpGateway $sumup,
        private OrgContext $context,
        private DatabaseManager $db,
        private OrgDonations $donations,
        private OrgSettings $orgSettings,
        private BankTransfer $bank,
        private AddOns $addOns,
    ) {}

    /** La spunta «Aggiungi X € per una donazione» al pagamento (spenta di default) e l'importo che l'associazione propone. */
    public function donations(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['checkout' => ['boolean'], 'deductible' => ['boolean'], 'amount' => ['nullable', 'string', 'max:12'],
            'invite_event' => ['boolean'], 'invite_confirm' => ['boolean'], 'invite_area' => ['boolean'], 'invite_email' => ['boolean']]));
        $raw = str_replace(',', '.', trim(Input::optionalString($data, 'amount') ?? ''));
        $cents = $raw === '' ? OrgDonations::DEFAULT_AMOUNT : (is_numeric($raw) ? (int) round((float) $raw * 100) : 0);
        if ($cents < OrgDonations::MIN_CENTS || $cents > OrgDonations::MAX_CENTS) {
            throw ValidationException::withMessages(['amount' => 'L\'importo proposto va da 1 € a 1.000 €.']);
        }
        $this->orgSettings->set(OrgDonations::CHECKOUT, Input::bool($data, 'checkout', false));
        $this->orgSettings->set(OrgDonations::DEDUCTIBLE, Input::bool($data, 'deductible', false));
        $this->orgSettings->set(OrgDonations::AMOUNT, $cents);
        foreach (DonationInvites::SPOTS as $spot) {
            $this->orgSettings->set(OrgDonations::INVITE_PREFIX.$spot, Input::bool($data, 'invite_'.$spot, false));
        }

        return back()->with('status', 'Donazioni salvate.');
    }

    public function index(Request $request): Response
    {
        $s = $this->payments->settings();
        $names = [];
        $list = $this->payments->list(null, 200);
        foreach ($this->db->connection($this->context->require()->connection)->table('app.people')->whereIn('id', array_values(array_unique(array_filter(array_column($list, 'person_id'), static fn (string $id): bool => $id !== ''))))->get(['id', 'first_name', 'last_name']) as $p) {
            if (is_string($p->id ?? null)) {
                $names[$p->id] = trim((is_string($p->last_name ?? null) ? $p->last_name : '').' '.(is_string($p->first_name ?? null) ? $p->first_name : ''));
            }
        }

        return Inertia::render('AreaSoci/PagamentiOnline', [
            'settings' => [
                'stripe_enabled' => $s->stripe_enabled ?? false, 'stripe_secret_set' => $s?->stripe_secret !== null, 'stripe_webhook_set' => $s?->stripe_webhook !== null,
                'paypal_enabled' => $s->paypal_enabled ?? false, 'paypal_client_id' => $s->paypal_client_id ?? '', 'paypal_secret_set' => $s?->paypal_secret !== null,
                'paypal_live' => $s->paypal_live ?? false, 'satispay_enabled' => $s->satispay_enabled ?? false, 'satispay_live' => $s->satispay_live ?? false,
                'satispay_connected' => $s?->satispay_private_key !== null && $s->satispay_key_id !== null,
                'sumup_enabled' => $s->sumup_enabled ?? false, 'sumup_merchant_code' => $s->sumup_merchant_code ?? '', 'sumup_api_key_set' => $s?->sumup_api_key !== null, 'account_id' => $s->account_id ?? '', 'ready' => $this->payments->providers(),
            ],
            'donations' => ['checkout' => $this->donations->checkout(), 'deductible' => $this->donations->deductible(),
                'invite_event' => $this->donations->invite(DonationInvites::EVENT), 'invite_confirm' => $this->donations->invite(DonationInvites::CONFIRM),
                'invite_area' => $this->donations->invite(DonationInvites::AREA), 'invite_email' => $this->donations->invite(DonationInvites::EMAIL), 'amount' => number_format($this->donations->amountCents() / 100, 2, ',', '')],
            'bank' => ['enabled' => $this->orgSettings->get(BankTransfer::ENABLED) === true, 'in_reminders' => $this->orgSettings->get(BankTransfer::IN_REMINDERS) === true,
                'title' => $this->bank->title(), 'note' => $this->bank->note(), 'accounts' => $this->bank->accounts(), 'max' => BankTransfer::MAX_ACCOUNTS],
            'sumupOn' => $this->addOns->enabled(Feature::SumUp),
            'webhookUrl' => $this->webhookUrl(),
            'accounts' => $this->ledger->openAccounts(),
            'payments' => array_map(static fn (array $p): array => [
                'id' => $p['id'], 'date' => date('d/m/Y H:i', (int) strtotime($p['created_at'])), 'person' => $names[$p['person_id']] ?? ($p['application_id'] !== null ? 'Domanda di adesione' : ''), 'person_id' => $p['person_id'],
                'provider' => OnlinePayments::label($p['provider'], true), 'status' => $p['status'], 'amount' => Money::format($p['amount_cents']),
                'items' => implode(', ', array_column($p['items'], 'label')), 'receipts' => implode(', ', $p['receipts']), 'error' => $p['error'],
                'refundable' => $p['status'] === 'review' && $p['paid_cents'] !== null ? max(0, $p['paid_cents'] - $p['refunded_cents']) : 0, 'refunded' => Money::format($p['refunded_cents']), 'has_receipts' => $p['receipts'] !== [] || $p['held'] !== [], 'stays_note' => OnlinePayments::staysNote($p['items']),
                'voidable' => ($p['receipts'] !== [] || $p['held'] !== []) && in_array($p['status'], ['settled', 'review'], true) && $p['paid_cents'] !== null && $p['paid_cents'] - $p['refunded_cents'] > 0,
            ], $list),
            'canSettings' => $request->user()?->can('org.settings') ?? false,
            'canAccounting' => $request->user()?->can('accounting.edit') ?? false,
            'canRefund' => $request->user()?->can('accounting.refund') ?? false,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'stripe_enabled' => ['boolean'],
            'stripe_secret' => ['nullable', 'string', 'max:255', 'regex:/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/'],
            'stripe_webhook' => ['nullable', 'string', 'max:255', 'regex:/^whsec_[A-Za-z0-9]+$/'],
            'paypal_enabled' => ['boolean'],
            'paypal_client_id' => ['nullable', 'string', 'max:200'],
            'paypal_secret' => ['nullable', 'string', 'max:255'],
            'paypal_live' => ['boolean'],
            'satispay_enabled' => ['boolean'],
            'satispay_live' => ['boolean'],
            'sumup_enabled' => ['boolean'],
            'sumup_merchant_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9]+$/'],
            'sumup_api_key' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'account_id' => ['nullable', 'uuid'],
            'forget' => ['array'],
            'forget.*' => ['in:stripe_secret,stripe_webhook,paypal_secret,satispay_private_key,sumup_api_key'],
        ]));
        $account = Input::optionalString($data, 'account_id');
        if ($account !== null && ! in_array($account, array_column($this->ledger->openAccounts(), 'id'), true)) {
            throw ValidationException::withMessages(['account_id' => 'Conto non valido.']);
        }
        $s = $this->payments->settings() ?? new PaymentSettings;
        $newStripe = Input::optionalString($data, 'stripe_secret') !== null;
        $newPaypal = Input::optionalString($data, 'paypal_secret') !== null || (Input::optionalString($data, 'paypal_client_id') ?? '') !== (is_string($s->paypal_client_id ?? null) ? $s->paypal_client_id : '');
        $newSumup = Input::optionalString($data, 'sumup_api_key') !== null || (Input::optionalString($data, 'sumup_merchant_code') ?? '') !== (is_string($s->sumup_merchant_code ?? null) ? $s->sumup_merchant_code : '');
        $s->fill([
            'stripe_enabled' => Input::bool($data, 'stripe_enabled', false), 'paypal_enabled' => Input::bool($data, 'paypal_enabled', false),
            'paypal_client_id' => Input::optionalString($data, 'paypal_client_id'), 'paypal_live' => Input::bool($data, 'paypal_live', false), 'account_id' => $account,
            'satispay_enabled' => Input::bool($data, 'satispay_enabled', false), 'satispay_live' => Input::bool($data, 'satispay_live', false),
        ]);
        // Con l'interruttore di SumUp spento le sue impostazioni non si toccano (si possono solo togliere le chiavi).
        $sumupOn = $this->addOns->enabled(Feature::SumUp);
        if ($sumupOn) {
            $s->fill(['sumup_enabled' => Input::bool($data, 'sumup_enabled', false), 'sumup_merchant_code' => Input::optionalString($data, 'sumup_merchant_code')]);
        }
        // Un segreto vuoto resta com'è; si toglie solo chiedendolo.
        foreach (['stripe_secret', 'stripe_webhook', 'paypal_secret', 'sumup_api_key'] as $k) {
            $v = Input::optionalString($data, $k);
            if ($v !== null && ($k !== 'sumup_api_key' || $sumupOn)) {
                $s->setAttribute($k, $v);
            }
        }
        foreach (is_array($data['forget'] ?? null) ? $data['forget'] : [] as $k) {
            if (is_string($k)) {
                $s->setAttribute($k, null);
                if ($k === 'satispay_private_key') {
                    $s->setAttribute('satispay_key_id', null);
                }
            }
        }
        $s->save();

        // Subito dopo le chiavi nuove: prova della connessione e, per Stripe, webhook creato da solo.
        $done = [];
        $problems = [];
        if ($newStripe && is_string($s->stripe_secret) && $s->stripe_secret !== '') {
            try {
                $this->stripe->test($s->stripe_secret);
                $done[] = 'La connessione con Stripe funziona.';
                if (($s->stripe_webhook ?? '') === '') {
                    [$ok, $text] = $this->createStripeWebhook($s);
                    if ($ok) {
                        $done[] = $text;
                    } else {
                        $problems[] = $text;
                    }
                }
            } catch (Throwable $e) {
                $problems[] = 'La prova della connessione con Stripe non è riuscita: '.$e->getMessage();
            }
        }
        if ($newPaypal && is_string($s->paypal_client_id) && $s->paypal_client_id !== '' && is_string($s->paypal_secret) && $s->paypal_secret !== '') {
            try {
                $this->paypal->token($s->paypal_live ?? false, $s->paypal_client_id, $s->paypal_secret);
                $done[] = 'La connessione con PayPal funziona.';
            } catch (Throwable $e) {
                $problems[] = 'La prova della connessione con PayPal non è riuscita: '.$e->getMessage();
            }
        }

        if ($sumupOn && $newSumup && is_string($s->sumup_api_key) && $s->sumup_api_key !== '' && is_string($s->sumup_merchant_code) && $s->sumup_merchant_code !== '') {
            try {
                $this->sumup->test($s->sumup_api_key, $s->sumup_merchant_code);
                $done[] = 'La connessione con SumUp funziona.';
            } catch (Throwable $e) {
                $problems[] = 'La prova della connessione con SumUp non è riuscita: '.$e->getMessage();
            }
        }

        $back = back()->with('status', trim('Impostazioni dei pagamenti salvate. '.implode(' ', $done)));

        return $problems === [] ? $back : $back->withErrors(['ledger' => implode(' ', $problems)]);
    }

    /** @return array{0: bool, 1: string} se è riuscito e cosa dire */
    private function createStripeWebhook(PaymentSettings $s): array
    {
        try {
            $webhook = $this->stripe->createWebhook((string) $s->stripe_secret, $this->webhookUrl());
        } catch (Throwable $e) {
            return [false, 'Il webhook di Stripe non si è creato da solo ('.$e->getMessage().'): aggiungilo a mano come indicato sotto.'];
        }
        if ($webhook === null) {
            return [false, "Su Stripe c'è già un webhook per questo indirizzo: Stripe non mostra più il suo segreto, copialo a mano dal pannello di Stripe."];
        }
        $s->stripe_webhook = $webhook['secret'];
        $s->save();

        return [true, 'Il webhook di Stripe è stato creato.'];
    }

    private function webhookUrl(): string
    {
        $slug = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->value('slug');

        return StaffLinkController::baseUrl(is_string($slug) ? $slug : '').'/area/webhook/stripe';
    }

    public function test(string $provider): RedirectResponse
    {
        abort_if($provider === 'sumup' && ! $this->addOns->enabled(Feature::SumUp), 404);
        $s = $this->payments->settings();
        try {
            if ($provider === 'stripe') {
                $this->stripe->test((string) ($s->stripe_secret ?? throw new RuntimeException('Manca la chiave segreta di Stripe.')));
            } elseif ($provider === 'satispay') {
                $this->satispay->test($s->satispay_live ?? false, (string) ($s->satispay_key_id ?? throw new RuntimeException('Satispay non è ancora collegato.')),
                    (string) ($s->satispay_private_key ?? throw new RuntimeException('Satispay non è ancora collegato.')));
            } elseif ($provider === 'sumup') {
                $this->sumup->test((string) ($s->sumup_api_key ?? throw new RuntimeException('Manca la chiave di SumUp.')), (string) ($s->sumup_merchant_code ?? throw new RuntimeException('Manca il codice commerciante di SumUp.')));
            } else {
                $this->paypal->token($s->paypal_live ?? false, (string) ($s->paypal_client_id ?? throw new RuntimeException('Manca il Client ID di PayPal.')),
                    (string) ($s->paypal_secret ?? throw new RuntimeException('Manca il segreto di PayPal.')));
            }
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['ledger' => 'Prova non riuscita: '.$e->getMessage()]);
        }

        return back()->with('status', 'Prova riuscita: le chiavi funzionano.');
    }

    /** Collega Satispay: il codice di attivazione (monouso) registra la chiave pubblica; la privata si salva solo cifrata. */
    public function connectSatispay(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['token' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9]+$/'], 'live' => ['boolean']]));
        $live = Input::bool($data, 'live', false);
        try {
            $keys = $this->satispay->connect($live, Input::string($data, 'token'));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
        $s = $this->payments->settings() ?? new PaymentSettings;
        $s->fill(['satispay_live' => $live, 'satispay_key_id' => $keys['key_id'], 'satispay_private_key' => $keys['private_key']]);
        $s->save();

        return back()->with('status', 'Satispay è collegato. Attivalo e scegli il conto degli incassi, poi premi «Salva».');
    }

    public function reviewed(string $payment): RedirectResponse
    {
        try {
            $this->payments->markReviewed($payment);
        } catch (MemberAccessError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Pagamento segnato come controllato.');
    }

    public function refund(Request $request, string $payment): RedirectResponse
    {
        $data = Input::of($request->validate(['amount' => ['nullable', 'string', 'max:20'], 'reason' => ['required', 'string', 'max:200']]));
        $amount = Input::optionalString($data, 'amount');
        $cents = $amount === null ? null : Money::parse($amount);
        if ($amount !== null && ($cents === null || $cents <= 0)) {
            throw ValidationException::withMessages(['amount' => 'Importo non valido.']);
        }
        $name = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->value('name');
        $before = $cents === null ? $this->payments->find($payment) : null;
        try {
            $mailed = $this->payments->refund($payment, $cents, Input::string($data, 'reason'), is_string($name) ? $name : '');
        } catch (MemberAccessError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        $notice = $mailed ? 'Il socio riceverà l\'avviso per email.' : 'Il socio non ha un\'email o l\'invio non è riuscito: avvisalo tu.';

        // Dopo lo storno, prenotazioni e iscrizioni restano e tornano da pagare: lo si dice chiaro, senza lasciarlo indovinare.
        $stays = $before === null ? '' : OnlinePayments::staysNote($before['items']);

        return back()->with('status', ($cents === null ? 'Rimborsato e annullato: ricevute e tessere comprese.' : 'Rimborso di '.Money::format($cents).' inviato al socio. ').($stays !== '' ? $stays.' ' : '').$notice);
    }
}
