<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Services\ProcessingFees;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Gestionale: la commissione di incasso di ogni metodo e se farla pagare a chi paga (spenta di partenza, con l'avviso sul divieto). */
final readonly class ProcessingFeesController
{
    public function __construct(
        private ProcessingFees $fees,
        private OrgContext $context,
        private AuditLog $audit,
    ) {}

    public function index(): Response
    {
        $methods = [];
        foreach (ProcessingFees::PROVIDERS as $p) {
            $f = $this->fees->of($p);
            $methods[] = [
                'id' => $p, 'name' => OnlinePayments::label($p, true),
                'fixed' => $f['fixed'] > 0 ? Money::plain($f['fixed']) : '',
                'pct' => $f['bp'] > 0 ? rtrim(rtrim(number_format($f['bp'] / 100, 2, ',', ''), '0'), ',') : '',
                'pass' => $f['pass'], 'note' => $this->fees->note($p),
            ];
        }

        return Inertia::render('AreaSoci/Commissioni', ['methods' => $methods]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (ProcessingFees::PROVIDERS as $p) {
            $rules[$p.'_fixed'] = ['nullable', 'string', 'max:12'];
            $rules[$p.'_pct'] = ['nullable', 'string', 'max:8'];
            $rules[$p.'_pass'] = ['boolean'];
        }
        $data = Input::of($request->validate($rules));
        $saved = [];
        foreach (ProcessingFees::PROVIDERS as $p) {
            $fixed = Money::parse(Input::optionalString($data, $p.'_fixed')) ?? 0;
            $raw = str_replace(',', '.', trim(Input::optionalString($data, $p.'_pct') ?? ''));
            if ($raw !== '' && ! is_numeric($raw)) {
                throw ValidationException::withMessages([$p.'_pct' => 'La percentuale va scritta in numeri, per esempio 1,5.']);
            }
            $bp = $raw === '' ? 0 : (int) round((float) $raw * 100);
            if ($fixed < 0 || $fixed > ProcessingFees::MAX_FIXED) {
                throw ValidationException::withMessages([$p.'_fixed' => 'La parte fissa va da 0 a 20 €.']);
            }
            if ($bp < 0 || $bp > ProcessingFees::MAX_BP) {
                throw ValidationException::withMessages([$p.'_pct' => 'La percentuale va da 0 a 25.']);
            }
            $pass = Input::bool($data, $p.'_pass', false);
            $this->fees->save($p, $fixed, $bp, $pass);
            $saved[$p] = $pass;
        }
        $this->audit->record('payment.fees_saved', 'core.orgs', $this->context->require()->id, ['pass' => implode(',', array_keys(array_filter($saved)))]);

        return back()->with('status', 'Commissioni salvate.');
    }
}
