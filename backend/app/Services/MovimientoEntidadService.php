<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\Taquilla;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;

/**
 * Movimientos de entidad entre árboles (banca → master, grupo → banca,
 * agencia → grupo, taquilla → grupo/agencia) con validación y recuento en
 * una única transacción (specs S7–S11).
 *
 * Orden de la transacción:
 *  1. Lock de mantenimiento ascendente sobre las bancas vieja/nueva (la
 *     venta y la anulación toman un lock compartido de su banca primero).
 *  2. Re-fetch `FOR UPDATE` de la entidad movida: el padre que se valida y
 *     recuenta es el comprometido; dos moves de la misma entidad no comparten
 *     padre obsoleto. Si el árbol cambió, se aborta 422 controlado.
 *  3. Destino válido, sin ciclo y pertenencia local→grupo.
 *  4. Overrides propios de la entidad movida contra la cadena NUEVA.
 *  5. Mutación del padre.
 *  6. Lectura BLOQUEANTE de las apuestas del subárbol (`FOR UPDATE`) y luego
 *     lock de los contadores afectados: mismo orden banca → apuesta →
 *     contador que la anulación, sin deadlocks.
 *  7. Validación de cada `limite_maximo` de los ancestros NUEVOS y recuento
 *     por reemplazo. Cualquier rechazo revierte TODO.
 */
final class MovimientoEntidadService
{
    public function __construct(
        private readonly ParticipacionService $jerarquia,
        private readonly ConfiguracionEntidadService $configuracion,
        private readonly RecontadorContadoresService $recontador,
    ) {}

    public function moverBanca(Banca $banca, ?int $nuevoMasterId): void
    {
        $this->ejecutar('banca', $banca, ['master_id' => $nuevoMasterId], function () use ($banca, $nuevoMasterId): void {
            if ($nuevoMasterId !== null && Master::find($nuevoMasterId) === null) {
                abort(422, 'El master destino no existe.');
            }

            $this->exigirSinCiclo('banca', (int) $banca->getKey(), 'master', $nuevoMasterId);
        });
    }

    public function moverGrupo(Grupo $grupo, int $nuevoBancaId): void
    {
        $this->ejecutar('grupo', $grupo, ['banca_id' => $nuevoBancaId], function () use ($grupo, $nuevoBancaId): void {
            if (Banca::find($nuevoBancaId) === null) {
                abort(422, 'La banca destino no existe.');
            }

            $this->exigirSinCiclo('grupo', (int) $grupo->getKey(), 'banca', $nuevoBancaId);
        });
    }

    public function moverAgencia(Agencia $agencia, int $nuevoGrupoId): void
    {
        $this->ejecutar('agencia', $agencia, ['grupo_id' => $nuevoGrupoId], function () use ($agencia, $nuevoGrupoId): void {
            if (Grupo::find($nuevoGrupoId) === null) {
                abort(422, 'El grupo destino no existe.');
            }

            $this->exigirSinCiclo('agencia', (int) $agencia->getKey(), 'grupo', $nuevoGrupoId);
        });
    }

    /**
     * La taquilla puede cambiar de grupo y/o de agencia. El grupo destino
     * debe contener al local destino (o al local actual si no se envía).
     */
    public function moverTaquilla(Taquilla $taquilla, ?int $nuevoGrupoId, ?int $nuevaAgenciaId): void
    {
        $grupoId = $nuevoGrupoId ?? ($taquilla->grupo_id !== null ? (int) $taquilla->grupo_id : null);

        $cambios = array_filter([
            'grupo_id' => $grupoId,
            'agencia_id' => $nuevaAgenciaId,
        ], static fn (mixed $valor): bool => $valor !== null);

        $this->ejecutar('taquilla', $taquilla, $cambios, function () use ($taquilla, $grupoId, $nuevaAgenciaId): void {
            if ($grupoId === null || Grupo::find($grupoId) === null) {
                abort(422, 'El grupo destino no existe.');
            }

            if ($nuevaAgenciaId !== null) {
                $agencia = Agencia::find($nuevaAgenciaId);

                if ($agencia === null) {
                    abort(422, 'El local destino no existe.');
                }

                if ((int) $agencia->grupo_id !== $grupoId) {
                    abort(422, 'El local no pertenece al grupo indicado.');
                }
            }

            $this->exigirSinCiclo('taquilla', (int) $taquilla->getKey(), 'grupo', $grupoId);
            $this->exigirSinCiclo('taquilla', (int) $taquilla->getKey(), 'agencia', $nuevaAgenciaId);
        });
    }

