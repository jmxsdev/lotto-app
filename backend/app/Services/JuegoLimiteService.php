<?php

namespace App\Services;

use App\Models\Juego;
use App\Models\JuegoLimite;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Configuracion\Domain\CascadaConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ConfiguracionNodo;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ResolutorConfiguracion;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use Lotto\Kernel\Juegos\Domain\TipoJuego;

/**
 * Lógica compartida de persistencia de límites (juego × entidad × moneda)
 * para los seis niveles de la jerarquía:
 * super_master → master → banca → grupo → agencia → taquilla.
 *
 * - JuegoController (updateLimites/batchLimites) la usa para los upserts
 *   individuales y masivos.
 * - Los stores de Banca/Grupo/Taquilla la usan para persistir los límites
 *   iniciales en la MISMA transacción que la creación de la entidad
 *   (create mode del panel: configurar límites desde el inicio).
 *
 * Semántica present-fields-only: solo se escriben los campos presentes en
 * el payload. Si algún campo de límite llega explícitamente null, se
 * ELIMINA la fila (volver a heredar del padre).
 */
class JuegoLimiteService
{
    private const CAMPOS = ['limite_minimo', 'limite_maximo', 'limite_tiempo'];

    /** @var array<string, ParametroConfiguracion> */
    private const PARAMETROS = [
        'limite_minimo' => ParametroConfiguracion::LimiteMinimo,
        'limite_maximo' => ParametroConfiguracion::LimiteMaximo,
        'limite_tiempo' => ParametroConfiguracion::LimiteTiempo,
    ];

    public function __construct(
        private readonly ArbolEntidadesService $arbol = new ArbolEntidadesService,
        private readonly ResolutorConfiguracion $resolutor = new ResolutorConfiguracion,
        private readonly CascadaConfiguracion $cascada = new CascadaConfiguracion,
    ) {}

    /**
     * Rechazo de validación con la forma estándar de Laravel (422) y el
     * texto histórico de cada regla, bajo la clave del campo afectado.
     *
     * @throws ValidationException
     */
    private function rechazar(string $clave, string $mensaje): never
    {
        throw ValidationException::withMessages([$clave => $mensaje]);
    }

    /**
     * Validar los ítems de límites recibidos (lanza ValidationException → 422).
     * Mismas reglas que POST /api/limites/batch.
     */
    public function validarItems(array $items): void
    {
        Validator::make(
            ['limites' => $items],
            [
                'limites' => ['required', 'array', 'min:1'],
                'limites.*.juego_id' => ['required', 'exists:juegos,id'],
                'limites.*.moneda' => ['required', Rule::in(['bs', 'usd'])],
                'limites.*.entidad_tipo' => ['nullable', 'string'],
                'limites.*.entidad_id' => ['nullable', 'integer', 'min:1'],
                'limites.*.banca_id' => ['nullable', 'integer', 'exists:bancas,id'],
                'limites.*.grupo_id' => ['nullable', 'integer', 'exists:grupos,id'],
                'limites.*.taquilla_id' => ['nullable', 'integer', 'exists:taquillas,id'],
                'limites.*.limite_minimo' => ['nullable', 'numeric', 'min:0'],
                'limites.*.limite_maximo' => ['nullable', 'numeric', 'min:0'],
                'limites.*.limite_tiempo' => ['nullable', 'integer', 'min:0'],
            ]
        )->validate();

        foreach ($items as $item) {
            if (isset($item['entidad_tipo']) xor isset($item['entidad_id'])) {
                $this->rechazar('entidad_tipo', 'Los campos entidad_tipo y entidad_id deben enviarse juntos.');
            }

            if (isset($item['entidad_tipo']) && ! in_array($item['entidad_tipo'], JuegoLimite::TIPOS, true)) {
                $this->rechazar('entidad_tipo', "El tipo de entidad {$item['entidad_tipo']} no es válido.");
            }

            $this->validarClavesEsquema($item);
        }
    }

    /**
     * Persistir los límites iniciales de una entidad recién creada, en la
     * misma transacción del store que la invoca.
     *
     * Los ítems NO traen entidades explícitas (ni columnas legacy ni
     * entidad_tipo/entidad_id): la entidad se recibe como argumento.
     *
     * @return array<int, JuegoLimite>
     */
    public function persistirParaEntidad(array $items, string $tipo, int $entidadId): array
    {
        if (! in_array($tipo, JuegoLimite::TIPOS, true)) {
            $this->rechazar('entidad_tipo', "El tipo de entidad {$tipo} no es válido.");
        }

        foreach ($items as $item) {
            if (isset($item['banca_id']) || isset($item['grupo_id']) || isset($item['taquilla_id']) || isset($item['entidad_tipo']) || isset($item['entidad_id'])) {
                $this->rechazar('limites', 'Al crear con límites, los ítems no deben incluir la entidad.');
            }
        }

        $objetivo = ['nivel' => $tipo, 'id' => $entidadId];
        $resultados = [];

        foreach ($items as $item) {
            $item['juego_id'] = (int) $item['juego_id'];
            $this->aplicarItemLimite($item, $objetivo, $resultados);
        }

        return $resultados;
    }

