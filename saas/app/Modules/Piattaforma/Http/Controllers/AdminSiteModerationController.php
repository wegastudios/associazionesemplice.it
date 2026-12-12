<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Http\Controllers;

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Piattaforma\Admin\PlatformAudit;
use App\Modules\Piattaforma\Admin\SiteModerationNotice;
use App\Modules\Piattaforma\Http\Middleware\UsePlatformSession;
use App\Modules\Piattaforma\Models\PlatformStaff;
use App\Modules\Sito\Contracts\ModerationError;
use App\Modules\Sito\Contracts\SiteModeration;
use App\Modules\Sito\Contracts\SiteModuleReview;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * «Moderazione siti» nell'amministrazione della piattaforma (Sito\Contracts\SiteModeration): i siti pubblicati di tutte
 * le associazioni e i contenuti segnalati (per esempio per il copyright). Lo staff che può modificare sospende o riattiva
 * un sito, sempre con il motivo; l'azione va nel registro e il titolare riceve un'email con il motivo. La sospensione
 * vera (le pagine pubbliche che rispondono «sito sospeso») è del modulo Sito.
 */
final readonly class AdminSiteModerationController
{
    public function __construct(
        private SiteModeration $moderation,
        private PlatformAudit $audit,
        private DatabaseManager $db,
        private SiteModuleReview $modules,
    ) {}

    public function index(): View
    {
        $staff = $this->staff();

        return view('admin.site-moderation', [
            'sites' => $this->moderation->sites(),
            'reports' => $this->moderation->reports(),
            'scripts' => $this->modules->activeCounts(),
            'canWrite' => $staff->canWrite(),
        ]);
    }

    public function suspend(Request $request, string $org, string $site): RedirectResponse
    {
        return $this->act($request, $org, $site, true);
    }

    public function resume(Request $request, string $org, string $site): RedirectResponse
    {
        return $this->act($request, $org, $site, false);
    }

    /** Segna gestita una segnalazione aperta, con il motivo (nel registro dello staff). */
    public function handleReport(Request $request, string $report): RedirectResponse
    {
        $staff = $this->staff();
        $found = null;
        foreach ($this->moderation->reports() as $r) {
            if ($r['id'] === $report) {
                $found = $r;
            }
        }
        abort_if($found === null, 404);
        $reason = trim($request->string('reason')->toString());
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Scrivi come l\'hai gestita (al massimo 500 caratteri): resta nel registro.']);
        }
        try {
            $this->moderation->markHandled($report);
        } catch (ModerationError $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }
        $this->audit->record('site.report.handled', $staff->id, $found['org_id'], ['site' => $found['site_id'], 'report' => $report, 'reason' => $reason], $request);

        return redirect()->route('platform.sites')->with('status', 'Segnalazione segnata come gestita.');
    }

    private function act(Request $request, string $org, string $site, bool $suspend): RedirectResponse
    {
        $staff = $this->staff();
        $found = null;
        foreach ($this->moderation->sites() as $s) {
            if ($s['org_id'] === $org && $s['site_id'] === $site) {
                $found = $s;
            }
        }
        abort_if($found === null, 404);
        $reason = trim($request->string('reason')->toString());
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Scrivi il motivo (al massimo 500 caratteri): lo legge anche il titolare.']);
        }
        try {
            if ($suspend) {
                $this->moderation->suspend($org, $site, $reason);
            } else {
                $this->moderation->resume($org, $site);
            }
        } catch (ModerationError $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }
        $this->audit->record($suspend ? 'site.suspended' : 'site.resumed', $staff->id, $org, ['site' => $site, 'reason' => $reason], $request);
        $notified = $this->notifyOwner($org, $found['org_name'], $found['url'], $reason, $suspend);

        return redirect()->route('platform.sites')->with('status', ($suspend ? 'Sito sospeso.' : 'Sito riattivato.')
            .($notified ? ' Il titolare riceve un\'email con il motivo.' : ' Email al titolare non inviata: avvisalo tu.'));
    }

    /** L'email al titolare più vecchio dell'associazione; un errore della posta non annulla l'azione. */
    private function notifyOwner(string $org, string $orgName, string $url, string $reason, bool $suspended): bool
    {
        $owner = $this->db->connection('pgsql')->table('core.org_users as m')->join('core.users as u', 'u.id', '=', 'm.user_id')
            ->where('m.org_id', $org)->where('m.role', OrgRole::Owner->value)->orderBy('m.created_at')->first(['u.email', 'u.name']);
        $email = $owner->email ?? null;
        $name = $owner->name ?? null;
        if (! is_string($email) || $email === '') {
            return false;
        }
        try {
            Notification::route('mail', $email)->notify(new SiteModerationNotice($suspended, is_string($name) ? $name : '', $orgName, $url, $reason));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    private function staff(): PlatformStaff
    {
        $staff = Auth::guard(UsePlatformSession::GUARD)->user();
        abort_unless($staff instanceof PlatformStaff, 403);

        return $staff;
    }
}
