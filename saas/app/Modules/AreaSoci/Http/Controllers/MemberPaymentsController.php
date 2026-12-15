<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberAccessError;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\AreaSoci\Services\ProcessingFees;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\BankTransfer;
use App\Modules\Core\Contracts\Iban;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgDonations;
use App\Modules\Crediti\Contracts\CourseCoins;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Soci\Contracts\MemberProfiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** Area soci: le voci da pagare, il pagamento online, l'esito; il webhook di Stripe. */
final readonly class MemberPaymentsController
{
    private const STATUS = ['created' => 'avviato', 'pending' => 'in attesa', 'settled' => 'pagato', 'review' => 'pagato, in verifica', 'failed' => 'non riuscito', 'cancelled' => 'annullato'];

    public function __construct(
        private BankTransfer $bank,
        private OnlinePayments $payments,
        private CurrentMember $current,
        private MemberPage $memberPage,
        private MemberProfiles $profiles,
        private OrgDonations $donations,
        private CourseCoins $courseCoins,
        private Credits $credits,
        private ProcessingFees $fees,
    ) {}

    public function index(): Response
    {
        return Inertia::render('AreaSoci/Paga', [
            'member' => $this->memberPage->props(),
            'donation' => ['enabled' => $this->donations->checkout(), 'amount_cents' => $this->donations->amountCents(), 'deductible' => $this->donations->deductible(), 'org' => $this->current->require()['org_name']],
            'providers' => $this->payments->providers(),
            'feeNotes' => $this->fees->notes(),
            'bank' => $this->bankBox(),
            'dues' => array_map(static fn (array $d): array => $d + ['amount_label' => Money::format($d['amount_cents'])], $this->payments->dues($this->current->ids())),
            // Voci da scegliere, non dovute (pacchetti della moneta interna): a parte, non spuntate.
            'coins' => $this->coins(),
            'choices' => array_map(static fn (array $d): array => $d + ['amount_label' => Money::format($d['amount_cents'])], $this->payments->choices($this->current->ids())),
            'history' => array_map(static fn (array $p): array => [
                'id' => $p['id'], 'date' => date('d/m/Y', (int) strtotime($p['created_at'])), 'amount' => Money::format($p['amount_cents']),
                'provider' => OnlinePayments::label($p['provider'], false), 'status' => self::STATUS[$p['status']] ?? $p['status'], 'receipts' => $p['receipts'],
                'items' => implode(', ', array_column($p['items'], 'label')),
            ], array_slice($this->payments->list($this->current->ids()), 0, 20)),
        ]);
    }

    /** @return array<string, mixed>|null le coordinate per il bonifico, se l'associazione le ha attivate */
    private function bankBox(): ?array
    {
        if (! $this->bank->enabled()) {
            return null;
        }

        return ['title' => $this->bank->title(), 'note' => $this->bank->note(),
            'accounts' => array_map(static fn (array $a): array => ['iban_text' => Iban::format($a['iban'])] + $a, $this->bank->accounts())];
    }

    /**
     * «Oppure paga in …»: i mesi dei corsi che chi è entrato può pagare nella moneta interna, con il saldo.
     *
     * @return array{plural: string, balance: int, balance_label: string, months: list<array<string, mixed>>}|null
     */
    private function coins(): ?array
    {
        $m = $this->current->require();
        $months = $this->courseCoins->payable($this->current->ids(), $m['person']);
        if ($months === []) {
            return null;
        }
        $name = $this->credits->coinName();
        $balance = $this->credits->balance($m['person']);

        return ['plural' => $name->plural, 'balance' => $balance, 'balance_label' => $name->n($balance), 'months' => array_map(static fn (array $x): array => $x + [
            'label' => $x['activity'].' — '.ucfirst(self::monthLabel($x['month'])), 'due_label' => Money::format($x['due']), 'credits_label' => $name->n($x['credits']),
        ], $months)];
    }

    private static function monthLabel(string $ym): string
    {
        $names = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

        return $names[(int) substr($ym, 5, 2) - 1].' '.substr($ym, 0, 4);
    }

    /** Paga un mese di corso nella moneta interna (dal saldo di chi è entrato). */
    public function payMonthInCoins(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'activity_id' => ['required', 'uuid'], 'person_id' => ['required', 'uuid'], 'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]));
        // Chi può pagare per chi lo decide il servizio: chi paga è sempre chi è entrato.
        try {
            $n = $this->courseCoins->pay(Input::string($data, 'activity_id'), Input::string($data, 'person_id'), Input::string($data, 'month'), $this->current->require()['person'], null);
        } catch (CreditError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', 'Pagato con '.$this->credits->coinName()->n($n).'.');
    }

    public function checkout(Request $request): SymfonyResponse
    {
        $data = Input::of($request->validate([
            'keys' => ['array', 'max:50'],
            'keys.*' => ['string', 'max:120'],
            'donation_cents' => ['nullable', 'integer', 'min:0', 'max:'.OrgDonations::MAX_CENTS],
            'provider' => ['required', Rule::in(['stripe', 'paypal', 'satispay', 'sumup'])],
        ]));
        $m = $this->current->require();
        $keys = array_values(array_filter(is_array($data['keys'] ?? null) ? $data['keys'] : [], is_string(...)));
        try {
            $url = $this->payments->checkout($m['person'], $this->current->ids(), $keys, Input::string($data, 'provider'),
                $this->profiles->details($m['person'])['email'] ?? null, $request->getSchemeAndHttpHost(), $m['org_name'],
                is_numeric($data['donation_cents'] ?? null) ? (int) $data['donation_cents'] : 0);
        } catch (MemberAccessError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return Inertia::location($url);
    }

    public function result(string $payment): Response
    {
        $m = $this->current->require();
        $p = $this->payments->confirm($payment, $m['person']) ?? abort(404);

        return Inertia::render('AreaSoci/Esito', [
            'member' => $this->memberPage->props(),
            'payment' => ['amount' => Money::format($p['amount_cents']), 'status' => $p['status'], 'label' => self::STATUS[$p['status']] ?? $p['status'],
                'items' => array_column($p['items'], 'label'), 'receipts' => $p['receipts']],
        ]);
    }

    public function cancelled(string $payment): RedirectResponse
    {
        $this->payments->cancel($payment, $this->current->require()['person']);

        return redirect('/area/paga')->with('status', 'Pagamento annullato: non ti è stato addebitato nulla.');
    }

    /** Stripe avvisa che un pagamento è andato a buon fine: si risponde subito, l'incasso si registra in coda. Senza firma valida: 400. */
    public function stripeWebhook(Request $request): HttpResponse
    {
        $status = $this->payments->stripeWebhook($request->getContent(), (string) $request->header('Stripe-Signature', ''));

        return response(match ($status) {
            200 => 'ok',
            400 => 'firma non valida',
            default => 'riprova più tardi',
        }, $status);
    }

    /** SumUp avvisa che un pagamento è cambiato (POST con l'id del pagamento): l'esito si rilegge da SumUp, non si crede all'avviso. */
    public function sumupCallback(Request $request): HttpResponse
    {
        $id = $request->input('id', $request->query('id', ''));
        $status = $this->payments->sumupCallback(is_string($id) ? $id : '');

        return response($status === 200 ? 'ok' : 'riprova più tardi', $status);
    }

    /** Satispay avvisa che un pagamento è cambiato (GET o POST con payment_id): l'esito si rilegge da Satispay, non si crede all'avviso. */
    public function satispayCallback(Request $request): HttpResponse
    {
        $id = $request->query('payment_id', $request->input('payment_id', ''));
        $status = $this->payments->satispayCallback(is_string($id) ? $id : '');

        return response($status === 200 ? 'ok' : 'riprova più tardi', $status);
    }
}
