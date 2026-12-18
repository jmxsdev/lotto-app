-- Database user grants for the application, the migrations and the read-only
-- accounts.
--
-- MySQL-specific. The PostgreSQL migration is a separate unit: this file relies
-- on the additive MySQL grant model (there is no DENY statement), on schema and
-- table level grants and on `mysql.role_edges`.
--
-- Wrapper parameters. The wrapper sets these session variables before running
-- the file; no account name and no credential is stored here:
--
--   @app_user, @app_host, @app_password                 application account
--   @migrations_user, @migrations_host, @migrations_password
--   @readonly_user, @readonly_host, @readonly_password  read-only account
--   @database                                           target database
--
-- If a parameter is missing or empty the file aborts before touching a grant.
--
-- The administrator applying the file needs CREATE USER, GRANT OPTION, CREATE
-- ROUTINE on the target database, EXECUTE on the helper procedure it creates
-- and SELECT on `mysql.role_edges`, and must run it with the target database
-- selected:
--
--   mysql --defaults-extra-file=<credentials file> <database> < database_user_grants.sql
--
-- The helper procedure runs with SQL SECURITY INVOKER, so an object that
-- survives a failed run carries no privileges of its own, and none of the
-- managed accounts holds EXECUTE, CREATE ROUTINE, ALTER ROUTINE or EVENT on the
-- target database: they can neither call it nor replace it. A direct invocation
-- that fails after the procedure was created still leaves the object behind, so
-- drop it explicitly:
--
--   mysql --defaults-extra-file=<credentials file> <database> \
--       -e 'DROP PROCEDURE IF EXISTS apply_database_user_grants;'
--
-- What a run does, in order:
--
--   1. Creates the three accounts when they do not exist and rotates their
--      passwords to the current parameter values.
--   2. Removes every privilege the accounts hold outside the matrix: role
--      memberships (`mysql.role_edges` ends up empty for them), global grants,
--      schema grants and table grants.
--   3. Grants the matrix again.
--
-- Matrix, scoped to the target database only. None of the accounts receives
-- privileges `ON *.*`, role memberships, or server level privileges such as
-- CREATE/DROP DATABASE:
--
--   application   SELECT and INSERT on the whole database, plus UPDATE and
--                 DELETE granted table by table, excluding `audit_events`. The
--                 audit trail is append-only and that guarantee is enforced in
--                 three layers: model, triggers and grants.
--   migrations    every schema level privilege except DROP, plus DROP granted
--                 table by table. MySQL ties `DROP DATABASE` to the schema
--                 level DROP privilege, so a schema level DROP would let the
--                 migrations account drop the whole database. Routines and
--                 events are withheld too: no migration in this repository
--                 creates a stored procedure, a stored function or an event,
--                 and EXECUTE, CREATE ROUTINE, ALTER ROUTINE or EVENT would
--                 let that account call or replace administrative objects
--                 left in the database.
--   read-only     SELECT on the whole database.
--
-- Operational consequence: a table created after the last run has no table
-- level grants until this file is applied again. Apply it after every
-- migration.
--
-- The audit retention account and any monitoring account are deliberately not
-- managed here.

DROP PROCEDURE IF EXISTS apply_database_user_grants;

DELIMITER $$

