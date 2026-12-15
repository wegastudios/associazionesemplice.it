<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Http\Middleware\AuthenticateMember;
use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberAccess;
use App\Modules\AreaSoci\Services\MemberTwoFactor;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\HostCookies;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgTexts;
use DateTimeInterface;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Cookie;

/** Entrata e uscita dei soci: email → link e codice, link della segreteria, scelta della scheda, uscita. */
final readonly class AccessController
{
    private const SENT = 'Se l\'indirizzo è di un socio, è partita un\'email con un link e un codice a 6 cifre: apri il link oppure scrivi qui il codice. Controlla anche la posta indesiderata.';

    public function __construct(
        private MemberAccess $access,
        private CurrentMember $current,
        private RateLimiter $limiter,
        private MemberTwoFactor $twoFactor,
    ) {}

    public function show(Request $request): Response
    {
        return Inertia::render('AreaSoci/Accesso', [
            'orgName' => self::org($request)['name'],
            'step' => $request->session()->get('member_login_step', 'email'),
            'email' => $request->session()->get('member_login_email', ''),
            'message' => $request->session()->get('member_login_message'),
            'demoMember' => DemoScale::memberEntryOpen(self::org($request)['slug']),
        ]);
    }

    public function request(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['email' => ['required', 'email:rfc', 'max:254']]));
        $email = mb_strtolower(Input::string($data, 'email'));
        $this->throttle('member-mail:'.$request->ip(), 10, 600);
        // Cinque all'ora per email e indirizzo: un estraneo non esaurisce le richieste di chi ha davvero bisogno del codice.
        // Per la sola email un tetto più largo contro gli invii a raffica. La risposta è comunque la stessa.
        $byPair = $this->limiter->attempt('member-mail:'.hash('sha256', $email.'|'.$request->ip()), 5, static fn (): bool => true, 3600) === true;
        $byEmail = $this->limiter->attempt('member-mail-all:'.hash('sha256', $email), 30, static fn (): bool => true, 3600) === true;
        if ($byPair && $byEmail) {
            $this->access->requestEmail($email, $request->getSchemeAndHttpHost(), self::org($request)['name']);
        }

        return redirect('/area/accesso')->with('member_login_step', 'code')->with('member_login_email', $email)->with('member_login_message', OrgTexts::say(self::SENT));
    }

    public function code(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['email' => ['required', 'email:rfc', 'max:254'], 'code' => ['required', 'digits:6']]));
        $this->throttle('member-code:'.$request->ip(), 20, 600);
        $person = $this->access->verifyCode(Input::string($data, 'email'), Input::string($data, 'code'));
        if ($person === null) {
            return redirect('/area/accesso')->with('member_login_step', 'code')->with('member_login_email', Input::string($data, 'email'))
                ->withErrors(['code' => 'Codice non corretto o scaduto: riprova o chiedine uno nuovo.']);
        }

        return $this->enter($request, $person, mb_strtolower(Input::string($data, 'email')));
    }

    /** Il link ricevuto per email si apre qui senza consumarlo (i controlli della posta lo aprono per verificarlo): si entra con il pulsante. */
    public function linkPage(Request $request, string $token): Response
    {
        return Inertia::render('AreaSoci/Entra', ['orgName' => self::org($request)['name'], 'token' => $token]);
    }

    public function link(Request $request, string $token): RedirectResponse
    {
        $this->throttle('member-link:'.$request->ip(), 20, 600);
        $who = $this->access->consumeLink($token);
        if ($who === null) {
            return redirect('/area/accesso')->with('member_login_message', 'Il link non vale più (è scaduto o è già stato usato): chiedine uno nuovo.');
        }

        return $this->enter($request, $who['person_id'], $who['email']);
    }

    /**
     * Dove andare dopo l'accesso: la pagina del QR salvata prima del login, solo se è un indirizzo di QR e della stessa
     * associazione; altrimenti l'area soci. Si usa una volta sola.
     */
    private static function returnPath(Request $request): string
    {
        $back = $request->session()->pull(AuthenticateMember::RETURN);
        $org = $request->attributes->get('member_org');
        $orgId = is_array($org) && is_string($org['id'] ?? null) ? $org['id'] : null;
        if (! is_array($back) || ! is_string($back['path'] ?? null) || preg_match(AuthenticateMember::RETURN_PATH, $back['path']) !== 1
            || $orgId === null || ($back['org'] ?? null) !== $orgId) {
            return '/area';
        }

        return $back['path'];
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->access->close($this->current->require()['session']);
        $request->session()->invalidate();

        return self::forgetMemberCookies($request, redirect('/area/accesso'));
    }

    public function logoutAll(Request $request): RedirectResponse
    {
        $this->access->closeAll($this->current->require()['person']);
        $request->session()->invalidate();

        return self::forgetMemberCookies($request, redirect('/area/accesso'))
            ->with('member_login_message', 'Uscita fatta da tutti i dispositivi.');
    }

    /** Apre la scheda di un minore di cui si è tutori (o torna alla propria). */
    public function switch(Request $request, string $person): RedirectResponse
    {
        if (! in_array($person, $this->current->ids(), true)) {
            abort(404);
        }
        $request->session()->put(AuthenticateMember::ACTIVE, $person);

        return redirect('/area');
    }

    private function enter(Request $request, string $personId, ?string $email): RedirectResponse
    {
        // Verifica in due passaggi accesa sulla scheda: prima del cookie d'accesso serve il codice dell'app (10 minuti).
        if ($this->twoFactor->isOn($personId)) {
            $request->session()->regenerate();
            $request->session()->put(TwoFactorController::PENDING, ['person' => $personId, 'email' => $email, 'at' => time()]);

            return redirect('/area/accesso/verifica');
        }

        return $this->open($request, $personId, $email);
    }

    /** Apre l'accesso (cookie della sessione del socio). Dopo il primo passaggio, e dopo il codice se la verifica è accesa. */
    public function open(Request $request, string $personId, ?string $email): RedirectResponse
    {
        $request->session()->forget(TwoFactorController::PENDING);
        $token = $this->access->open($personId, $email, $request->userAgent());
        $request->session()->regenerate();
        $request->session()->forget(AuthenticateMember::ACTIVE);

        $to = self::returnPath($request);

        return redirect($to)->withCookie(self::sessionCookie($request, $token, now()->addDays(MemberAccess::MAX_DAYS)));
    }

    /** Il cookie dell'accesso. Con il prefisso __Host- il percorso deve essere «/» (Core\Contracts\HostCookies); altrimenti resta «/area» come prima. */
    public static function sessionCookie(Request $request, string $token, DateTimeInterface $expires): Cookie
    {
        return Cookie::create(AuthenticateMember::cookieName($request), $token, $expires, HostCookies::eligible($request) ? '/' : '/area', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX);
    }

    /** Cancella il cookie dell'accesso con entrambi i nomi (quello col prefisso e quello di prima, che ha un altro percorso). */
    private static function forgetMemberCookies(Request $request, RedirectResponse $response): RedirectResponse
    {
        if (HostCookies::eligible($request)) {
            $response->withCookie(Cookie::create(AuthenticateMember::cookieName($request))->withPath('/')->withExpires(1)->withSecure(true));
        }

        return $response->withCookie(Cookie::create(AuthenticateMember::COOKIE)->withPath('/area')->withExpires(1));
    }

    private function throttle(string $key, int $max, int $seconds): void
    {
        if ($this->limiter->tooManyAttempts($key, $max)) {
            throw ValidationException::withMessages(['email' => 'Troppi tentativi: riprova tra qualche minuto.']);
        }
        $this->limiter->hit($key, $seconds);
    }

    /** @return array{id: string, name: string, slug: string} */
    public static function org(Request $request): array
    {
        $org = $request->attributes->get('member_org');

        return is_array($org) && is_string($org['id'] ?? null) && is_string($org['name'] ?? null) && is_string($org['slug'] ?? null)
            ? ['id' => $org['id'], 'name' => $org['name'], 'slug' => $org['slug']] : abort(404);
    }
}
