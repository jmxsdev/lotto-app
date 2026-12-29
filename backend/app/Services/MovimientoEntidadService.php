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
use Lotto\Kernel\Configuracion\Domain\ConfiguracionNodo;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ResolutorConfiguracion;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Movimientos de entidad entre árboles (banca → master, grupo → banca,
 * agencia → grupo, taquilla → grupo/agencia) con validación y recuento en
 * una única transacción (specs S7–S11).
 *
 * Orden de la transacción:
 *  1. Lock de mantenimiento ascendente sobre TODAS las bancas de los
 *     subárboles de los ancestros viejos y nuevos (más la banca vieja/nueva):
 *     la venta y la anulación toman un lock compartido de su propia banca, de
 *     modo que una venta en una banca hermana bajo un ancestro afectado queda
 *     serializada. Los locks se toman en orden ascendente de id.
 *  2. Re-fetch `FOR UPDATE` de la entidad movida: el padre que se valida y
 *     recuenta es el comprometido; dos moves de la misma entidad no comparten
 *     padre obsoleto. Si el árbol cambió, se aborta 422 controlado.
 *  3. Destino válido, sin ciclo y pertenencia local→grupo.
 *  4. Overrides propios de la entidad movida y de sus descendientes contra la
 *     cadena NUEVA.
 *  5. Mutación del padre.
 *  6. Validación de los `limite_maximo`/`limite_minimo`/`limite_tiempo` de la
 *     entidad movida y su subárbol contra todos los ancestros NUEVOS.
 *  7. Lectura BLOQUEANTE de las apuestas del subárbol (`FOR UPDATE`) y luego
 *     lock de los contadores afectados: mismo orden banca → apuesta →
 *     contador que la anulación, sin deadlocks.
 *  8. Validación de cada `limite_maximo` de los ancestros NUEVOS y recuento
 *     por reemplazo. Cualquier rechazo revierte TODO.
 */
final class MovimientoEntidadService
{
    public function __construct(
        private readonly ArbolEntidadesService $jerarquia,
        private readonly ConfiguracionEntidadService $configuracion,
        private readonly RecontadorContadoresService $recontador,
        private readonly ResolutorConfiguracion $resolutor = new ResolutorConfiguracion,
    ) {}