CREATE PROCEDURE apply_database_user_grants()
SQL SECURITY INVOKER
BEGIN
    DECLARE v_message VARCHAR(255) DEFAULT NULL;
    DECLARE v_database VARCHAR(255);
    DECLARE v_database_quoted VARCHAR(300);
    DECLARE v_account VARCHAR(300);
    DECLARE v_table VARCHAR(255);
    DECLARE v_table_quoted VARCHAR(300);
    DECLARE v_role_user VARCHAR(255);
    DECLARE v_role_host VARCHAR(255);
    DECLARE v_member_user VARCHAR(255);
    DECLARE v_member_host VARCHAR(255);
    DECLARE v_done INT DEFAULT 0;

    DECLARE cur_roles CURSOR FOR
        SELECT from_user, from_host, to_user, to_host
          FROM mysql.role_edges
         WHERE (to_user = @app_user AND to_host = @app_host)
            OR (to_user = @migrations_user AND to_host = @migrations_host)
            OR (to_user = @readonly_user AND to_host = @readonly_host);

    DECLARE cur_tables CURSOR FOR
        SELECT table_name
          FROM information_schema.tables
         WHERE table_schema = v_database
           AND table_type = 'BASE TABLE'
         ORDER BY table_name;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;

    -- ---------------------------------------------------------------------
    -- Fail-closed guard: nothing is changed when a parameter is missing.
    -- ---------------------------------------------------------------------

    IF @app_user IS NULL OR @app_user = '' THEN
        SET v_message = 'missing required parameter: @app_user';
    ELSEIF @app_host IS NULL OR @app_host = '' THEN
        SET v_message = 'missing required parameter: @app_host';
    ELSEIF @app_password IS NULL OR @app_password = '' THEN
        SET v_message = 'missing required parameter: @app_password';
    ELSEIF @migrations_user IS NULL OR @migrations_user = '' THEN
        SET v_message = 'missing required parameter: @migrations_user';
    ELSEIF @migrations_host IS NULL OR @migrations_host = '' THEN
        SET v_message = 'missing required parameter: @migrations_host';
    ELSEIF @migrations_password IS NULL OR @migrations_password = '' THEN
        SET v_message = 'missing required parameter: @migrations_password';
    ELSEIF @readonly_user IS NULL OR @readonly_user = '' THEN
        SET v_message = 'missing required parameter: @readonly_user';
    ELSEIF @readonly_host IS NULL OR @readonly_host = '' THEN
        SET v_message = 'missing required parameter: @readonly_host';
    ELSEIF @readonly_password IS NULL OR @readonly_password = '' THEN
        SET v_message = 'missing required parameter: @readonly_password';
    ELSEIF @database IS NULL OR @database = '' THEN
        SET v_message = 'missing required parameter: @database';
    ELSEIF @app_user = @migrations_user AND @app_host = @migrations_host THEN
        SET v_message = 'the application and migrations accounts must be different';
    ELSEIF @app_user = @readonly_user AND @app_host = @readonly_host THEN
        SET v_message = 'the application and read-only accounts must be different';
    ELSEIF @migrations_user = @readonly_user AND @migrations_host = @readonly_host THEN
        SET v_message = 'the migrations and read-only accounts must be different';
    ELSEIF @database IN ('mysql', 'information_schema', 'performance_schema', 'sys') THEN
        SET v_message = 'the target database cannot be a MySQL system schema';
    ELSEIF @app_user = 'root' OR @migrations_user = 'root' OR @readonly_user = 'root' THEN
        SET v_message = 'the managed accounts cannot be root';
    ELSEIF @app_user LIKE 'mysql.%' OR @migrations_user LIKE 'mysql.%' OR @readonly_user LIKE 'mysql.%' THEN
        SET v_message = 'the managed accounts cannot be MySQL system accounts';
    END IF;

    IF v_message IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_message;
    END IF;

    SET v_database = @database;
    SET v_database_quoted = CONCAT('`', REPLACE(v_database, '`', '``'), '`');

    -- ---------------------------------------------------------------------
    -- 1. Accounts exist and their passwords are rotated.
    -- ---------------------------------------------------------------------

    SET v_account = CONCAT(QUOTE(@app_user), '@', QUOTE(@app_host));
    SET @grant_statement = CONCAT('CREATE USER IF NOT EXISTS ', v_account, ' IDENTIFIED BY ', QUOTE(@app_password));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;
    SET @grant_statement = CONCAT('ALTER USER ', v_account, ' IDENTIFIED BY ', QUOTE(@app_password));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    SET v_account = CONCAT(QUOTE(@migrations_user), '@', QUOTE(@migrations_host));
    SET @grant_statement = CONCAT('CREATE USER IF NOT EXISTS ', v_account, ' IDENTIFIED BY ', QUOTE(@migrations_password));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;
    SET @grant_statement = CONCAT('ALTER USER ', v_account, ' IDENTIFIED BY ', QUOTE(@migrations_password));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    SET v_account = CONCAT(QUOTE(@readonly_user), '@', QUOTE(@readonly_host));
    SET @grant_statement = CONCAT('CREATE USER IF NOT EXISTS ', v_account, ' IDENTIFIED BY ', QUOTE(@readonly_password));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;
    SET @grant_statement = CONCAT('ALTER USER ', v_account, ' IDENTIFIED BY ', QUOTE(@readonly_password));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    -- ---------------------------------------------------------------------
    -- 2. Convergence: drop everything outside the matrix.
    -- ---------------------------------------------------------------------

    OPEN cur_roles;
    role_loop: LOOP
        FETCH cur_roles INTO v_role_user, v_role_host, v_member_user, v_member_host;
        IF v_done = 1 THEN
            LEAVE role_loop;
        END IF;
        SET @grant_statement = CONCAT('REVOKE ', QUOTE(v_role_user), '@', QUOTE(v_role_host),
                                      ' FROM ', QUOTE(v_member_user), '@', QUOTE(v_member_host));
        PREPARE grant_runner FROM @grant_statement;
        EXECUTE grant_runner;
        DEALLOCATE PREPARE grant_runner;
    END LOOP;
    CLOSE cur_roles;
    SET v_done = 0;

    SET @grant_statement = CONCAT('REVOKE ALL PRIVILEGES, GRANT OPTION FROM ',
                                  QUOTE(@app_user), '@', QUOTE(@app_host));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    SET @grant_statement = CONCAT('REVOKE ALL PRIVILEGES, GRANT OPTION FROM ',
                                  QUOTE(@migrations_user), '@', QUOTE(@migrations_host));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    SET @grant_statement = CONCAT('REVOKE ALL PRIVILEGES, GRANT OPTION FROM ',
                                  QUOTE(@readonly_user), '@', QUOTE(@readonly_host));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    -- ---------------------------------------------------------------------
    -- 3. The matrix.
    -- ---------------------------------------------------------------------

    -- Application: SELECT and INSERT on the whole database, `audit_events`
    -- included; UPDATE and DELETE are granted table by table below.
    SET @grant_statement = CONCAT('GRANT SELECT, INSERT ON ', v_database_quoted, '.* TO ',
                                  QUOTE(@app_user), '@', QUOTE(@app_host));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    -- Migrations: every schema level privilege except DROP, and none of the
    -- routine or event privileges (no migration creates routines or events).
    SET @grant_statement = CONCAT('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, ',
                                  'TRIGGER, CREATE TEMPORARY TABLES, LOCK TABLES, ',
                                  'CREATE VIEW, SHOW VIEW ON ', v_database_quoted, '.* TO ',
                                  QUOTE(@migrations_user), '@', QUOTE(@migrations_host));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    -- Read-only: SELECT on the whole database.
    SET @grant_statement = CONCAT('GRANT SELECT ON ', v_database_quoted, '.* TO ',
                                  QUOTE(@readonly_user), '@', QUOTE(@readonly_host));
    PREPARE grant_runner FROM @grant_statement;
    EXECUTE grant_runner;
    DEALLOCATE PREPARE grant_runner;

    -- Table level grants: UPDATE and DELETE for the application (every table
    -- except `audit_events`) and DROP for the migrations account.
    OPEN cur_tables;
    table_loop: LOOP
        FETCH cur_tables INTO v_table;
        IF v_done = 1 THEN
            LEAVE table_loop;
        END IF;
        SET v_table_quoted = CONCAT(v_database_quoted, '.`', REPLACE(v_table, '`', '``'), '`');

        IF v_table <> 'audit_events' THEN
            SET @grant_statement = CONCAT('GRANT UPDATE, DELETE ON ', v_table_quoted, ' TO ',
                                          QUOTE(@app_user), '@', QUOTE(@app_host));
            PREPARE grant_runner FROM @grant_statement;
            EXECUTE grant_runner;
            DEALLOCATE PREPARE grant_runner;
        END IF;

        SET @grant_statement = CONCAT('GRANT DROP ON ', v_table_quoted, ' TO ',
                                      QUOTE(@migrations_user), '@', QUOTE(@migrations_host));
        PREPARE grant_runner FROM @grant_statement;
        EXECUTE grant_runner;
        DEALLOCATE PREPARE grant_runner;
    END LOOP;
    CLOSE cur_tables;
    SET v_done = 0;
END$$

DELIMITER ;

CALL apply_database_user_grants();

DROP PROCEDURE apply_database_user_grants;
