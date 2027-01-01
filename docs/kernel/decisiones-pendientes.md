# Decisiones pendientes — implementación y deudas

**Actualizado:** 2026-12-15 (remediación de auditoría F3b).
**Estado:** todas las decisiones de negocio de Fase 3 están tomadas en
[`decisiones-tomadas.md`](decisiones-tomadas.md). Este archivo solo lista lo que
queda implementar, diferir o verificar.

## Corte de fases

| Fase | Trabajo |
|---|---|
| **F3 — cierre** | Parche de auditoría local + suite completa + push/PR/merge |
| **F3b — implementado (remediación 2026-12-15)** | D-02, D-03, D-04, D-05, D-06, D-07, D-11, D-12, D-13 |
| **F4** | F2-01, F2-a, F2-b |
| **F4b** | Adaptadores Laravel del kernel (`kernel-laravel`): persistencia, auth, auditoría, dispositivo — ver [`phase-4b.md`](phase-4b.md). No incluye provisioning (F5d/5e) |
| **F5** | Invariantes pendientes 5a–5e: rol inmutable, operador único activo, aislamiento de super_master, provisioning por CLI, system_admin — ver [`phase-5.md`](phase-5.md) |
| **F6** | Cierre técnico: retiro de proyecciones legacy, roles de BD, extracción del cierre de caja al kernel (compartido) y migración a PostgreSQL (compartido) — ver [`phase-6.md`](phase-6.md) |
| **Proceso** | D-08 gate local; D-09 suite (parte del cierre F3) |

D-02/D-03/D-06 quedaron implementadas en F3b y auditadas; la remediación del
2026-12-15 cerró los bypasses residuales de D-02 (límites y bancas).

## Implementación de decisiones tomadas

