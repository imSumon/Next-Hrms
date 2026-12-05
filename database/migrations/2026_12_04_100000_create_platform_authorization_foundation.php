<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M3-A (PLATFORM-AUTH-01, D-LOCAL-03, D1–D3): platform authorization foundation.
 *
 * Three new tables, separate from every company-level table (AUTH-SAFE-01: no
 * existing table, check or grant is read or changed):
 *  - platform_administrators: one platform tier per user (super_admin,
 *    platform_admin, platform_hr_admin), active/inactive, never deleted, tier fixed.
 *  - platform_permission_grants: permissions a Super Admin delegates. The CHECK
 *    lists only delegable keys; a trigger limits each key to the tiers allowed to
 *    hold it and refuses grants to Super Admins (who hold every key implicitly).
 *  - platform_audit_events: append-only (UPDATE, DELETE and TRUNCATE refused).
 *
 * The last active Super Admin cannot be deactivated or removed (trigger), so the
 * platform can never be left without one. No rows are written here; the first
 * Super Admin is appointed only by the guarded hrms:platform-bootstrap-super-admin command.
 *
 * down() drops the three tables and their functions, and refuses while any
 * platform administrator exists (rollback never discards platform history).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

CREATE TABLE platform_administrators (
    id text NOT NULL,
    user_id text NOT NULL,
    tier text NOT NULL,
    status text NOT NULL,
    appointed_by_user_id text NULL,
    created_at timestamp(0) with time zone NOT NULL DEFAULT now(),
    updated_at timestamp(0) with time zone NOT NULL DEFAULT now(),
    CONSTRAINT platform_administrators_pkey PRIMARY KEY (id),
    CONSTRAINT platform_administrators_user_unique UNIQUE (user_id),
    CONSTRAINT platform_administrators_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT platform_administrators_appointed_by_fk FOREIGN KEY (appointed_by_user_id) REFERENCES users (id),
    CONSTRAINT platform_administrators_tier_chk CHECK (tier IN ('super_admin', 'platform_admin', 'platform_hr_admin')),
    CONSTRAINT platform_administrators_status_chk CHECK (status IN ('active', 'inactive'))
);

CREATE TABLE platform_permission_grants (
    platform_administrator_id text NOT NULL,
    permission_key text NOT NULL,
    granted_by_user_id text NULL,
    granted_at timestamp(0) with time zone NOT NULL DEFAULT now(),
    CONSTRAINT platform_permission_grants_pkey PRIMARY KEY (platform_administrator_id, permission_key),
    CONSTRAINT platform_permission_grants_admin_fk FOREIGN KEY (platform_administrator_id) REFERENCES platform_administrators (id),
    CONSTRAINT platform_permission_grants_granted_by_fk FOREIGN KEY (granted_by_user_id) REFERENCES users (id),
    CONSTRAINT platform_permission_grants_key_chk CHECK (permission_key IN (
        'platform.companies.view',
        'platform.companies.onboard',
        'platform.companies.activate',
        'platform.audit.read',
        'platform.config.manage'
    ))
);

CREATE TABLE platform_audit_events (
    id text NOT NULL,
    acting_user_id text NULL,
    action_kind text NOT NULL,
    subject_kind text NOT NULL,
    subject_id text NOT NULL,
    company_id text NULL,
    previous_value text NULL,
    new_value text NULL,
    reason text NULL,
    source text NOT NULL,
    acted_at timestamp(0) with time zone NOT NULL DEFAULT now(),
    CONSTRAINT platform_audit_events_pkey PRIMARY KEY (id),
    CONSTRAINT platform_audit_events_source_chk CHECK (source IN ('console', 'web'))
);
CREATE INDEX platform_audit_events_subject_idx ON platform_audit_events (subject_kind, subject_id);
CREATE INDEX platform_audit_events_acted_at_idx ON platform_audit_events (acted_at);

