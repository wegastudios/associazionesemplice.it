<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Gateways\BrevoNewsletter;
use App\Modules\Comunicazioni\Gateways\MailchimpNewsletter;
use App\Modules\Comunicazioni\Gateways\NewsletterGateway;
use App\Modules\Comunicazioni\Models\CommunicationSettings;
use App\Modules\Comunicazioni\Models\NewsletterSync;
use App\Modules\Comunicazioni\Rules\NewsletterRules;
use App\Modules\Soci\Contracts\Audiences;
use App\Modules\Soci\Contracts\ConsentChannel;
use SensitiveParameter;
use Throwable;

/**
 * Newsletter (dal Newsletter del plugin): tiene allineata la lista del fornitore scelto (Brevo o Mailchimp) con le
 * persone che hanno dato il consenso alla newsletter. Si iscrive chi ha il consenso, un'email valida e non è anonimo;
 * chi revoca il consenso, cambia indirizzo o viene anonimizzato esce dalla lista. Non si richiama il servizio per chi
 * non è cambiato (impronta dei dati). Quando una persona esce, l'indirizzo si cancella anche da qui.
 * Il fornitore e le chiavi li sceglie l'associazione (CommunicationSettings); le chiavi sono cifrate.
 */
final class NewsletterService
{
    /** Fornitori disponibili: id => classe. */
    private const PROVIDERS = ['brevo' => BrevoNewsletter::class, 'mailchimp' => MailchimpNewsletter::class];

    public function __construct(private readonly Audiences $audiences, private readonly AuditLog $audit) {}

    /** @return array<string, string> id => nome */
    public static function providers(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $id => $class) {
            $out[$id] = (new $class([]))->label();
        }