| ID | Qué falta |
|---|---|
| D-02 | Implementado en F3b-01 (#132). |
| D-03 | Implementado en F3b-02 (#133). |
| D-04 | Implementado en F3b-05/06 (#129/#130); panel en F3b-08. |
| D-05 | Implementado en F3b-08/11: panel “Mi entidad” y pestaña de participación. |
| D-06 | Implementado en F3b-03 (#134). |
| D-07 | Implementado en F3b-07 (#128). |
| D-11 | Implementado en F3b-04/04b (#127/#131); panel en F3b-08. |
| F2-01 | Migración a `bancas.master_id NOT NULL`, backfill/reseed y eliminación del flujo “sin master” |
| D-12 | Reajustado 2026-12-12: la taquilla no tiene clave; el cierre usa la del ancestro más cercano; gestión self-only; auditoría con dueño; migración de claves de taquilla a ancestros. |
| D-13 | Implementado en F3b-10a/10b/10c/11: kernel, consulta, distribución y panel; comisiones retiradas. |

## Implementadas en F3b

### D-13 — Participación de ganancias

Módulo de kernel para asignar porcentajes de ganancias en el árbol:

- super_master = 100%;
- cada padre asigna a sus hijos directos, suma cero;
- lo no asignado queda retenido;
- el cálculo de ganancias queda fuera: cada sistema pasa un monto.

**Modelo 2026-12-09:** la participación es el único mecanismo de reparto. Se
retira el modelo de tasas/comisiones (`porcentaje_pago`, `ComisionService`,
`ComisionDefault`, `/comisiones`). La participación puede ser global
(`juego_id = null`) o por juego; el monto es la ganancia del juego o del total
del sistema, calculada fuera del módulo.
**Gasto:** premios pagados (loterías y, hasta ahora, apuestas deportivas).
**Atribución (A):** el premio se atribuye al período del sorteo/apuesta, no a
la fecha de pago; un premio de enero pagado en febrero actualiza enero.
**Consulta:** la distribución es una consulta que se recalcula; no se persiste
un asiento. Si se pagan nuevos premios de un período, la próxima consulta
refleja la ganancia actualizada.
**Asumido:** la fila por juego reemplaza a la global; el total del sistema usa
el árbol global. La asignación de porcentajes por API/panel se implementó en
F3b-10b/F3b-11 (consulta recalculada, sin asientos persistidos).

Diseño: [`diseno-participaciones.md`](diseno-participaciones.md).

Resueltas e implementadas: atribución del premio al período del sorteo,
precedencia de la fila por juego sobre la global y retiro de reportes/cierre
de comisiones. La remediación 2026-12-15 agregó: consulta escalada por
`asignado/10000` en raíces no-super, rechazo de asignación a hijo inactivo
(422), `maximo_permitido_bps`/`hijos_afectados` en el 422, historial con
actor/motivo y revalidación de participación en el movimiento de entidad
(422 si no cabe; re-parenta y audita si cabe).

## Diferido a F4

### F2-b — `POST /users` con `role=master`

Mientras F4 no implemente la creación de entidad + operador:

- la API debe rechazar `role=master` con 403 (Ajuste 6; fail-closed);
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

Estado: **verde**. Suite completa F3b **1924/1924, 12,356 assertions**;
kernel **121/121**; panel build verde. La corrida incluye los fixes de las
pasadas de auditoría y el reajuste R7 de clave por ancestro.

## Deudas F2/F4

- **Migración `master_id` NOT NULL:** cerrada en código con la migración
  `2026_12_17_000001_make_bancas_master_id_not_nullable`. Aborta si quedan
  bancas sin master: en pre-producción se reseedea con
  `php artisan migrate:fresh --seed`; en una base con datos hay que crear las
  entidades `masters` y remapear `bancas.master_id` antes de migrar. Follow-up
  de UI: el botón "desvincular" del panel de masters ahora recibe 422 y hay que
  retirarlo o cambiarlo por un movimiento de banca.
- **F2-a (desactivación):** la poda y la reactivación general están decididas.
  Falta la marca de “desactivado por ancestro” vs “desactivado por decisión
  propia” para no revivir hijos que ya estaban inactivos.
- **D-08:** el gate es local (parche de Fase 3 + suite completa antes de F4). El
  trigger de CI por PR queda diferido; si se retoma, MySQL y grants de bases
  paralelas deben configurarse en el workflow.
- **D-07 (resuelto):** el comando y el seeder producen la misma matriz
  (34 de catálogo; master 34, banca 28, grupo 24, agencia 21, taquilla 14) y
  limpian la caché de Spatie; `manage_clave_cierre` retirado de taquilla y
  permisos de comisiones retirados.

## Preguntas abiertas

1. **D-08:** confirmado: la suite completa va después del parche de F3 y antes de **F3b**.
2. **F2-a:** definir la marca de “desactivado por ancestro” vs “desactivado por
   decisión propia” para que la reactivación no reviva hijos que ya estaban
   inactivos.
3. **D-12 (resuelto, R7):** la taquilla no tiene clave propia; el cierre valida
   contra la clave activa del ancestro más cercano
   (agencia → grupo → banca → master → super_master). Cada entidad gestiona solo
   su propia clave y la taquilla no gestiona ninguna.
4. **D-13 (resuelto e implementado):** el historial persiste actor, motivo y
   porcentaje anterior; asignar a una entidad inactiva se rechaza (422); el
   movimiento de entidad revalida la participación contra el disponible del
   nuevo padre (422 con `maximo_permitido_bps`), re-parenta la fila y audita;
   la consulta de una raíz no-super escala por su `asignado`. El campo legacy
   `juego_limites.participacion` ya fue retirado.
5. **D-04 (resuelto):** el contador A está implementado y el runtime resuelve
   la cadena completa de configuración (super→master→banca→grupo→agencia→taquilla);
   `null` borra el override (hereda) y existe `DELETE` de configuración por
   clave; `max_ventas_totales` se retiró del catálogo kernel (A13). El campo
   legacy `juego_limites.participacion` fue retirado.
