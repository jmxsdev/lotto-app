-- Privilegios de esquema y de tablas de lotto-app (PostgreSQL 16).
--
-- Separación por rol:
--   aplicación   DML sobre el esquema, sin DDL (no crea ni altera objetos) y
--                sin UPDATE/DELETE sobre `audit_events` (ver
--                `audit_events_grants.sql`, que se aplica después de este).
--   migraciones  DDL: crea y altera objetos, y es dueña de lo que crea.
--   retención    no recibe nada aquí: su único privilegio es sobre
--                `audit_events` (`audit_events_grants.sql`).
--
-- Variables psql (identificadores): :"rol_app", :"rol_migraciones", :"rol_retencion"
--
-- Lo aplican `crear_roles_de_postgres.sh` (operación) y la migración de
-- privilegios (desarrollo y pruebas), de modo que el esquema que deja
-- `migrate:fresh` ya tiene los privilegios correctos. Si se agrega una
-- migración que cree tablas, hay que volver a aplicar este archivo.

-- Esquema: la aplicación solo puede usarlo; la cuenta de migraciones lo
-- administra. PUBLIC no debe poder crear objetos.
REVOKE CREATE ON SCHEMA public FROM PUBLIC;

GRANT USAGE ON SCHEMA public TO :"rol_app";

GRANT USAGE, CREATE ON SCHEMA public TO :"rol_migraciones";

GRANT USAGE ON SCHEMA public TO :"rol_retencion";

-- Tablas y secuencias existentes.
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO :"rol_app";

GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO :"rol_app";

GRANT ALL ON ALL TABLES IN SCHEMA public TO :"rol_migraciones";

GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO :"rol_migraciones";

-- Tablas y secuencias que cree después la cuenta de migraciones.
ALTER DEFAULT PRIVILEGES FOR ROLE :"rol_migraciones" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"rol_app";

ALTER DEFAULT PRIVILEGES FOR ROLE :"rol_migraciones" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO :"rol_app";

ALTER DEFAULT PRIVILEGES FOR ROLE :"rol_migraciones" IN SCHEMA public
    GRANT ALL ON TABLES TO :"rol_migraciones";

ALTER DEFAULT PRIVILEGES FOR ROLE :"rol_migraciones" IN SCHEMA public
    GRANT ALL ON SEQUENCES TO :"rol_migraciones";
