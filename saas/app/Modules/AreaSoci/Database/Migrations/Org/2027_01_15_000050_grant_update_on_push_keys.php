<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * Il passaggio di formato della cifratura (saas:crypt:upgrade-format) legge con blocco e riscrive la chiave privata delle
 * notifiche: serve il permesso UPDATE, oltre a quelli che la tabella aveva già. Nessun dato cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrgSchema::grant('app.push_keys', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        OrgSchema::grant('app.push_keys', ['SELECT', 'INSERT', 'DELETE']);
    }
};
