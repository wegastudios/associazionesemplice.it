<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Http\Controllers;

use App\Modules\Piattaforma\Admin\PlatformAudit;
use App\Modules\Piattaforma\Http\Middleware\UsePlatformSession;
use App\Modules\Piattaforma\Models\PlatformStaff;
use App\Modules\Sito\Contracts\ModerationError;
use App\Modules\Sito\Contracts\SiteModuleReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * «Script dei siti» nell'amministrazione della piattaforma (decisione di Luca, 10/12/2026): lo staff legge lo script che
 * un'associazione vuole mettere sul suo sito, con gli indirizzi che contatta e la versione che sostituisce, poi approva o
 * rifiuta con il motivo; può spegnere tutti gli script di un sito. Ogni azione va nel registro dello staff.
 */
final readonly class AdminSiteModulesController
{
    public function __construct(private SiteModuleReview $review, private PlatformAudit $audit) {}

    public function index(): View
    {
        return view('admin.site-modules', ['requests' => $this->review->pending(), 'canWrite' => $this->staff()->canWrite()]);
    }

    public function approve(Request $request, string $module): RedirectResponse
    {
        $staff = $this->staff();
        $found = $this->find($module);
        try {
            $this->review->approve($module, $staff->id);
        } catch (ModerationError $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }
        $this->audit->record('site.module.approved', $staff->id, $found['org_id'], ['site' => $found['site_id'], 'module' => $module, 'name' => $found['name']], $request);

        return redirect()->route('platform.sites.modules')->with('status', 'Script approvato: è sul sito.');
    }

    public function reject(Request $request, string $module): RedirectResponse
    {
        $staff = $this->staff();
        $found = $this->find($module);
        $reason = $this->reason($request, 'Scrivi il motivo (al massimo 500 caratteri): lo leggono titolare e amministratori.');
        try {
            $this->review->reject($module, $staff->id, $reason);
        } catch (ModerationError $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }
        $this->audit->record('site.module.rejected', $staff->id, $found['org_id'], ['site' => $found['site_id'], 'module' => $module, 'name' => $found['name'], 'reason' => $reason], $request);

        return redirect()->route('platform.sites.modules')->with('status', 'Script rifiutato.');
    }

    public function disable(Request $request, string $org, string $site): RedirectResponse
    {
        $staff = $this->staff();
        $reason = $this->reason($request, 'Scrivi il motivo (al massimo 500 caratteri): resta nel registro.');
        $count = $this->review->disableAll($org, $site, $staff->id);
        abort_if($count === 0, 404);
        $this->audit->record('site.module.disabled', $staff->id, $org, ['site' => $site, 'count' => $count, 'reason' => $reason], $request);

        return redirect()->route('platform.sites')->with('status', 'Script spenti: '.$count.'.');
    }

    /** @return array{org_id: string, site_id: string, name: string} */
    private function find(string $module): array
    {
        foreach ($this->review->pending() as $request) {
            if ($request['id'] === $module) {
                return $request;
            }
        }
        abort(404);
    }

    private function reason(Request $request, string $message): string
    {
        $reason = trim($request->string('reason')->toString());
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => $message]);
        }

        return $reason;
    }

    private function staff(): PlatformStaff
    {
        $staff = Auth::guard(UsePlatformSession::GUARD)->user();
        abort_unless($staff instanceof PlatformStaff, 403);

        return $staff;
    }
}
