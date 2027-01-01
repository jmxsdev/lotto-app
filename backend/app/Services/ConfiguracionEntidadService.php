<?php

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Models\ConfiguracionEntidad;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Configuracion\Domain\CascadaConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ConfiguracionNodo;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ResolutorConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ResultadoConfiguracion;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Adaptador Eloquent de la configuración heredada.
 *
 * La fuente única es `configuraciones_entidad`: cada entidad declara sus
 * propios overrides y el resolutor del kernel calcula el valor efectivo por
 * la cadena del árbol.
 */
final class ConfiguracionEntidadService
{
    /** Parámetros que viven en la configuración de entidad. */
    private const PARAMETROS_ENTIDAD = [
        ParametroConfiguracion::MonedasPermitidas,
        ParametroConfiguracion::VigenciaPremios,
        ParametroConfiguracion::TiempoEliminacion,
    ];

    public function __construct(
        private readonly ResolutorConfiguracion $resolutor,
        private readonly CascadaConfiguracion $cascada,
        private readonly ArbolEntidadesService $arbol,
        private readonly AuditRecorder $recorder,
        private readonly AuditScopeResolver $scopeResolver,
    ) {}

    /**
     * Valor efectivo de un parámetro para la entidad indicada.
     */
    public function valorEfectivo(Model $entidad, ParametroConfiguracion $parametro): mixed
    {
        return $this->resolutor
            ->resolver($this->nodos($entidad), $parametro)
            ->valor;
    }

    /**
     * @return array{entidad: array{tipo: string, id: int}, efectiva: array<string, mixed>, propios: array<string, mixed>}
     */
    public function obtener(string $tipo, Model $entidad): array
    {
        $nodos = $this->nodos($entidad);
        $efectiva = [];

        foreach (self::PARAMETROS_ENTIDAD as $parametro) {
            $valor = $this->resolutor->resolver($nodos, $parametro);
            $efectiva[$parametro->value] = [
                'valor' => $valor->valor,
                'origen' => $valor->origen->value,
                'limite_padre' => $valor->limitePadre,
            ];
        }

        return [
            'entidad' => ['tipo' => $tipo, 'id' => (int) $entidad->getKey()],
            'efectiva' => $efectiva,
            'propios' => $this->propios($tipo, $entidad),
        ];
    }

    /**
     * @param  array<string, mixed>  $valores
     * @return array{entidad: array{tipo: string, id: int}, efectiva: array<string, mixed>, propios: array<string, mixed>}
     */
    public function guardar(
        string $tipo,
        Model $entidad,
        array $valores,
        User $actor,
        ?AuditReason $reason = null,
        ?string $reasonText = null,
    ): array {
        $nodos = $this->nodos($entidad);
        $errores = [];

        foreach ($valores as $clave => $valor) {
            $parametro = ParametroConfiguracion::tryFrom($clave);

            if ($parametro === null) {
                $errores[$clave] = 'Parámetro de configuración desconocido.';

                continue;
            }

            if (! in_array($parametro, self::PARAMETROS_ENTIDAD, true)) {
                $errores[$clave] = 'Parámetro de entidad desconocido. Los límites por juego se configuran en la matriz de límites.';

                continue;
            }

            $resultado = $this->resolutor->validarOverride($nodos, $parametro, $valor);

            if (! $resultado->esPermitido()) {
                $errores[$clave] = $resultado->errores['valor'] ?? 'Valor inválido.';
            }
        }

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }

        DB::transaction(function () use ($tipo, $entidad, $valores, $actor, $reason, $reasonText): void {
            foreach ($valores as $clave => $valor) {
                // S3: null borra el override y la entidad vuelve a heredar.
                if ($valor === null) {
                    ConfiguracionEntidad::query()
                        ->where('entidad_tipo', $tipo)
                        ->where('entidad_id', (int) $entidad->getKey())
                        ->where('clave', $clave)
                        ->delete();

                    continue;
                }

                ConfiguracionEntidad::updateOrCreate(
                    [
                        'entidad_tipo' => $tipo,
                        'entidad_id' => (int) $entidad->getKey(),
                        'clave' => $clave,
                    ],
                    [
                        'valor' => $valor,
                        'created_by' => $actor->id,
                        'updated_by' => $actor->id,
                    ],
                );
            }

            foreach ($valores as $clave => $valor) {
                $parametro = ParametroConfiguracion::tryFrom($clave);

                if ($parametro !== null) {
                    // Cascada B contra el valor efectivo posterior al cambio:
                    // al borrar un override, el nuevo techo es el del padre.
                    $nuevoPadre = $this->resolutor
                        ->resolver($this->nodos($entidad), $parametro)
                        ->valor;

                    $this->aplicarCascada($tipo, $entidad, $parametro, $nuevoPadre, $actor, $reason, $reasonText);
                }
            }
        });