    /**
     * Aplicar un ítem de límite a una entidad objetivo.
     *
     * Semántica present-fields-only: solo se escriben los campos presentes
     * en el payload. Si algún campo de límite llega explícitamente null,
     * se ELIMINA la fila (volver a heredar del padre).
     */
    public function aplicarItemLimite(array $item, ?array $objetivo, array &$resultados): void
    {
        $this->validarClavesEsquema($item);

        [$tipo, $entidadId] = $this->resolverEntidadObjetivo($objetivo, $item);
        $juegoId = (int) $item['juego_id'];
        $moneda = (string) $item['moneda'];

        $presentes = [];

        foreach (self::CAMPOS as $campo) {
            if (array_key_exists($campo, $item)) {
                $presentes[$campo] = $item[$campo];
            }
        }

        $clave = [
            'juego_id' => $juegoId,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidadId,
            'moneda' => $moneda,
        ];

        // Null explícito en cualquier campo de límite → eliminar fila (heredar)
        $tieneNull = false;
        foreach ($presentes as $valor) {
            if ($valor === null) {
                $tieneNull = true;
                break;
            }
        }

        if ($tieneNull) {
            JuegoLimite::where($clave)->delete();

            return;
        }

        if (empty($presentes)) {
            $this->rechazar('limites', 'Cada ítem de límite debe incluir al menos un campo configurable.');
        }

        // Validar jerarquía (hijo ≤ padre) antes de escribir
        $this->validarRestrictividad(
            $tipo,
            $entidadId,
            $juegoId,
            $moneda,
            $presentes['limite_minimo'] ?? null,
            $presentes['limite_maximo'] ?? null,
            $presentes['limite_tiempo'] ?? null,
        );

        $resultados[] = JuegoLimite::updateOrCreate($clave, $presentes);

        $this->cascadaHijos($tipo, $entidadId, $juegoId, $moneda);
    }

    /**
     * El `limites_schema` del tipo de juego manda sobre las claves aceptadas.
     * El almacenamiento sigue siendo de columnas fijas: un tipo puede elegir
     * un subconjunto (mín/máx/tiempo), pero no inventar columnas nuevas.
     *
     * @param  array<string, mixed>  $item
     */
    public function validarClavesEsquema(array $item): void
    {
        $juego = Juego::with('tipoJuego')->find($item['juego_id'] ?? null);

        if ($juego === null || $juego->tipoJuego === null) {
            return;
        }

        $tipo = TipoJuego::desdeArray([
            'codigo' => $juego->tipoJuego->codigo,
            'nombre' => $juego->tipoJuego->nombre,
            'activo' => $juego->tipoJuego->activo,
            'limites_schema' => $juego->tipoJuego->limites_schema,
        ]);

        $permitidas = array_values(array_intersect($tipo->esquema->claves(), self::CAMPOS));

        $estructurales = [
            'juego_id', 'entidad_tipo', 'entidad_id', 'banca_id', 'grupo_id', 'taquilla_id', 'moneda',
            'fraccion', 'reason_code', 'reason_text', 'scope', 'tipo', 'id',
        ];

        foreach (array_keys($item) as $clave) {
            if (in_array($clave, $estructurales, true)) {
                continue;
            }

            if ($tipo->esquema->campo($clave)?->esParticipacion()) {
                $this->rechazar($clave, "El campo de límite {$clave} se configura en participaciones, no como límite de juego.");
            }

            if (! in_array($clave, $permitidas, true)) {
                $this->rechazar($clave, "El campo de límite {$clave} no está soportado por el tipo de juego {$tipo->codigo}.");
            }
        }
    }

