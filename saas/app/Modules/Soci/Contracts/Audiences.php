<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Destinatari delle comunicazioni (email a gruppi, SMS, newsletter) nell'associazione corrente. Solo lettura. Il
 * cellulare arriva già decifrato: chi lo riceve non lo salva e non lo scrive nei registri. Un ospite senza email riceve
 * all'email di chi lo ospita (`via_host` = true).
 *
 * Riga: id, nome, cognome, tipo (MemberType), email (o null), cellulare (o null), active_until (ultimo giorno della tessera,
 * Y-m-d, null per i fondatori e per chi non ne ha mai avuta), sospeso, anonimizzato, via_host.
 *
 * @phpstan-type Recipient array{id: string, first_name: string, last_name: string, type: string, email: string|null, phone: string|null, active_until: string|null, suspended: bool, anonymized: bool, via_host: bool}
 */
interface Audiences
{
    /** @return list<Recipient> */
    public function group(AudienceGroup $group): array;

    /**
     * Le stesse righe per un elenco di persone (per esempio gli iscritti a un'attività). Gli id sconosciuti si saltano.
     *
     * @param  list<string>  $personIds
     * @return list<Recipient>
     */
    public function people(array $personIds): array;

    /**
     * Tra le persone indicate, quelle che oggi hanno il consenso al canale.
     *
     * @param  list<string>  $personIds
     * @return list<string>
     */
    public function withConsent(ConsentChannel $channel, array $personIds): array;

    /**
     * Tutte le persone (non cancellate né anonimizzate) che oggi hanno il consenso al canale: per la newsletter.
     *
     * @return list<string>
     */
    public function consenting(ConsentChannel $channel): array;
}
