<?php

namespace App\Services;

use App\Models\Juego;
use App\Models\JuegoLimite;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Juegos\Domain\TipoJuego;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;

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

    public function __construct(
        private readonly ParticipacionService $participaciones = new ParticipacionService,
    ) {}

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
                abort(422, 'Los campos entidad_tipo y entidad_id deben enviarse juntos.');
            }

            if (isset($item['entidad_tipo']) && ! in_array($item['entidad_tipo'], JuegoLimite::TIPOS, true)) {
                abort(422, "El tipo de entidad {$item['entidad_tipo']} no es válido.");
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
            abort(422, "El tipo de entidad {$tipo} no es válido.");
        }

        foreach ($items as $item) {
            if (isset($item['banca_id']) || isset($item['grupo_id']) || isset($item['taquilla_id']) || isset($item['entidad_tipo']) || isset($item['entidad_id'])) {
                abort(422, 'Al crear con límites, los ítems no deben incluir la entidad.');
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
            abort(422, 'Cada ítem de límite debe incluir al menos un campo configurable.');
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

        $tipo = null;

        if ($juego !== null && $juego->tipoJuego !== null) {
            $tipo = TipoJuego::desdeArray([
                'codigo' => $juego->tipoJuego->codigo,
                'nombre' => $juego->tipoJuego->nombre,
                'activo' => $juego->tipoJuego->activo,
                'limites_schema' => $juego->tipoJuego->limites_schema,
            ]);

            $permitidas = array_values(array_intersect($tipo->esquema->claves(), self::CAMPOS));
        } else {
            // Fail-closed (F3b-05c): un juego sin tipo con schema solo acepta
            // las columnas básicas de límite; una clave desconocida es 422.
            $permitidas = self::CAMPOS;
        }

        $estructurales = [
            'juego_id', 'entidad_tipo', 'entidad_id', 'banca_id', 'grupo_id', 'taquilla_id', 'moneda',
            'fraccion', 'reason_code', 'reason_text', 'scope', 'tipo', 'id',
        ];

        foreach (array_keys($item) as $clave) {
            if (in_array($clave, $estructurales, true)) {
                continue;
            }

            if (! in_array($clave, $permitidas, true)) {
                abort(422, $tipo !== null
                    ? "El campo de límite {$clave} no está soportado por el tipo de juego {$tipo->codigo}."
                    : "El campo de límite {$clave} no está soportado: el juego no tiene un tipo con schema.");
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
        $descendientes = $this->participaciones->descendientes(new EntidadRef($tipo, $entidadId));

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

            if ($padre->limite_maximo !== null
                && $hijo->limite_maximo !== null
                && (float) $hijo->limite_maximo > (float) $padre->limite_maximo) {
                $cambios['limite_maximo'] = $padre->limite_maximo;
            }

            if ($padre->limite_minimo !== null
                && $hijo->limite_minimo !== null
                && (float) $hijo->limite_minimo < (float) $padre->limite_minimo) {
                $cambios['limite_minimo'] = $padre->limite_minimo;
            }

            if ($padre->limite_tiempo !== null
                && $hijo->limite_tiempo !== null
                && (int) $hijo->limite_tiempo > (int) $padre->limite_tiempo) {
                $cambios['limite_tiempo'] = $padre->limite_tiempo;
            }

            if ($cambios !== []) {
                $hijo->update($cambios);
            }
        }
    }

    /**
     * Validar que un límite hijo no sea más permisivo que el límite
     * efectivo de su cadena de ancestros. Cada campo se valida de forma
     * independiente contra el ancestro más cercano que tenga un valor no
     * nulo para ese campo.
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
        $efectivos = $this->limitesEfectivosAncestros($tipo, $entidadId, $juegoId, $moneda);

        // validar limite_maximo: hijo ≤ padre
        if ($limiteMaximo !== null && $efectivos['limite_maximo'] !== null) {
            if ($limiteMaximo > $efectivos['limite_maximo']) {
                abort(422, "El límite máximo ({$limiteMaximo}) no puede ser mayor que el límite del nivel superior ({$efectivos['limite_maximo']}).");
            }
        }

        // validar limite_minimo: hijo ≥ padre
        if ($limiteMinimo !== null && $efectivos['limite_minimo'] !== null) {
            if ($limiteMinimo < $efectivos['limite_minimo']) {
                abort(422, "El límite mínimo ({$limiteMinimo}) no puede ser menor que el límite del nivel superior ({$efectivos['limite_minimo']}).");
            }
        }

        // validar limite_tiempo: hijo ≤ padre
        if ($limiteTiempo !== null && $efectivos['limite_tiempo'] !== null) {
            if ((int) $limiteTiempo > (int) $efectivos['limite_tiempo']) {
                abort(422, "El límite de tiempo ({$limiteTiempo}) no puede ser mayor que el límite del nivel superior ({$efectivos['limite_tiempo']}).");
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
     * Valores efectivos por campo tomados del ancestro más cercano que
     * tenga un valor no nulo para cada campo, recorriendo toda la cadena.
     *
     * @return array{limite_maximo: mixed, limite_minimo: mixed, limite_tiempo: mixed}
     */
    private function limitesEfectivosAncestros(
        string $tipo,
        int $entidadId,
        int $juegoId,
        string $moneda,
    ): array {
        $efectivos = [
            'limite_maximo' => null,
            'limite_minimo' => null,
            'limite_tiempo' => null,
        ];

        foreach ($this->participaciones->ancestros(new EntidadRef($tipo, $entidadId)) as $ancestro) {
            $limite = JuegoLimite::query()
                ->where('juego_id', $juegoId)
                ->where('entidad_tipo', $ancestro->tipo)
                ->where('entidad_id', $ancestro->id)
                ->where('moneda', $moneda)
                ->first();

            if ($limite === null) {
                continue;
            }

            foreach (array_keys($efectivos) as $campo) {
                if ($efectivos[$campo] === null && $limite->{$campo} !== null) {
                    $efectivos[$campo] = $limite->{$campo};
                }
            }

            if (! in_array(null, $efectivos, true)) {
                break;
            }
        }

        return $efectivos;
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
            abort(422, 'Cada ítem de límite debe indicar la entidad objetivo.');
        }

        if (! in_array($tipo, JuegoLimite::TIPOS, true) || $entidadId <= 0) {
            abort(422, 'La entidad objetivo del límite no es válida.');
        }

        if ($this->participaciones->entidad(new EntidadRef($tipo, $entidadId)) === null) {
            abort(422, "La entidad {$tipo} indicada no existe.");
        }

        return [$tipo, $entidadId];
    }
}
