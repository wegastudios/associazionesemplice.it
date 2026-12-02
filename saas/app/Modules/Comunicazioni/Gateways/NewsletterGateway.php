<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Gateways;

/**
 * Un servizio di newsletter (dal NewsletterProvider del plugin; MailPoet non si porta). Gli errori si segnalano con
 * RuntimeException. Chi si è disiscritto dal servizio non va mai reiscritto.
 *
 * @phpstan-type Contact array{email: string, first_name: string, last_name: string, type: string, card: string}
 */
interface NewsletterGateway
{
    public function id(): string;

    public function label(): string;

    /** @return array<string, string> campi di impostazione: chiave => etichetta */
    public static function fields(): array;

    /** @return list<string> chiavi di fields() che sono segreti */
    public static function secretFields(): array;

    /** Cosa manca per usarlo; vuoto se la configurazione è completa. */
    public function missing(): string;

    /**
     * Liste o pubblici tra cui scegliere: id => nome.
     *
     * @return array<int|string, string> (le chiavi numeriche di PHP diventano interi)
     */
    public function lists(): array;

    /**
     * Iscrive (o aggiorna) un contatto alla lista. $extra: inviare anche tipo di socio e stato della tessera.
     *
     * @param  Contact  $contact
     */
    public function subscribe(array $contact, string $list, bool $extra): void;

    /** Toglie (disiscrive) un indirizzo dalla lista; se non c'è non è un errore. */
    public function remove(string $email, string $list): void;

    /**
     * Prova di collegamento.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(): array;
}
