<?php

declare(strict_types=1);

namespace App\Modules\Core\Platform;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Residui della D3 sullo schema `public` (avvisi di `saas:health`): oggetti di `public` (lo schema stesso, tabelle, viste,
 * sequenze, funzioni) che non sono del ruolo proprietario, e CREATE su `public` concesso ad altri (applicazione, backup,
 * ruolo di gruppo, PUBLIC). La correzione passa gli oggetti al ruolo proprietario e revoca CREATE: tutto in una sola
 * transazione, con verifica finale; se qualcosa resta, nulla viene scritto. Per ogni istruzione si prepara quella di ritorno.
 * Gli oggetti delle estensioni e le sequenze legate a una colonna (seguono la loro tabella) non si toccano.
 */
final class PublicSchemaCleanup
{
    private const OBJECTS = <<<'SQL'
        WITH o AS (SELECT oid FROM pg_roles WHERE rolname = ?)
        SELECT 'SCHEMA' AS kind, quote_ident(n.nspname) AS ident, quote_ident(pg_get_userbyid(n.nspowner)) AS owner
          FROM pg_namespace n WHERE n.nspname = 'public' AND n.nspowner <> (SELECT oid FROM o)
        UNION ALL
        SELECT CASE c.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE'
                              WHEN 'f' THEN 'FOREIGN TABLE' ELSE 'TABLE' END,
               c.oid::regclass::text, quote_ident(pg_get_userbyid(c.relowner))
          FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
         WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'S', 'f') AND c.relowner <> (SELECT oid FROM o)
           AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid
                           AND (d.deptype = 'e' OR (c.relkind = 'S' AND d.deptype IN ('a', 'i'))))
        UNION ALL
        SELECT CASE p.prokind WHEN 'p' THEN 'PROCEDURE' WHEN 'a' THEN 'AGGREGATE' ELSE 'FUNCTION' END,
               p.oid::regprocedure::text, quote_ident(pg_get_userbyid(p.proowner))
          FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE n.nspname = 'public' AND p.proowner <> (SELECT oid FROM o)
           AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
        ORDER BY 1, 2
        SQL;

    /** Chi ha CREATE su `public` per concessione esplicita (0 = PUBLIC), escluso il ruolo proprietario. */
    private const CREATE_GRANTEES = <<<'SQL'
        SELECT DISTINCT CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END AS grantee
          FROM pg_namespace n, aclexplode(n.nspacl) a
         WHERE n.nspname = 'public' AND a.privilege_type = 'CREATE' AND a.grantee <> n.nspowner
           AND (a.grantee = 0 OR pg_get_userbyid(a.grantee) <> ?)
        ORDER BY 1
        SQL;

    /**
     * @return array{objects: list<array{kind: string, ident: string, owner: string}>, create: list<string>, effective: list<string>}
     */
    public static function findings(Connection $db, string $ownerRole, string $appRole, string $backupRole): array
    {
        $objects = [];
        foreach ($db->select(self::OBJECTS, [$ownerRole]) as $row) {
            $objects[] = ['kind' => self::text($row, 'kind'), 'ident' => self::text($row, 'ident'), 'owner' => self::text($row, 'owner')];
        }
        $create = [];
        foreach ($db->select(self::CREATE_GRANTEES, [$ownerRole]) as $row) {
            $create[] = self::text($row, 'grantee');
        }
        $effective = [];
        foreach (['applicazione' => $appRole, 'backup' => $backupRole] as $label => $role) {
            $row = $role === '' ? null : $db->selectOne("SELECT has_schema_privilege(?, 'public', 'CREATE') AS h", [$role]);
            if (is_object($row) && ($row->h ?? false) === true) {
                $effective[] = $label;
            }
        }

        return ['objects' => $objects, 'create' => $create, 'effective' => $effective];
    }

    /**
     * Istruzioni di correzione e di ritorno. Prima gli oggetti dentro lo schema, poi lo schema, poi le revoche.
     *
     * @param  array{objects: list<array{kind: string, ident: string, owner: string}>, create: list<string>, effective: list<string>}  $findings
     * @return array{apply: list<string>, rollback: list<string>}
     */
    public static function statements(array $findings, string $ownerRole): array
    {
        $to = self::quote($ownerRole);
        $apply = [];
        $rollback = [];
        $objects = $findings['objects'];
        usort($objects, static fn (array $a, array $b): int => [$a['kind'] === 'SCHEMA', $a['kind'], $a['ident']] <=> [$b['kind'] === 'SCHEMA', $b['kind'], $b['ident']]);
        foreach ($objects as $o) {
            $apply[] = "ALTER {$o['kind']} {$o['ident']} OWNER TO {$to}";
            $rollback[] = "ALTER {$o['kind']} {$o['ident']} OWNER TO {$o['owner']}";
        }
        foreach ($findings['create'] as $grantee) {
            $apply[] = "REVOKE CREATE ON SCHEMA public FROM {$grantee}";
            $rollback[] = "GRANT CREATE ON SCHEMA public TO {$grantee}";
        }

        return ['apply' => $apply, 'rollback' => array_reverse($rollback)];
    }

    /**
     * Applica in una transazione e verifica: se dopo restano oggetti di altri, concessioni di CREATE o CREATE effettivo
     * per applicazione o backup, annulla tutto ed eccezione (nulla scritto).
     *
     * @return array{applied: int, rollback: list<string>}
     */
    public static function apply(Connection $db, string $ownerRole, string $appRole, string $backupRole): array
    {
        $plan = self::statements(self::findings($db, $ownerRole, $appRole, $backupRole), $ownerRole);

        return $db->transaction(static function () use ($db, $plan, $ownerRole, $appRole, $backupRole): array {
            foreach ($plan['apply'] as $sql) {
                $db->statement($sql);
            }
            $after = self::findings($db, $ownerRole, $appRole, $backupRole);
            $left = count($after['objects']) + count($after['create']) + count($after['effective']);
            if ($left > 0) {
                throw new RuntimeException("dopo la correzione restano {$left} punti aperti: annullato, nulla scritto");
            }

            return ['applied' => count($plan['apply']), 'rollback' => $plan['rollback']];
        });
    }

    private static function quote(string $role): string
    {
        return '"'.str_replace('"', '""', $role).'"';
    }

    private static function text(mixed $row, string $key): string
    {
        $value = is_object($row) ? ($row->{$key} ?? null) : null;

        return is_string($value) ? $value : '';
    }
}
