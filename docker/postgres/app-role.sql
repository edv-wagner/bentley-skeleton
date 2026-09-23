-- The application's database role, its privileges, and the setting the audit grant depends on.
--
-- Run by `bin/install prod` as the schema owner, BEFORE the migrate service starts, and again
-- after it finishes (the second pass is what the sweep at the bottom is for). Idempotent
-- throughout: every statement here converges rather than assumes a starting state, so a
-- re-deploy, a rotated password and a first install all take the same path.
--
-- Why this is not a migration: migrations run as the owner and describe the schema, which is
-- the same for every installation. Roles and grants are a property of the *deployment* — the
-- role names come from DB_USER/DB_OWNER — and a migration cannot read a mounted secret.
--
-- Passwords are read from the mounted secret files with \getenv-free \set, not passed as psql
-- arguments: an argument would put the credential in the host's process list.

\set ON_ERROR_STOP on

-- The application role. LOGIN only: it must never own the schema, because the whole point of
-- the split is that the account serving requests cannot alter or drop what it reads.
--
-- \gexec rather than a DO block, because psql does NOT substitute its variables inside
-- dollar-quoted strings — `:'app_role'` inside $$ ... $$ reaches the server literally and
-- fails with a syntax error. This form keeps the substitution where psql can see it.
SELECT format('CREATE ROLE %I LOGIN', :'app_role')
 WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'app_role')
\gexec

-- Set on every run, so rotating docker/secrets/db_password converges by re-running the
-- installer instead of by remembering a psql incantation.
\set app_password `cat /run/secrets/db_password`
ALTER ROLE :"app_role" WITH LOGIN PASSWORD :'app_password';

-- THE line that makes Version20260822184438's conditional grant fire.
--
-- That migration wraps its INSERT-only grant on security_event in
-- `IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = current_setting('bentley.app_role', true))`.
-- With the setting unset, current_setting returns NULL, the branch is skipped, the migration
-- reports success, and the audit log ends up writable by the application — the exact opposite
-- of what ADR-0012 promises, with no error anywhere.
--
-- Set on the DATABASE, not the session: the migrate container opens its own connection long
-- after this one has closed, and a session-level setting would be gone by then.
ALTER DATABASE :"db_name" SET bentley.app_role = :'app_role';

GRANT CONNECT ON DATABASE :"db_name" TO :"app_role";
GRANT USAGE   ON SCHEMA   public     TO :"app_role";

-- Tables the owner creates from here on are covered without anyone remembering to grant them.
-- This is the half that handles future migrations; the sweep below handles the tables that
-- already exist, which default privileges deliberately do not touch.
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner_role" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"app_role";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner_role" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO :"app_role";
