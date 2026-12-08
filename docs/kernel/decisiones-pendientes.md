# Decisiones pendientes — implementación y deudas

**Actualizado:** 2026-12-08.
**Estado:** todas las decisiones de negocio de Fase 3 están tomadas en
[`decisiones-tomadas.md`](decisiones-tomadas.md). Este archivo solo lista lo que
queda implementar, diferir o verificar.

## Implementación de decisiones tomadas

| ID | Qué falta |
|---|---|
| D-02 | Quitar el bypass global del super_master en `UserPolicy` y listados; tests de dos árboles |
| D-03 | Acotar tickets al árbol y negar `sinRol`; adaptar `TicketController::show` |
| D-04 | Módulo de configuración heredada: catálogo, tabla, resolver, validador, límites por juego/moneda, cascada B, sin `parent_id` |
| D-05 | Panel “Mi entidad” con ficha (D-11) y configuración (D-04) |
| D-06 | Auditoría por nivel: filtros por banca/grupo/agencia/taquilla |
| D-07 | Comando `permissions:sync` + seeder como fuente de verdad |
| D-11 | Módulo de ficha de contacto/fiscal en el kernel |
| F2-01 | Migración a `bancas.master_id NOT NULL`, backfill/reseed y eliminación del flujo “sin master” |
| D-12 | Diseño de detalle de la clave operativa heredada (ver abajo) |

## Diferido a F4

### F2-b — `POST /users` con `role=master`

Mientras F4 no implemente la creación de entidad + operador:

- la API debe rechazar `role=master` con 422;
- no debe quedar ningún usuario master huérfano;
- el panel “Nuevo Master” sigue deshabilitado.

En F4 se implementa en una transacción:

1. crear la entidad `masters` bajo el super_master;
2. crear el `operadores`;
3. crear/actualizar el usuario;
4. auditar.

## Operativo

### D-09 — Suite completa

Comando:

```bash
cd /home/gzuz/Documentos/lotto-app-worktrees/kernel-identidad/backend
composer test:parallel && vendor/bin/phpunit --configuration=packages/kernel/phpunit.xml
```

Estado: última corrida completa **1924/1930**; los 6 fallos eran fixtures de
H10 y ya se corrigieron (39/39 en los tres archivos afectados). Falta la corrida
completa final después del parche de Fase 3 y antes de F4.

## Deudas F2/F4

- **Migración `master_id` NOT NULL:** la migración histórica es fresh-only;
  para una base con datos hay que backfillear entidades/operadores y remapear
  `bancas.master_id`. En pre-producción se puede reseedear.
- **F2-a (desactivación):** definir el comportamiento de las bancas de un master
  desactivado: reasignar operador o desactivar las bancas. No cascada silenciosa.
- **D-08:** el gate es local (parche de Fase 3 + suite completa antes de F4). El
  trigger de CI por PR queda diferido; si se retoma, MySQL y grants de bases
  paralelas deben configurarse en el workflow.
- **D-07:** el comando y el seeder deben producir la misma matriz de 26 permisos
  para banca y limpiar la caché de Spatie.

## Preguntas abiertas

1. **D-08:** confirmar que “antes de empezar fase 3” significa antes de **F4**.
2. **D-12:** “hacia arriba” — ¿el padre puede validar con la clave del hijo, o
   solo se hereda hacia abajo? La herencia natural es hacia abajo; lo otro
   requiere una regla explícita.
3. **F2-a:** definir la marca de “desactivado por ancestro” vs “desactivado por
   decisión propia” para que la reactivación no reviva hijos que ya estaban
   inactivos. La poda y la reactivación general ya están decididas.
4. **D-04:** el contador acumulado de ventas, ¿se lleva por entidad y juego
   (sumando taquillas), por taquilla y juego, o ambos? ¿La `participacion` del
   hijo es techo, rango o se difiere a comisiones? Ver
   `diseno-contadores-ventas.md`.
5. **D-12:** alcance por nivel, intentos/lockout y exigencia; la herencia ya está
   decidida padre → hijo.
