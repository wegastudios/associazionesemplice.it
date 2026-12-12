<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Sito\Contracts\SiteSupportTickets;
use App\Modules\Sito\Mail\SiteModuleStaffNotice;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

/**
 * Il ticket sul sito di supporto (contratto in supporto/docs/SAAS_TICKETS.md, richieste firmate). Senza il segreto, o se
 * il supporto non risponde, all'apertura lo staff riceve un'email: la richiesta resta comunque in «Script dei siti».
 */
final readonly class HttpSiteSupportTickets implements SiteSupportTickets
{
    private const PATH = '/api/v1/saas/tickets';

    public function __construct(private Factory $http, private Config $config, private DatabaseManager $db, private ExceptionHandler $errors) {}

    public function open(string $requestUuid, string $orgId, string $siteId, string $moduleId, string $moduleName): void
    {
        $name = $this->db->connection('pgsql')->table('core.orgs')->where('id', $orgId)->value('name');
        $org = is_string($name) ? $name : 'Associazione';
        $url = $this->reviewUrl();
        if ($this->secret() !== null) {
            try {
                $response = $this->send('POST', self::PATH, [
                    'request_uuid' => $requestUuid, 'entity' => $org, 'module_id' => $moduleId, 'staff_url' => $url, 'priority' => 3,
                    'subject' => 'Script del sito da approvare: '.$moduleName,
                    'body' => "L'associazione «{$org}» ha inviato lo script «{$moduleName}» per il suo sito. Controllalo nella pagina «Script dei siti»: {$url}",
                ]);
                if ($response->successful()) {
                    return;
                }
                $this->errors->report(new RuntimeException('Ticket di assistenza non aperto: risposta '.$response->status()));
            } catch (Throwable $e) {
                $this->errors->report($e);
            }
        }
        $this->mailStaff($org, $moduleName, $url);
    }

    public function close(string $requestUuid, string $note): void
    {
        if ($this->secret() === null) {
            return;
        }
        $response = $this->send('PATCH', self::PATH.'/'.$requestUuid, ['status' => 'solved', 'note' => $note]);
        // 404: il ticket non era mai stato aperto (allora lo staff ha avuto l'email).
        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException('Ticket di assistenza non chiuso: risposta '.$response->status());
        }
    }

    /** @param  array<string, int|string>  $data */
    private function send(string $method, string $path, array $data): Response
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->getTimestamp();
        $signature = hash_hmac('sha256', $timestamp."\n".$method."\n".$path."\n".hash('sha256', $body), (string) $this->secret());
        $base = $this->config->get('services.support_tickets.url');

        return $this->http->withHeaders(['X-Timestamp' => $timestamp, 'X-Signature' => $signature])->acceptJson()
            ->connectTimeout(3)->timeout(8)->withBody($body, 'application/json')
            ->send($method, rtrim(is_string($base) ? $base : '', '/').$path);
    }

    private function secret(): ?string
    {
        $secret = $this->config->get('services.support_tickets.secret');

        return is_string($secret) && strlen($secret) >= 32 ? $secret : null;
    }

    private function reviewUrl(): string
    {
        $base = $this->config->get('app.url');

        return rtrim(is_string($base) ? $base : '', '/').'/saas/admin/moderazione-siti/script';
    }

    /** Ai super amministratori: quelli del file d'ambiente e quelli attivi nello staff. */
    private function mailStaff(string $org, string $module, string $url): void
    {
        $configured = $this->config->get('saas.staff_issuer.super_admins', '');
        $emails = explode(',', is_string($configured) ? $configured : '');
        foreach ($this->db->connection('pgsql')->table('core.staff_super_admins as a')->join('core.staff_people as p', 'p.id', '=', 'a.person_id')->where('p.active', true)->pluck('p.email')->all() as $email) {
            if (is_string($email)) {
                $emails[] = $email;
            }
        }
        $emails = array_values(array_unique(array_filter(array_map(static fn (string $e): string => mb_strtolower(trim($e)), $emails), static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false)));
        if ($emails === []) {
            $this->errors->report(new RuntimeException('Script del sito in attesa: nessun indirizzo dello staff a cui scrivere.'));

            return;
        }
        MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $emails), new SiteModuleStaffNotice($org, $module, $url), MailQueue::URGENT, now()->addHours(MailQueue::BULK_RETRY_HOURS)));
    }
}
