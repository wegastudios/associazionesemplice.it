<?php

declare(strict_types=1);

use App\Modules\Core\Platform\PublicSchemaCleanup;
use Illuminate\Support\Facades\DB;

/*
 * Residui D3 sullo schema public: oggetti non del proprietario e CREATE concesso ad altri. La prova vera usa l'utente
 * amministratore del servizio PostgreSQL di CI (PGUSER/PGPASSWORD) e rimette tutto com'era con le istruzioni di ritorno.
 */

it('prepara prima gli oggetti, poi lo schema, poi le revoche, e il ritorno al contrario', function (): void {
    $plan = PublicSchemaCleanup::statements([
        'objects' => [
            ['kind' => 'SCHEMA', 'ident' => 'public', 'owner' => 'pg_database_owner'],
            ['kind' => 'TABLE', 'ident' => 'zz_tabella', 'owner' => 'gruppo'],
        ],
        'create' => ['PUBLIC', 'as_app'],
        'effective' => ['applicazione'],
    ], 'as_owner');

    expect($plan['apply'])->toBe([
        'ALTER TABLE zz_tabella OWNER TO "as_owner"',
        'ALTER SCHEMA public OWNER TO "as_owner"',
        'REVOKE CREATE ON SCHEMA public FROM PUBLIC',
        'REVOKE CREATE ON SCHEMA public FROM as_app',
    ])->and($plan['rollback'])->toBe([
        'GRANT CREATE ON SCHEMA public TO as_app',
        'GRANT CREATE ON SCHEMA public TO PUBLIC',
        'ALTER SCHEMA public OWNER TO pg_database_owner',
        'ALTER TABLE zz_tabella OWNER TO gruppo',
    ]);
});

it('senza --ritorno non esegue', function (): void {
    $this->artisan('saas:db:public-schema')->expectsOutputToContain('--ritorno')->assertFailed();
});

it('il dry-run conta senza scrivere', function (): void {
    $this->artisan('saas:db:public-schema', ['--dry-run' => true])
        ->expectsOutputToContain('oggetti non del proprietario')
        ->assertSuccessful();
});

it('passa al proprietario gli oggetti di public, revoca CREATE e torna indietro col ritorno', function (): void {
    $user = getenv('PGUSER');
    $password = getenv('PGPASSWORD');
    if (! is_string($user) || $user === '' || ! is_string($password)) {
        $this->markTestSkipped('manca l\'utente amministratore del servizio PostgreSQL di prova');
    }
    $base = config('database.connections.pgsql_owner');
    config(['database.connections.zz_admin_public' => array_merge(is_array($base) ? $base : [], ['username' => $user, 'password' => $password])]);
    $admin = DB::connection('zz_admin_public');
    $ownerConnection = DB::connection('pgsql_owner');
    $owner = (string) $ownerConnection->getConfig('username');
    $app = (string) $ownerConnection->getConfig('app_role');
    $backup = (string) $ownerConnection->getConfig('backup_role');
    $group = 'zz_gruppo_public';
    try {
        $admin->statement("CREATE ROLE {$group} NOLOGIN");
    } catch (Throwable) {
        $this->markTestSkipped('l\'utente amministratore di prova non può creare ruoli');
    }
    $rollback = [];
    try {
        $admin->statement('CREATE TABLE public.zz_prova_public (id int)');
        $admin->statement("ALTER TABLE public.zz_prova_public OWNER TO {$group}");
        $admin->statement("GRANT CREATE ON SCHEMA public TO {$app}");

        $before = PublicSchemaCleanup::findings($admin, $owner, $app, $backup);
        expect(array_column($before['objects'], 'ident'))->toContain('zz_prova_public')
            ->and($before['create'])->toContain($app)
            ->and($before['effective'])->toContain('applicazione');

        $result = PublicSchemaCleanup::apply($admin, $owner, $app, $backup);
        $rollback = $result['rollback'];
        $after = PublicSchemaCleanup::findings($admin, $owner, $app, $backup);
        expect($result['applied'])->toBeGreaterThan(0)
            ->and($after)->toBe(['objects' => [], 'create' => [], 'effective' => []])
            ->and($admin->selectOne("SELECT pg_get_userbyid(relowner) AS o FROM pg_class WHERE oid = 'public.zz_prova_public'::regclass")->o)->toBe($owner);
    } finally {
        foreach ($rollback as $sql) {
            $admin->statement($sql);
        }
        $admin->statement('DROP TABLE IF EXISTS public.zz_prova_public');
        $admin->statement("REVOKE CREATE ON SCHEMA public FROM {$app}");
        $admin->statement("DROP OWNED BY {$group}");
        $admin->statement("DROP ROLE {$group}");
        DB::purge('zz_admin_public');
    }
});
