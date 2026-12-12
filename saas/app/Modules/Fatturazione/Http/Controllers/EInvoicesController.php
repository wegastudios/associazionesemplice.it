<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Http\Controllers;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Input;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\InvoiceCodec;
use App\Modules\Fatturazione\Data\InvoiceLine;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Data\Payment;
use App\Modules\Fatturazione\Models\EInvoice;
use App\Modules\Fatturazione\Models\EInvoiceEvent;
use App\Modules\Fatturazione\Rules\Amounts;
use App\Modules\Fatturazione\Rules\InvoiceLimits;
use App\Modules\Fatturazione\Rules\InvoiceRules;
use App\Modules\Fatturazione\Rules\InvoiceTotals;
use App\Modules\Fatturazione\Services\EInvoiceService;
use App\Modules\Fatturazione\Services\InvoiceInvalid;
use App\Modules\Fatturazione\Services\InvoiceLedger;
use App\Modules\Fatturazione\Services\InvoicePdf;
use App\Modules\Fatturazione\Services\QuotaExceeded;
use App\Modules\Fatturazione\Services\QuotaService;
use App\Modules\Fatturazione\Services\SellerProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Fatture elettroniche: elenco, nuova bozza, emissione, invio allo SDI, stato e file XML. */
final readonly class EInvoicesController
{
    public function __construct(
        private EInvoiceService $service,
        private QuotaService $quota,
        private AddOns $addOns,
        private SellerProfile $seller,
        private Ledger $ledger,
        private InvoiceLedger $invoiceLedger,
    ) {}

    public function index(Request $request): Response
    {
        $year = (int) now('Europe/Rome')->format('Y');

        return Inertia::render('Fatturazione/Elenco', [
            'invoices' => EInvoice::query()->orderByDesc('created_at')->limit(200)->get()->map(fn (EInvoice $i): array => $this->row($i))->values()->all(),
            'quota' => $this->quota->snapshot($year),
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'hasArchive' => $this->addOns->enabled(Feature::EInvoiceArchive),
            'simulated' => config('saas.einvoice_bridge', 'fake') !== 'portal',
        ]);
    }

    public function create(Request $request): Response
    {
        $related = EInvoice::query()->where('type', 'TD01')->whereNotNull('seq')->orderByDesc('created_at')->limit(100)->get();

        return Inertia::render('Fatturazione/Nuova', [
            'today' => now('Europe/Rome')->toDateString(),
            'regimes' => InvoiceRules::REGIMES,
            'defaultRegime' => $this->seller->regime(now('Europe/Rome')->toDateString()),
            'natures' => InvoiceLimits::forDate(now('Europe/Rome')->toDateString())->natures,
            'paymentModes' => ['MP05' => 'Bonifico', 'MP08' => 'Carta di pagamento', 'MP01' => 'Contanti', 'MP02' => 'Assegno', 'MP12' => 'RIBA', 'MP19' => 'Addebito diretto SEPA'],
            'issued' => $related->map(fn (EInvoice $i): array => ['id' => $i->id, 'label' => ($i->number ?? '').' · '.$i->issue_date])->values()->all(),
            'seller' => ['name' => $this->seller->party()->name, 'vat' => $this->seller->party()->vatId],
            'type' => $request->query('tipo') === 'nota' ? 'TD04' : 'TD01',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'type' => ['required', 'in:TD01,TD04'],
            'date' => ['required', 'date_format:Y-m-d'],
            'related_id' => ['nullable', 'uuid'],
            'regime' => ['required', 'string', 'max:4'],
            'buyer_kind' => ['required', 'in:company,person'],
            'buyer_name' => ['nullable', 'string', 'max:80'],
            'buyer_first_name' => ['nullable', 'string', 'max:60'],
            'buyer_last_name' => ['nullable', 'string', 'max:60'],
            'buyer_vat' => ['nullable', 'string', 'max:28'],
            'buyer_tax_code' => ['nullable', 'string', 'max:16'],
            'buyer_street' => ['required', 'string', 'max:60'],
            'buyer_zip' => ['required', 'string', 'max:5'],
            'buyer_city' => ['required', 'string', 'max:60'],
            'buyer_province' => ['nullable', 'string', 'max:2'],
            'buyer_country' => ['nullable', 'string', 'size:2'],
            'recipient_code' => ['nullable', 'string', 'size:7'],
            'recipient_pec' => ['nullable', 'email', 'max:200'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.description' => ['required', 'string', 'max:1000'],
            'lines.*.quantity' => ['required', 'string', 'max:12'],
            'lines.*.price' => ['required', 'string', 'max:14'],
            'lines.*.vat_rate' => ['required', 'integer', 'min:0', 'max:100'],
            'lines.*.nature' => ['nullable', 'string', 'max:4'],
            'lines.*.reference' => ['nullable', 'string', 'max:100'],
            'payment_mode' => ['nullable', 'string', 'max:4'],
            'iban' => ['nullable', 'string', 'max:34'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:200'],
        ]));

        $lines = [];
        foreach (Input::rows($data, 'lines') as $row) {
            $quantity = self::milli(Input::string($row, 'quantity'));
            $price = self::cents(Input::string($row, 'price'));
            if ($quantity === null || $price === null) {
                return back()->withErrors(['lines' => 'Quantità e prezzo vanno scritti come numeri (per esempio 2 e 15,50).'])->withInput();
            }
            $rate = Input::raw($row, 'vat_rate');
            $lines[] = new InvoiceLine(
                Input::string($row, 'description'), $quantity, $price, is_numeric($rate) ? (int) $rate : 0,
                Input::optionalString($row, 'nature'), Input::optionalString($row, 'reference'),
            );
        }

        $type = Input::string($data, 'type');
        $relatedNumber = null;
        $relatedDate = null;
        $relatedId = Input::optionalString($data, 'related_id');
        if ($type === 'TD04') {
            $related = $relatedId === null ? null : EInvoice::query()->where('type', 'TD01')->whereNotNull('seq')->find($relatedId);
            if ($related === null) {
                return back()->withErrors(['related_id' => 'Scegli la fattura emessa che la nota di credito corregge.'])->withInput();
            }
            $relatedNumber = $related->number;
            $relatedDate = $related->issue_date;
        } else {
            $relatedId = null;
        }

        $company = Input::string($data, 'buyer_kind') === 'company';
        $country = strtoupper(Input::optionalString($data, 'buyer_country') ?? 'IT');
        $buyer = new Party(
            $company ? Input::optionalString($data, 'buyer_name') : null,
            $company ? null : Input::optionalString($data, 'buyer_first_name'),
            $company ? null : Input::optionalString($data, 'buyer_last_name'),
            self::digitsOrNull(Input::optionalString($data, 'buyer_vat'), $country),
            ($tc = Input::optionalString($data, 'buyer_tax_code')) === null ? null : strtoupper($tc),
            Input::string($data, 'buyer_street'), null, Input::string($data, 'buyer_zip'), Input::string($data, 'buyer_city'),
            ($pv = Input::optionalString($data, 'buyer_province')) === null ? null : strtoupper($pv), $country,
        );
        $mode = Input::optionalString($data, 'payment_mode');
        $note = Input::optionalString($data, 'note');
        $draft = new Invoice(
            type: $type, number: '', date: Input::string($data, 'date'), seller: $this->seller->party(),
            sellerRegime: Input::string($data, 'regime'), buyer: $buyer,
            recipientCode: strtoupper(Input::optionalString($data, 'recipient_code') ?? ($country === 'IT' ? '0000000' : 'XXXXXXX')),
            recipientPec: Input::optionalString($data, 'recipient_pec'), lines: $lines, stampDuty: false,
            payment: $mode === null ? null : new Payment($mode, ($iban = Input::optionalString($data, 'iban')) === null ? null : strtoupper(str_replace(' ', '', $iban)), Input::optionalString($data, 'due_date')),
            notes: $note === null ? [] : [$note], relatedNumber: $relatedNumber, relatedDate: $relatedDate,
        );
        // Il bollo da 2 € scatta da solo quando le righe senza IVA superano 77,47 €.
        $invoice = new Invoice(
            $draft->type, $draft->number, $draft->date, $draft->seller, $draft->sellerRegime, $draft->buyer, $draft->recipientCode,
            $draft->recipientPec, $draft->lines, InvoiceTotals::stampRequired($draft, InvoiceLimits::forDate($draft->date)), $draft->payment, $draft->notes, $draft->relatedNumber, $draft->relatedDate,
        );

        $userId = $request->user()?->getAuthIdentifier();
        $row = $this->service->createDraft($invoice, $relatedId, is_string($userId) ? $userId : null);

        return to_route('fatture.show', $row->id)->with('status', 'Bozza salvata. Controlla i dati e poi emetti la fattura.');
    }

    public function show(Request $request, string $invoice): Response
    {
        $row = EInvoice::query()->findOrFail($invoice);
        // La bozza non ha ancora il numero: si controlla con uno provvisorio, il vero si assegna all'emissione.
        $shown = InvoiceCodec::fromArray(array_merge($row->invoice, ['number' => '0/'.$row->year]));
        $problems = $row->status === 'draft' ? InvoiceRules::validate($shown, InvoiceLimits::forDate($shown->date)) : [];

        return Inertia::render('Fatturazione/Dettaglio', [
            'invoice' => $this->row($row) + [
                'data' => $row->invoice,
                'last_error' => $row->last_error,
                'has_xml' => $row->xml !== null,
                'file_expired' => $row->file_expired_at !== null,
                'file_name' => $row->file_name,
            ],
            'problems' => $problems,
            'simulated' => config('saas.einvoice_bridge', 'fake') !== 'portal',
            'events' => EInvoiceEvent::query()->where('einvoice_id', $row->id)->orderBy('created_at')->get()
                ->map(fn (EInvoiceEvent $e): array => ['kind' => $e->kind, 'detail' => $e->detail, 'at' => $e->created_at->toIso8601String()])->values()->all(),
            'quota' => $this->quota->snapshot((int) now('Europe/Rome')->format('Y')),
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'ledger' => [
                'registered' => $row->ledger_ids !== null,
                'at' => $row->ledger_at?->toIso8601String(),
                // Si può registrare una fattura emessa, non scartata, non ancora registrata.
                'can' => $row->seq !== null && $row->status !== 'rejected' && $row->ledger_ids === null,
                'accounts' => $this->ledger->openAccounts(),
                'categories' => $this->ledger->incomeCategories(),
                'methods' => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
                'today' => now('Europe/Rome')->toDateString(),
            ],
        ]);
    }

    public function registerLedger(Request $request, string $invoice): RedirectResponse
    {
        $data = Input::of($request->validate([
            'account_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'method' => ['nullable', 'string', 'max:20'],
            'category_id' => ['nullable', 'uuid'],
        ]));
        $category = Input::optionalString($data, 'category_id');

        try {
            $this->invoiceLedger->register(
                EInvoice::query()->findOrFail($invoice)->id,
                Input::string($data, 'account_id'),
                Input::string($data, 'date'),
                PaymentMethod::tryFrom(Input::optionalString($data, 'method') ?? ''),
                $category,
            );
        } catch (LedgerError|RuntimeException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('status', 'Registrata nella prima nota.');
    }

    public function removeLedger(string $invoice): RedirectResponse
    {
        try {
            $this->invoiceLedger->unregister(EInvoice::query()->findOrFail($invoice)->id);
        } catch (LedgerError|RuntimeException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('status', 'Tolta dalla prima nota: i movimenti sono stati stornati.');
    }

    public function issue(string $invoice): RedirectResponse
    {
        try {
            $row = $this->service->issue(EInvoice::query()->findOrFail($invoice)->id);
        } catch (InvoiceInvalid $e) {
            return back()->withErrors(['invoice' => 'Non si può emettere: '.implode(' ', $e->errors)]);
        } catch (RuntimeException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return to_route('fatture.show', $row->id)->with('status', 'Fattura emessa con il numero '.$row->number.'. Da ora non si modifica più.');
    }

    public function send(string $invoice): RedirectResponse
    {
        try {
            $this->service->send(EInvoice::query()->findOrFail($invoice)->id);
        } catch (QuotaExceeded|SdiBridgeError|RuntimeException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('status', 'Fattura inviata: lo stato si aggiorna man mano che lo SDI risponde.');
    }

    public function refresh(string $invoice): RedirectResponse
    {
        try {
            $this->service->refresh(EInvoice::query()->findOrFail($invoice)->id);
        } catch (SdiBridgeError $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('status', 'Stato aggiornato.');
    }

    /** Copia di cortesia in PDF di una fattura emessa: non è il documento fiscale (vale l'XML). */
    public function pdf(string $invoice): HttpResponse
    {
        $row = EInvoice::query()->whereNotNull('seq')->findOrFail($invoice);

        $pdfInvoice = InvoiceCodec::fromArray($row->invoice);

        return response((new InvoicePdf)->render($pdfInvoice, InvoiceLimits::forDate($pdfInvoice->date)), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($row->number ?? 'fattura')).'-copia-di-cortesia.pdf"',
        ]);
    }

    public function xml(string $invoice): HttpResponse
    {
        $row = EInvoice::query()->whereNotNull('xml')->findOrFail($invoice);

        return response((string) $row->xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.($row->file_name ?? 'fattura.xml').'"',
        ]);
    }

    public function destroy(string $invoice): RedirectResponse
    {
        $row = EInvoice::query()->findOrFail($invoice);
        if ($row->status !== 'draft') {
            return back()->withErrors(['invoice' => 'Solo una bozza si può eliminare: una fattura emessa si corregge con una nota di credito.']);
        }
        $row->delete();

        return to_route('fatture.index')->with('status', 'Bozza eliminata.');
    }

    /** @return array{id: string, type: string, number: string|null, issue_date: string, status: string, total: string, buyer: string, created_at: string} */
    private function row(EInvoice $i): array
    {
        $buyer = $i->invoice['buyer'] ?? [];
        $name = '';
        if (is_array($buyer)) {
            $parts = [];
            foreach (['name', 'first_name', 'last_name'] as $key) {
                $v = $buyer[$key] ?? null;
                if (is_string($v) && $v !== '') {
                    $parts[] = $v;
                }
            }
            $name = implode(' ', $parts);
        }

        return [
            'id' => $i->id, 'type' => $i->type, 'number' => $i->number, 'issue_date' => $i->issue_date, 'status' => $i->status,
            'total' => Amounts::format($i->total_cents), 'buyer' => $name, 'created_at' => $i->created_at->toIso8601String(),
        ];
    }

    /** «2» o «2,5» → millesimi; null se non è un numero. */
    private static function milli(string $text): ?int
    {
        if (preg_match('/^(\d{1,7})(?:[.,](\d{1,3}))?$/', trim($text), $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 1000 + (int) str_pad($m[2] ?? '', 3, '0');
    }

    /** «15,50» → centesimi; null se non è un importo. */
    private static function cents(string $text): ?int
    {
        if (preg_match('/^(\d{1,9})(?:[.,](\d{1,2}))?$/', trim($text), $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /** Per i clienti italiani solo le cifre della partita IVA; per l'estero il numero com'è. */
    private static function digitsOrNull(?string $vat, string $country): ?string
    {
        if ($vat === null) {
            return null;
        }

        return $country === 'IT' ? preg_replace('/\D/', '', $vat) : trim($vat);
    }
}
