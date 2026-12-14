<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Contracts\SiteModeration;
use App\Modules\Sito\Mail\SiteBookingConfirm;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * Prenotazione o iscrizione dal sito di chi non è socio: il modulo sta sull'indirizzo dell'applicazione (i siti non hanno
 * moduli), la richiesta la registra e la gestisce Attività (PublicRequests). Finché Attività non la offre, o per le
 * attività che non ammettono ospiti, la pagina non esiste. La conferma è un pulsante (POST): i controlli automatici della
 * posta che aprono i collegamenti non confermano niente.
 */
final readonly class SiteBookingController
{
    /** Email di conferma al massimo, allo stesso indirizzo e per lo stesso sito, contro l'uso per disturbare terzi. */
    private const PER_ADDRESS = 3;

    private const PER_SITE_DAY = 200;

    private const LABELS = ['first_name' => 'Nome', 'last_name' => 'Cognome', 'email' => 'Email', 'phone' => 'Telefono', 'tax_code' => 'Codice fiscale', 'birth_date' => 'Data di nascita', 'note' => 'Note (facoltative)'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AddOns $addOns,
        private SiteModeration $moderation,
    ) {}

    public function show(string $site, string $activity): Response
    {
        $org = $this->org($site);

        return $this->context->run($org['id'], fn (): Response => $this->form($site, $activity, $this->opening($activity), [], ''));
    }

    public function store(string $site, string $activity, Request $request): Response
    {
        $org = $this->org($site);

        return $this->context->run($org['id'], function () use ($site, $activity, $request, $org): Response {
            $opening = $this->opening($activity);
            $old = [];
            foreach ([...array_keys(self::LABELS), 'session_id'] as $key) {
                $old[$key] = $request->string($key)->toString();
            }
            $rules = [
                'first_name' => ['required', 'string', 'max:80'], 'last_name' => ['required', 'string', 'max:80'],
                'email' => ['required', 'email', 'max:190'], 'phone' => ['required', 'string', 'max:30'],
                'tax_code' => ['nullable', 'string', 'max:16'], 'birth_date' => ['nullable', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:500'],
                'privacy' => ['accepted'], 'website' => ['nullable', 'string', 'max:0'],
                'session_id' => $opening['dates'] === [] ? ['nullable', 'string', 'max:0'] : ['required', 'string', 'in:'.implode(',', array_column($opening['dates'], 'session_id'))],
            ];
            foreach ($opening['fields'] as $field) {
                if (isset($rules[$field])) {
                    $rules[$field] = array_values(array_merge(['required'], array_diff($rules[$field], ['nullable'])));
                }
            }
            if (Validator::make($request->all(), $rules)->fails()) {
                return $this->form($site, $activity, $opening, $old, 'Controlla i campi: sono tutti obbligatori, tranne le note, e va spuntata la presa visione dell\'informativa.', 422);
            }
            $email = strtolower(trim($request->string('email')->toString()));
            $keys = ['site-booking:'.$site.':'.hash('sha256', $email) => [self::PER_ADDRESS, 3600], 'site-booking:'.$site => [self::PER_SITE_DAY, 86400]];
            foreach ($keys as $key => [$max]) {
                if (RateLimiter::tooManyAttempts($key, $max)) {
                    return $this->form($site, $activity, $opening, $old, 'Sono arrivate troppe richieste: riprova più tardi o contatta la segreteria.', 429);
                }
            }
            $person = ['first_name' => '', 'last_name' => '', 'email' => $email, 'phone' => ''];
            foreach (['first_name', 'last_name', 'phone'] as $k) {
                $person[$k] = trim($request->string($k)->toString());
            }
            foreach (['tax_code', 'birth_date', 'note'] as $k) {
                $value = trim($request->string($k)->toString());
                $person[$k] = $value !== '' ? $value : null;
            }
            $session = $request->string('session_id')->toString();
            try {
                $token = app(PublicRequests::class)->request($activity, $session !== '' ? $session : null, $person);
            } catch (ActivityError $e) {
                return $this->form($site, $activity, $opening, $old, $e->getMessage(), 422);
            }
            foreach ($keys as $key => [, $seconds]) {
                RateLimiter::hit($key, $seconds);
            }
            Notification::route('mail', $email)->notify(new SiteBookingConfirm($org['name'], $opening['name'], $this->appUrl('/prenota/'.$site.'/conferma/'.$token)));

            return $this->page('Controlla la posta', '<p>Ti abbiamo scritto a <strong>'.self::e($email).'</strong>: apri il collegamento per confermare la richiesta. Senza conferma non vale.</p>');
        });
    }

    public function confirmForm(string $site, string $token): Response
    {
        $this->org($site);

        return $this->page('Conferma la richiesta', '<form method="post" action="/prenota/'.self::e($site).'/conferma/'.self::e($token).'">'.self::csrf().'<p><button type="submit">Confermo la richiesta</button></p></form>');
    }

    public function confirm(string $site, string $token): Response
    {
        $org = $this->org($site);
        $result = $this->context->run($org['id'], static fn (): string => app(PublicRequests::class)->confirm($token));
        [$title, $text] = match ($result) {
            PublicRequests::BOOKED => ['Fatto', 'La tua richiesta è confermata: ti aspettiamo. Per disdire contatta la segreteria.'],
            PublicRequests::PENDING => ['Richiesta ricevuta', 'La segreteria la controlla (o aspetta il pagamento, se richiesto) e ti scrive per email.'],
            default => ['Collegamento non valido', 'È scaduto o è già stato usato, oppure la richiesta non è più possibile (in quel caso ti scriviamo il motivo per email). Se serve, invia di nuovo la richiesta.'],
        };

        return $this->page($title, '<p>'.$text.'</p>');
    }

    /**
     * Il sito pubblicato e la sua associazione; 404 se il sito non c'è, è sospeso, l'add-on è spento o Attività non offre
     * le richieste.
     *
     * @return array{id: string, name: string}
     */
    private function org(string $subdomain): array
    {
        $row = $this->db->connection('pgsql')->table('core.published_sites as p')->join('core.orgs as o', 'o.id', '=', 'p.org_id')
            ->where('p.subdomain', $subdomain)->where('o.status', 'active')->whereNull('o.deleted_at')->first(['p.site_id', 'p.org_id', 'o.name']);
        if ($row === null || ! is_string($row->org_id ?? null) || ! is_string($row->site_id ?? null) || ! app()->bound(PublicRequests::class)
            || $this->moderation->isSuspended($row->org_id, $row->site_id) || ! $this->addOns->enabled(Feature::Site, $row->org_id)) {
            abort(404);
        }

        return ['id' => $row->org_id, 'name' => is_string($row->name ?? null) ? $row->name : ''];
    }

    /**
     * Solo attività «sul sito» e aperte ai non soci.
     *
     * @return array{open: bool, reason: string|null, kind: string, name: string, dates: list<array{session_id: string, date: string, start: string|null, end: string|null, free: int|null}>, fee_cents: int, prepay: bool, approval: bool, fields: list<string>}
     */
    private function opening(string $activityId): array
    {
        if (! in_array($activityId, array_column(app(PublicActivities::class)->all(), 'id'), true)) {
            abort(404);
        }

        return app(PublicRequests::class)->open($activityId);
    }

    /**
     * @param  array{open: bool, reason: string|null, kind: string, name: string, dates: list<array{session_id: string, date: string, start: string|null, end: string|null, free: int|null}>, fee_cents: int, prepay: bool, approval: bool, fields: list<string>}  $o
     * @param  array<string, string>  $old
     */
    private function form(string $site, string $activity, array $o, array $old, string $error, int $status = 200): Response
    {
        if (! $o['open']) {
            return $this->page($o['name'], '<p>'.self::e($o['reason'] ?? 'Le richieste dal sito non sono aperte.').'</p>');
        }
        $body = '<p>Prezzo per chi non è socio: <strong>'.($o['fee_cents'] > 0 ? '€ '.number_format($o['fee_cents'] / 100, 2, ',', '.') : 'gratuito').'</strong>.'
            .($o['prepay'] ? ' Si paga in anticipo con bonifico: le istruzioni arrivano per email, e senza pagamento entro 24 ore il posto si libera.' : '')
            .($o['approval'] ? ' La segreteria approva ogni richiesta.' : '').'</p>'
            .($error !== '' ? '<p class="err" role="alert">'.self::e($error).'</p>' : '')
            .'<form method="post" action="/prenota/'.self::e($site).'/'.self::e($activity).'">'.self::csrf();
        if ($o['dates'] !== []) {
            $body .= '<p><label for="session_id">Data</label><select id="session_id" name="session_id" required>';
            foreach ($o['dates'] as $d) {
                $label = date('d/m/Y', (int) strtotime($d['date'])).($d['start'] !== null ? ' ore '.substr($d['start'], 0, 5) : '').($d['free'] !== null ? ' — posti liberi: '.$d['free'] : '');
                $body .= '<option value="'.self::e($d['session_id']).'"'.(($old['session_id'] ?? '') === $d['session_id'] ? ' selected' : '').'>'.self::e($label).'</option>';
            }
            $body .= '</select></p>';
        }
        $types = ['email' => 'email', 'phone' => 'tel', 'birth_date' => 'date'];
        foreach (['first_name', 'last_name', 'email', 'phone', ...array_intersect(['tax_code', 'birth_date'], $o['fields']), 'note'] as $name) {
            $body .= '<p><label for="'.$name.'">'.self::LABELS[$name].'</label><input id="'.$name.'" name="'.$name.'" type="'.($types[$name] ?? 'text').'" value="'.self::e($old[$name] ?? '').'"'.($name === 'note' ? '' : ' required').'></p>';
        }
        $domain = config('saas.members_domain');
        $privacy = 'https://'.$site.'.'.(is_string($domain) && $domain !== '' ? $domain : 'associazionesemplice.it').'/privacy';
        $body .= '<p style="display:none"><label>Non compilare <input name="website" tabindex="-1" autocomplete="off"></label></p>'
            .'<p><label><input type="checkbox" name="privacy" value="1" required> Ho letto l\'<a href="'.self::e($privacy).'" target="_blank" rel="noopener">informativa sui dati</a></label></p>'
            .'<p><button type="submit">Invia la richiesta</button></p></form>';

        return $this->page($o['name'], $body, $status);
    }

    private function page(string $title, string $body, int $status = 200): Response
    {
        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            .'<title>'.self::e($title).'</title><style>'
            .'input:not([type=checkbox]),select{display:block;width:100%;box-sizing:border-box;min-height:2.75rem;padding:.6rem .8rem;border:1.5px solid #8a8f98;border-radius:.6rem;font:inherit}'
            .'label{font-weight:600}input:focus-visible,select:focus-visible,button:focus-visible{outline:3px solid #1f5fbf;outline-offset:2px}.err{color:#a40000;font-weight:700}'
            .'button{min-height:2.75rem;padding:.7rem 1.4rem;border:0;border-radius:.6rem;background:#1f5fbf;color:#fff;font:inherit;font-weight:700;cursor:pointer}'
            .'</style></head><body style="font-family:system-ui;max-width:32rem;margin:2rem auto;padding:0 1rem;line-height:1.5"><h1>'.self::e($title).'</h1>'.$body.'</body></html>';

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function appUrl(string $path): string
    {
        $url = config('app.url');

        return rtrim(is_string($url) ? $url : '', '/').$path;
    }

    private static function csrf(): string
    {
        return '<input type="hidden" name="_token" value="'.self::e(csrf_token() ?? '').'">';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