        return $this->obtener($tipo, $entidad);
    }

    /**
     * Guarda los overrides de configuración que llegan por el alta o edición
     * de una entidad: valida contra el padre efectivo, persiste en la tabla
     * canónica y aplica la cascada a los descendientes.
     *
     * @param  array<string, mixed>  $valores
     */
    public function guardarOverrides(
        string $tipo,
        Model $entidad,
        array $valores,
        User $actor,
        ?AuditReason $reason = null,
        ?string $reasonText = null,
    ): void {
        $filtrados = [];

        foreach ($valores as $clave => $valor) {
            $parametro = ParametroConfiguracion::tryFrom($clave);

            if ($parametro !== null && in_array($parametro, self::PARAMETROS_ENTIDAD, true)) {
                $filtrados[$clave] = $valor;
            }
        }

        if ($filtrados === []) {
            return;
        }

        $errores = [];

        foreach ($filtrados as $clave => $valor) {
            $resultado = $this->resolutor->validarOverride(
                $this->nodos($entidad),
                ParametroConfiguracion::from($clave),
                $valor,
            );

            if (! $resultado->esPermitido()) {
                $errores[$clave] = $this->mensajeValidacion($tipo, $clave, $valor, $resultado);
            }
        }

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }

        DB::transaction(function () use ($tipo, $entidad, $filtrados, $actor, $reason, $reasonText): void {
            foreach ($filtrados as $clave => $valor) {
                if ($valor === null) {
                    ConfiguracionEntidad::query()
                        ->where('entidad_tipo', $tipo)
                        ->where('entidad_id', (int) $entidad->getKey())
                        ->where('clave', $clave)
                        ->delete();

                    continue;
                }

                ConfiguracionEntidad::updateOrCreate(
                    [
                        'entidad_tipo' => $tipo,
                        'entidad_id' => (int) $entidad->getKey(),
                        'clave' => $clave,
                    ],
                    [
                        'valor' => $valor,
                        'created_by' => $actor->id,
                        'updated_by' => $actor->id,
                    ],
                );
            }

            foreach ($filtrados as $clave => $valor) {
                $parametro = ParametroConfiguracion::from($clave);
                $nuevoPadre = $this->resolutor
                    ->resolver($this->nodos($entidad), $parametro)
                    ->valor;

                $this->aplicarCascada($tipo, $entidad, $parametro, $nuevoPadre, $actor, $reason, $reasonText);
            }
        });
    }

    /**
     * Validación de solo lectura: ¿los overrides propios de la entidad y de
     * todos sus descendientes caben dentro de la configuración efectiva de su
     * NUEVA cadena de ancestros?
     *
     * Se usa en el movimiento de entidades (S7/S12). La cadena se arma con
     * una copia en memoria de la entidad con los padres destino ya aplicados,
     * de modo que no se muta nada antes de validar. Para cada descendiente se
     * reconstruye su cadena nueva: cadena nueva de la entidad movida + su
     * camino por debajo de ella (hasta el propio descendiente).
     *
     * @param  array<string, mixed>  $cambios
     *
     * @throws ValidationException
     */
    public function validarTraslado(string $tipo, Model $entidad, array $cambios): void
    {
        if ($cambios === []) {
            return;
        }

        $copia = clone $entidad;
        $copia->forceFill($cambios);
        $copia->unsetRelations();

        $nodos = $this->nodos($copia);
        $errores = [];

        foreach ($this->valoresDe($copia) as $clave => $valor) {
            $parametro = ParametroConfiguracion::tryFrom($clave);

            if ($parametro === null || ! in_array($parametro, self::PARAMETROS_ENTIDAD, true)) {
                continue;
            }

            $resultado = $this->resolutor->validarOverride($nodos, $parametro, $valor);

            if (! $resultado->esPermitido()) {
                $errores[$clave] = $this->mensajeValidacion($tipo, $clave, $valor, $resultado);
            }
        }

        $movedRef = new EntidadRef($tipo, (int) $entidad->getKey());
        $idMovida = (int) $entidad->getKey();

        foreach ($this->arbol->descendientes($movedRef) as $descendiente) {
            $modelo = $this->arbol->entidad($descendiente);

            if ($modelo === null) {
                continue;
            }

            $cadena = $this->cadenaDescendiente($nodos, $tipo, $idMovida, $descendiente, $modelo);

            if ($cadena === null) {
                continue;
            }

            foreach ($this->valoresDe($modelo) as $clave => $valor) {
                $parametro = ParametroConfiguracion::tryFrom($clave);

                if ($parametro === null || ! in_array($parametro, self::PARAMETROS_ENTIDAD, true)) {
                    continue;
                }

                $resultado = $this->resolutor->validarOverride($cadena, $parametro, $valor);

                if ($resultado->esPermitido()) {
                    continue;
                }

                $mensaje = $this->mensajeValidacionDescendiente(
                    $descendiente,
                    $modelo,
                    $clave,
                    $valor,
                    $resultado,
                );

                $errores[$clave] = isset($errores[$clave])
                    ? $errores[$clave].' '.$mensaje
                    : $mensaje;
            }
        }

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    /**
     * Cadena completa de un descendiente en el árbol NUEVO: la cadena ya
     * resuelta de la entidad movida + el camino del descendiente por debajo de
     * ella (sin incluir de nuevo a la entidad movida) + su propio nodo.
     *
     * @param  ConfiguracionNodo[]  $cadenaMovida
     * @return ConfiguracionNodo[]|null
     */
    private function cadenaDescendiente(
        array $cadenaMovida,
        string $tipoMovido,
        int $idMovido,
        EntidadRef $descendiente,
        Model $modelo,
    ): ?array {
        $camino = [];
        $encontrado = false;

        foreach ($this->arbol->ancestros($descendiente) as $ancestro) {
            if ($ancestro->tipo === $tipoMovido && $ancestro->id === $idMovido) {
                $encontrado = true;
                break;
            }

            $camino[] = $ancestro;
        }

        if (! $encontrado) {
            return null;
        }

        $cadena = $cadenaMovida;

        foreach (array_reverse($camino) as $refCamino) {
            $modeloCamino = $this->arbol->entidad($refCamino);

            if ($modeloCamino === null) {
                continue;
            }

            $cadena[] = new ConfiguracionNodo(
                $this->arbol->nivelDe($modeloCamino) ?? throw new \InvalidArgumentException('Nivel no resoluble para la entidad de la cadena.'),
                $this->valoresDe($modeloCamino),
            );
        }

        $cadena[] = new ConfiguracionNodo(
            $this->arbol->nivelDe($modelo) ?? throw new \InvalidArgumentException('Nivel no resoluble para la entidad de la cadena.'),
            $this->valoresDe($modelo),
        );

        return $cadena;
    }

    private function mensajeValidacionDescendiente(
        EntidadRef $ref,
        Model $modelo,
        string $clave,
        mixed $valor,
        ResultadoConfiguracion $resultado,
    ): string {
        $nombre = (string) ($modelo->getAttribute('name')
            ?? $modelo->getAttribute('code')
            ?? $ref->id);
        $sujeto = match ($ref->tipo) {
            'super_master' => 'El super master',
            'master' => 'El master',
            'banca' => 'La banca',
            'grupo' => 'El grupo',
            'agencia' => 'La agencia',
            'taquilla' => 'La taquilla',
            default => ucfirst($ref->tipo),
        };

        return sprintf(
            '%s %s (id %d, tipo %s): %s',
            $sujeto,
            $nombre,
            $ref->id,
            $ref->tipo,
            $this->mensajeValidacion($ref->tipo, $clave, $valor, $resultado),
        );
    }

    /**
     * Nodos de configuración de la cadena raíz a entidad, vía el servicio de árbol.
     *
     * @return ConfiguracionNodo[]
     */
    private function nodos(Model $entidad): array
    {
        $nodos = [];

        foreach ($this->arbol->cadenaDeModelos($entidad) as $modelo) {
            $nivel = $this->arbol->nivelDe($modelo);

            if ($nivel !== null) {
                $nodos[] = new ConfiguracionNodo(
                    $nivel,
                    $this->valoresDe($modelo),
                );
            }
        }

        return $nodos;
    }

    /**
     * @return array<string, mixed>
     */
    private function valoresDe(Model $modelo): array
    {
        $tipo = $this->arbol->tipoDe($modelo) ?? '';
        $valores = ConfiguracionEntidad::query()
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', (int) $modelo->getKey())
            ->pluck('valor', 'clave')
            ->all();

        return $valores;
    }

    /**
     * @return array<string, mixed>
     */
    private function aplicarCascada(
        string $tipo,
        Model $entidad,
        ParametroConfiguracion $parametro,
        mixed $nuevoPadre,
        ?User $actor = null,
        ?AuditReason $reason = null,
        ?string $reasonText = null,
    ): void {
        $descendientes = $this->arbol->descendientes(
            new EntidadRef($tipo, (int) $entidad->getKey()),
        );

        if ($descendientes === []) {
            return;
        }

        $filas = ConfiguracionEntidad::query()
            ->where('clave', $parametro->value)
            ->where(function ($query) use ($descendientes): void {
                foreach ($descendientes as $ref) {
                    $query->orWhere(function ($sub) use ($ref): void {
                        $sub->where('entidad_tipo', $ref->tipo)->where('entidad_id', $ref->id);
                    });
                }
            })
            ->get()
            ->keyBy(static fn (ConfiguracionEntidad $fila): string => $fila->entidad_tipo.':'.$fila->entidad_id);

        foreach ($filas as $fila) {
            $ajuste = $this->cascada->ajustar($parametro, $nuevoPadre, [$fila->valor])[0];

            if (! $ajuste->ajustado) {
                continue;
            }

            $antes = $fila->valor;

            $fila->update([
                'valor' => $ajuste->valor,
                'updated_by' => $actor?->id ?? $fila->updated_by,
            ]);

            if ($actor === null) {
                continue;
            }

            $modelo = $this->arbol->entidad(new EntidadRef($fila->entidad_tipo, (int) $fila->entidad_id));

            if ($modelo === null) {
                continue;
            }

            // Diseño D-04 §6: cada cambio de la cascada se audita con actor,
            // entidad, clave, antes/después y motivo (fail-closed).
            $evento = (new AuditEventData(
                action: AuditAction::EntityConfigUpdated,
                entityType: $fila->entidad_tipo,
                entityId: (int) $fila->entidad_id,
                scope: $this->scopeResolver->forModel($modelo),
                before: [$parametro->value => $antes],
                after: [$parametro->value => $ajuste->valor],
                context: [
                    'claves' => [$parametro->value],
                    'cascada' => true,
                    'origen' => ['tipo' => $tipo, 'id' => (int) $entidad->getKey()],
                ],
            ))->withReason($reason, $reasonText);

            $this->recorder->critical(AuditAction::EntityConfigUpdated, $evento);
        }
    }

    private function propios(string $tipo, Model $entidad): array
    {
        return ConfiguracionEntidad::query()
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', (int) $entidad->getKey())
            ->whereIn('clave', array_map(
                static fn (ParametroConfiguracion $parametro): string => $parametro->value,
                self::PARAMETROS_ENTIDAD,
            ))
            ->pluck('valor', 'clave')
            ->all();
    }

    private function mensajeValidacion(
        string $tipo,
        string $clave,
        mixed $valor,
        ResultadoConfiguracion $resultado,
    ): string {
        $sujeto = match ($tipo) {
            'banca' => 'La banca',
            'grupo' => 'El grupo',
            'taquilla' => 'La taquilla',
            default => ucfirst($tipo),
        };

        $de = match ($tipo) {
            'banca' => 'de la banca',
            'grupo' => 'del grupo',
            'taquilla' => 'de la taquilla',
            default => "de {$tipo}",
        };

        return match ($clave) {
            ParametroConfiguracion::VigenciaPremios->value => "La vigencia de premios {$de} ({$valor} días) no puede ser mayor que la del nivel superior ({$resultado->valorPadre} días). La jerarquía inferior solo puede acortar el plazo.",
            ParametroConfiguracion::TiempoEliminacion->value => "El tiempo máximo {$de} ({$valor} minutos) no puede ser mayor que el del nivel superior ({$resultado->valorPadre} minutos). La jerarquía inferior solo puede acortar el plazo.",
            ParametroConfiguracion::MonedasPermitidas->value => "{$sujeto} no puede habilitar una moneda que el nivel superior ha deshabilitado. La jerarquía inferior solo puede restringir, no expandir.",
            default => $resultado->errores['valor'] ?? 'Valor inválido.',
        };
    }
}