-- Tier fixed, no deletion, last active Super Admin protected.
CREATE FUNCTION platform_administrators_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Platform administrators are never deleted; deactivate instead.';
    END IF;
    IF NEW.tier <> OLD.tier OR NEW.user_id <> OLD.user_id THEN
        RAISE EXCEPTION 'A platform administrator''s user and tier cannot be changed.';
    END IF;
    IF OLD.tier = 'super_admin' AND OLD.status = 'active' AND NEW.status <> 'active' THEN
        -- Serialise concurrent Super Admin deactivations; the check below then sees committed changes.
        PERFORM pg_advisory_xact_lock(hashtext('platform_administrators.super_admin'));
        IF NOT EXISTS (
            SELECT 1 FROM platform_administrators
            WHERE tier = 'super_admin' AND status = 'active' AND id <> OLD.id
        ) THEN
            RAISE EXCEPTION 'The last active Super Admin cannot be deactivated.';
        END IF;
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END;
$$;
CREATE TRIGGER platform_administrators_no_delete BEFORE DELETE ON platform_administrators
    FOR EACH ROW EXECUTE FUNCTION platform_administrators_guard();
CREATE TRIGGER platform_administrators_guard_update BEFORE UPDATE ON platform_administrators
    FOR EACH ROW EXECUTE FUNCTION platform_administrators_guard();
CREATE FUNCTION platform_administrators_no_truncate() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Platform administrators are never deleted; deactivate instead.';
END;
$$;
CREATE TRIGGER platform_administrators_no_truncate BEFORE TRUNCATE ON platform_administrators
    FOR EACH STATEMENT EXECUTE FUNCTION platform_administrators_no_truncate();

-- Delegated keys only, by tier; Super Admins hold every key implicitly.
CREATE FUNCTION platform_permission_grants_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    grantee_tier text;
BEGIN
    IF TG_OP = 'UPDATE' THEN
        RAISE EXCEPTION 'Platform permission grants are not updated; revoke and grant instead.';
    END IF;
    SELECT tier INTO grantee_tier FROM platform_administrators WHERE id = NEW.platform_administrator_id;
    IF grantee_tier = 'super_admin' THEN
        RAISE EXCEPTION 'Super Admins hold every platform permission; nothing is granted to them.';
    END IF;
    IF grantee_tier = 'platform_hr_admin'
       AND NEW.permission_key NOT IN ('platform.companies.view', 'platform.audit.read') THEN
        RAISE EXCEPTION 'Permission % cannot be granted to a Platform HR Admin.', NEW.permission_key;
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER platform_permission_grants_guard BEFORE INSERT OR UPDATE ON platform_permission_grants
    FOR EACH ROW EXECUTE FUNCTION platform_permission_grants_guard();

-- Append-only platform audit.
CREATE FUNCTION platform_audit_events_append_only() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Platform audit events are append-only.';
END;
$$;
CREATE TRIGGER platform_audit_events_no_update BEFORE UPDATE ON platform_audit_events
    FOR EACH ROW EXECUTE FUNCTION platform_audit_events_append_only();
CREATE TRIGGER platform_audit_events_no_delete BEFORE DELETE ON platform_audit_events
    FOR EACH ROW EXECUTE FUNCTION platform_audit_events_append_only();
CREATE TRIGGER platform_audit_events_no_truncate BEFORE TRUNCATE ON platform_audit_events
    FOR EACH STATEMENT EXECUTE FUNCTION platform_audit_events_append_only();
SQL);
    }

    public function down(): void
    {
        if ((int) DB::table('platform_administrators')->count() > 0) {
            throw new RuntimeException('Platform administrators exist. Rollback never discards platform administrators or platform audit history.');
        }
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
DROP TABLE platform_permission_grants;
DROP TABLE platform_audit_events;
DROP TABLE platform_administrators;
DROP FUNCTION platform_permission_grants_guard();
DROP FUNCTION platform_audit_events_append_only();
DROP FUNCTION platform_administrators_no_truncate();
DROP FUNCTION platform_administrators_guard();
SQL);
    }
};
