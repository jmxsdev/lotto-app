# Diseño — Participación de ganancias

**Estado:** en diseño (D-13). No implementado.
**Objetivo:** módulo de kernel para asignar y distribuir la participación de
ganancias en el árbol, sin depender de cómo cada sistema calcula las ganancias.

## 1. Concepto

La participación es la **riqueza que un padre asigna a sus hijos** sobre las
ganancias. El nodo raíz es el `super_master`, que nace con el **100%** de la
participación. Cada padre puede asignar parte de su porcentaje a sus hijos
directos; lo que no asigna queda como **retenido** por el padre.

Reglas:

- **Suma cero:** un padre no puede asignar a sus hijos más de lo que tiene.
- Si asigna todo, su retenido queda en 0.
- Un hijo puede asignar a su vez parte de lo que recibió a sus hijos.
- La suma de todos los retenidos y asignaciones hoja es siempre 100%.
- No se asignan porcentajes negativos.
- Un padre solo asigna a sus **hijos directos**; no salta niveles.
- El porcentaje es una propiedad del hijo, validada contra el padre actual.
- No se guarda un `parent_id` de configuración: la relación se resuelve por el
  árbol actual. Si un hijo se mueve de padre, su porcentaje se revalida contra
  el nuevo padre.

## 2. Ejemplo

```text
super_master: 100% (10,000 bps)
  asigna 10% a master M1; retiene 90%
  asigna 20% a master M2; retiene 70%

M1 (10%):
  asigna 5% a banca B1
  asigna 3% a banca B2
  retiene 2%

B1 (5%):
  asigna 2% a grupo G1
  retiene 3%

Distribución final:
  super_master 70%
  M2           20%
  M1            2%
  B2            3%
  B1            3%
  G1            2%
  Total       100%
```

Si la ganancia del período es 1,000,000 Bs:

```text
super_master: 700,000
M2:           200,000
M1:            20,000
B2:            30,000
B1:            30,000
G1:            20,000
```

### Validaciones

- M1 intenta asignar 11% → inválido (solo tiene 10%).
- M1 asigna 6% a B1 y 5% a B2 → inválido (suma 11% > 10%).
- B1 intenta asignar 6% a G1 → inválido (solo tiene 5%).
- Si M1 baja su asignación a B1 de 5% a 4%, B1 debe ajustar a G1 si su
  asignación queda por encima de su nuevo total.

## 3. Independencia del cálculo de ganancias

El módulo **no calcula ganancias**. Solo maneja:

- porcentajes en **basis points** (1% = 100 bps; 100% = 10,000 bps);
- el árbol de asignaciones;
- la validación de suma cero;
- la distribución de un monto que recibe como input.

Dos formas de uso:

1. **Solo porcentajes:** el módulo devuelve el porcentaje efectivo de cada
   entidad; cada sistema lo aplica a su propio cálculo de ganancias.
2. **Distribución:** el sistema calcula la ganancia (como quiera) y la pasa al
   módulo; el módulo devuelve el monto por entidad.

```php
interface CalculadoraGanancias
{
    public function ganancias(Periodo $periodo): Monto;
}
```

Cada sistema implementa su `CalculadoraGanancias`; el árbol de participación es
el mismo. El kernel no conoce ingresos, costos ni reglas de negocio de ganancia.

## 4. Modelo de kernel propuesto

```text
Lotto\Kernel\Participaciones\Domain
  - Porcentaje        (basis points, 0..10000)
  - Participacion     (entidad, porcentaje, vigencia)
  - ArbolParticipacion (relación actual padre-hijo)
  - PoliticaParticipacion (asignar, validar suma cero, disponible)
  - DistribuidorGanancias (monto + árbol → montos por entidad)
  - ReglaRedondeo     (residuo por centavos)
```

Invariantes puras:

- raíz = 100%;
- `suma(hijos) ≤ asignado(padre)`;
- `retenido = asignado - suma(hijos)`;
- no negativo;
- el porcentaje de un hijo no puede superar el disponible del padre;
- el movimiento de un hijo revalida contra el nuevo padre.

## 5. Persistencia y árbol

Tabla propuesta `participaciones`:

```text
id
entidad_tipo / entidad_id     (hijo)
porcentaje_bps
vigente_desde / vigente_hasta (opcional, para historial)
created_by / updated_by
timestamps
unique(entidad_tipo, entidad_id, vigente_desde)
```

- El padre no se guarda como `parent_id` de configuración: se deriva del árbol
  actual de la entidad.
- Para auditoría histórica se puede guardar `asignado_por` (usuario) y el
  período de vigencia.
- Al distribuir ganancias de un período, se usa el porcentaje vigente en ese
  período; si no hay historial, se usa el actual.

## 6. Autorización

- El padre asigna a sus hijos directos.
- El hijo no puede asignarse a sí mismo ni al padre.
- Un ancestro puede ver el árbol completo de su subárbol.
- Cambios auditados con actor, entidad, porcentaje anterior/nuevo y motivo.
- Si un padre reduce su asignación y deja inválidos a sus descendientes, se
  aplica la misma política B de D-04 (advertencia, cascada y auditoría) o se
  rechaza el cambio.

## 7. Casos especiales

- **Entidad desactivada:** ¿su participación vuelve al padre, queda suspendida
  o se conserva para cuando se reactive? A definir.
- **Reactivación:** si la participación volvió al padre, al reactivar hay que
  reasignarla; si se conservó, se restaura.
- **Movimiento de entidad:** el porcentaje debe caber en el disponible del nuevo
  padre; si no, se rechaza o se ajusta con advertencia.
- **Redondeo:** con montos que no dividen exacto, usar centavos + largest
  remainder; el residuo puede ir al root o al ancestro. A definir.
- **Dos sistemas:** comparten el árbol de participación, pero cada uno calcula
  sus ganancias y llama al distribuidor con su monto.

## 8. Preguntas abiertas

1. ¿La participación se guarda con historial por período o solo el valor
   actual?
2. ¿Qué pasa con la participación de una entidad desactivada: vuelve al padre,
   se suspende o se conserva?
3. ¿Al mover una entidad, se rechaza el movimiento si no cabe en el nuevo padre,
   o se ajusta con advertencia?
4. Regla de redondeo del residuo: root, ancestro o largest remainder.
5. ¿El hijo puede asignar a sus hijos aunque él no tenga participación (0%)?
   La respuesta natural es no.
6. ¿La participación se puede cambiar en cualquier momento o solo antes de un
   período de ganancias?
7. ¿El campo `juego_limites.participacion` (0-100, dato muerto) se retira o se
   deja como legacy? No es el mismo concepto que esta participación.
