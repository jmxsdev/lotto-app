# Diseño — Contadores y límites de venta

**Estado:** opción A implementada en F3b-06c (2026-12-09).
**Objetivo:** definir si el máximo acumulado de ventas se controla por entidad,
por taquilla o por ambos, y si conviene un módulo de kernel para contadores.

## 1. Problema

`max_ventas_totales_bs` es un límite acumulado por juego y moneda. Falta
definir dónde vive el contador:

- **Entidad + juego + moneda:** el máximo es el total de la entidad, sumando
  todas sus taquillas.
- **Taquilla + juego + moneda:** cada taquilla tiene su propio acumulado; el
  máximo efectivo es el del ancestro más cercano.
- **Ambos:** la entidad tiene un total y cada taquilla un sub-límite.

El contador no se reinicia: es acumulado de por vida.

## 2. Opciones con ejemplo

Supuesto: banca B1 con dos taquillas T1 y T2, juego X, moneda BS, máximo 100.

### A. Por entidad (agregado de taquillas)

```text
B1 total = 100
T1 vende 60 → B1 acumulado 60
T2 vende 40 → B1 acumulado 100
T1 intenta 1 más → rechazado (B1 llegó a 100)
```

- **Ventaja:** “máximo de ventas totales” significa el total real de la banca.
- **Coste:** contador por entidad/juego/moneda; concurrencia y agregación.

### B. Por taquilla

```text
B1 máximo = 100 (se hereda a cada taquilla)
T1 puede vender 100
T2 puede vender 100
Total de la banca: hasta 200
```

- **Ventaja:** simple; el contador es local a la taquilla.
- **Coste:** el máximo de la banca no es un total; se multiplica por la
  cantidad de taquillas.

### C. Ambos (total + sub-límites)

```text
B1 total = 100
T1 sub-límite = 60
T2 sub-límite = 60
T1 vende 60
T2 puede vender hasta 40 (por el total de B1, aunque su sub-límite sea 60)
```

- **Ventaja:** controla el total de la entidad y el peso de cada taquilla.
- **Coste:** dos contadores y una validación transaccional.

**Decisión:** opción A. El máximo es el total de la entidad, sumando sus
taquillas. Cada venta incrementa el contador de la entidad (y de los ancestros
que tengan límite) y se rechaza si supera el límite efectivo de cualquiera de
ellos. B y C quedan descartadas por ahora; C podría retomarse si se necesitan
sub-límites por taquilla.

## 3. Módulo de kernel propuesto

Si se elige A o C, conviene un módulo puro:

```text
Lotto\Kernel\Limites\Domain
  - LimiteVentas      (scope, juego, moneda, max, período acumulado)
  - ContadorVentas    (scope, juego, moneda, acumulado)
  - EvaluadorVenta    (¿puede vender? ¿cuánto queda?)
  - ResultadoLimite   (permitido/denegado, restante, motivo)
```

El kernel no conoce DB ni Eloquent. La app/`kernel-laravel` implementa el
contador atómico (transacción + `increment` condicional) y la auditoría.

Ventaja: el otro sistema puede reutilizar el evaluador y el contador con su
propio adaptador.

## 4. `participacion`

**Aclaración:** `juego_limites.participacion` es un decimal 0-100 por juego,
sin lector de negocio (dato muerto). **No es** la participación de ganancias
del árbol (D-13). Esta sección solo documenta el campo legacy; la participación
real vive en [`diseno-participaciones.md`](diseno-participaciones.md). Opciones
para el campo legacy:

1. **Techo simple:** hijo ≤ padre. Ejemplo: banca 20 → grupo 15 → taquilla 10.
2. **Rango:** el padre define mínimo y máximo; el hijo se mueve dentro. Requiere
   dos valores o una regla de rango.
3. **Diferir la restricción:** aceptar el campo 0-100 ahora y definir la
   herencia cuando se construya comisiones.

**Recomendación:** opción 3 hasta que comisiones defina la semántica; si se
necesita una regla ya, opción 1 (techo simple) es la más barata.

## 5. Preguntas abiertas (resueltas en F3b-06c / R4)

1. Contador: **A** — por entidad + juego + moneda; R4 lo extiende a los seis niveles de la cadena.
2. `participacion`: **retirada** de `juego_limites`; vive en el módulo `participaciones` (D-13).
3. Sin caché: el contador se lee y actualiza en la misma transacción de la venta.
4. Concurrencia: venta rechazada si no cabe; creación atómica del contador (`INSERT ... ON DUPLICATE KEY UPDATE` + `lockForUpdate`); R4 serializa por lock de banca y detecta movimientos concurrentes.
5. Sin evento de auditoría por venta: la evidencia son las apuestas y los eventos de negocio existentes. R4 agrega `php artisan contadores:recontar` (idempotente) para reconstruir contadores desde apuestas no anuladas.

---

## Corrección 2026-12-09 — el máximo es por juego

El contador acumulado se valida contra `juego_limites.limite_maximo` para el
juego y la moneda, no contra un `max_ventas_totales` de entidad. La acción
masiva “aplicar a todos los juegos” escribe una fila por juego; el contador
sigue leyendo el límite del juego correspondiente.
