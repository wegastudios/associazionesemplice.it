<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Contabilita\Contracts\AccountType;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\TransactionAttachments;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Receipt;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Contabilita\Refunds\VolunteerRefundService;
use App\Modules\Contabilita\Rules\AttachmentRules;
use App\Modules\Contabilita\Rules\Vat;
use App\Modules\Contabilita\Watch\ExpenseFundService;
use App\Modules\Contabilita\Watch\WatchSettings;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Soci\Contracts\People;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Prima nota: elenco per esercizio, incassi, spese, giroconti, storni. */
final readonly class LedgerController
{
    public function __construct(
        private Ledger $ledger,
        private FiscalYearService $years,
        private Activities $activities,
        private OrgFiscal $fiscal,
        private TransactionAttachments $attachments,
        private ExpenseFundService $expenseFunds,
        private WatchSettings $watchSettings,
        private VolunteerRefundService $refunds,
        private People $people,
    ) {}

    public function index(Request $request): Response
    {
        // Come nel plugin: il registro dei movimenti chiede «Vedere fondi e conti». Chi non lo vede ma registra incassi o spese
        // trova qui solo i moduli per farlo.
        $user = $request->user();
        $register = $user?->can('accounting.funds') ?? false;
        $canEdit = $user?->can('accounting.edit') ?? false;
        $canIncome = $canEdit && ($user?->can('accounting.income') ?? false);
        $canExpense = $canEdit && ($user?->can('accounting.expense') ?? false);
        abort_unless($register || $canIncome || $canExpense, 403);

        // I filtri (PrimaNota.vue) ricaricano solo year, account, activity, rows, next e prev, e mandano sempre l'anno:
        // quello che non dipende dal filtro è una funzione, calcolata solo al caricamento intero della pagina.
        $yearList = null;
        /** @return list<array{year: int, starts_on: string, ends_on: string, status: string}> */
        $years = function () use (&$yearList): array {
            return $yearList ??= $this->years->all();
        };
        $year = $request->has('anno') ? $request->integer('anno') : ($years()[0]['year'] ?? (int) now()->format('Y'));
        $account = $request->string('conto')->toString();

        $query = Transaction::query()->where('fiscal_year', $year)
            ->orderByDesc('tx_date')->orderByDesc('created_at')->orderByDesc('id');
        if (! $register) {
            $query->whereRaw('false');
        }
        if ($account !== '' && Str::isUuid($account)) {
            $query->where('account_id', $account);
        }
        $activity = $request->string('attivita')->toString();
        if ($activity !== '' && Str::isUuid($activity)) {
            $query->where('activity_id', $activity);
        }
        // Per voce: su una voce d'entrata compaiono anche i suoi storni, con il segno meno.
        $category = $request->string('voce')->toString();
        if ($category !== '' && Str::isUuid($category)) {
            $query->where('category_id', $category);
        }
        // Per persona (dal plugin): i movimenti a suo nome e quelli che ha pagato lei, per esempio per un figlio.
        $person = $request->string('persona')->toString();
        $personCard = $register && $person !== '' && Str::isUuid($person) ? $this->people->card($person) : null;
        if ($personCard !== null) {
            $query->where(static fn ($q) => $q->where('person_id', $person)->orWhere('payer_person_id', $person));
        } else {
            $person = '';
        }
        $page = $query->cursorPaginate(50)->withQueryString();

        $accounts = Account::query()->orderBy('sort_order')->get(['id', 'name', 'type', 'closed_at']);
        $categories = Category::query()->orderBy('sort_order')->get(['id', 'name', 'kind']);
        $receipts = Receipt::query()
            ->whereIn('id', collect($page->items())->pluck('receipt_id')->filter()->unique()->values())
            ->get(['id', 'number', 'year', 'voided_at'])->keyBy('id');
        // Ricevute annullate con righe ancora valide: per quelle si offre la ricevuta sostitutiva.
        $replaced = Receipt::query()->whereIn('replaces_id', $receipts->keys())->pluck('replaces_id')->flip();
        $activityNames = $this->activities->names(array_values(array_filter(collect($page->items())->pluck('activity_id')->unique()->all(), is_string(...))));
        // Allegati (E9a): solo con l'interruttore acceso, in una query per la pagina.
        $attachmentsOn = $this->attachments->enabled();
        $attached = $attachmentsOn ? $this->attachments->forTransactions(array_values(array_filter(collect($page->items())->pluck('id')->all(), is_string(...)))) : [];
        $refundOf = $this->refunds->byTransactions(array_values(array_filter(collect($page->items())->pluck('id')->all(), is_string(...))));

        return Inertia::render('Contabilita/PrimaNota', [
            'year' => $year,
            'years' => $years,
            'account' => $account,
            'activity' => $activity,
            'category' => $category,
            'person' => $person,
            'personName' => $personCard === null ? '' : trim($personCard['first_name'].' '.$personCard['last_name']),
            'activities' => fn (): array => $this->activities->options(),
            'accounts' => fn (): array => $accounts->map(fn (Account $a): array => ['id' => $a->id, 'name' => $a->name, 'open' => $a->closed_at === null, 'cash' => $a->type === AccountType::Cash->value])->values()->all(),
            'categories' => fn (): array => $categories->map(fn (Category $c): array => [
                'id' => $c->id, 'name' => $c->name, 'income' => $c->kind->isIncome(), 'expense' => $c->kind->isExpense(), 'adjustment' => $c->kind->value === 'adjustment',
            ])->values()->all(),
            'methods' => fn (): array => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
            'rows' => collect($page->items())->map(fn (Transaction $t): array => [
                'id' => $t->id,
                'date' => $t->tx_date->format('d/m/Y'),
                'type' => $t->type->value,
                'type_label' => $t->type->label(),
                'amount' => Money::format($t->type->sign() * $t->amount_cents),
                'account' => $accounts->firstWhere('id', $t->account_id)?->name,
                'category' => $categories->firstWhere('id', $t->category_id)?->name,
                'reversal' => $t->reversal, // storno dell'entrata: «storno» accanto alla voce
                'method' => $t->method->label(),
                'description' => $t->description,
                'receipt' => $t->receipt_id !== null && isset($receipts[$t->receipt_id]) ? $receipts[$t->receipt_id]->label() : null,
                'receipt_id' => $t->receipt_id,
                'receipt_voided' => $t->receipt_id !== null && isset($receipts[$t->receipt_id]) && $receipts[$t->receipt_id]->voided_at !== null,
                'receipt_replaceable' => $t->voided_at === null && $t->receipt_id !== null && isset($receipts[$t->receipt_id]) && $receipts[$t->receipt_id]->voided_at !== null && ! isset($replaced[$t->receipt_id]),
                'voided' => $t->voided_at !== null,
                'void_reason' => $t->void_reason === 'Stornato' ? 'Annullato' : $t->void_reason, // i motivi salvati prima del cambio di nome si leggono con il nome nuovo
                'activity_id' => $t->activity_id,
                'activity' => $t->activity_id !== null ? ($activityNames[$t->activity_id] ?? null) : null,
                // Solo con la partita IVA: senza, un movimento è solo un importo e nessuna dicitura IVA compare.
                'vat' => ! $this->fiscal->hasVat() ? null : ($t->vat_reverse_charge ? 'Reverse charge' : ($t->vat_rate === null ? null : OrgFiscal::label($t->vat_rate))),
                'attachments' => $attached[$t->id] ?? [],
                'refund' => $refundOf[$t->id] ?? null, // rimborso pagato con questo movimento: lo scontrino sta lì
            ])->values(),
            'next' => $page->nextPageUrl(),
            'prev' => $page->previousPageUrl(),
            // Saldi solo a chi può vedere fondi e conti.
            'balances' => fn (): ?array => $register ? collect($this->ledger->balances())->map(fn (int $c): string => Money::format($c))->all() : null,
            'register' => $register,
            'canEdit' => $canEdit && $register,
            'canIncome' => $canIncome,
            'canExpense' => $canExpense,
            'attachmentsOn' => $attachmentsOn,
            // Spese ai fondi (E9b): la spunta «Attribuzione automatica» e i fondi ancora da documentare, solo con l'interruttore acceso.
            'fundWatch' => fn (): ?array => ! $this->expenseFunds->enabled() ? null : [
                'autoDefault' => $this->watchSettings->on('watch_auto_default'),
                'funds' => array_values(array_map(static fn (array $f): array => ['id' => $f['id'],
                    'label' => $f['name'].($f['closed_at'] === null ? '' : ' (liquidato)').($register ? ' — da documentare '.Money::format($f['missing']) : '')],
                    array_filter($this->expenseFunds->coverage(), static fn (array $f): bool => $f['missing'] > 0))),
            ],
            'attachAccept' => AttachmentRules::ACCEPT,
            // Aliquote scelte in Aspetto fiscale: senza partita IVA non c'è nessuna scelta.
            'fiscal' => fn (): array => ['hasVat' => $this->fiscal->hasVat(), 'includesVat' => $this->fiscal->includesVat(), 'rates' => $this->fiscal->rates()],
        ]);
    }

    public function income(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'account_id' => ['required', 'uuid'],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
            'receipt' => ['boolean'],
            'person_id' => ['nullable', 'uuid'],
            'document_ref' => ['nullable', 'string', 'max:80'],
            'activity_id' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.category_id' => ['required', 'uuid'],
            'lines.*.amount' => ['required', 'string', 'max:20'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.competence_month' => ['nullable', 'date_format:Y-m'],
            'lines.*.vat_rate' => ['nullable'],
            'lines.*.discount' => ['nullable', 'string', 'max:20'],
            'lines.*.discount_note' => ['nullable', 'string', 'max:80'],
            'submission' => ['nullable', 'uuid'],
        ]));

        return $this->once($request, $data, function () use ($data): string {
            $lines = [];
            foreach (Input::rows($data, 'lines') as $i => $line) {
                $rate = Vat::cleanRate(Input::raw($line, 'vat_rate'));
                $discount = Input::optionalString($line, 'discount') === null ? 0 : self::cents(Input::raw($line, 'discount'), "lines.{$i}.discount");
                $lines[] = new IncomeLine(
                    Input::string($line, 'category_id'),
                    $this->gross(self::cents(Input::raw($line, 'amount'), "lines.{$i}.amount", $discount > 0), $rate),
                    Input::optionalString($line, 'description') ?? '',
                    Input::optionalString($line, 'competence_month'),
                    $rate,
                    $discount,
                    Input::optionalString($line, 'discount_note') ?? '',
                );
            }
            $method = Input::optionalString($data, 'method');
            $result = $this->ledger->recordIncome(new Income(
                Input::string($data, 'date'),
                Input::string($data, 'account_id'),
                $lines,
                $method === null ? null : PaymentMethod::from($method),
                Input::optionalString($data, 'person_id'),
                Input::bool($data, 'receipt', true),
                Input::optionalString($data, 'document_ref'),
                Input::optionalString($data, 'activity_id'),
            ));

            return $result['receipt'] === null ? 'Incasso registrato.' : "Incasso registrato: ricevuta n. {$result['receipt']}.";
        });
    }

    public function expense(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'account_id' => ['required', 'uuid'],
            'category_id' => ['required', 'uuid'],
            'amount' => ['required', 'string', 'max:20'],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
            'description' => ['nullable', 'string', 'max:255'],
            'document_ref' => ['nullable', 'string', 'max:80'],
            'vat_rate' => ['nullable'],
            // Spesa in uso promiscuo: percentuale dell'IVA detraibile («60» o «60,5»); vuota = tutta detraibile.
            'vat_deductible' => ['nullable', 'string', 'max:8'],
            'activity_id' => ['nullable', 'uuid'],
            'submission' => ['nullable', 'uuid'],
            // Spese ai fondi (E9b): attribuzione automatica, oppure chi ha anticipato la spesa e il fondo da coprire.
            'fund_auto' => ['nullable', 'boolean'],
            'person_id' => ['nullable', 'uuid'],
            'fund_choice' => ['nullable', 'string', 'max:40'],
        ]));

        // Gli allegati della spesa (E9a), come nel plugin: si controllano prima e si registrano insieme alla spesa, tutto o niente.
        $files = $this->attachments->enabled() ? LedgerAttachmentsController::uploaded($request) : [];
        // Con l'attribuzione automatica il beneficiario e il fondo non si scelgono (come nel plugin, la spunta li nasconde).
        $watch = $this->expenseFunds->enabled();
        $auto = ! $watch || $request->boolean('fund_auto', true);
        $person = $auto ? null : Input::optionalString($data, 'person_id');
        $choice = $auto ? '' : (Input::optionalString($data, 'fund_choice') ?? '');

        return $this->once($request, $data, function () use ($data, $files, $watch, $person, $choice): string {
            $method = Input::optionalString($data, 'method');
            $reverse = Input::raw($data, 'vat_rate') === 'reverse_charge';
            $rate = Vat::cleanRate(Input::raw($data, 'vat_rate'));
            $deductible = trim(str_replace('%', '', Input::optionalString($data, 'vat_deductible') ?? ''));
            $deductibleBp = $deductible === '' || $rate === null ? null : Money::parse($deductible);
            if ($deductible !== '' && $rate !== null && $deductibleBp === null) {
                throw ValidationException::withMessages(['vat_deductible' => 'Percentuale di IVA detraibile non valida.']);
            }
            $expense = new Expense(
                Input::string($data, 'date'),
                Input::string($data, 'account_id'),
                Input::string($data, 'category_id'),
                $this->gross(self::cents(Input::raw($data, 'amount'), 'amount'), $rate),
                $method === null ? null : PaymentMethod::from($method),
                Input::optionalString($data, 'description') ?? '',
                $person,
                Input::optionalString($data, 'document_ref'),
                $rate,
                Input::optionalString($data, 'activity_id'),
                $reverse,
                vatDeductibleBp: $deductibleBp,
            );
            // La scelta del fondo si applica prima dei documenti: «Nessun fondo» o un fondo scelto a mano non si riattribuiscono.
            $result = $this->attachments->record(function () use ($expense, $watch, $choice): string {
                $tx = $this->ledger->recordExpense($expense);
                if ($watch) {
                    $this->expenseFunds->onRecorded($tx, $choice);
                }

                return $tx;
            }, $files);
            $n = count($result['attachments']);

            return ($n === 0 ? 'Spesa registrata.' : 'Spesa registrata con '.$n.($n === 1 ? ' allegato.' : ' allegati.')).$this->expenseFunds->savedNote($result['transaction']);
        });
    }

    public function transfer(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'from_account_id' => ['required', 'uuid'],
            'to_account_id' => ['required', 'uuid'],
            'amount' => ['required', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:255'],
            'submission' => ['nullable', 'uuid'],
        ]));

        return $this->once($request, $data, function () use ($data): string {
            $this->ledger->recordTransfer(
                Input::string($data, 'date'),
                Input::string($data, 'from_account_id'),
                Input::string($data, 'to_account_id'),
                self::cents(Input::raw($data, 'amount'), 'amount'),
                Input::optionalString($data, 'description') ?? '',
            );

            return 'Giroconto registrato.';
        });
    }

    public function void(Request $request, string $transaction): RedirectResponse
    {
        $data = Input::of($request->validate(['reason' => ['required', 'string', 'max:255']]));

        return $this->attempt(fn (): string => $this->ledger->void($transaction, Input::string($data, 'reason')) > 1
            ? 'Movimento annullato insieme ai movimenti collegati.'
            : 'Movimento annullato.');
    }

    /** Cambia l'attività (centro di costo) di un movimento. */
    public function activity(Request $request, string $transaction): RedirectResponse
    {
        $data = Input::of($request->validate(['activity_id' => ['nullable', 'uuid']]));

        return $this->attempt(function () use ($transaction, $data): string {
            $this->ledger->assignActivity($transaction, Input::optionalString($data, 'activity_id'));

            return 'Corso o evento del movimento aggiornato.';
        });
    }

    /**
     * Gettone monouso del modulo: il form ne genera uno all'apertura e lo manda con ogni invio. Il primo invio registra e
     * ricorda l'esito; un secondo invio con lo stesso gettone (doppio clic, ripetizione del browser) non registra niente e
     * risponde con lo stesso messaggio. Se l'invio fallisce il gettone si libera, così dopo la correzione si può riprovare.
     *
     * @param  array<mixed>  $data
     * @param  Closure(): string  $action
     */
    private function once(Request $request, array $data, Closure $action): RedirectResponse
    {
        $token = Input::optionalString($data, 'submission');
        if ($token === null) {
            return $this->attempt($action);
        }
        $user = $request->user()?->getAuthIdentifier();
        $key = 'ledger-submission:'.(is_string($user) || is_int($user) ? (string) $user : '').':'.$token;
        if (! Cache::add($key, '', 600)) {
            $outcome = Cache::get($key);

            return back()->with('status', is_string($outcome) && $outcome !== '' ? $outcome : 'Registrazione già inviata: attendi un momento.');
        }
        $done = false;
        try {
            $message = 'Registrato.';
            $response = $this->attempt(function () use ($action, &$message): string {
                return $message = $action();
            });
            Cache::put($key, $message, 600);
            $done = true;

            return $response;
        } finally {
            if (! $done) {
                Cache::forget($key);
            }
        }
    }

    /** @param  Closure(): string  $action */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            return back()->with('status', $action());
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
    }

    /** Prezzi «senza IVA» (Aspetto fiscale): all'importo inserito si aggiunge l'IVA; altrimenti è già finale. */
    private function gross(int $cents, ?int $rate): int
    {
        if ($rate === null || $rate === 0 || $this->fiscal->includesVat()) {
            return $cents;
        }

        return $cents + (int) round($cents * $rate / 100);
    }

    /** @param  bool  $zero  zero ammesso (la voce gratis, con lo sconto) */
    private static function cents(mixed $value, string $field, bool $zero = false): int
    {
        $cents = Money::parse(is_string($value) ? $value : null);
        if ($cents === null || $cents < 0 || ($cents === 0 && ! $zero)) {
            throw ValidationException::withMessages([$field => 'Importo non valido.']);
        }

        return $cents;
    }
}