    /**
     * @param  array<string, mixed>  $cambios
     */
    private function ejecutar(string $tipo, Model $entidad, array $cambios, callable $validarDestino): void
    {
        DB::transaction(function () use ($tipo, $entidad, $cambios, $validarDestino): void {
            // 1) Bancas candidatas (estado del request + destino) en orden
            //    ascendente. Es el PRIMER lock, igual que venta/anulación:
            //    banca → fila de entidad/FK → apuestas → contadores. Evita el
            //    ciclo con el lock compartido que la venta toma sobre la
            //    taquilla al insertar la apuesta.
            $bancasCandidatas = $this->normalizarBancas($this->bancasAfectadas($tipo, $entidad, $cambios));
            $this->bloquearBancas($bancasCandidatas);

            // 2) Re-fetch bloqueante de la entidad movida: el padre que se
            //    valida y se recuenta es SIEMPRE el comprometido, nunca el de
            //    la instancia del request (dos moves concurrentes de la misma
            //    entidad no pueden usar un padre obsoleto).
            $fresca = $entidad->newQuery()
                ->whereKey($entidad->getKey())
                ->lockForUpdate()
                ->first();

            if ($fresca === null) {
                abort(422, 'La entidad a mover no existe.');
            }

            // La instancia del controller pasa a reflejar el estado bloqueado;
            // así el audit posterior ve el cambio real de padre.
            $entidad->setRawAttributes($fresca->getAttributes(), true);
            $entidad->syncChanges();
            $entidad->unsetRelations();

            $cambios = $this->soloCambiosReales($entidad, $cambios);

            if ($cambios === []) {
                return;
            }

            // 3) Bancas definitivas desde el estado bloqueado. Si un move
            //    concurrente cambió el árbol, se aborta controlado (nunca se
            //    toma un lock fuera de orden).
            $bancas = $this->normalizarBancas($this->bancasAfectadas($tipo, $entidad, $cambios));

            if (array_diff($bancas, $bancasCandidatas) !== []) {
                abort(422, 'La entidad cambió de árbol durante el movimiento. Reintente la operación.');
            }

            // Destino válido y árbol consistente (lecturas frescas).
            $validarDestino();

            // Overrides propios contra la cadena NUEVA (sin mutar todavía).
            $this->configuracion->validarTraslado($tipo, $entidad, $cambios);

            $ref = new EntidadRef($tipo, (int) $entidad->getKey());
            $ancestrosViejos = $this->jerarquia->ancestros($ref);

            $entidad->forceFill($cambios);
            $entidad->save();
            $entidad->unsetRelations();

            $ancestrosNuevos = $this->jerarquia->ancestros($ref);
            $nuevos = $this->diferencia($ancestrosNuevos, $ancestrosViejos);
            $afectados = $this->mezclar([$ref], $ancestrosViejos, $ancestrosNuevos);

            // Lectura bloqueante de apuestas ANTES de los contadores: una
            // venta/anulación concurrente en el subárbol (incluidas ramas
            // hermanas de un ancestro compartido) bloquea o queda incluida en
            // el recuento; nunca se pierde ni se cuenta doble.
            $totales = $this->recontador->totales($afectados, true);
            $this->recontador->bloquearContadores($afectados);

            $this->validarLimitesDeVentas($tipo, $entidad, $nuevos, $totales);

            $this->recontador->persistir($afectados, $totales);
        });
    }

