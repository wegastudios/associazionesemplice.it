<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\VolunteerRefunds;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Area soci: «Rimborsi spese» del volontario (passo E8b, dal plugin RefundsFront). Le sue richieste, il ritiro di quelle
 * ancora da approvare e il modulo «Chiedi un rimborso». Solo per la scheda di un volontario: agli altri soci la pagina
 * risponde con il messaggio del plugin; con l'interruttore spento non c'è (404).
 */
final readonly class MemberRefundsController
{
    public function __construct(
        private VolunteerRefunds $refunds,
        private CurrentMember $current,
        private MemberPage $memberPage,
    ) {}

    public function index(): Response
    {
        $this->enabled();
        $person = $this->current->active();
        $allowed = $this->refunds->availableTo($person);
        $rate = $this->refunds->kmRate();
        $kinds = [];
        foreach ($this->refunds->memberKinds() as $value => $label) {
            $kinds[] = ['value' => $value, 'label' => $label];
        }

        return Inertia::render('AreaSoci/Rimborsi', [
            'member' => $this->memberPage->props(),
            'allowed' => $allowed,
            'refusal' => $allowed ? null : VolunteerRefunds::VOLUNTEERS_ONLY,
            'rows' => $allowed ? array_map(static fn (array $r): array => [
                'id' => $r['id'], 'description' => $r['description'], 'date' => date('d/m/Y', (int) strtotime($r['expense_date'])),
                'amount' => Money::format($r['amount_cents']), 'status' => $r['status'], 'status_label' => $r['status_label'],
                'reject_reason' => $r['status'] === 'rejected' ? $r['reject_reason'] : null, 'has_file' => $r['has_file'], 'can_withdraw' => $r['can_withdraw'],
            ], $this->refunds->mine($person)) : [],
            'kinds' => $allowed ? $kinds : [],
            'kmRate' => $allowed && $rate > 0 ? Money::format($rate) : null,
            'today' => now('Europe/Rome')->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->enabled();
        if (DemoScale::uploadsOff() && $request->hasFile('file')) {
            throw ValidationException::withMessages(['refund' => DemoScale::UPLOADS_OFF]);
        }
        $data = Input::of($request->validate([
            'kind' => ['required', Rule::in(array_keys($this->refunds->memberKinds()))],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['nullable', 'string', 'max:20'],
            'km' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'file' => ['nullable', 'file', 'max:10240', 'mimetypes:application/pdf,image/jpeg,image/png,image/webp'],
        ], [
            'kind.in' => 'Tipo di rimborso non valido.',
            'file.max' => 'Il file non può superare 10 MB.',
            'file.mimetypes' => 'Carica un PDF o un\'immagine (JPG, PNG o WebP).',
        ]));
        $file = $request->file('file');
        $km = $data['km'] ?? null;
        try {
            $this->refunds->requestAsMember($this->current->active(), Input::string($data, 'kind'), Input::string($data, 'expense_date'), Input::string($data, 'description'),
                Input::optionalString($data, 'amount'), is_numeric($km) ? (int) $km : null, $file instanceof UploadedFile ? $file : null);
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['refund' => $e->getMessage()]);
        }

        return back()->with('status', 'Richiesta inviata. La segreteria la esamina e ti avvisa per email.');
    }

    public function withdraw(string $refund): RedirectResponse
    {
        $this->enabled();
        try {
            $this->refunds->withdraw($refund, $this->current->active());
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['refund' => $e->getMessage()]);
        }

        return back()->with('status', 'Richiesta ritirata.');
    }

    public function file(string $refund): StreamedResponse
    {
        $this->enabled();
        try {
            return $this->refunds->memberFile($refund, $this->current->active());
        } catch (LedgerError) {
            abort(404);
        }
    }

    private function enabled(): void
    {
        abort_unless($this->refunds->enabled(), 404);
    }
}
