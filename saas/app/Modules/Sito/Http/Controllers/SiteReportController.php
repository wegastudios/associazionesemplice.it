<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Segnalazione pubblica di un sito (contenuto illecito o ingannevole): niente accesso, niente dati personali, poche per
 * indirizzo. Sta sull'indirizzo dell'applicazione perché i siti non hanno moduli; la segnalazione arriva allo staff
 * (core.site_reports, SiteModeration::reports()). Il link sta nel piè di pagina di ogni sito.
 */
final readonly class SiteReportController
{
    /** Segnalazioni aperte oltre le quali non se ne accettano altre per lo stesso sito (contro l'inondazione). */
    private const MAX_OPEN = 200;

    public function __construct(private DatabaseManager $db) {}

    public function show(string $site, Request $request): Response
    {
        $row = $this->published($site);
        if ($row === null) {
            abort(404);
        }

        return $this->page($site, $this->path($request->query('pagina')), '');
    }

    public function store(string $site, Request $request): Response
    {
        $row = $this->published($site);
        if ($row === null) {
            abort(404);
        }
        $request->validate(['note' => ['required', 'string', 'min:10', 'max:1000'], 'pagina' => ['nullable', 'string', 'max:200'], 'website' => ['nullable', 'string', 'max:0']]);
        $note = trim($request->string('note')->toString());
        $conn = $this->db->connection('pgsql');
        $open = $conn->table('core.site_reports')->where('site_id', $row['site_id'])->whereNull('handled_at')->count();
        if ($open < self::MAX_OPEN) {
            $domain = config('saas.members_domain');
            $path = $this->path($request->input('pagina'));
            $conn->table('core.site_reports')->insert([
                'id' => Str::uuid7()->toString(), 'org_id' => $row['org_id'], 'site_id' => $row['site_id'],
                'url' => 'https://'.$site.'.'.(is_string($domain) && $domain !== '' ? $domain : 'associazionesemplice.it').$path, 'title' => $site, 'note' => $note, 'reported_at' => now(),
            ]);
        }

        return $this->page($site, '', 'Grazie: abbiamo ricevuto la segnalazione e la valuteremo.');
    }

    /** @return array{site_id: string, org_id: string}|null */
    private function published(string $subdomain): ?array
    {
        $row = $this->db->connection('pgsql')->table('core.published_sites')->where('subdomain', $subdomain)->first(['site_id', 'org_id']);

        return $row !== null && is_string($row->site_id ?? null) && is_string($row->org_id ?? null) ? ['site_id' => $row->site_id, 'org_id' => $row->org_id] : null;
    }

    /** Solo un percorso del sito: comincia con «/» e ha lettere, numeri e pochi segni. */
    private function path(mixed $value): string
    {
        return is_string($value) && preg_match('#^/[a-z0-9/_.-]{0,150}$#', $value) === 1 ? $value : '/';
    }

    private function page(string $site, string $path, string $done): Response
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = $done !== ''
            ? '<p>'.$e($done).'</p>'
            : '<form method="post" action="/segnala/'.$e($site).'"><input type="hidden" name="_token" value="'.$e(csrf_token() ?? '').'"><input type="hidden" name="pagina" value="'.$e($path).'">'
                .'<p><label for="note">Cosa non va in questo sito? (da 10 a 1000 caratteri)</label></p>'
                .'<p><textarea id="note" name="note" rows="6" cols="60" maxlength="1000" required></textarea></p>'
                .'<p style="display:none"><label>Non compilare <input name="website" tabindex="-1" autocomplete="off"></label></p>'
                .'<p><button type="submit">Invia la segnalazione</button></p></form>'
                .'<p>Non servono i tuoi dati. Per emergenze o reati rivolgiti alle autorità.</p>';

        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            .'<title>Segnala un sito</title><style>'
            .'textarea{width:100%;box-sizing:border-box;padding:.75rem .9rem;border:1.5px solid #8a8f98;border-radius:.6rem;font:inherit;line-height:1.5}'
            .'textarea:focus-visible{outline:3px solid #1f5fbf;outline-offset:2px;border-color:#1f5fbf}'
            .'button{min-height:2.75rem;padding:.7rem 1.4rem;border:0;border-radius:.6rem;background:#1f5fbf;color:#fff;font:inherit;font-weight:700;cursor:pointer}'
            .'button:hover{background:#174a96}button:focus-visible{outline:3px solid #1f5fbf;outline-offset:2px}'
            .'</style></head><body style="font-family:system-ui;max-width:42rem;margin:2rem auto;padding:0 1rem;line-height:1.5"><h1>Segnala il sito '.$e($site).'</h1>'.$body.'</body></html>';
        $headers = ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store'];

        return new Response($html, 200, $headers);
    }
}
