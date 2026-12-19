-- Privilegios de `audit_events` (PostgreSQL 16).
--
-- El append-only de auditoría se sostiene en tres capas: el modelo, los
-- triggers de la base y estos privilegios. La cuenta de aplicación solo puede
-- leer e insertar: no puede actualizar ni borrar eventos, ni siquiera fijando
-- el bypass de retención (que además exige ser la cuenta de retención).
--
-- La cuenta de retención borra únicamente dentro de su transacción autorizada
-- (`SET LOCAL audit.retention = 'on'` + rol de retención); el trigger valida
-- ambas cosas.
--
-- Se aplica después de `database_user_grants.sql`, porque revoca lo que ese
-- archivo concede de forma general.
--
-- Variables psql (identificadores): :"rol_app", :"rol_retencion"

REVOKE ALL ON TABLE audit_events FROM PUBLIC;

REVOKE ALL ON TABLE audit_events FROM :"rol_app";

GRANT SELECT, INSERT ON TABLE audit_events TO :"rol_app";

REVOKE ALL ON TABLE audit_events FROM :"rol_retencion";

GRANT SELECT, DELETE ON TABLE audit_events TO :"rol_retencion";

-- La cadena de hashes es de la aplicación: la retención no la toca.
REVOKE ALL ON TABLE audit_chain_state FROM PUBLIC;

REVOKE ALL ON TABLE audit_chain_state FROM :"rol_retencion";
