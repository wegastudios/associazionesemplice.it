<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\Input;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Rimborsi ai volontari» (passo E8a, dal plugin, Cassa → Rimborsi): elenco con i filtri per stato, scheda con Approva,
 * Rifiuta, Annulla e Paga, richiesta registrata dalla segreteria, impostazioni ed esportazione. Spento con SAAS_VOLUNTEER_REFUNDS.
 */
final readonly class VolunteerRefundsController
{
    public function __construct(
        private VolunteerRefundService $refunds,
        private Ledger $ledger,
    ) {}

    public function index(Request $request): Response
    {
        $this->enabled();

        return $this->page($request, null);
    }

    public function show(Request $request, string $refund): Response
    {
        $this->enabled();
        $r = $this->refunds->get($refund);
        if ($r === null) {
            abort(404);
        }

        return $this->page($request, [
            'id' => $r['id'], 'number' => $r['number'], 'person' => $r['person'],
            'kind' => (RefundRules::kinds()[$r['kind']] ?? '').($r['km'] !== null ? ' — '.$r['km'].' km' : ''),
            'date' => self::date($r['expense_date']), 'description' => $r['description'], 'amount' => Money::format($r['amount_cents']),
            'has_file' => $r['has_file'], 'status' => $r['status'], 'status_label' => RefundRules::statuses()[$r['status']] ?? '',
            'reject_reason' => $r['reject_reason'], 'paid_on' => $r['paid_on'] === null ? null : self::date($r['paid_on']), 'tx_id' => $r['tx_id'],
        ]);
    }

    /** @param  array<string, mixed>|null  $detail */
    private function page(Request $request, ?array $detail): Response
    {
        $status = $request->string('stato')->toString();
        $status = isset(RefundRules::statuses()[$status]) ? $status : '';
        $counts = $this->refunds->counts();
        $kinds = RefundRules::kinds();
        $rate = $this->refunds->kmRate();
        $statuses = [];
        foreach (RefundRules::statuses() as $value => $label) {
            $statuses[] = ['value' => $value, 'label' => $label, 'count' => $counts[$value] ?? 0];
        }
        $available = [];
        foreach (RefundRules::availableKinds($rate) as $value => $label) {
            $available[] = ['value' => $value, 'label' => $label];
        }
        $canManage = Gate::allows('accounting.refund');

        return Inertia::render('Contabilita/Rimborsi', [
            'status' => $status,
            'statuses' => $statuses,
            'rows' => array_map(static fn (array $r): array => [
                'id' => $r['id'], 'number' => $r['number'], 'person' => $r['person'], 'date' => self::date($r['expense_date']), 'description' => $r['description'],
                'kind' => explode(' (', $kinds[$r['kind']] ?? '')[0], 'amount' => Money::format($r['amount_cents']), 'status' => $r['status'],
                'status_label' => RefundRules::statuses()[$r['status']] ?? '',
            ], $this->refunds->all($status)),
            'kinds' => $available,
            'kmRate' => $rate > 0 ? Money::format($rate) : null,
            'selfcertLimits' => array_map(Money::format(...), $this->refunds->selfcertLimits(now('Europe/Rome')->toDateString())),
            'settings' => ['km_rate' => $rate > 0 ? Money::plain($rate) : '', 'self_approve' => $this->refunds->selfApprovalAllowed()],
            'detail' => $detail,
            'accounts' => $detail !== null && ($detail['status'] ?? null) === RefundRules::APPROVED ? $this->ledger->openAccounts() : [],
            'today' => now('Europe/Rome')->toDateString(),
            'canManage' => $canManage,
            'canPay' => $canManage && Gate::allows('accounting.expense'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->enabled();
        if (DemoScale::uploadsOff() && $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => DemoScale::UPLOADS_OFF]);
        }
        $data = Input::of($request->validate([
            'person_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(array_keys(RefundRules::kinds()))],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['nullable', 'string', 'max:20'],
            'km' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'file' => ['nullable', 'file', 'max:10240', 'mimetypes:'.implode(',', VolunteerRefundService::MIMES)],
        ], [
            'person_id.required' => 'Scegli il volontario.',
            'file.max' => 'Il file non può superare 10 MB.',
            'file.mimetypes' => 'Carica un PDF o un\'immagine (JPG, PNG o WebP).',
        ]));
        $file = $request->file('file');
        $km = $data['km'] ?? null;
        try {
            $r = $this->refunds->request(Input::string($data, 'person_id'), Input::string($data, 'kind'), Input::string($data, 'expense_date'),
                Input::string($data, 'description'), Input::optionalString($data, 'amount'), is_numeric($km) ? (int) $km : null, $file instanceof UploadedFile ? $file : null);
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['refund' => $e->getMessage()]);
        }

        return redirect()->route('refunds.show', ['refund' => $r['id']])->with('status', 'Richiesta registrata.');
    }

    public function approve(Request $request, string $refund): RedirectResponse
    {
        $this->enabled();

        return $this->attempt(fn () => $this->refunds->approve($refund, $this->email($request)), 'Rimborso approvato. Il volontario è stato avvisato per email.');
    }

    public function reject(Request $request, string $refund): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['reason' => ['nullable', 'string', 'max:255']]));

        return $this->attempt(fn () => $this->refunds->reject($refund, Input::optionalString($data, 'reason') ?? '', $this->email($request)), 'Rimborso rifiutato.');
    }

    public function cancel(string $refund): RedirectResponse
    {
        $this->enabled();

        return $this->attempt(fn () => $this->refunds->cancel($refund), 'Richiesta annullata.');
    }

    public function pay(Request $request, string $refund): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['account_id' => ['required', 'uuid'], 'paid_on' => ['required', 'date_format:Y-m-d']], ['account_id.required' => 'Scegli il conto.']));

        return $this->attempt(fn () => $this->refunds->pay($refund, Input::string($data, 'account_id'), Input::string($data, 'paid_on'), $this->email($request)),
            'Rimborso pagato e registrato in prima nota.');
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['km_rate' => ['nullable', 'string', 'max:20'], 'self_approve' => ['boolean']]));
        $raw = trim(Input::optionalString($data, 'km_rate') ?? '');
        $cents = $raw === '' ? 0 : Money::parse($raw);
        if ($cents === null || $cents < 0) {
            throw ValidationException::withMessages(['settings' => 'Tariffa al chilometro non valida.']);
        }
        try {
            $this->refunds->saveSettings($cents, $request->boolean('self_approve'));
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['settings' => $e->getMessage()]);
        }

        return back()->with('status', 'Impostazioni dei rimborsi salvate.');
    }

    public function file(string $refund): StreamedResponse
    {
        $this->enabled();
        try {
            return $this->refunds->download($refund);
        } catch (LedgerError) {
            abort(404);
        }
    }

    public function export(Request $request): HttpResponse
    {
        $this->enabled();
        $status = $request->string('stato')->toString();
        $status = isset(RefundRules::statuses()[$status]) ? $status : '';

        return new HttpResponse($this->refunds->csv($status), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="rimborsi-'.now('Europe/Rome')->toDateString().'.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function email(Request $request): ?string
    {
        $email = $request->user()?->getAttribute('email');

        return is_string($email) ? $email : null;
    }

    /**
     * @param  Closure(): mixed  $action
     */
    private function attempt(Closure $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['refund' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }

    private static function date(string $ymd): string
    {
        return date('d/m/Y', (int) strtotime($ymd));
    }

    private function enabled(): void
    {
        abort_unless($this->refunds->enabled(), 404);
    }
}
