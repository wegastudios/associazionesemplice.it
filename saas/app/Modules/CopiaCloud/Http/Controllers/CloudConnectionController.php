<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Http\Controllers;

use App\Modules\CopiaCloud\Destinations\CloudException;
use App\Modules\CopiaCloud\Destinations\CloudFailure;
use App\Modules\CopiaCloud\Services\CloudConnector;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Pagina «Copia nel cloud»: tre dichiarazioni, permesso dato sul sito di Google o Microsoft, ritorno, scollega. */
final readonly class CloudConnectionController
{
    /** Richiesta in corso, nella sessione di chi collega: vale una volta sola e per pochi minuti. */
    private const PENDING = 'cloud_copy_pending';

    private const MINUTES = 15;

    public function __construct(private CloudConnector $connector, private OrgContext $context) {}

    public function index(): Response
    {
        return Inertia::render('CopiaCloud/Collega', ['connection' => $this->connector->view(), 'providers' => $this->connector->available()]);
    }

    public function connect(Request $request): HttpResponse
    {
        $rules = ['provider' => ['required', 'string', 'max:20']];
        $messages = [];
        foreach (CloudConnector::DECLARATIONS as $d) {
            $rules[$d] = ['accepted'];
            $messages[$d.'.accepted'] = 'Per collegare serve questa dichiarazione.';
        }
        $provider = Input::string(Input::of($request->validate($rules, $messages)), 'provider');
        $destination = $this->connector->destination($provider);
        if ($destination === null) {
            return back()->withErrors(['provider' => 'Questo servizio non si può collegare.']);
        }

        $this->connector->declared($provider);
        $state = Str::random(40);
        $verifier = Str::random(64);
        $request->session()->put(self::PENDING, [
            'state' => $state, 'verifier' => $verifier, 'provider' => $provider,
            'org' => $this->context->require()->id, 'until' => now()->addMinutes(self::MINUTES)->getTimestamp(),
        ]);

        return Inertia::location($destination->authorizationUrl($state, $verifier, self::returnUrl($provider)));
    }

    /** Ritorno dal servizio: vale solo per la richiesta partita da questa sessione e per la stessa associazione. */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        $pending = $request->session()->pull(self::PENDING);
        $state = $request->query('state');
        $page = redirect()->route('cloud.copy');
        $pending = is_array($pending) ? $pending : [];
        $expected = $pending['state'] ?? null;
        $verifier = $pending['verifier'] ?? null;
        $until = $pending['until'] ?? null;
        if (! is_string($state) || ! is_string($expected) || ! hash_equals($expected, $state) || ! is_string($verifier)
            || ($pending['provider'] ?? null) !== $provider || ($pending['org'] ?? null) !== $this->context->require()->id
            || ! is_int($until) || $until < now()->getTimestamp()) {
            return $page->withErrors(['cloud' => 'Il collegamento è scaduto o non è partito da qui. Riprova.']);
        }
        $code = $request->query('code');
        $destination = $this->connector->destination($provider);
        if (! is_string($code) || $code === '' || $destination === null) {
            return $page->withErrors(['cloud' => 'Il permesso non è stato dato: non è cambiato niente.']);
        }
        try {
            $this->connector->connect($destination, $code, $verifier, self::returnUrl($provider));
        } catch (CloudException $e) {
            return $page->withErrors(['cloud' => $e->failure === CloudFailure::Reconnect
                ? 'Il permesso di salvare i file non è arrivato. Riprova e, se te lo chiede, lascialo selezionato.'
                : 'Il servizio non risponde. Riprova tra qualche minuto.']);
        }

        return $page->with('status', $destination->label().' collegato. La prima copia parte entro un\'ora.');
    }

    public function disconnect(): RedirectResponse
    {
        $this->connector->disconnect();

        return redirect()->route('cloud.copy')->with('status', 'Cloud scollegato. I file già copiati restano nel tuo account.');
    }

    /** Sempre sull'indirizzo dell'applicazione: è quello registrato presso Google e Microsoft. */
    private static function returnUrl(string $provider): string
    {
        $base = config('app.url');

        return rtrim(is_string($base) ? $base : '', '/').route('cloud.copy.callback', ['provider' => $provider], false);
    }
}
