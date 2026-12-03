<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Indirizzo proprio del sito pubblicato (quello verificato dell'associazione): il sito risponde anche lì. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE core.published_sites ADD COLUMN custom_domain text');
        DB::statement('CREATE UNIQUE INDEX published_sites_domain ON core.published_sites (custom_domain) WHERE custom_domain IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX core.published_sites_domain');
        DB::statement('ALTER TABLE core.published_sites DROP COLUMN custom_domain');
    }
};
