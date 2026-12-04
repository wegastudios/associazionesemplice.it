<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Http\Controllers;

use App\Modules\Backup\Contracts\ExternalCopy;
use App\Modules\Core\Contracts\PlatformSettingsStore;
use App\Modules\Piattaforma\Admin\PlatformAudit;
use App\Modules\Piattaforma\Models\PlatformStaff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Impostazioni → Copia esterna (decisione del titolare del 4/12/2026): destinazione SFTP dei dump, prova di collegamento,
 * attivazione. Solo l'amministratore cambia, prova e attiva; nessuna 2FA in più (2FA mai obbligatoria). Ogni modifica va
 * nel registro con le sole chiavi cambiate. Cambiare la destinazione la disattiva: si riattiva dopo una nuova prova.
 */
final readonly class AdminExternalBackupController
{
    private const PREFIX = 'external.';

    /** Le chiavi che si scrivono dal modulo (attiva ha i suoi pulsanti). */
    private const FORM = ['external.host', 'external.port', 'external.username', 'external.private_key', 'external.passphrase',
        'external.password', 'external.fingerprint', 'external.root', 'external.in_eu'];

    public function __construct(
        private PlatformSettingsStore $settings,
        private PlatformAudit $audit,
        private ExternalCopy $copy,
    ) {}

    public function show(): View
    {
        return $this->page();
    }

    public function save(Request $request): RedirectResponse|View
    {
        $staff = $this->admin();
        $values = [];
        foreach (self::FORM as $key) {
            $value = $request->input('settings.'.str_replace('.', '_', $key));
            $values[$key] = is_string($value) ? $value : '';
        }
        $values['external.in_eu'] = $request->boolean('settings.external_in_eu') ? '1' : '';
        $clear = array_values(array_filter(
            array_map(static fn (mixed $k): string => is_string($k) ? $k : '', (array) $request->input('clear', [])),
            static fn (string $k): bool => in_array($k, ['external.private_key', 'external.passphrase', 'external.password'], true),
        ));

        try {
            $changed = $this->settings->save($values, $clear, null);
        } catch (InvalidArgumentException $e) {
            return $this->page($e->getMessage(), $values);
        }

        if ($changed !== []) {
            // Destinazione cambiata: la copia si ferma finché una nuova prova non riesce e qualcuno la riattiva.
            $this->settings->save(['external.active' => ''], [], null);
            $this->audit->record(ExternalCopy::UPDATED, $staff->id, null, ['keys' => $changed], $request);
        }

        return redirect()->route('platform.settings.external')
            ->with('status', $changed === [] ? 'Nessuna modifica.' : 'Destinazione salvata. Fai la prova prima di attivarla.');
    }

    public function test(Request $request): RedirectResponse
    {
        $staff = $this->admin();
        $result = $this->copy->test();
        $this->audit->record(ExternalCopy::TESTED, $staff->id, null, ['ok' => $result['ok']], $request);

        return redirect()->route('platform.settings.external')->with($result['ok'] ? 'status' : 'problem', $result['message']);
    }

    public function activate(Request $request): RedirectResponse
    {
        $staff = $this->admin();
        $on = $request->boolean('on');
        $status = $this->copy->status();
        if ($on && ! $status['can_activate']) {
            return redirect()->route('platform.settings.external')->with('problem', 'Prima serve una prova riuscita dopo l\'ultima modifica.');
        }
        if ($on && ! $this->inEu()) {
            return redirect()->route('platform.settings.external')->with('problem', 'Conferma che la destinazione è nell\'Unione europea.');
        }

        $this->settings->save(['external.active' => $on ? '1' : ''], [], null);
        $this->audit->record($on ? ExternalCopy::ACTIVATED : ExternalCopy::DEACTIVATED, $staff->id, null, [], $request);

        return redirect()->route('platform.settings.external')->with('status', $on ? 'Copia esterna attivata.' : 'Copia esterna disattivata.');
    }

    private function admin(): PlatformStaff
    {
        $staff = Auth::guard('platform')->user();
        abort_unless($staff instanceof PlatformStaff && $staff->canManageUsers(), 403, 'Solo l\'amministratore cambia la copia esterna.');

        return $staff;
    }

    private function inEu(): bool
    {
        return ($this->settings->forPage()['external.in_eu']['value'] ?? '') === '1';
    }

    /**
     * @param  array<string, string>|null  $sent  valori appena inviati (se il salvataggio è fallito)
     */
    private function page(?string $problem = null, ?array $sent = null): View
    {
        $fields = array_filter($this->settings->forPage(), static fn (string $key): bool => str_starts_with($key, self::PREFIX)
            && $key !== 'external.active', ARRAY_FILTER_USE_KEY);
        if ($sent !== null) {
            foreach ($fields as $key => $field) {
                $fields[$key]['value'] = $field['secret'] ? '' : ($sent[$key] ?? '');
            }
        }
        $staff = Auth::guard('platform')->user();

        return view('admin.external-backup', [
            'fields' => $fields,
            'status' => $this->copy->status(),
            'problem' => $problem,
            'canEdit' => $staff instanceof PlatformStaff && $staff->canManageUsers(),
        ]);
    }
}
