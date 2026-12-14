<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Throwable;

/** Gli indirizzi dello staff a cui vanno gli avvisi di esercizio: super amministratori (file d'ambiente e staff attivo). */
final class StaffRecipients
{
    /** @return list<string> */
    public static function emails(Config $config, DatabaseManager $db): array
    {
        $configured = $config->get('saas.staff_issuer.super_admins', '');
        $emails = explode(',', is_string($configured) ? $configured : '');
        try {
            foreach ($db->connection('pgsql')->table('core.staff_super_admins as a')->join('core.staff_people as p', 'p.id', '=', 'a.person_id')->where('p.active', true)->pluck('p.email') as $email) {
                if (is_string($email)) {
                    $emails[] = $email;
                }
            }
        } catch (Throwable) {
            // database non raggiungibile: restano gli indirizzi della configurazione
        }

        $clean = [];
        foreach ($emails as $email) {
            $email = mb_strtolower(trim($email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! in_array($email, $clean, true)) {
                $clean[] = $email;
            }
        }

        return $clean;
    }
}
