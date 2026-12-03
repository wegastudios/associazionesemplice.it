<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Http\Controllers;

use App\Modules\Core\Contracts\OwnerExports;
use App\Modules\Piattaforma\Admin\PlatformAudit;
use App\Modules\Piattaforma\Admin\SuperAdmins;
use App\Modules\Piattaforma\Http\Middleware\UsePlatformSession;
use App\Modules\Piattaforma\Models\PlatformStaff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * «Copie per i titolari» nell'amministrazione della piattaforma (Core\Contracts\OwnerExports): l'elenco delle copie
 * complete preparate per i titolari, con stato e scadenza, e la richiesta «copia completa per tutte le associazioni»
 * per la chiusura del servizio (decisione del titolare, risposta dei consulenti del 2/12/2026). La richiesta per tutte
 * la fa solo il super amministratore, con la conferma: va in coda e la pagina risponde subito. Resta nel registro.
 */
final readonly class AdminOwnerExportsController
{
    public function __construct(
        private OwnerExports $exports,
        private PlatformAudit $audit,
        private SuperAdmins $superAdmins,
    ) {}

    public function index(Request $request): View
    {
        $staff = $this->staff();
        $batch = $request->string('richiesta')->toString();
        $batch = Str::isUuid($batch) ? $batch : null;

        return view('admin.owner-exports', [
            'batches' => $this->exports->batches(),
            'copies' => $this->exports->copies($batch),
            'batch' => $batch,
            'labels' => OwnerExports::STATUS_LABELS,
            'maxDays' => OwnerExports::MAX_DAYS,
            'canPrepareAll' => $staff->canWrite() && $this->superAdmins->is($staff),
        ]);
    }

    public function prepareAll(Request $request): RedirectResponse
    {
        $staff = $this->staff();
        abort_unless($this->superAdmins->is($staff), 403);
        $days = $request->integer('days', 30);
        if ($days < 1 || $days > OwnerExports::MAX_DAYS) {
            throw ValidationException::withMessages(['days' => 'I giorni vanno da 1 a '.OwnerExports::MAX_DAYS.'.']);
        }
        if (! $request->boolean('confirm')) {
            throw ValidationException::withMessages(['confirm' => 'Spunta la conferma: ogni titolare riceve un\'email quando la sua copia è pronta.']);
        }
        $id = $this->exports->prepareForAll($days, $staff->id);
        $this->audit->record('orgs.owner_exports_requested', $staff->id, null, ['batch' => $id, 'days' => $days], $request);

        return redirect()->route('platform.owner-exports', ['richiesta' => $id])
            ->with('status', 'Richiesta in coda: le copie si preparano una dopo l\'altra e ogni titolare riceve un\'email quando la sua è pronta.');
    }

    private function staff(): PlatformStaff
    {
        $staff = Auth::guard(UsePlatformSession::GUARD)->user();
        abort_unless($staff instanceof PlatformStaff, 403);

        return $staff;
    }
}