    /**
     * Mueve una banca a otro master. Toda banca tiene master: no existe el
     * destino nulo.
     */
    public function moverBanca(Banca $banca, int $nuevoMasterId): void
    {
        $this->ejecutar('banca', $banca, ['master_id' => $nuevoMasterId], function () use ($banca, $nuevoMasterId): void {
            if (Master::find($nuevoMasterId) === null) {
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
        // Padre que vio el request antes de tomar cualquier lock. Si la fila
        // bloqueada ya tiene otro padre, otro move ganó la carrera: se aborta
        // controlado en vez de recalcular con ancestros del snapshot viejo.
        $padresOriginales = $this->padresDeEntidad($tipo, $entidad);

        DB::transaction(function () use ($tipo, $entidad, $cambios, $validarDestino, $padresOriginales): void {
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

            if ($this->padresDeEntidad($tipo, $fresca) !== $padresOriginales) {
                abort(422, 'La entidad cambió de árbol durante el movimiento. Reintente la operación.');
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

            $this->validarLimitesDelSubarbol($tipo, $entidad, $ancestrosNuevos, $nuevos);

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
     * Campos de padre de la entidad, normalizados a int|null.
     *
     * @return array<string, int|null>
     */
    private function padresDeEntidad(string $tipo, Model $entidad): array
    {
        $campos = match ($tipo) {
            'banca' => ['master_id'],
            'grupo' => ['banca_id'],
            'agencia' => ['grupo_id'],
            'taquilla' => ['grupo_id', 'agencia_id'],
            default => [],
        };

        $padres = [];

        foreach ($campos as $campo) {
            $valor = $entidad->getAttribute($campo);
            $padres[$campo] = $valor !== null ? (int) $valor : null;
        }

        return $padres;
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
     * Bancas raíz vieja y nueva más TODAS las bancas de los subárboles de los
     * ancestros viejos y nuevos. La venta toma un lock compartido de su banca;
     * un move recuenta ancestros compartidos (master/super), así que debe
     * serializarse también contra ventas en bancas hermanas de esos ancestros.
     *
     * @param  array<string, mixed>  $cambios
     * @return array<int, int|null>
     */
    private function bancasAfectadas(string $tipo, Model $entidad, array $cambios): array
    {
        $ref = new EntidadRef($tipo, (int) $entidad->getKey());

        $ancestros = array_merge(
            $this->jerarquia->ancestros($ref),
            $this->ancestrosDestino($tipo, $entidad, $cambios),
        );

        $bancas = [
            $this->bancaActual($entidad),
            $this->bancaDestino($tipo, $entidad, $cambios),
        ];

        foreach ($ancestros as $ancestro) {
            $bancas = array_merge($bancas, $this->bancasDelSubarbolAncestro($ancestro));
        }

        return $bancas;
    }

    /**
     * Ancestros nuevos de la entidad con los cambios de padre aplicados en
     * memoria (sin mutar el modelo ni la base).
     *
     * @param  array<string, mixed>  $cambios
     * @return EntidadRef[]
     */
    private function ancestrosDestino(string $tipo, Model $entidad, array $cambios): array
    {
        $copia = clone $entidad;
        $copia->forceFill($cambios);

        $padre = $this->padreDeCopia($tipo, $copia);

        if ($padre === null) {
            return [];
        }

        return array_merge([$padre], $this->jerarquia->ancestros($padre));
    }

    private function padreDeCopia(string $tipo, Model $entidad): ?EntidadRef
    {
        if ($tipo === 'taquilla' && $entidad->getAttribute('agencia_id') !== null) {
            return new EntidadRef('agencia', (int) $entidad->getAttribute('agencia_id'));
        }

        $campo = match ($tipo) {
            'banca' => 'master_id',
            'grupo' => 'banca_id',
            'agencia' => 'grupo_id',
            default => null,
        };

        if ($campo === null || $entidad->getAttribute($campo) === null) {
            return null;
        }

        $tipoPadre = match ($tipo) {
            'banca' => 'master',
            'grupo' => 'banca',
            'agencia' => 'grupo',
            default => null,
        };

        return $tipoPadre !== null
            ? new EntidadRef($tipoPadre, (int) $entidad->getAttribute($campo))
            : null;
    }

    /**
     * Bancas cuyo árbol de ventas pasa por el ancestro dado. Para un
     * super_master/master es todo su subárbol de bancas; para banca/grupo/
     * agencia/taquilla es la banca raíz de esa cadena.
     *
     * @return array<int, int>
     */
    private function bancasDelSubarbolAncestro(EntidadRef $ancestro): array
    {
        return match ($ancestro->tipo) {
            'super_master' => DB::table('bancas')
                ->join('masters', 'masters.id', '=', 'bancas.master_id')
                ->where('masters.super_master_id', $ancestro->id)
                ->pluck('bancas.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
            'master' => DB::table('bancas')
                ->where('master_id', $ancestro->id)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
            'banca' => [$ancestro->id],
            'grupo' => $this->bancasDeValor(
                $this->bancaDeGrupo($ancestro->id),
            ),
            'agencia' => $this->bancasDeValor(
                $this->bancaDeGrupo(Agencia::find($ancestro->id)?->grupo_id),
            ),
            'taquilla' => $this->bancasDeValor(
                $this->bancaDeTaquilla($ancestro->id),
            ),
            default => [],
        };
    }

    /**
     * @return array<int, int>
     */
    private function bancasDeValor(?int $bancaId): array
    {
        return $bancaId !== null ? [$bancaId] : [];
    }

    private function bancaDeTaquilla(int $taquillaId): ?int
    {
        $taquilla = Taquilla::find($taquillaId);

        if ($taquilla === null) {
            return null;
        }

        return $this->bancaDeGrupo(
            Agencia::find($taquilla->agencia_id)?->grupo_id ?? $taquilla->grupo_id,
        );
    }

    private function bancaActual(Model $entidad): ?int
    {
        return match (true) {
            $entidad instanceof Banca => (int) $entidad->getKey(),
            $entidad instanceof Grupo => $entidad->banca_id !== null ? (int) $entidad->banca_id : null,
            $entidad instanceof Agencia => $this->bancaDeGrupo($entidad->grupo_id),
            $entidad instanceof Taquilla => $this->bancaDeGrupo(
                Agencia::find($entidad->agencia_id)?->grupo_id ?? $entidad->grupo_id,
            ),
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

        // La agencia destino manda: su grupo es el grupo destino de la
        // taquilla (el movimiento valida esa coherencia antes de copiar).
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
     * Valida los límites configurados en la entidad movida y en todo su
     * subárbol contra TODOS los ancestros nuevos (el diff de la cadena
     * vieja→nueva). Se compara cada campo no nulo con el valor no nulo de cada
     * ancestro para el mismo juego/moneda; nunca se corta en un ancestro con
     * el campo nulo. La mutación ya se aplicó dentro de la transacción: un
     * rechazo revierte todo.
     *
     * @param  EntidadRef[]  $ancestrosNuevos
     * @param  EntidadRef[]  $nuevos
     */
    private function validarLimitesDelSubarbol(
        string $tipo,
        Model $entidad,
        array $ancestrosNuevos,
        array $nuevos,
    ): void {
        if ($nuevos === []) {
            return;
        }

        $ref = new EntidadRef($tipo, (int) $entidad->getKey());
        $entidades = array_merge([$ref], $this->jerarquia->descendientes($ref));

        // Filas de límite de los ancestros nuevos, por juego|moneda y ancestro.
        $limitesNuevos = [];

        foreach ($nuevos as $ancestro) {
            $filasAncestro = JuegoLimite::query()
                ->where('entidad_tipo', $ancestro->tipo)
                ->where('entidad_id', $ancestro->id)
                ->get();

            foreach ($filasAncestro as $limiteAncestro) {
                $clave = $limiteAncestro->juego_id.'|'.$limiteAncestro->moneda;
                $limitesNuevos[$clave][$ancestro->clave()] = $limiteAncestro;
            }
        }

        if ($limitesNuevos === []) {
            return;
        }

        $idsPorTipo = [];

        foreach ($entidades as $entidadRef) {
            $idsPorTipo[$entidadRef->tipo][] = $entidadRef->id;
        }

        $filasSubarbol = JuegoLimite::query()
            ->with('juego')
            ->where(function ($query) use ($idsPorTipo): void {
                foreach ($idsPorTipo as $entidadTipo => $ids) {
                    $query->orWhere(function ($sub) use ($entidadTipo, $ids): void {
                        $sub->where('entidad_tipo', $entidadTipo)->whereIn('entidad_id', $ids);
                    });
                }
            })
            ->orderBy('id')
            ->get();

        $destino = $ancestrosNuevos[0] ?? null;
        $parametros = [
            'limite_maximo' => ParametroConfiguracion::LimiteMaximo,
            'limite_minimo' => ParametroConfiguracion::LimiteMinimo,
            'limite_tiempo' => ParametroConfiguracion::LimiteTiempo,
        ];

        foreach ($filasSubarbol as $fila) {
            $clave = $fila->juego_id.'|'.$fila->moneda;
            $porAncestro = $limitesNuevos[$clave] ?? [];

            if ($porAncestro === []) {
                continue;
            }

            $nivelFila = Nivel::tryFrom($fila->entidad_tipo);

            if ($nivelFila === null) {
                continue;
            }

            // Cadena nueva raíz → destino + nodo candidato de la fila: el
            // kernel resuelve el valor efectivo por campo (Techo/Piso) y
            // valida el override del subárbol contra ese efectivo.
            $cadena = [];

            foreach (array_reverse($nuevos) as $ancestro) {
                $nivelAncestro = Nivel::tryFrom($ancestro->tipo);
                $filaAncestro = $porAncestro[$ancestro->clave()] ?? null;

                if ($nivelAncestro === null || $filaAncestro === null) {
                    continue;
                }

                $cadena[] = new ConfiguracionNodo($nivelAncestro, $this->valoresLimite($filaAncestro));
            }

            $cadena[] = new ConfiguracionNodo($nivelFila, $this->valoresLimite($fila));

            foreach ($parametros as $campo => $parametro) {
                if ($fila->{$campo} === null) {
                    continue;
                }

                $resultado = $this->resolutor->validarOverride($cadena, $parametro, $fila->{$campo});

                if ($resultado->esPermitido()) {
                    continue;
                }

                // Ancestro responsable: el primero desde el destino hacia la
                // raíz (orden de $nuevos) con valor no nulo en ese campo; su
                // valor es el efectivo que resolvió el kernel.
                foreach ($nuevos as $ancestro) {
                    $filaAncestro = $porAncestro[$ancestro->clave()] ?? null;

                    if ($filaAncestro !== null && $filaAncestro->{$campo} !== null) {
                        $this->rechazarPorLimiteSubarbol(
                            $tipo,
                            $entidad,
                            $destino,
                            $fila,
                            $campo,
                            $fila->{$campo},
                            $ancestro,
                            $filaAncestro->{$campo},
                        );
                    }
                }
            }
        }
    }

    /**
     * @return array<string, mixed> Solo los campos no nulos de la fila.
     */
    private function valoresLimite(JuegoLimite $fila): array
    {
        $valores = [];

        foreach (['limite_minimo', 'limite_maximo', 'limite_tiempo'] as $campo) {
            if ($fila->{$campo} !== null) {
                $valores[$campo] = $fila->{$campo};
            }
        }

        return $valores;
    }

    private function rechazarPorLimiteSubarbol(
        string $tipo,
        Model $entidad,
        ?EntidadRef $destino,
        JuegoLimite $fila,
        string $campo,
        mixed $valorConfigurado,
        EntidadRef $ancestro,
        mixed $valorAncestro,
    ): void {
        $nombre = $this->nombreModelo($entidad);
        $nombreDestino = $destino !== null ? $this->nombreDeRef($destino) : '';
        $nombreHijo = $this->nombreDeRef(new EntidadRef($fila->entidad_tipo, (int) $fila->entidad_id));
        $nombreAncestro = $this->nombreDeRef($ancestro);
        $juego = (string) ($fila->juego?->name ?? ('juego '.$fila->juego_id));
        $moneda = $fila->moneda === 'usd' ? 'USD' : 'BS';

        $etiqueta = match ($campo) {
            'limite_minimo' => 'límite mínimo',
            'limite_tiempo' => 'límite de tiempo',
            default => 'límite máximo',
        };

        $relacion = $campo === 'limite_minimo' ? 'es menor que' : 'excede';

        $destinoTexto = $destino !== null
            ? sprintf('%s %s (id %d)', $this->sujeto($destino->tipo), $nombreDestino, $destino->id)
            : 'el nuevo destino';

        abort(422, sprintf(
            'No se puede mover %s %s (id %d) a %s: el %s configurado en %s %s (id %d) para el juego %s en %s (%s) %s el %s %s %s (id %d) (%s).',
            $this->sujeto($tipo),
            $nombre,
            (int) $entidad->getKey(),
            $destinoTexto,
            $etiqueta,
            $this->sujeto($fila->entidad_tipo),
            $nombreHijo,
            (int) $fila->entidad_id,
            $juego,
            $moneda,
            $this->formatearLimite($valorConfigurado),
            $relacion,
            $etiqueta,
            $this->deSujeto($ancestro->tipo),
            $nombreAncestro,
            $ancestro->id,
            $this->formatearLimite($valorAncestro),
        ));
    }

    private function nombreModelo(Model $modelo): string
    {
        return (string) ($modelo->getAttribute('name')
            ?? $modelo->getAttribute('code')
            ?? $modelo->getKey());
    }

    private function nombreDeRef(EntidadRef $ref): string
    {
        $modelo = $this->jerarquia->entidad($ref);

        return $modelo !== null ? $this->nombreModelo($modelo) : (string) $ref->id;
    }

    private function formatearLimite(mixed $valor): string
    {
        $texto = number_format((float) $valor, 2, '.', '');
        $texto = rtrim(rtrim($texto, '0'), '.');

        return $texto === '' ? '0' : $texto;
    }

    private function aSujeto(string $tipo): string
    {
        $nombre = str_replace('_', ' ', $tipo);

        return in_array($tipo, ['super_master', 'master', 'grupo'], true)
            ? 'al '.$nombre
            : 'a la '.$nombre;
    }

    private function deSujeto(string $tipo): string
    {
        $nombre = str_replace('_', ' ', $tipo);

        return in_array($tipo, ['super_master', 'master', 'grupo'], true)
            ? 'del '.$nombre
            : 'de la '.$nombre;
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
