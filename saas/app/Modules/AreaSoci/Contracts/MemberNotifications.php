<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Contracts;

/**
 * Notifiche push ai telefoni dei soci, per gli altri moduli (add-on «App dei soci»). Senza l'add-on o con le notifiche
 * spente non parte nulla e il risultato è 0: chi chiama continua a mandare le sue email come sempre. Il testo lo scrive
 * sempre un modulo, mai un socio.
 */
interface MemberNotifications
{
    /**
     * @param  list<string>  $personIds  le persone a cui arriva (ogni loro dispositivo)
     * @param  string  $url  pagina dell'area soci da aprire, es. «/area/eventi» (vuoto = la home dell'area)
     * @return int notifiche consegnate al servizio di push
     */
    public function notify(array $personIds, string $title, string $body, string $url = ''): int;
}
