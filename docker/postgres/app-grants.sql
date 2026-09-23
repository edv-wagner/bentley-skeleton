-- Privileges on the tables that already exist, and the exceptions that must survive the sweep.
--
-- Run by `bin/install prod` as the schema owner, AFTER migrations. Separate from
-- app-role.sql because it can only run once the tables exist, and because what it does is
-- riskier: it grants broadly and then takes specific privileges back. The assertions at the
-- bottom are what make that safe to run unattended.
--
-- `ALTER DEFAULT PRIVILEGES` in app-role.sql covers tables created after it was set. It does
-- nothing for tables that already existed — an upgrade from an existing volume, or the very
-- first deploy where migrations ran before anyone thought about roles. Hence the sweep.

\set ON_ERROR_STOP on

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES    IN SCHEMA public TO :"app_role";
GRANT USAGE, SELECT                  ON ALL SEQUENCES IN SCHEMA public TO :"app_role";

-- ADR-0012: the audit log is append-only, enforced by the grant rather than by everyone
-- remembering not to update it. The sweep above just handed the application UPDATE and DELETE
-- on it; this takes them straight back. Order matters, and the assertion below is why running
-- the two in this order is safe rather than merely intended.
REVOKE ALL            ON TABLE security_event FROM :"app_role";
GRANT  INSERT, SELECT ON TABLE security_event TO   :"app_role";

-- Migration state belongs to the owner. The readiness probe only needs to read it, and an
-- application that can rewrite its own migration history can hide a failed deploy from you.
REVOKE ALL    ON TABLE doctrine_migration_versions FROM :"app_role";
GRANT  SELECT ON TABLE doctrine_migration_versions TO   :"app_role";

-- Prove it, rather than trust the order above. A deploy that silently left the audit log
-- writable is precisely the failure this whole arrangement exists to prevent, so it fails
-- the install instead.
-- current_setting(), not a psql variable: psql does not substitute inside dollar quotes, and
-- reading the GUC here proves as a side effect that app-role.sql set it — which is the single
-- condition the audit grant in Version20260822184438 depends on and the one thing that fails
-- silently.
DO $$
DECLARE
    app text := current_setting('bentley.app_role', true);
BEGIN
    IF app IS NULL OR app = '' THEN
        RAISE EXCEPTION 'bentley.app_role is not set on this database — the audit grant in the migration was skipped silently (ADR-0012)';
    END IF;

    IF has_table_privilege(app, 'security_event', 'UPDATE')
       OR has_table_privilege(app, 'security_event', 'DELETE') THEN
        RAISE EXCEPTION 'the application role can modify security_event — the append-only grant (ADR-0012) did not hold';
    END IF;

    IF NOT has_table_privilege(app, 'security_event', 'INSERT') THEN
        RAISE EXCEPTION 'the application role cannot write security_event — every audited action would fail';
    END IF;

    IF NOT has_table_privilege(app, '"user"', 'SELECT') THEN
        RAISE EXCEPTION 'the application role cannot read "user" — nobody could sign in';
    END IF;

    IF NOT has_table_privilege(app, 'disposable_database', 'SELECT') THEN
        RAISE EXCEPTION 'the application role cannot read disposable_database — /health/disposable would 500 (ADR-0045)';
    END IF;
END
$$;
