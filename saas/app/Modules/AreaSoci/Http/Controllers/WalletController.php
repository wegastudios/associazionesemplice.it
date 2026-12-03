<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Wallet\MemberWallet;
use App\Modules\Core\Contracts\Input;
use App\Modules\Soci\Contracts\MemberProfiles;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/**
 * Tessera nel telefono. Soci: scaricano il .pkpass di Apple o aprono il link di Google (404 se l'associazione non l'ha accesa).
 * Gestionale: accende e spegne, carica i certificati (password di conferma) e li toglie.
 */
final readonly class WalletController
{
    public function __construct(private MemberWallet $wallet, private CurrentMember $current, private MemberProfiles $profiles) {}

    public function apple(Request $request): Response
    {
        if (! $this->wallet->appleReady()) {
            abort(404);
        }
        $card = $this->cardData($request);
        try {
            $bytes = $this->wallet->applePass($card);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return new Response($bytes, 200, [
            'Content-Type' => 'application/vnd.apple.pkpass', 'Content-Disposition' => 'attachment; filename="tessera.pkpass"',
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function google(Request $request): RedirectResponse
    {
        if (! $this->wallet->googleReady()) {
            abort(404);
        }
        try {
            $url = $this->wallet->googleUrl($this->cardData($request), $request->getSchemeAndHttpHost());
        } catch (InvalidArgumentException) {
            return back()->withErrors(['wallet' => 'Non riesco a preparare la tessera per Google Wallet: avvisa la segreteria.']);
        }

        return redirect()->away($url);
    }

    /**
     * Solo i soci in regola (non sospesi, non usciti) hanno la tessera nel telefono.
     *
     * @return array{serial: string, name: string, type: string, card_number: string, until_text: string, expires_iso: string|null, org: string, color: string, url: string, description: string, id: string}
     */
    private function cardData(Request $request): array
    {
        $m = $this->current->require();
        $card = $this->profiles->card($this->current->active()) ?? abort(404);
        if (! $card['member'] || $card['left'] || $card['suspended']) {
            abort(404);
        }
        $custom = str_starts_with((string) $request->route()?->getName(), 'custom.');
        $url = $custom
            ? URL::signedRoute('custom.member.verify', ['host' => $request->getHost(), 'person' => $card['id'], 'v' => $card['qr_version']])
            : URL::signedRoute('member.verify', ['org' => $m['org_slug'], 'person' => $card['id'], 'v' => $card['qr_version']]);
        $until = $card['valid_to'];

        return [
            'id' => $card['id'], 'serial' => 'asem-'.$card['id'],
            'name' => trim($card['first_name'].' '.$card['last_name']), 'type' => $card['type_label'],
            'card_number' => $card['card_number'] ?? '—',
            'until_text' => $until !== null ? $this->dmy($until) : '—',
            'expires_iso' => $until !== null ? $this->endOfDay($until) : null,
            'org' => $m['org_name'], 'color' => MemberWallet::COLOR, 'url' => $url, 'description' => 'Tessera associativa',
        ];
    }

    /** La data può arrivare come Y-m-d o già come d/m/Y. */
    private function dmy(string $d): string
    {
        $x = DateTimeImmutable::createFromFormat('Y-m-d', $d);

        return $x === false ? $d : $x->format('d/m/Y');
    }

    private function endOfDay(string $d): ?string
    {
        $x = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $d.' 23:59:59');

        return $x === false ? null : $x->format('c');
    }

    // ---------- Gestionale ----------

    public function update(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['enabled' => ['boolean']]));
        $on = Input::bool($data, 'enabled', false);
        $status = $this->wallet->status();
        if ($on && $status['apple'] === null && $status['google'] === null) {
            return back()->withErrors(['wallet' => 'Carica prima almeno un certificato (Apple o Google).']);
        }
        $this->wallet->setEnabled($on);

        return back()->with('status', $on ? 'Tessera nel telefono accesa.' : 'Tessera nel telefono spenta.');
    }

    public function saveApple(Request $request): RedirectResponse
    {
        $request->validate([
            'p12' => ['nullable', 'required_without:cert', 'file', 'max:100'], 'p12_password' => ['nullable', 'string', 'max:200'],
            'cert' => ['nullable', 'required_without:p12', 'file', 'max:100'], 'key' => ['nullable', 'required_with:cert', 'file', 'max:100'],
            'wwdr' => ['required', 'file', 'max:100'],
        ]);
        $p12 = $request->file('p12');
        $cert = $request->file('cert');
        $key = $request->file('key');
        $wwdr = $request->file('wwdr');
        $password = $request->input('p12_password');
        try {
            if ($p12 !== null) {
                $this->wallet->saveApple((string) $p12->get(), is_string($password) ? $password : '', (string) $wwdr?->get());
            } else {
                $this->wallet->saveApplePem((string) $cert?->get(), (string) $key?->get(), (string) $wwdr?->get());
            }
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['wallet' => $e->getMessage()]);
        }

        return back()->with('status', 'Certificato di Apple Wallet salvato.');
    }

    public function saveGoogle(Request $request): RedirectResponse
    {
        $request->validate(['issuer' => ['required', 'string', 'max:40'], 'json' => ['required', 'file', 'max:50']]);
        $issuer = $request->input('issuer');
        try {
            $this->wallet->saveGoogle(is_string($issuer) ? $issuer : '', (string) $request->file('json')?->get());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['wallet' => $e->getMessage()]);
        }

        return back()->with('status', 'Chiave di Google Wallet salvata.');
    }

    public function clear(): RedirectResponse
    {
        $this->wallet->clear();

        return back()->with('status', 'Certificati e chiavi tolti: la tessera nel telefono è spenta.');
    }
}