    /**
     * Cascada B: si un padre baja su máximo, sube su mínimo o baja su tiempo,
     * ajusta los overrides de sus descendientes para que no queden fuera del
     * nuevo techo/piso. Los hijos sin override heredan solos y no se tocan.
     */
    private function cascadaHijos(
        string $tipo,
        int $entidadId,
        int $juegoId,
        string $moneda,
    ): void {
        $descendientes = $this->arbol->descendientes(new EntidadRef($tipo, $entidadId));

        if ($descendientes === []) {
            return;
        }

        $padre = JuegoLimite::query()
            ->where('juego_id', $juegoId)
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', $entidadId)
            ->where('moneda', $moneda)
            ->first();

        if ($padre === null || ($padre->limite_maximo === null && $padre->limite_minimo === null && $padre->limite_tiempo === null)) {
            return;
        }

        $idsPorTipo = [];
        foreach ($descendientes as $descendiente) {
            $idsPorTipo[$descendiente->tipo][] = $descendiente->id;
        }

        $hijos = JuegoLimite::query()
            ->where('juego_id', $juegoId)
            ->where('moneda', $moneda)
            ->where(function ($query) use ($idsPorTipo): void {
                $primero = true;

                foreach ($idsPorTipo as $tipoHijo => $ids) {
                    $metodo = $primero ? 'where' : 'orWhere';
                    $query->{$metodo}(function ($sub) use ($tipoHijo, $ids): void {
                        $sub->where('entidad_tipo', $tipoHijo)->whereIn('entidad_id', $ids);
                    });
                    $primero = false;
                }
            })
            ->get();

        foreach ($hijos as $hijo) {
            $cambios = [];

            foreach (self::PARAMETROS as $campo => $parametro) {
                $ajuste = $this->cascada->ajustar($parametro, $padre->{$campo}, [$hijo->{$campo}])[0];

                if ($ajuste->ajustado) {
                    $cambios[$campo] = $ajuste->valor;
                }
            }

            if ($cambios !== []) {
                $hijo->update($cambios);
            }
        }
    }

    /**
     * Validar que un límite hijo no sea más permisivo que el límite
     * efectivo de su cadena de ancestros. Cada campo se valida de forma
     * independiente contra el valor efectivo de la cadena (Techo/Piso del
     * kernel de Configuración): el ancestro más cercano con valor para ese
     * campo manda, sin importar que un ancestro intermedio tenga el campo
     * en null.
     */
    public function validarRestrictividad(
        string $tipo,
        int $entidadId,
        int $juegoId,
        string $moneda,
        $limiteMinimo,
        $limiteMaximo,
        $limiteTiempo = null,
    ): void {
        $ref = new EntidadRef($tipo, $entidadId);
        $cadena = $this->nodosLimites(array_reverse($this->arbol->ancestros($ref)), $juegoId, $moneda);

        $nivel = Nivel::tryFrom($tipo);

        if ($nivel !== null) {
            $cadena[] = new ConfiguracionNodo($nivel);
        }

        $campos = [
            'limite_maximo' => [$limiteMaximo, ParametroConfiguracion::LimiteMaximo,
                static fn (mixed $valor, mixed $padre): string => "El límite máximo ({$valor}) no puede ser mayor que el límite del nivel superior ({$padre})."],
            'limite_minimo' => [$limiteMinimo, ParametroConfiguracion::LimiteMinimo,
                static fn (mixed $valor, mixed $padre): string => "El límite mínimo ({$valor}) no puede ser menor que el límite del nivel superior ({$padre})."],
            'limite_tiempo' => [$limiteTiempo, ParametroConfiguracion::LimiteTiempo,
                static fn (mixed $valor, mixed $padre): string => "El límite de tiempo ({$valor}) no puede ser mayor que el límite del nivel superior ({$padre})."],
        ];

        foreach ($campos as $campo => [$valor, $parametro, $mensaje]) {
            if ($valor === null) {
                continue;
            }

            $resultado = $this->resolutor->validarOverride($cadena, $parametro, $valor);

            if (! $resultado->esPermitido()) {
                $this->rechazar($campo, $mensaje($valor, $resultado->valorPadre));
            }
        }
    }

    /**
     * Compatibilidad con la firma legacy (banca/grupo/taquilla). El nivel
     * efectivo es el más específico presente en el payload.
     */
    public function validarRestrictividadLimite(
        int $bancaId,
        int $juegoId,
        string $moneda,
        ?int $grupoId,
        ?int $taquillaId,
        $limiteMinimo,
        $limiteMaximo,
        $limiteTiempo = null,
    ): void {
        $tipo = $taquillaId !== null ? 'taquilla' : ($grupoId !== null ? 'grupo' : 'banca');
        $entidadId = $taquillaId ?? $grupoId ?? $bancaId;

        $this->validarRestrictividad(
            $tipo,
            $entidadId,
            $juegoId,
            $moneda,
            $limiteMinimo,
            $limiteMaximo,
            $limiteTiempo,
        );
    }

