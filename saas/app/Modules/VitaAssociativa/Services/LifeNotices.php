<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\MailText;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Core\Contracts\ReminderKinds;
use App\Modules\Soci\Contracts\People;
use App\Modules\VitaAssociativa\Models\Poll;
use App\Modules\VitaAssociativa\Rules\ConventionRules;
use App\Modules\VitaAssociativa\Rules\PollRules;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Throwable;

/**
 * Avvisi ai soci della vita associativa (dal plugin: Polls::remind, Reminders::loans, Conventions::announce): votazione
 * aperta e in chiusura (ultime 48 ore) a chi ha diritto e non ha votato, rientro scaduto dei prestiti a chi ha il bene,
 * nuova convenzione a chi ne ha diritto (una volta, a mano dalla segreteria). Una sola email per persona e avviso
 * (tabella app.reminders). I giri automatici valgono con la spunta dei promemoria dell'ente e solo con l'add-on acceso;
 * un indirizzo mancante o non valido salta la persona. Avvisi solo per la persona stessa (un minore non vota né prende in prestito).
 */
final readonly class LifeNotices
{
    /** La spunta dei promemoria dell'ente (Soci\Services\ReminderService::ENABLED). */
    public const ENABLED = 'soci.reminders_enabled';

    public const POLL_OPEN = 'poll_open';

    public const POLL_CLOSING = 'poll_closing';

    public const LOAN_LATE = 'loan_late';

    public const CONVENTION_NEW = 'convention_new';

    public function __construct(
        private OrgContext $context,
        private DatabaseManager $db,
        private OrgSettings $settings,
        private AddOns $addOns,
        private People $people,
        private PollService $polls,
        private InventoryService $inventory,
        private ConventionService $conventions,
        private AreaLink $area,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->get(self::ENABLED, false) === true && $this->addOns->enabled(Feature::AssociationLife, $this->context->require()->id);
    }

    /**
     * Il giro quotidiano. Con $send falso conta soltanto gli avvisi che partirebbero.
     *
     * @return array{poll_open: int, poll_closing: int, loan_late: int}
     */
    public function run(bool $send = true): array
    {
        $out = ['poll_open' => 0, 'poll_closing' => 0, 'loan_late' => 0];
        $polls = ReminderKinds::on($this->settings, ReminderKinds::POLLS) ? Poll::query()->whereNull('deleted_at')->where('notify', true)->orderBy('opens_at')->get() : [];
        foreach ($polls as $p) {
            $row = $this->polls->row($p);
            if ($row['status'] !== PollRules::OPEN) {
                continue;
            }
            $closing = $p->closes_at->getTimestamp() - now()->getTimestamp() <= 2 * 86400;
            $area = $this->area->url('vita');
            $where = $area === null ? 'dalla segreteria' : 'dall\'area soci: '.$area;
            $title = MailText::plain($p->title);
            $isPoll = $p->kind === 'poll';
            $until = $p->closes_at->setTimezone('Europe/Rome')->format('d/m/Y \a\l\l\e H:i');
            foreach ($this->polls->eligibleIds($p) as $personId) {
                if ($this->polls->hasVoted($p->id, $personId)) {
                    continue;
                }
                if ($this->deliver($personId, self::POLL_OPEN, $p->id, ($isPoll ? 'Nuovo sondaggio: ' : 'Votazione aperta: ').$title,
                    [($isPoll ? 'è aperto un sondaggio' : 'è aperta una votazione').' per i soci: «'.$title.'». Puoi rispondere fino al '.$until.' '.$where.'.'.($p->secret ? "\nIl voto è segreto." : '')], $send)) {
                    $out['poll_open']++;
                }
                if ($closing && $this->deliver($personId, self::POLL_CLOSING, $p->id, ($isPoll ? 'Si chiude presto il sondaggio: ' : 'Si chiude presto la votazione: ').$title,
                    ['il '.($isPoll ? 'sondaggio' : 'la votazione').' «'.$title.'» si chiude il '.$until.($isPoll ? ' e non risulta la tua risposta. Puoi rispondere ' : ' e non risulta il tuo voto. Puoi votare ').$where.'.'], $send)) {
                    $out['poll_closing']++;
                }
            }
        }
        foreach (ReminderKinds::on($this->settings, ReminderKinds::LOANS) ? $this->inventory->overdue() : [] as $l) {
            $due = date('d/m/Y', (int) strtotime($l['due_on']));
            if ($this->deliver($l['person_id'], self::LOAN_LATE, $l['id'], 'Da restituire: '.MailText::plain($l['item_name']),
                ['la restituzione di «'.MailText::plain($l['item_name']).'» era prevista per il '.$due.'. Quando puoi, riportalo in segreteria, oppure scrivici se ti serve più tempo. Se l\'hai già riportato, ignora questo messaggio.'], $send)) {
                $out['loan_late']++;
            }
        }

        return $out;
    }

    /**
     * Avvisa i soci di una nuova convenzione (una volta sola, a mano). Con $send falso conta chi sarebbe avvisato.
     *
     * @return int avvisi partiti (o da mandare)
     *
     * @throws InvalidArgumentException
     */
    public function announceConvention(string $id, bool $send = true): int
    {
        $c = $this->conventions->find($id) ?? throw new InvalidArgumentException('Convenzione non trovata.');
        $row = $this->conventions->row($c);
        if ($row['status'] !== ConventionRules::STATUS_ACTIVE) {
            throw new InvalidArgumentException('L\'avviso si manda per una convenzione in corso (non scaduta, non archiviata, già iniziata).');
        }
        if ($send && $c->announced_at !== null) {
            throw new InvalidArgumentException('I soci sono già stati avvisati di questa convenzione.');
        }
        $area = $this->area->url('vita');
        $name = MailText::plain($c->name);
        $lines = ['abbiamo una nuova convenzione per i soci: '.$name.".\nVantaggio: ".MailText::plain($c->benefit)
            .($c->valid_to !== null ? "\nValida fino al ".$c->valid_to->format('d/m/Y').'.' : '')
            .($area !== null ? "\nCodice, condizioni e istruzioni per farti riconoscere sono nell'area soci, sezione «Vita»: ".$area : '')];
        $n = 0;
        foreach ($this->conventions->entitledIds($c) as $personId) {
            if ($this->deliver($personId, self::CONVENTION_NEW, $c->id, 'Nuova convenzione: '.$name, $lines, $send)) {
                $n++;
            }
        }
        if ($send && $n > 0) { // con zero invii (nessun indirizzo) si può riprovare
            $c->update(['announced_at' => now()]);
        }

        return $n;
    }

    /**
     * Manda (o conta) l'avviso a una persona, una sola volta per tipo e riferimento.
     *
     * @param  list<string>  $lines
     */
    private function deliver(string $personId, string $kind, string $ref, string $subject, array $lines, bool $send): bool
    {
        $card = $this->people->card($personId);
        if ($card === null || ! is_string($card['email']) || filter_var($card['email'], FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $org = $this->context->require()->id;
        $reminders = $this->connection()->table('app.reminders');
        if (! $send) {
            return ! $reminders->where('person_id', $personId)->where('kind', $kind)->where('ref', $ref)->exists();
        }
        // Prima si segna (chiave unica): una sola per persona e avviso, anche se l'invio non va.
        if ($reminders->insertOrIgnore(['org_id' => $org, 'person_id' => $personId, 'kind' => $kind, 'ref' => $ref]) === 0) {
            return false;
        }
        try {
            MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $card['email']), new AssemblyCallMail($subject, 'Ciao '.MailText::plain($card['first_name']).',', $lines),
                MailQueue::BULK, now()->addHours(MailQueue::BULK_RETRY_HOURS))->forFeature(Feature::AssociationLife, $org));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
