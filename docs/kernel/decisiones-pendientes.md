# Decisiones pendientes — implementación y deudas

**Actualizado:** 2026-12-12.
**Estado:** todas las decisiones de negocio de Fase 3 están tomadas en
[`decisiones-tomadas.md`](decisiones-tomadas.md). Este archivo solo lista lo que
queda implementar, diferir o verificar.

## Corte de fases

| Fase | Trabajo |
|---|---|
| **F3 — cierre** | Parche de auditoría local + suite completa + push/PR/merge |
| **F3b — propuesto** | D-02, D-03, D-04, D-05, D-06, D-07, D-11, D-12, D-13 |
| **F4** | F2-01, F2-a, F2-b |
| **F4b** | Adaptadores Laravel del kernel (`kernel-laravel`): persistencia, auth, auditoría, dispositivo — ver [`phase-4b.md`](phase-4b.md). No incluye provisioning (F5d/5e) |
| **F5** | Invariantes pendientes 5a–5e: rol inmutable, operador único activo, aislamiento de super_master, provisioning por CLI, system_admin — ver [`phase-5.md`](phase-5.md) |
| **F6** | Cierre técnico: retiro de proyecciones legacy, roles de BD, extracción del cierre de caja al kernel (compartido) y migración a PostgreSQL (compartido) — ver [`phase-6.md`](phase-6.md) |
| **Proceso** | D-08 gate local; D-09 suite (parte del cierre F3) |

D-02/D-03/D-06 se proponen para F3b. Si se consideran parte de F3, son
bloqueantes de cierre y deben implementarse antes de la suite final.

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

Preguntas abiertas: atribución de premios al período del sorteo vs fecha de
pago, precedencia global vs por juego y reemplazo de los reportes/cierre de
comisiones.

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
- **D-07:** el comando y el seeder deben producir la misma matriz de 34
  permisos de catálogo (28 en la matriz de banca) y limpiar la caché de Spatie.

## Preguntas abiertas

1. **D-08:** confirmado: la suite completa va después del parche de F3 y antes de **F3b**.
2. **F2-a:** definir la marca de “desactivado por ancestro” vs “desactivado por
   decisión propia” para que la reactivación no reviva hijos que ya estaban
   inactivos.
3. **D-12:** resuelto: la clave no se hereda; pertenece a la entidad que la usa,
   la define un superior y la validación solo consulta su fila.
4. **D-13:** historial por período, participación de una entidad desactivada y
   movimiento a otro padre quedan como evolución. El campo legacy
   `juego_limites.participacion` ya fue retirado.
5. **D-04:** el contador A está implementado y el campo legacy
   `juego_limites.participacion` fue retirado.
