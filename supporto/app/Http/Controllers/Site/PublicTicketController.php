<?php

namespace App\Http\Controllers\Site;

use App\Exceptions\HubRejectedException;
use App\Exceptions\HubUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\SupportTicket;
use App\Models\Topic;
use App\Services\Site\CustomerLink;
use App\Services\Site\HubClient;
use App\Services\Site\HumanCheck;
use App\Services\Site\TicketService;
use App\Support\Analytics;
use App\Support\ProductPlans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Modulo ticket pubblico e pagina del ticket per il cliente (link firmato). */
class PublicTicketController extends Controller
{
    public function create(Request $request, HumanCheck $human): View|RedirectResponse
    {
        if (! is_array($request->session()->get('customer'))) {
            return $this->toPortalLogin();
        }

        return view('site.ticket-new', [
            'formToken' => $human->issue(),
            'products' => ProductPlans::selectable((array) ($request->session()->get('customer.plans') ?? [])),
            'privacyUrl' => config('support.privacy.url'),
            'topics' => Topic::query()->forPublic()->orderBy('sort')->orderBy('name')->get(),
            'plans' => Plan::query()->where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
            'related' => $request->query('rif'),
            'customer' => $request->session()->get('customer'),
        ]);
    }

    public function store(Request $request, TicketService $tickets, HumanCheck $human): RedirectResponse
    {
        // Solo chi ha fatto l'accesso dal portale può aprire un ticket
        if (! is_array($request->session()->get('customer'))) {
            return $this->toPortalLogin();
        }

        // Controllo anti-bot: campo trappola compilato = scarto silenzioso (il bot crede di aver inviato)
        $check = $human->verify($request);
        if ($check === HumanCheck::BOT) {
            return redirect()->route('ticket.received');
        }
        if ($check !== HumanCheck::OK) {
            $message = $check === HumanCheck::TOO_FAST
                ? 'Il modulo è stato inviato troppo in fretta: attendi qualche secondo e premi di nuovo Invia.'
                : 'Il modulo è scaduto: ricarica la pagina e invia di nuovo la richiesta.';

            // Il testo scritto resta nel modulo; il modulo ricaricato porta una marca nuova
            return back()->withInput($request->except(HumanCheck::TOKEN_FIELD))->withErrors(['form' => $message]);
        }

        $data = $request->validate([
            'privacy_accepted' => 'accepted',
            'customer_name' => 'required|string|max:150',
            'customer_email' => 'required|email|max:190',
            'subject' => 'required|string|max:200',
            'body' => 'required|string|min:10|max:10000',
            'product' => ['required', Rule::in(array_keys(ProductPlans::PRODUCTS))],
            'topic_id' => 'nullable|integer|exists:topics,id',
            'plan_id' => 'nullable|integer|exists:plans,id',
            'related_hub_id' => 'nullable|integer|min:1',
        ], [
            'privacy_accepted.accepted' => 'Per inviare la richiesta devi accettare l\'informativa sulla privacy e il trattamento dei dati.',
        ]);
        unset($data['privacy_accepted']);

        // Con l'accesso unico nome, email e piano vengono dal portale e non dal modulo (non modificabili)
        if (is_array($customer = $request->session()->get('customer'))) {
            $data['customer_email'] = $customer['email'];
            $data['customer_id'] = $customer['customer_id'] ?? null;
            if ($customer['name'] !== null) {
                $data['customer_name'] = $customer['name'];
            }
            $data['plan_id'] = $customer['plan_id'] ?? null;
        }

        // Il prodotto «Gestionale» si sceglie solo se le guide sono accese o si è clienti del gestionale
        if (! array_key_exists($data['product'], ProductPlans::selectable((array) ($request->session()->get('customer.plans') ?? [])))) {
            return back()->withInput($request->except(HumanCheck::TOKEN_FIELD))->withErrors(['product' => "Scegli il prodotto dall'elenco."]);
        }

        // L'argomento deve essere del prodotto scelto o «Per tutti»
        if (! empty($data['topic_id']) && ! Topic::query()->forPublic()->whereKey($data['topic_id'])
            ->where(fn ($q) => $q->whereNull('product')->orWhere('product', $data['product']))->exists()) {
            return back()->withInput($request->except(HumanCheck::TOKEN_FIELD))->withErrors(['topic_id' => 'L\'argomento scelto non riguarda questo prodotto.']);
        }
        // Piano e livello di assistenza vengono dal portale (accesso unico), non dal modulo
        $data += ProductPlans::pick((array) ($request->session()->get('customer.plans') ?? []), $data['product']);

        $ticket = $tickets->open([
            ...$data,
            // Prova dell'accettazione esplicita: data e versione dell'informativa mostrata
            'privacy_accepted_at' => now(),
            'privacy_version' => (string) config('support.privacy.version'),
            'portal_context' => ['user_agent' => mb_substr((string) $request->userAgent(), 0, 200)],
        ]);

        // Statistiche: solo l'argomento, mai il testo né l'id del ticket
        Analytics::flash($request, 'ticket_open', ['topic' => (string) (Topic::query()->whereKey($data['topic_id'] ?? 0)->value('name') ?? 'nessuno')]);

        // Con l'id assegnato il cliente va alla pagina del ticket; senza (hub non raggiungibile) vede la conferma di ricezione
        return $ticket->isRegistered()
            ? redirect(CustomerLink::show($ticket))->with('ok', "Richiesta ricevuta: la tua richiesta è la numero {$ticket->hub_id}. Ti abbiamo scritto una conferma per email.")
            : redirect()->route('ticket.received');
    }

