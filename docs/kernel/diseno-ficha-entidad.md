# Diseño — Ficha de contacto y fiscal de entidades

**Estado:** D-11 tomada (2026-12-07); implementada (F3b-04/04b/08) y reforzada en la remediación F3b (2026-12-15): longitudes, caracteres de control y requeridos por tipo en `ValidadorFicha`, input anidado inválido → 422 y auditoría de perfil solo de campos cambiados con PII redactada.
**Fecha:** 2026-12-07.
**Decisión relacionada:** `decisiones-pendientes.md` D-11.
**Objetivo:** módulo de kernel reutilizable para la ficha de contacto y fiscal
de cualquier entidad, también para el otro sistema.

## 1. Estado actual

| Entidad | Contacto/fiscal | Configuración |
|---|---|---|
| `super_masters` | No tiene | No tiene |
| `masters` | No tiene | No tiene |
| `bancas` | `rif`, email, teléfono, dirección, estado, municipio | `config`, monedas, vigencia, tiempo |
| `grupos` | `rif`, email, teléfono, dirección, estado, municipio | monedas, vigencia, tiempo |
| `agencias` | `rif`, email, teléfono, dirección, estado, municipio | No tiene |
| `taquillas` | `rif`, email, teléfono, dirección, estado, municipio | vigencia, tiempo |

Problemas:

- Los campos están repetidos en varias tablas.
- `masters` y `super_masters` no tienen ficha de contacto/fiscal.
- La validación está duplicada en `BancaController`, `GrupoController`,
  `AgenciaController` y probablemente `TaquillaController`.
- No hay un módulo de kernel que el otro sistema pueda reutilizar.
- `banca.config` es un JSON libre sin semántica; no es ficha fiscal.

La ficha de contacto/fiscal **no se hereda**: cada entidad tiene la suya. La
configuración (monedas, límites, vigencias, tiempos) sí se hereda (D-04). Son
dos conceptos separados.

## 2. Módulo propuesto en el kernel

Namespace: `Lotto\Kernel\Entidades\Domain`.

### 2.1 Value objects

```text
FichaContacto
  - email: ?string
  - telefono: ?string
  - direccion: ?string
  - estado: ?string
  - municipio: ?string

FichaFiscal
  - rif: ?string
  - razonSocial: ?string
  - direccionFiscal: ?string
  - pais: ?string
  - regimenFiscal: ?string   // opcional; sin catálogo de valores en F3b

PerfilEntidad
  - nombre: string
  - codigo: string
  - contacto: FichaContacto
  - fiscal: FichaFiscal
```

`PerfilEntidad` no incluye configuración heredada; esa vive en el módulo de
configuración (D-04). Si el producto quiere una vista única, se compone en la
app.

**D-11 no incluye límites.** Los límites por juego (mínimo, máximo,
participación, BS/USD) son parte de D-04.

### 2.2 Validación pura

`ValidadorFicha`:

- email válido;
- teléfono con formato permitido;
- RIF con formato configurable (por defecto Venezuela: `V/E/J/G` + dígitos);
- campos fiscales requeridos según el tipo de entidad;
- longitud y caracteres permitidos.

Las reglas de país/negocio se inyectan como configuración del validador; el
kernel no conoce Laravel ni la base de datos.

### 2.3 Persistencia

Opciones:

1. **Tabla genérica `perfiles_entidad`**:
   ```text
   id
   entidad_tipo
   entidad_id
   contacto (JSON)
   fiscal (JSON)
   created_by / updated_by
   timestamps
   unique(entidad_tipo, entidad_id)
   ```
   Ventaja: una sola tabla para los seis niveles y para el otro sistema.
   Coste: migrar los campos actuales de banca/grupo/agencia/taquilla.

2. **Columnas por entidad**: agregar los campos faltantes a `masters` y
   `super_masters`, y mantener los existentes. Menos migración, pero repite
   columnas y validación.

**Recomendación:** tabla genérica + adaptador Eloquent en
`lotto/kernel-laravel`; las columnas actuales se migran o se mantienen como
caché materializada durante la transición.

### 2.4 API

```text
GET /api/v1/entidades/{tipo}/{id}/perfil
PUT /api/v1/entidades/{tipo}/{id}/perfil
```

- `GET` devuelve contacto, fiscal y metadatos de auditoría.
- `PUT` valida con `ValidadorFicha` y audita antes/después.
- Los endpoints actuales de banca/grupo/agencia/taquilla pueden adaptarse o
  mantener compatibilidad mientras se migra.
- Autorización: `PoliticaAlcance` + D-01 (árbol actual). Un ancestro puede
  editar la ficha de un descendiente; un hijo no edita al padre.

### 2.5 Reutilización por el otro sistema

El módulo debe ser PHP puro:

- sin `Illuminate\*`, sin Eloquent, sin `abort`;
- value objects inmutables;
- validador con reglas inyectables;
- el otro sistema aporta su adaptador de persistencia y sus reglas fiscales.

## 3. Preguntas abiertas

1. **Entidades con ficha:** ¿solo banca/grupo/agencia/taquilla, o también
   master/super_master?
2. **Validación:** ¿RIF venezolano únicamente o multi-país? ¿El otro sistema
   tiene otra regla?
3. **Persistencia:** ¿tabla genérica `perfiles_entidad` o columnas por entidad?
4. **API/UI:** ¿se expone un endpoint genérico o se mantienen los actuales?
5. **Datos existentes:** ¿se migran las columnas actuales o se dejan como
   compatibilidad?
6. **Valores de `regimenFiscal`:** el campo existe como opcional; los valores
   se definen cuando el otro sistema los confirme.

**Campos ya definidos:** email, teléfono, dirección, estado, municipio, RIF,
razón social, dirección fiscal, país y régimen opcional. Si se necesitan más,
se agregan al kernel.

## 4. Primer slice sugerido

1. `FichaContacto`, `FichaFiscal`, `PerfilEntidad` y `ValidadorFicha` en el
   kernel, con tests puros.
2. Definir el contrato fiscal mínimo con el otro sistema.
3. Adaptador Eloquent + tabla/columnas.
4. Endpoints y auditoría.
5. Migración de los datos actuales.

Sin tocar código todavía: primero hay que cerrar el contrato fiscal (D-11).
