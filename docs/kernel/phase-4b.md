# Fase 4b — Adaptadores Laravel del kernel (`kernel-laravel`)

**Estado:** propuesto/agregado (sin ejecutar). **No bloquea ni pertenece a Fase 5.**

## Por qué existe esta fase

El paquete `lotto/kernel` (dominio puro) ya implementa identidad, jerarquía,
autorización, configuración, clave operativa y participaciones. Su contraparte
`lotto/kernel-laravel` (adaptadores Eloquent, Spatie, Sanctum, auditoría,
dispositivo) quedó como esqueleto: solo el `KernelLaravelServiceProvider` y
directorios vacíos. Las menciones existentes ("en Fase 4/6 se mueven a
`kernel-laravel`" los adaptadores `ResolverActor`/`ResolverNodo`) no asignaban
este trabajo a ninguna fase ejecutable. Esta fase lo recoge, sin invadir F5.

## Alcance

| Unidad | Trabajo | Evidencia |
|---|---|---|
| 4b-1 Persistencia | Repositorios Eloquent para los puertos del kernel; mover `ResolverActor` y `ResolverNodo` desde la app a `kernel-laravel` conservando el comportamiento actual | Tests de adaptador + suite de la app verde |
| 4b-2 Auth | Adaptador de permisos Spatie (matriz del kernel → permisos/roles) y de token Sanctum para el actor | Tests de matriz y de actor por token |
| 4b-3 Auditoría | Recorder + consulta append-only con cadena de hash sobre el esquema de eventos existente | Tests de integridad de cadena y de fail-closed |
| 4b-4 Dispositivo | `VerifyMac` y política de dispositivo de lotería como puerto/adaptador | Tests de la política de lotería |

Regla de frontera (vigente): `lotto/kernel` no importa `Illuminate\` ni `App\`;
`lotto/kernel-laravel` depende de `lotto/kernel` + Laravel. Un test de
arquitectura verifica la frontera.

## Fuera de alcance (sigue siendo Fase 5)

- **F5d — Provisioning de super_master por CLI**: el comando de consola que crea
  super_masters (hoy `Console/` en el árbol destino del paquete).
- **F5e/6 — `system_admin`**: tabla `system_admins`, provisioning solo por CLI
  (`php artisan system-admin:provision`), auditoría append-only de sus acciones,
  no borrable por roles de negocio, y roles de BD (`readonly_analytics`).
  Invariantes I14–I17 y B7 de `docs/kernel/auditoria-invariantes.md`.
- UI del panel y reglas de negocio (juegos, apuestas, pagos): no se reutilizan
  en el kernel; viven en cada consumidor.

## Gates de cierre

- Suite del kernel puro verde; tests de adaptadores verdes contra la DB de test.
- `migrate:fresh --seed` pasa (migraciones del paquete vía tag `kernel-migrations`).
- Suite de la app verde tras mover los adaptadores (sin cambios de comportamiento).
- Pint pass. Sin códigos de fase en nombres/comentarios del código creado.
