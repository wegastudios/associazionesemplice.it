<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sport\Jobs\SendCardReminder;
use App\Modules\Sport\Models\BodyCard;
use App\Modules\Sport\Rules\AffiliationRules;
use App\Modules\Sport\Rules\Expiry;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Promemoria al socio per la tessera dell'ente in scadenza o scaduta da poco (dal plugin, Affiliations::run_reminders):
 * un'email per tessera e scadenza (tabella app.reminders, tipo card_soon / card_expired, riferimento «tessera:scadenza»).
 * Per un minore o un ospite senza email scrive al tutore o a chi l'ha portato. Nel lavoro in coda solo identificativi:
 * testo e indirizzo si ricavano al momento dell'invio. Si accende con la stessa impostazione dei promemoria dello Sport.
 */
final readonly class CardReminders
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    /** Accoda il promemoria se la persona ha un indirizzo e non l'ha già avuto per questa scadenza. Dice se è stato accodato. */
    public function deliver(string $personId, string $kind, string $cardId, string $expiresOn): bool
    {
        $ref = $cardId.':'.$expiresOn;
        if ($this->recipient($personId) === null || $this->connection()->table('app.reminders')->where('person_id', $personId)->where('kind', $kind)->where('ref', $ref)->exists()) {
            return false;
        }
        // Prima si prenota l'invio (chiave unica): due giri in parallelo non mandano due email.
        $claimed = $this->connection()->table('app.reminders')->insertOrIgnore(['org_id' => $this->context->require()->id, 'person_id' => $personId, 'kind' => $kind, 'ref' => $ref]);
        if ($claimed === 0) {
            return false;
        }
        try {
            SendCardReminder::dispatch($this->context->require()->id, $personId, $kind, $cardId);
        } catch (Throwable $e) {
            $this->releaseClaim($personId, $kind, $cardId);
            report($e);

            return false;
        }

        return true;
    }

    /** Manda il promemoria (dal lavoro in coda), se la tessera c'è ancora e la scadenza è quella segnalata. */
    public function sendQueued(string $personId, string $kind, string $cardId): void
    {
        $to = $this->recipient($personId);
        $card = BodyCard::query()->whereKey($cardId)->where('person_id', $personId)->whereNull('deleted_at')->first();
        if ($to === null || ! $card instanceof BodyCard || $card->expires_on === null) {
            return;
        }
        $soon = $kind === 'card_soon';
        $name = 'tessera '.AffiliationRules::bodyLabel($card->body, $card->body_label);
        $about = $to['about'];
        $subject = $about !== '' ? 'La '.$name.' di '.$about.($soon ? ' sta per scadere' : ' è scaduta') : 'La '.$name.($soon ? ' sta per scadere' : ' è scaduta');
        $line = ($about !== '' ? 'la '.$name.' di '.$about : 'la tua '.$name).' (stagione '.$card->season.') '.($soon ? 'scade il ' : 'è scaduta il ').Expiry::itDate($card->expires_on).'. Per rinnovarla rivolgiti alla segreteria.';
        $org = $this->connection()->table('app.orgs')->value('name');
        // Siamo già dentro un lavoro in coda: la posta parte subito.
        Notification::route('mail', $to['email'])->notifyNow(new CardNotification($subject, 'Ciao '.$to['first_name'].',', $line, is_string($org) ? $org : ''));
    }

    /** Toglie la prenotazione di un promemoria non partito, così il giro successivo può riprovare. */
    public function releaseClaim(string $personId, string $kind, string $cardId): void
    {
        $this->connection()->table('app.reminders')->where('person_id', $personId)->where('kind', $kind)->where('ref', 'like', $cardId.':%')->delete();
    }

    /**
     * A chi scrivere: la persona, se ha l'email; senza, il tutore (minore) o chi l'ha portata (ospite), con il nome della persona.
     *
     * @return array{email: string, first_name: string, about: string}|null
     */
    public function recipient(string $personId): ?array
    {
        $p = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->whereNull('left_on')
            ->first(['first_name', 'email', 'host_person_id']);
        if ($p === null) {
            return null;
        }
        if (filter_var(self::str($p, 'email'), FILTER_VALIDATE_EMAIL) !== false) {
            return ['email' => self::str($p, 'email'), 'first_name' => self::str($p, 'first_name'), 'about' => ''];
        }
        $guardian = $this->connection()->table('app.guardians')->where('person_id', $personId)->orderByDesc('is_operative')->value('guardian_person_id');
        $other = is_string($guardian) ? $guardian : (self::str($p, 'host_person_id') !== '' ? self::str($p, 'host_person_id') : null);
        $g = $other === null ? null : $this->connection()->table('app.people')->where('id', $other)->whereNull('deleted_at')->whereNull('anonymized_at')->first(['first_name', 'email']);

        return $g !== null && filter_var(self::str($g, 'email'), FILTER_VALIDATE_EMAIL) !== false
            ? ['email' => self::str($g, 'email'), 'first_name' => self::str($g, 'first_name'), 'about' => self::str($p, 'first_name')]
            : null;
    }

    private static function str(object $row, string $key): string
    {
        $v = get_object_vars($row)[$key] ?? null;

        return is_string($v) ? $v : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
