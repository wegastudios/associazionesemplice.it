<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Admin;

use App\Modules\Piattaforma\Identity\StaffIdentityConfig;
use App\Modules\Piattaforma\Models\PlatformStaff;
use Illuminate\Database\DatabaseManager;

/**
 * Il ruolo più alto dello staff (super amministratore): la persona dell'elenco unico con la stessa email è nei super
 * amministratori (core.staff_super_admins) ed è attiva, oppure l'email è tra quelle della configurazione del server
 * (SAAS_STAFF_SUPER_ADMINS). Serve per le scelte riservate, come «accesa anche fuori piano».
 */
final readonly class SuperAdmins
{
    public function __construct(private DatabaseManager $db, private StaffIdentityConfig $config) {}

    public function is(PlatformStaff $staff): bool
    {
        $email = mb_strtolower(trim($staff->email));
        if ($email === '') {
            return false;
        }
        if (in_array($email, $this->config->superAdmins(), true)) {
            return true;
        }

        return $this->db->connection('pgsql')->table('core.staff_super_admins as a')
            ->join('core.staff_people as p', 'p.id', '=', 'a.person_id')
            ->where('p.email', $email)->where('p.active', true)->exists();
    }
}