    /**
     * @param  array<int, int|null>  $ids
     * @return array<int, int>
     */
    private function normalizarBancas(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (int|string|null $id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0,
        )));

        sort($ids);

        return $ids;
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function bloquearBancas(array $ids): void
    {
        foreach ($ids as $id) {
            DB::table('bancas')->where('id', $id)->lockForUpdate()->first();
        }
    }

    /**
     * Deja solo los campos de padre que realmente cambian respecto del
     * estado bloqueado. Evita un move no-op (dos movimientos concurrentes de
     * la misma entidad al mismo destino) y audita/recuenta de más.
     *
     * @param  array<string, mixed>  $cambios
     * @return array<string, mixed>
     */
    private function soloCambiosReales(Model $entidad, array $cambios): array
    {
        $reales = [];

        foreach ($cambios as $campo => $valor) {
            $actual = $entidad->getAttribute($campo);
            $actual = $actual !== null ? (int) $actual : null;
            $nuevo = $valor !== null ? (int) $valor : null;

            if ($actual !== $nuevo) {
                $reales[$campo] = $valor;
            }
        }

        return $reales;
    }

    /**
     * Bancas raíz vieja y nueva. La venta toma un lock compartido de su
     * banca; el move bloquea ambas en orden ascendente de id.
     *
     * @param  array<string, mixed>  $cambios
     * @return array<int, int|null>
     */
    private function bancasAfectadas(string $tipo, Model $entidad, array $cambios): array
    {
        return [
            $this->bancaActual($entidad),
            $this->bancaDestino($tipo, $entidad, $cambios),
        ];
    }

    private function bancaActual(Model $entidad): ?int
    {
        return match (true) {
            $entidad instanceof Banca => (int) $entidad->getKey(),
            $entidad instanceof Grupo => $entidad->banca_id !== null ? (int) $entidad->banca_id : null,
            $entidad instanceof Agencia => $this->bancaDeGrupo($entidad->grupo_id),
            $entidad instanceof Taquilla => $entidad->agencia_id !== null
                ? $this->bancaDeGrupo(Agencia::find($entidad->agencia_id)?->grupo_id)
                : $this->bancaDeGrupo($entidad->grupo_id),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $cambios
     */
    private function bancaDestino(string $tipo, Model $entidad, array $cambios): ?int
    {
        return match ($tipo) {
            'banca' => (int) $entidad->getKey(),
            'grupo' => isset($cambios['banca_id']) ? (int) $cambios['banca_id'] : null,
            'agencia' => $this->bancaDeGrupo($cambios['grupo_id'] ?? null),
            'taquilla' => $this->bancaDestinoTaquilla($entidad, $cambios),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $cambios
     */
    private function bancaDestinoTaquilla(Model $entidad, array $cambios): ?int
    {
        /** @var Taquilla $taquilla */
        $taquilla = $entidad;

        $agenciaId = array_key_exists('agencia_id', $cambios)
            ? $cambios['agencia_id']
            : $taquilla->agencia_id;

        if ($agenciaId !== null) {
            return $this->bancaDeGrupo(Agencia::find($agenciaId)?->grupo_id);
        }

        $grupoId = array_key_exists('grupo_id', $cambios)
            ? $cambios['grupo_id']
            : $taquilla->grupo_id;

        return $this->bancaDeGrupo($grupoId);
    }

    private function bancaDeGrupo(mixed $grupoId): ?int
    {
        if ($grupoId === null) {
            return null;
        }

        $bancaId = Grupo::find((int) $grupoId)?->banca_id;

        return $bancaId !== null ? (int) $bancaId : null;
    }

    private function exigirSinCiclo(string $tipo, int $id, string $tipoDestino, ?int $destinoId): void
    {
        if ($destinoId === null) {
            return;
        }

        if ($tipo === $tipoDestino && $id === $destinoId) {
            abort(422, 'Una entidad no puede ser su propio padre.');
        }

        foreach ($this->jerarquia->descendientes(new EntidadRef($tipo, $id)) as $descendiente) {
            if ($descendiente->tipo === $tipoDestino && $descendiente->id === $destinoId) {
                abort(422, 'El destino no puede ser descendiente de la entidad movida.');
            }
        }
    }

    /**
     * @param  EntidadRef[]  $nuevos
     * @param  array<string, int>  $totales
     */
    private function validarLimitesDeVentas(string $tipo, Model $entidad, array $nuevos, array $totales): void
    {
        foreach ($nuevos as $ancestro) {
            $limites = JuegoLimite::query()
                ->where('entidad_tipo', $ancestro->tipo)
                ->where('entidad_id', $ancestro->id)
                ->whereNotNull('limite_maximo')
                ->with('juego')
                ->get();

            foreach ($limites as $limite) {
                $clave = $ancestro->tipo.'|'.$ancestro->id.'|'.$limite->juego_id.'|'.$limite->moneda;
                $acumulado = $totales[$clave] ?? 0;
                $maximo = (int) round((float) $limite->limite_maximo * 100);

                if ($acumulado > $maximo) {
                    $this->rechazarPorLimite($tipo, $entidad, $ancestro, $limite, $acumulado, $maximo);
                }
            }
        }
    }

    private function rechazarPorLimite(
        string $tipo,
        Model $entidad,
        EntidadRef $ancestro,
        JuegoLimite $limite,
        int $acumuladoCentavos,
        int $maximoCentavos,
    ): void {
        $modeloAncestro = $this->jerarquia->entidad($ancestro);

        $nombre = (string) ($entidad->getAttribute('name')
            ?? $entidad->getAttribute('code')
            ?? $entidad->getKey());
        $nombreAncestro = (string) ($modeloAncestro?->getAttribute('name')
            ?? $modeloAncestro?->getAttribute('code')
            ?? $ancestro->id);
        $juego = (string) ($limite->juego?->name ?? ('juego '.$limite->juego_id));
        $moneda = $limite->moneda === 'usd' ? 'USD' : 'BS';

        abort(422, sprintf(
            'No se puede mover %s %s (id %d) a %s %s (id %d): las ventas acumuladas del juego %s en %s (%s) superan el límite de %s destino (%s).',
            $this->sujeto($tipo),
            $nombre,
            (int) $entidad->getKey(),
            $this->sujeto($ancestro->tipo),
            $nombreAncestro,
            $ancestro->id,
            $juego,
            $moneda,
            $this->monto($acumuladoCentavos),
            $this->sujeto($ancestro->tipo),
            $this->monto($maximoCentavos),
        ));
    }

    private function sujeto(string $tipo): string
    {
        $nombre = str_replace('_', ' ', $tipo);

        return in_array($tipo, ['banca', 'agencia', 'taquilla'], true)
            ? 'la '.$nombre
            : 'el '.$nombre;
    }

    private function monto(int $centavos): string
    {
        $texto = number_format(abs($centavos) / 100, 2, '.', '');
        $texto = rtrim(rtrim($texto, '0'), '.');

        return $texto === '' ? '0' : $texto;
    }

    /**
     * @param  EntidadRef[]  $nuevos
     * @param  EntidadRef[]  $viejos
     * @return EntidadRef[]
     */
    private function diferencia(array $nuevos, array $viejos): array
    {
        $claves = array_map(static fn (EntidadRef $ref): string => $ref->clave(), $viejos);

        return array_values(array_filter(
            $nuevos,
            static fn (EntidadRef $ref): bool => ! in_array($ref->clave(), $claves, true),
        ));
    }

    /**
     * @param  EntidadRef[]  ...$grupos
     * @return EntidadRef[]
     */
    private function mezclar(array ...$grupos): array
    {
        $unicos = [];

        foreach ($grupos as $refs) {
            foreach ($refs as $ref) {
                $unicos[$ref->clave()] = $ref;
            }
        }

        return array_values($unicos);
    }
}