    /**
     * Valores efectivos de una entidad para un juego/moneda, resueltos por
     * campo con el kernel de Configuración (Techo/Piso) sobre la cadena
     * completa raíz → entidad. Es la única lectura de límites efectivos:
     * la usan la venta y las validaciones de este servicio.
     *
     * @return array{limite_minimo: mixed, limite_maximo: mixed, limite_tiempo: mixed}
     */
    public function limitesEfectivos(
        string $tipo,
        int $entidadId,
        int $juegoId,
        string $moneda,
    ): array {
        $nodos = $this->nodosLimites(
            $this->arbol->cadenaDeRefs(new EntidadRef($tipo, $entidadId)),
            $juegoId,
            $moneda,
        );

        return $this->resolverEfectivos($nodos);
    }

    /**
     * @param  ConfiguracionNodo[]  $nodos
     * @return array{limite_minimo: mixed, limite_maximo: mixed, limite_tiempo: mixed}
     */
    private function resolverEfectivos(array $nodos): array
    {
        return [
            'limite_minimo' => $this->resolutor->resolver($nodos, ParametroConfiguracion::LimiteMinimo)->valor,
            'limite_maximo' => $this->resolutor->resolver($nodos, ParametroConfiguracion::LimiteMaximo)->valor,
            'limite_tiempo' => $this->resolutor->resolver($nodos, ParametroConfiguracion::LimiteTiempo)->valor,
        ];
    }

    /**
     * Arma los nodos de configuración de una cadena (raíz → fin) para un
     * juego/moneda, con una sola consulta. Cada nodo declara solo los
     * campos no nulos de su fila: un null explícito no bloquea la herencia
     * del ancestro para ese campo.
     *
     * @param  EntidadRef[]  $refs
     * @return ConfiguracionNodo[]
     */
    private function nodosLimites(array $refs, int $juegoId, string $moneda): array
    {
        if ($refs === []) {
            return [];
        }

        $filas = JuegoLimite::query()
            ->where('juego_id', $juegoId)
            ->where('moneda', $moneda)
            ->where(function ($query) use ($refs): void {
                foreach ($refs as $ref) {
                    $query->orWhere(function ($sub) use ($ref): void {
                        $sub->where('entidad_tipo', $ref->tipo)->where('entidad_id', $ref->id);
                    });
                }
            })
            ->get()
            ->keyBy(static fn (JuegoLimite $fila): string => $fila->entidad_tipo.':'.$fila->entidad_id);

        $nodos = [];

        foreach ($refs as $ref) {
            $nivel = Nivel::tryFrom($ref->tipo);

            if ($nivel === null) {
                continue;
            }

            $valores = [];
            $fila = $filas->get($ref->clave());

            if ($fila !== null) {
                foreach (self::CAMPOS as $campo) {
                    if ($fila->{$campo} !== null) {
                        $valores[$campo] = $fila->{$campo};
                    }
                }
            }

            $nodos[] = new ConfiguracionNodo($nivel, $valores);
        }

        return $nodos;
    }

    /**
     * Resolver la entidad objetivo del ítem: explícita (genérica), legacy
     * (banca/grupo/taquilla) o el objetivo de alcance recibido.
     *
     * @return array{0: string, 1: int}
     */
    private function resolverEntidadObjetivo(?array $objetivo, array $item): array
    {
        if ($objetivo !== null) {
            $tipo = (string) $objetivo['nivel'];
            $entidadId = (int) $objetivo['id'];
        } elseif (isset($item['entidad_tipo'], $item['entidad_id'])) {
            $tipo = (string) $item['entidad_tipo'];
            $entidadId = (int) $item['entidad_id'];
        } elseif (! empty($item['taquilla_id'])) {
            $tipo = 'taquilla';
            $entidadId = (int) $item['taquilla_id'];
        } elseif (! empty($item['grupo_id'])) {
            $tipo = 'grupo';
            $entidadId = (int) $item['grupo_id'];
        } elseif (! empty($item['banca_id'])) {
            $tipo = 'banca';
            $entidadId = (int) $item['banca_id'];
        } else {
            $this->rechazar('entidad_id', 'Cada ítem de límite debe indicar la entidad objetivo.');
        }

        if (! in_array($tipo, JuegoLimite::TIPOS, true) || $entidadId <= 0) {
            $this->rechazar('entidad_id', 'La entidad objetivo del límite no es válida.');
        }

        if ($this->arbol->entidad(new EntidadRef($tipo, $entidadId)) === null) {
            $this->rechazar('entidad_id', "La entidad {$tipo} indicada no existe.");
        }

        return [$tipo, $entidadId];
    }
}
