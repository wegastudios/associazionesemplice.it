<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Jobs;

use App\Modules\Attivita\Services\AttestatoMail;
use App\Modules\Attivita\Services\AttestatoPdf;
use App\Modules\Attivita\Services\AttestatoService;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\CurrentOrg;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\ThrottledMail;
use App\Modules\Soci\Contracts\People;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

/**
 * L'attestato mandato dalla segreteria a chi l'ha ricevuto (AttestatiController::send). Di solito parte subito; con la
 * posta ferma o la quota dell'ora finita aspetta qui. Nel lavoro ci sono solo identificativi: PDF, indirizzo e testo si
 * ricavano al momento dell'invio. Senza email o senza i contatti della segreteria non parte.
 */
final class SendAttestatoMail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $maxExceptions = 3;

    public function __construct(public readonly string $orgId, public readonly string $attestatoId)
    {
        $this->onQueue(MailQueue::URGENT);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ThrottledMail];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [300, 900, 3600];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(MailQueue::BULK_RETRY_HOURS);
    }

    public function handle(OrgContext $context): void
    {
        $context->run($this->orgId, function (CurrentOrg $org): void {
            $contacts = app(OrgContacts::class)->all();
            $to = self::recipient($this->attestatoId);
            if ($to === null || $contacts === null) {
                return;
            }
            self::send($this->attestatoId, $to['email'], $to['name'], $contacts, self::orgName($org));
        });
    }

    /**
     * Email e nome di chi ha ricevuto l'attestato, se ha un indirizzo.
     *
     * @return array{email: string, name: string}|null
     */
    public static function recipient(string $attestatoId): ?array
    {
        $personId = app(AttestatoService::class)->personOf($attestatoId);
        $card = $personId === null ? null : app(People::class)->card($personId);
        if ($card === null || $card['email'] === null || trim($card['email']) === '') {
            return null;
        }

        return ['email' => $card['email'], 'name' => trim($card['first_name'].' '.$card['last_name'])];
    }

    /**
     * L'email con l'attestato in PDF, e la riga nel registro azioni.
     *
     * @param  array{email: string, phone: string}  $contacts
     */
    public static function send(string $attestatoId, string $to, string $name, array $contacts, string $orgName): void
    {
        $doc = app(AttestatoPdf::class)->build($attestatoId);
        Mail::to($to)->send(new AttestatoMail($orgName, $doc['activity'], $name, $doc['pdf'], $doc['filename'], $contacts['email'], $contacts['phone']));
        app(AuditLog::class)->record('attestato.sent', 'app.attestati', $attestatoId);
    }

    public static function orgName(CurrentOrg $org): string
    {
        $name = app(DatabaseManager::class)->connection($org->connection)->table('app.orgs')->value('name');

        return is_string($name) ? $name : '';
    }
}