        return $out;
    }

    /** @return array<string, string> campi di un fornitore: chiave => etichetta */
    public static function fieldsOf(string $provider): array
    {
        $class = self::PROVIDERS[$provider] ?? null;

        return $class === null ? [] : $class::fields();
    }

    /** Il fornitore configurato, o null se manca o è incompleto. */
    public function gateway(): ?NewsletterGateway
    {
        $s = CommunicationSettings::query()->first();
        $class = $s === null || $s->newsletter_provider === null ? null : (self::PROVIDERS[$s->newsletter_provider] ?? null);
        if ($s === null || $class === null) {
            return null;
        }
        $gateway = new $class($s->newsletter_config ?? []);

        return $gateway->missing() === '' ? $gateway : null;
    }

    /**
     * Salva fornitore e chiavi. Una chiave lasciata vuota resta com'era. Cambiare fornitore azzera la lista scelta e
     * lo stato di allineamento (le persone andranno iscritte alla nuova lista).
     *
     * @param  array<string, string>  $keys
     */
    public function saveSettings(string $provider, #[SensitiveParameter] array $keys): void
    {
        $class = self::PROVIDERS[$provider] ?? throw new BroadcastError('Fornitore di newsletter non valido.');
        $s = CommunicationSettings::query()->first() ?? new CommunicationSettings;
        $same = $s->newsletter_provider === $provider;
        $config = $same ? ($s->newsletter_config ?? []) : [];
        foreach (array_keys($class::fields()) as $key) {
            $value = trim($keys[$key] ?? '');
            if ($value !== '') {
                $config[$key] = $value;
            }
        }
        $s->newsletter_provider = $provider;
        $s->newsletter_config = $config;
        if (! $same) {
            $s->newsletter_list = null;
            NewsletterSync::query()->delete();
        }
        $s->save();
        $this->audit->record('newsletter.settings', 'app.communication_settings', $s->id, ['provider' => $provider]); // senza le chiavi
    }

    /** Toglie fornitore, lista e chiavi della newsletter e lo stato di allineamento (gli indirizzi non restano da noi). */
    public function clearSettings(): void
    {
        $s = CommunicationSettings::query()->first();
        if ($s === null) {
            return;
        }
        $provider = $s->newsletter_provider;
        $s->newsletter_provider = null;
        $s->newsletter_list = null;
        $s->newsletter_config = null;
        $s->save();
        NewsletterSync::query()->delete();
        $this->audit->record('newsletter.cleared', 'app.communication_settings', $s->id, ['provider' => $provider]); // senza le chiavi
    }

    /** Sceglie la lista del fornitore a cui iscrivere. */
    public function chooseList(string $list): void
    {
        $gateway = $this->gateway() ?? throw new BroadcastError('Scegli il fornitore e inserisci le sue chiavi.');
        if (! array_key_exists($list, $gateway->lists())) {
            throw new BroadcastError('Lista non trovata nel tuo account.');
        }
        $s = CommunicationSettings::query()->firstOrFail();
        if ($s->newsletter_list !== $list) {
            NewsletterSync::query()->delete(); // un'altra lista: ripartire dallo stato vuoto
        }
        $s->newsletter_list = $list;
        $s->save();
        $this->audit->record('newsletter.list', 'app.communication_settings', $s->id, []);
    }

    /**
     * Per la pagina: mai le chiavi, solo se ci sono; più i totali dell'allineamento.
     *
     * @return array{provider: string|null, list: string|null, keys: array<string, bool>, ready: bool, subscribed: int, errors: int}
     */
    public function settingsView(): array
    {
        $s = CommunicationSettings::query()->first();
        $cfg = $s->newsletter_config ?? [];
        $keys = [];
        foreach (self::PROVIDERS as $class) {
            foreach (array_keys($class::fields()) as $key) {
                $keys[$key] = ($cfg[$key] ?? '') !== '';
            }
        }

        return [
            'provider' => $s?->newsletter_provider, 'list' => $s?->newsletter_list, 'keys' => $keys,
            'ready' => $this->gateway() !== null && ($s->newsletter_list ?? '') !== '',
            'subscribed' => NewsletterSync::query()->where('status', NewsletterRules::ST_SUBSCRIBED)->count(),
            'errors' => NewsletterSync::query()->whereIn('status', [NewsletterRules::ST_ERROR, NewsletterRules::ST_REMOVE_ERR])->count(),
        ];
    }

    /**
     * Le liste del fornitore, per sceglierne una.
     *
     * @return array<int|string, string>
     */
    public function lists(): array
    {
        $gateway = $this->gateway();
        if ($gateway === null) {
            return [];
        }
        try {
            return $gateway->lists();
        } catch (Throwable $e) {
            throw new BroadcastError($e->getMessage());
        }
    }

    /**
     * Prova di collegamento: non cambia nulla.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(): array
    {
        $gateway = $this->gateway();

        return $gateway === null ? ['ok' => false, 'message' => 'Scegli il fornitore e inserisci le sue chiavi.'] : $gateway->check();
    }

    /**
     * Allinea la lista: iscrive, aggiorna e toglie. Un errore su una persona non ferma le altre.
     *
     * @return array{subscribed: int, removed: int, kept: int, errors: int}|null null se il fornitore o la lista non sono pronti
     */
    public function sync(?string $today = null): ?array
    {
        $gateway = $this->gateway();
        $list = CommunicationSettings::query()->value('newsletter_list');
        if ($gateway === null || ! is_string($list) || $list === '') {
            return null;
        }
        $today ??= now()->format('Y-m-d');
        $out = ['subscribed' => 0, 'removed' => 0, 'kept' => 0, 'errors' => 0];

        $ids = $this->audiences->consenting(ConsentChannel::Newsletter);
        $people = [];
        foreach ($this->audiences->people($ids) as $p) {
            $people[$p['id']] = $p;
        }
        /** @var array<string, NewsletterSync> $rows */
        $rows = [];
        foreach (NewsletterSync::query()->get() as $row) {
            $rows[$row->person_id] = $row;
        }

        foreach ($people as $id => $p) {
            $row = $rows[$id] ?? null;
            $person = [
                'type' => $p['type'], 'email' => $p['email'], 'first_name' => $p['first_name'], 'last_name' => $p['last_name'],
                'active_until' => $p['active_until'], 'suspended_at' => $p['suspended'] ? 'x' : null, 'anonymized_at' => $p['anonymized'] ? 'x' : null,
            ];
            $synced = $row === null ? null : ['status' => $row->status, 'email' => (string) $row->email, 'hash' => $row->hash];
            $action = NewsletterRules::action($person, true, $synced, $today, false);

            if ($action === NewsletterRules::KEEP) {
                $out['kept']++;
            } elseif ($action === NewsletterRules::REMOVE && $row !== null) {
                $this->remove($gateway, $list, $row, $out);
            } elseif ($action === NewsletterRules::SUBSCRIBE) {
                $contact = NewsletterRules::contact($person, $today);
                if ($row !== null && $row->status === NewsletterRules::ST_SUBSCRIBED && (string) $row->email !== '' && (string) $row->email !== $contact['email']) {
                    $this->remove($gateway, $list, $row, $out); // ha cambiato indirizzo: l'indirizzo vecchio esce
                }
                $this->subscribe($gateway, $list, $id, $contact, $row, $out);
            }
        }

        // Chi era in lista e oggi non ha più il consenso (o non c'è più): esce.
        foreach ($rows as $id => $row) {
            if (! isset($people[$id]) && in_array($row->status, [NewsletterRules::ST_SUBSCRIBED, NewsletterRules::ST_REMOVE_ERR], true)) {
                $this->remove($gateway, $list, $row, $out);
            }
        }
        $this->audit->record('newsletter.synced', 'app.communication_settings', CommunicationSettings::query()->firstOrFail()->id, $out);

        return $out;
    }

    /**
     * @param  array{email: string, first_name: string, last_name: string, type: string, card: string}  $contact
     * @param  array{subscribed: int, removed: int, kept: int, errors: int}  $out
     */
    private function subscribe(NewsletterGateway $gateway, string $list, string $personId, array $contact, ?NewsletterSync $row, array &$out): void
    {
        try {
            $gateway->subscribe($contact, $list, false);
            $this->save($row, $personId, ['email' => $contact['email'], 'hash' => NewsletterRules::hash($contact, false), 'status' => NewsletterRules::ST_SUBSCRIBED, 'error' => null]);
            $out['subscribed']++;
        } catch (Throwable $e) {
            $this->save($row, $personId, ['email' => $contact['email'], 'hash' => null, 'status' => NewsletterRules::ST_ERROR, 'error' => mb_substr($e->getMessage(), 0, 240)]);
            $out['errors']++;
        }
    }

    /**
     * Persona anonimizzata: esce subito dalla lista del fornitore e la sua riga si cancella (l'indirizzo non resta qui).
     * Se il fornitore non risponde la riga resta, segnata come «da togliere», e il passaggio notturno riprova. Senza fornitore
     * pronto (chiavi tolte, add-on perso) non c'è nulla da chiamare: la riga si cancella comunque.
     */
    public function forgetPerson(string $personId): void
    {
        $row = NewsletterSync::query()->where('person_id', $personId)->first();
        if ($row === null) {
            return;
        }
        $gateway = $this->gateway();
        $list = CommunicationSettings::query()->value('newsletter_list');
        $email = (string) $row->email;
        if ($gateway !== null && is_string($list) && $list !== '' && $email !== '' && in_array($row->status, [NewsletterRules::ST_SUBSCRIBED, NewsletterRules::ST_REMOVE_ERR], true)) {
            try {
                $gateway->remove($email, $list);
            } catch (Throwable $e) {
                $row->fill(['status' => NewsletterRules::ST_REMOVE_ERR, 'error' => mb_substr($e->getMessage(), 0, 240), 'synced_at' => now()])->save();
                $this->audit->record('newsletter.forget_failed', 'app.newsletter_sync', $row->id, []);

                return;
            }
        }
        $row->delete();
        $this->audit->record('newsletter.person_forgotten', 'app.newsletter_sync', $row->id, []);
    }

    /**
     * @param  array{subscribed: int, removed: int, kept: int, errors: int}  $out
     */
    private function remove(NewsletterGateway $gateway, string $list, NewsletterSync $row, array &$out): void
    {
        $email = (string) $row->email;
        try {
            if ($email !== '') {
                $gateway->remove($email, $list);
            }
            $row->fill(['email' => null, 'hash' => null, 'status' => NewsletterRules::ST_REMOVED, 'error' => null, 'synced_at' => now()])->save(); // l'indirizzo non si conserva
            $out['removed']++;
        } catch (Throwable $e) {
            $row->fill(['status' => NewsletterRules::ST_REMOVE_ERR, 'error' => mb_substr($e->getMessage(), 0, 240), 'synced_at' => now()])->save();
            $out['errors']++;
        }
    }

    /** @param  array{email: string|null, hash: string|null, status: string, error: string|null}  $data */
    private function save(?NewsletterSync $row, string $personId, array $data): void
    {
        $row ??= new NewsletterSync(['person_id' => $personId]);
        $row->fill($data + ['synced_at' => now()])->save();
    }
}
