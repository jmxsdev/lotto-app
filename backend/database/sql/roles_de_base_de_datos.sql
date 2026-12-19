-- Roles de base de datos de lotto-app (PostgreSQL 16).
--
-- Crea las tres cuentas con las que corre el sistema. Ninguna es superusuario:
-- la separación real de privilegios es la que sostiene el append-only de
-- auditoría, así que solo el bootstrap (superusuario) puede crearlas.
--
-- Lo aplica `crear_roles_de_postgres.sh`, que valida las variables y después
-- concede privilegios con `database_user_grants.sql` y
-- `audit_events_grants.sql`. Las migraciones NO crean roles: solo conceden
-- privilegios sobre el esquema que ya existe.
--
-- Variables psql:
--   :"rol_app"         cuenta de la aplicación (DML, sin DDL)
--   :"rol_migraciones" cuenta de migraciones (DDL)
--   :"rol_retencion"   cuenta de retención de auditoría (SELECT/DELETE)
--   :'password_app', :'password_migraciones', :'password_retencion'
--
-- El script es idempotente: si el rol ya existe, refuerza sus atributos y su
-- contraseña en lugar de fallar, y nunca deja una cuenta con SUPERUSER o
-- CREATEROLE por accidente.

SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD %L',
              :'rol_app', :'password_app')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'rol_app')
\gexec

SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD %L',
              :'rol_migraciones', :'password_migraciones')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'rol_migraciones')
\gexec

SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD %L',
              :'rol_retencion', :'password_retencion')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'rol_retencion')
\gexec

-- Refuerzo de atributos y contraseña aunque el rol ya existiera.
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD %L',
              :'rol_app', :'password_app')
\gexec

SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD %L',
              :'rol_migraciones', :'password_migraciones')
\gexec

SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD %L',
              :'rol_retencion', :'password_retencion')
\gexec

-- Conexión a la base: solo la cuenta de migraciones puede crear objetos
-- (CREATE EXTENSION citext y DDL del esquema).
SELECT format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), :'rol_app')
\gexec

SELECT format('GRANT CONNECT, CREATE ON DATABASE %I TO %I', current_database(), :'rol_migraciones')
\gexec

SELECT format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), :'rol_retencion')
\gexec

SELECT format('REVOKE CREATE ON DATABASE %I FROM %I', current_database(), :'rol_app')
\gexec

SELECT format('REVOKE CREATE ON DATABASE %I FROM %I', current_database(), :'rol_retencion')
\gexec

-- La cuenta de migraciones es dueña del esquema: sin esto no puede conceder
-- ni revocar privilegios sobre `public` ni sobre las tablas que crea.
SELECT format('ALTER SCHEMA public OWNER TO %I', :'rol_migraciones')
\gexec