    private function toPortalLogin(): RedirectResponse
    {
        return redirect(rtrim((string) config('support.sso.portal'), '/').'/supporto/accedi');
    }

    public function received(): View
    {
        return view('site.ticket-received');
    }

    public function show(int $hubId, HubClient $hub): View
    {
        $ticket = $this->find($hubId)->load('messages', 'topic');

        return view('site.ticket', [
            'ticket' => $ticket,
            'messages' => $ticket->messages->where('author_type', '!=', 'note'),
            'replyUrl' => CustomerLink::reply($ticket),
            'canReopen' => $this->canReopen($hub),
        ]);
    }

    public function reply(Request $request, int $hubId, TicketService $tickets): RedirectResponse
    {
        $ticket = $this->find($hubId);
        $data = $request->validate(['body' => 'required|string|min:2|max:10000']);

        try {
            $tickets->customerReply($ticket, $data['body']);
        } catch (HubRejectedException $e) {
            if ($e->errorCode === 'REOPEN_DISABLED') {
                return back()->withErrors(['body' => 'Questa richiesta è chiusa: aprine una nuova.'])
                    ->with('new_ticket_url', route('ticket.create', ['rif' => $ticket->hub_id]));
            }

            return back()->withInput()->withErrors(['body' => 'Non è stato possibile inviare la risposta. Riprova più tardi.']);
        } catch (HubUnavailableException) {
            return back()->withInput()->withErrors(['body' => 'Il servizio è momentaneamente non raggiungibile: riprova tra qualche minuto.']);
        }

        Analytics::flash($request, 'ticket_reply');

        return redirect(CustomerLink::show($ticket))->with('ok', 'Risposta inviata.');
    }

    /** Se il portale consente di riaprire le richieste chiuse; nel dubbio (servizio non raggiungibile) si lascia provare. */
    private function canReopen(HubClient $hub): bool
    {
        try {
            return (bool) ($hub->rules()['allow_reopen'] ?? true);
        } catch (HubUnavailableException|HubRejectedException) {
            return true;
        }
    }

    private function find(int $hubId): SupportTicket
    {
        return SupportTicket::query()->where('hub_id', $hubId)->firstOrFail();
    }
}
