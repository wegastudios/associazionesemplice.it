<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Rules;

/**
 * Newsletter: chi si iscrive e chi si toglie (regole pure, senza rete). Dal NewsletterRules del plugin. Si iscrive solo chi
 * ha dato il consenso, ha un'email valida e non è anonimizzato; chi revoca, cambia indirizzo o viene anonimizzato esce.
 *
 * Una persona è un array con: type (valore di MemberType), email, first_name, last_name, active_until (Y-m-d),
 * suspended_at, anonymized_at.
 */
final class NewsletterRules
{
    public const SUBSCRIBE = 'subscribe';

    public const REMOVE = 'remove';

    public const KEEP = 'keep';

    public const SKIP = 'skip';

    public const ST_SUBSCRIBED = 'subscribed';

    public const ST_REMOVED = 'removed';

    public const ST_ERROR = 'error';

    public const ST_REMOVE_ERR = 'remove_err';

    private const MEMBER_TYPES = ['founder', 'ordinary', 'volunteer'];

    private const LABELS = [
        'founder' => 'Socio fondatore',
        'ordinary' => 'Socio ordinario',
        'volunteer' => 'Socio e volontario',
        'guest' => 'Ospite di un socio',
        'guardian' => 'Genitore o tutore (non socio)',
        'supporter' => 'Sostenitore (non socio)',
    ];

    /** @param  array<string, mixed>  $person */
    private static function str(array $person, string $key): string
    {
        $v = $person[$key] ?? '';

        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * @param  array<string, mixed>  $person
     */
    public static function eligible(array $person, bool $consent): bool
    {
        if (! $consent || ! empty($person['anonymized_at'])) {
            return false;
        }
        $email = trim(self::str($person, 'email'));

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Stato della tessera per la lista: attiva, scaduta, sospesa o nessuna.
     *
     * @param  array<string, mixed>  $person
     */
    public static function cardState(array $person, string $today): string
    {
        $type = self::str($person, 'type');
        if (! in_array($type, self::MEMBER_TYPES, true)) {
            return 'nessuna';
        }
        if (! empty($person['suspended_at'])) {
            return 'sospesa';
        }
        if ($type === 'founder') {
            return 'attiva';
        }

        return ! empty($person['active_until']) && self::str($person, 'active_until') >= $today ? 'attiva' : 'scaduta';
    }

    /**
     * I dati che vanno alla lista.
     *
     * @param  array<string, mixed>  $person
     * @return array{email: string, first_name: string, last_name: string, type: string, card: string}
     */
    public static function contact(array $person, string $today): array
    {
        $type = self::str($person, 'type');

        return [
            'email' => mb_strtolower(trim(self::str($person, 'email'))),
            'first_name' => mb_substr(trim(self::str($person, 'first_name')), 0, 100),
            'last_name' => mb_substr(trim(self::str($person, 'last_name')), 0, 100),
            'type' => self::LABELS[$type] ?? '',
            'card' => self::cardState($person, $today),
        ];
    }

    /**
     * Impronta dei dati inviati: se non cambia, non si richiama il servizio.
     *
     * @param  array<string, string>  $contact
     */
    public static function hash(array $contact, bool $extra): string
    {
        return hash('sha256', (string) json_encode([$contact, $extra]));
    }

    /** Impronta dell'indirizzo come la vuole Mailchimp. */
    public static function mailchimpHash(string $email): string
    {
        return hash('md5', strtolower(trim($email))); // lo vuole così l'API di Mailchimp (identificativo, non sicurezza)
    }

    /**
     * Cosa fare di una persona: SUBSCRIBE, REMOVE, KEEP o SKIP.
     *
     * @param  array<string, mixed>  $person
     * @param  array{status: string, email: string, hash: ?string}|null  $synced  riga di sincronizzazione precedente
     */
    public static function action(array $person, bool $consent, ?array $synced, string $today, bool $extra): string
    {
        $listed = $synced !== null && in_array((string) $synced['status'], [self::ST_SUBSCRIBED, self::ST_REMOVE_ERR], true);
        if (! self::eligible($person, $consent)) {
            return $listed ? self::REMOVE : self::SKIP;
        }
        $contact = self::contact($person, $today);
        if ($synced !== null && $synced['status'] === self::ST_SUBSCRIBED && (string) $synced['email'] === $contact['email'] && (string) $synced['hash'] === self::hash($contact, $extra)) {
            return self::KEEP;
        }

        return self::SUBSCRIBE;
    }

    /** Datacenter Mailchimp dalla chiave («abc123-us21» → us21). Vuoto se il formato è sbagliato. */
    public static function mailchimpDc(string $key): string
    {
        return preg_match('/-([a-z]{2}\d{1,2})$/', trim($key), $m) === 1 ? $m[1] : '';
    }
}
