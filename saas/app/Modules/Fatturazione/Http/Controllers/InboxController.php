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
use App\Modules\Fatturazione\Models\EInvoiceInbox;
use App\Modules\Fatturazione\Rules\Amounts;
use App\Modules\Fatturazione\Services\InboxLedger;
use App\Modules\Fatturazione\Services\InboxService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Fatture ricevute (passive): elenco, dettaglio, registrazione come spesa in prima nota, file XML. */
final readonly class InboxController
{
    /** Tipi di documento che si registrano senza avvisi: fattura, nota di debito, parcella, acconto. */
    private const PLAIN_TYPES = ['TD01', 'TD02', 'TD05', 'TD06', 'TD24', 'TD25'];

    public function __construct(
        private InboxService $inbox,
        private InboxLedger $inboxLedger,
        private Ledger $ledger,
        private AddOns $addOns,
    ) {}

    public function index(Request $request): Response
    {
        $code = config('saas.einvoice.destination_code');
        $code = is_string($code) && trim($code) !== '' ? trim($code) : null;

        return Inertia::render('Fatturazione/Ricevute', [
            'items' => EInvoiceInbox::query()->orderByDesc('created_at')->limit(200)->get()
                ->map(fn (EInvoiceInbox $i): array => $this->row($i))->values()->all(),
            // Finché il codice destinatario della piattaforma non c'è, le passive non sono attive.
            'active' => $code !== null,
            'destinationCode' => $code,
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'hasArchive' => $this->addOns->enabled(Feature::EInvoiceArchive),
        ]);
    }

    public function show(Request $request, string $item): Response
    {
        $row = EInvoiceInbox::query()->findOrFail($item);

        return Inertia::render('Fatturazione/RicevutaDettaglio', [
            'item' => $this->row($row) + ['parse_error' => $row->parse_error, 'file_name' => $row->file_name, 'ledger_id' => $row->ledger_id],
            'warning' => $this->warning($row),
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'ledger' => [
                'accounts' => $this->ledger->openAccounts(),
                'methods' => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
                'today' => now('Europe/Rome')->toDateString(),
            ],
        ]);
    }

    /** «Controlla ora»: scarica subito le nuove invece di aspettare la mezz'ora. */
    public function fetch(): RedirectResponse
    {
        try {
            $new = $this->inbox->fetch();
        } catch (SdiBridgeError $e) {
            return back()->withErrors(['inbox' => $e->getMessage()]);
        }

        return back()->with('status', $new === 0 ? 'Nessuna fattura nuova.' : "Arrivate {$new} fatture nuove.");
    }

    public function register(Request $request, string $item): RedirectResponse
    {
        $data = Input::of($request->validate([
            'account_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'method' => ['nullable', 'string', 'max:20'],
            'kind' => ['required', 'in:general,activity'],
        ]));

        try {
            $this->inboxLedger->register(
                EInvoiceInbox::query()->findOrFail($item)->id,
                Input::string($data, 'account_id'),
                Input::string($data, 'date'),
                PaymentMethod::tryFrom(Input::optionalString($data, 'method') ?? ''),
                Input::string($data, 'kind'),
            );
        } catch (LedgerError|RuntimeException $e) {
            return back()->withErrors(['inbox' => $e->getMessage()]);
        }

        return back()->with('status', 'Registrata come spesa nella prima nota.');
    }

    public function unregister(string $item): RedirectResponse
    {
        try {
            $this->inboxLedger->unregister(EInvoiceInbox::query()->findOrFail($item)->id);
        } catch (LedgerError|RuntimeException $e) {
            return back()->withErrors(['inbox' => $e->getMessage()]);
        }

        return back()->with('status', 'Tolta dalla prima nota: la spesa è stata stornata.');
    }

    public function ignore(string $item): RedirectResponse
    {
        return $this->mark($item, true, 'Messa da parte.');
    }

    public function restore(string $item): RedirectResponse
    {
        return $this->mark($item, false, 'Rimessa tra quelle da guardare.');
    }

    public function xml(string $item): HttpResponse
    {
        $row = EInvoiceInbox::query()->whereNotNull('xml')->findOrFail($item);

        return response((string) $row->xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $row->file_name).'"',
        ]);
    }

    private function mark(string $item, bool $ignored, string $message): RedirectResponse
    {
        try {
            $this->inboxLedger->setIgnored(EInvoiceInbox::query()->findOrFail($item)->id, $ignored);
        } catch (RuntimeException $e) {
            return back()->withErrors(['inbox' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }

    /** Avviso (mai un blocco) per i documenti che il commercialista deve guardare. Da far controllare ai consulenti. */
    private function warning(EInvoiceInbox $row): ?string
    {
        if ($row->doc_type === 'TD04') {
            return 'È una nota di credito: riduce una spesa già registrata, quindi si inserisce a mano in prima nota.';
        }
        if ($row->doc_type !== null && ! in_array($row->doc_type, self::PLAIN_TYPES, true)) {
            return 'Questo tipo di documento ('.$row->doc_type.') può avere un trattamento dell’IVA particolare, per esempio l’inversione contabile: la spesa si registra al totale, il resto lo guarda il commercialista.';
        }

        return null;
    }

    /** @return array{id: string, number: ?string, issue_date: ?string, doc_type: ?string, supplier: ?string, supplier_vat: ?string, total: ?string, status: string, received_at: ?string, has_xml: bool} */
    private function row(EInvoiceInbox $i): array
    {
        return [
            'id' => $i->id, 'number' => $i->number, 'issue_date' => $i->issue_date, 'doc_type' => $i->doc_type,
            'supplier' => $i->supplier_name, 'supplier_vat' => $i->supplier_vat,
            'total' => $i->total_cents === null ? null : Amounts::format($i->total_cents),
            'status' => $i->status, 'received_at' => $i->received_at?->toIso8601String(), 'has_xml' => $i->xml !== null,
        ];
    }
}
