<?php

namespace App\Uat;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * PAY-M1c-T1D-1S: reads the live identity of the default database connection
 * for the guarded UAT runtime. Every value comes from PostgreSQL itself, not
 * from configuration. Any failure yields null (or a null field), which the
 * guard treats as unverifiable and refuses; no exception detail is kept.
 *
 * Privilege notes for the runtime role (no grant is made here):
 * - current_database(), inet_server_addr(), inet_server_port(), pg_has_role()
 *   and the pg_roles, pg_database, pg_class, pg_proc and pg_namespace catalogs
 *   are readable by PUBLIC by default.
 * - pg_control_system() is not in PostgreSQL 18's default REVOKE list, so it is
 *   executable through PUBLIC unless an administrator revokes it. If it is not
 *   executable, system_identifier is null and the guard refuses.
 */
class UatIdentityProbe
{
    /**
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        try {
            $connection = DB::connection();
            $row = $connection->selectOne(<<<'SQL'
SELECT current_database() AS database_name,
       host(inet_server_addr()) AS server_address,
       inet_server_port() AS server_port,
       current_user::text AS current_role_name,
       session_user::text AS session_role_name,
       r.rolsuper AS is_superuser,
       (r.rolcreaterole OR r.rolcreatedb OR r.rolreplication OR r.rolbypassrls) AS has_privileged_attributes,
       pg_has_role(current_user, d.datdba, 'MEMBER') AS owns_database,
       (EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'public' AND pg_has_role(current_user, c.relowner, 'MEMBER'))
        OR EXISTS (SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                 WHERE n.nspname = 'public' AND pg_has_role(current_user, p.proowner, 'MEMBER'))
        OR EXISTS (SELECT 1 FROM pg_namespace n
                 WHERE n.nspname = 'public' AND n.nspowner <> 'pg_database_owner'::regrole
                   AND pg_has_role(current_user, n.nspowner, 'MEMBER'))) AS owns_objects
  FROM pg_roles r, pg_database d
 WHERE r.rolname = current_user AND d.datname = current_database()
SQL);
        } catch (Throwable) {
            return null;
        }
        if ($row === null) {
            return null;
        }
        $identity = (array) $row;

        try {
            $system = $connection->selectOne('SELECT system_identifier::text AS system_identifier FROM pg_control_system()');
            $identity['system_identifier'] = $system === null ? null : ($system->system_identifier ?? null);
        } catch (Throwable) {
            $identity['system_identifier'] = null;
        }

        return $identity;
    }
}
