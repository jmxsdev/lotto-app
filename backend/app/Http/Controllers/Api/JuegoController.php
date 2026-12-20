<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScope;
use App\Audit\AuditScopeResolver;
use App\Http\Controllers\Controller;
use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Services\JuegoLimiteService;
use App\Services\JuegoPluginManager;
use App\Services\ParticipacionService;
use App\Services\PremiosConfigService;
use App\Services\PremiosEngine;
use App\Support\PremiosOficiales;
use App\Support\Scope\AlcanceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;

class JuegoController extends Controller
{
    /**
     * Claves por página de evidencia del lote. La redacción de auditoría
     * conserva hasta 100 entradas por arreglo, así que el estado anterior y
     * posterior se reparte en páginas de ese tamaño para que ninguna clave
     * quede fuera del `before`.
     */
    private const AUDITORIA_CLAVES_POR_PAGINA = 100;

    /**
     * Páginas que la redacción de auditoría conserva antes de descartar el
     * resto. El tope de claves que queda registrado es el producto de ambos.
     */
    private const AUDITORIA_PAGINAS_MAXIMAS = 100;

    public function __construct(
        private JuegoLimiteService $limites,
        private readonly AlcanceService $alcance,
        private readonly AuditRecorder $audit,
        private readonly AuditScopeResolver $scopeResolver,
        private readonly ParticipacionService $jerarquia,
    ) {}

    public function index()
    {
        $juegos = Juego::with('pluginJuego')->get();

        return response()->json($juegos);
    }

    public function show(Juego $juego)
    {
        return response()->json($juego->load('pluginJuego', 'auditoria.user'));
    }

    public function toggle(Request $request, Juego $juego)
    {
        $request->validate([
            'active' => 'required|boolean',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        $oldActive = (bool) $juego->active;
        $newActive = (bool) $request->active;

        $reasonRaw = $request->input('reason_code');
        $reason = is_string($reasonRaw) ? AuditReason::tryFrom($reasonRaw) : null;
        $reasonTextRaw = $request->input('reason_text');
        $reasonText = is_string($reasonTextRaw) ? $reasonTextRaw : null;

        // P0 fail-closed: el toggle y el plugin se revierten si la evidencia
        // de auditoría no se puede persistir.
        DB::transaction(function () use (
            $juego,
            $user,
            $oldActive,
            $newActive,
            $reason,
            $reasonText
        ): void {
            $juego->update([
                'active' => $newActive,
                'updated_by' => $user->id,
            ]);

            // Sincroniza el plugin en AMBOS sentidos: la relación `pluginJuego`
            // filtra por active=true (devuelve null al reactivar), así que se
            // actualiza por la relación sin filtro (pluginJuegos).
            $juego->pluginJuegos()->update([
                'active' => $newActive,
                'updated_by' => $user->id,
            ]);

            $event = (new AuditEventData(
                action: AuditAction::GameToggled,
                entityType: 'juego',
                entityId: (int) $juego->id,
                scope: new AuditScope,
                before: ['active' => $oldActive],
                after: ['active' => $newActive],
            ))->withReason($reason, $reasonText);

            $this->audit->critical(AuditAction::GameToggled, $event);
        });

        return response()->json($juego->load('pluginJuego', 'updatedByUser'));
    }

    public function update(Request $request, Juego $juego)
    {
        $user = $request->user();

        $request->validate([
            'name' => 'sometimes|string|max:255',
            'config' => 'nullable|array',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $changes = $request->only(['name', 'config']);

        if (empty($changes)) {
            return response()->json($juego->load('pluginJuego'));
        }

        $before = $juego->only(['name', 'config']);

        $reasonRaw = $request->input('reason_code');
        $reason = is_string($reasonRaw) ? AuditReason::tryFrom($reasonRaw) : null;
        $reasonTextRaw = $request->input('reason_text');
        $reasonText = is_string($reasonTextRaw) ? $reasonTextRaw : null;

        // P1 best-effort: una caída de auditoría no bloquea la actualización.
        DB::transaction(function () use (
            $juego,
            $user,
            $changes,
            $before,
            $reason,
            $reasonText
        ): void {
            $juego->update(array_merge($changes, ['updated_by' => $user->id]));
            $after = $juego->only(['name', 'config']);

            $event = (new AuditEventData(
                action: AuditAction::GameUpdated,
                entityType: 'juego',
                entityId: (int) $juego->id,
                scope: new AuditScope,
                before: $before,
                after: $after,
            ))->withReason($reason, $reasonText);

            $this->audit->record(AuditAction::GameUpdated, $event);
        });

        return response()->json($juego->load('pluginJuego'));
    }

    /**
     * Edición atómica de premios (D1/D2/D3, spec configuracion-premios):
     * PUT /api/v1/juegos/{juego}/premios.
     *
     * El body ES el objeto `premios` completo ({base, modalidades, comodines}).
     * Validación estricta del esquema + claves de modalidad en plugin ∪
     * catálogo oficial; el servicio hace el merge seguro, los espejos legacy
     * y la evidencia canónica `game.prizes_updated`. Solo roles
     * super_master|master (ruta).
     */
    public function updatePremios(Request $request, Juego $juego)
    {
        $user = $request->user();

        // REQ7/D3: la-ricachona (y cualquier juego sin base oficial) no tiene
        // premios configurables → 422 con mensaje claro.
        $oficial = PremiosOficiales::para($juego->slug);
        if ($oficial === null || ! isset($oficial['base'])) {
            return response()->json(['message' => 'Este juego no tiene premios oficiales configurables.'], 422);
        }

        $request->validate([
            'base' => 'required|integer|min:1',
            'modalidades' => 'sometimes|array',
            'modalidades.*' => 'integer|min:1',
            'comodines' => 'sometimes|array',
            'comodines.*.tipo' => 'required|in:flag,letra,numero,palabra',
            'comodines.*.premio_multiplo' => 'required|integer|min:1',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        // Reemplazo atómico: omitir modalidades/comodines los deja vacíos.
        $premios = $request->only(['base', 'modalidades', 'comodines']);
        $premios['modalidades'] ??= [];
        $premios['comodines'] ??= [];

        // D3: claves de modalidad válidas en plugin->obtenerModalidades() ∪
        // catálogo oficial, sin bloquear claves canónicas que el plugin no liste.
        $service = app(PremiosConfigService::class);
        $clavesValidas = $service->clavesModalidadValidas($juego);
        foreach (array_keys($premios['modalidades']) as $clave) {
            if (! in_array($clave, $clavesValidas, true)) {
                return response()->json(['message' => "La modalidad [{$clave}] no es válida para este juego."], 422);
            }
        }

        // `acumulativo` solo es válido con tipo=palabra (spec).
        foreach ($premios['comodines'] as $clave => $comodin) {
            if (! empty($comodin['acumulativo']) && ($comodin['tipo'] ?? null) !== 'palabra') {
                return response()->json(['message' => "El comodín [{$clave}] solo puede ser acumulativo con tipo 'palabra'."], 422);
            }
        }

        $reasonRaw = $request->input('reason_code');
        $reasonCode = is_string($reasonRaw) ? $reasonRaw : null;
        $reasonTextRaw = $request->input('reason_text');
        $reasonText = is_string($reasonTextRaw) ? $reasonTextRaw : null;

        $juego = $service->actualizar($juego, $premios, $user->id, $reasonCode, $reasonText);

        return response()->json($juego->load('pluginJuego', 'updatedByUser'));
    }

    public function opciones(Juego $juego)
    {
        $opciones = $juego->opciones()->get();

        if ($opciones->isEmpty()) {
            $plugin = app(JuegoPluginManager::class)->getPlugin($juego);
            if ($plugin) {
                return response()->json($plugin->obtenerOpciones());
            }
        }

        return response()->json($opciones);
    }

    public function horarios(Juego $juego)
    {
        $horarios = $juego->horarios()->get();

        if ($horarios->isEmpty()) {
            $plugin = app(JuegoPluginManager::class)->getPlugin($juego);
            if ($plugin) {
                $pluginHorarios = $plugin->obtenerHorarios();

                return response()->json(array_map(fn ($h) => ['hora' => $h], $pluginHorarios));
            }
        }

        return response()->json($horarios);
    }

    public function reglas(Juego $juego)
    {
        $plugin = app(JuegoPluginManager::class)->getPlugin($juego);

        if (! $plugin) {
            return response()->json(['message' => 'No hay plugin registrado para este juego.'], 404);
        }

        $reglas = $plugin->obtenerReglas();
        $modalidades = $plugin->obtenerModalidades();
        $config = $juego->config;
        if (is_array($config) && ! empty($config['modalidades_permitidas'])) {
            $modalidades = array_filter($modalidades, fn ($m) => in_array($m['code'], $config['modalidades_permitidas']));
        }
        $reglas['modalidades'] = array_values($modalidades);

        // F1d (D10/§3.3): expone `premios` del motor ({base, modalidades,
        // comodines} desde config.premios) de forma ADITIVA sobre las reglas
        // del plugin. El contrato previo no se rompe.
        $reglas['premios'] = app(PremiosEngine::class)->reglas($juego);

        return response()->json($reglas);
    }

    // ==================================================
    // LÍMITES POR JUEGO
    // ==================================================

    /**
     * Listar límites de un juego, filtrados por jerarquía del usuario
     * y opcionalmente por banca, grupo o taquilla.
     * GET /api/limites/{juego}?banca_id=&grupo_id=&taquilla_id=
     */
    public function limites(Request $request, Juego $juego)
    {
        $user = $request->user();

        if (! $user->hasAnyRole([Rol::SuperMaster->value, Rol::Master->value, Rol::Banca->value, Rol::Grupo->value, Rol::Agencia->value]) && ! $this->alcance->esActorDeSistema($user)) {
            return response()->json(['message' => 'No tienes permiso para ver límites.'], 403);
        }

        $filtros = $request->validate([
            'banca_id' => 'nullable|integer|exists:bancas,id',
            'grupo_id' => 'nullable|integer|exists:grupos,id',
            'taquilla_id' => 'nullable|integer|exists:taquillas,id',
            'entidad_tipo' => ['nullable', Rule::in(JuegoLimite::TIPOS)],
            'entidad_id' => 'nullable|integer|min:1',
        ]);

        if (isset($filtros['entidad_tipo']) xor isset($filtros['entidad_id'])) {
            abort(422, 'Los filtros entidad_tipo y entidad_id deben enviarse juntos.');
        }

        $query = JuegoLimite::where('juego_id', $juego->id)->with('entidad');

        // Alcance de filas por jerarquía del usuario (contrato LIMITES del
        // servicio: super_master > master > banca > agencia > grupo, primer
        // match gana).
        $query = $this->alcance->applyToEntidades(
            $query,
            $user,
            'limite',
            'No tienes permiso para ver límites.'
        );

        // Filtros explícitos de entidad (validados previamente). Se aplican
        // DESPUÉS del alcance jerárquico: intersectan, nunca amplían.
        if (isset($filtros['entidad_tipo'])) {
            $query->where('entidad_tipo', $filtros['entidad_tipo'])
                ->where('entidad_id', (int) $filtros['entidad_id']);
        }

        if (isset($filtros['banca_id'])) {
            $this->filtrarLimitesPorEntidad($query, 'banca', (int) $filtros['banca_id']);
        }

        if (isset($filtros['grupo_id'])) {
            $this->filtrarLimitesPorEntidad($query, 'grupo', (int) $filtros['grupo_id']);
        }

        if (isset($filtros['taquilla_id'])) {
            $this->filtrarLimitesPorEntidad($query, 'taquilla', (int) $filtros['taquilla_id']);
        }

        $limites = $query->get();

        return response()->json($limites);
    }

    /**
     * Matriz completa de límites de una entidad (banca, grupo o taquilla).
     * GET /api/limites?banca_id=|grupo_id=|taquilla_id=
     *
     * Devuelve todos los juegos activos y sus límites en UNA sola respuesta,
     * indexados por "juego_id:moneda", sin consultas por juego. Para las
     * celdas sin fila propia se resuelve el origen heredado del nivel
     * superior (taquilla → grupo → banca). El alcance del rol se aplica
     * primero: los filtros intersectan, nunca amplían.
     *
     * Modo scope: GET /api/limites?scope=masters|bancas|grupos|agencias|taquillas
     * (XOR con los filtros de entidad) devuelve la matriz de TODAS las
     * entidades del tipo visibles para el rol, indexada por
     * "entidad_id:juego_id:moneda", con `mixto` para marcar juego×moneda donde
     * las entidades difieren en si tienen fila propia. Sin origen en este modo.
     */
    public function listarLimites(Request $request)
    {
        $user = $request->user();

        if (! $user->hasAnyRole([Rol::SuperMaster->value, Rol::Master->value, Rol::Banca->value, Rol::Grupo->value, Rol::Agencia->value]) && ! $this->alcance->esActorDeSistema($user)) {
            return response()->json(['message' => 'No tienes permiso para ver límites.'], 403);
        }

        $filtros = $request->validate([
            'banca_id' => 'nullable|integer|exists:bancas,id',
            'grupo_id' => 'nullable|integer|exists:grupos,id',
            'taquilla_id' => 'nullable|integer|exists:taquillas,id',
            'entidad_tipo' => ['nullable', Rule::in(JuegoLimite::TIPOS)],
            'entidad_id' => 'nullable|integer|min:1',
            'scope' => 'nullable|in:masters,bancas,grupos,agencias,taquillas',
        ]);

        $scope = $filtros['scope'] ?? null;

        // XOR: modo scope (un tipo) vs modo entidad (una entidad)
        $entidadLegacy = array_filter([
            'banca_id' => $filtros['banca_id'] ?? null,
            'grupo_id' => $filtros['grupo_id'] ?? null,
            'taquilla_id' => $filtros['taquilla_id'] ?? null,
        ], fn ($valor) => $valor !== null);

        $entidadGenerica = null;
        if (isset($filtros['entidad_tipo']) || isset($filtros['entidad_id'])) {
            if (! isset($filtros['entidad_tipo'], $filtros['entidad_id'])) {
                abort(422, 'Los filtros entidad_tipo y entidad_id deben enviarse juntos.');
            }

            $entidadGenerica = [
                'tipo' => $filtros['entidad_tipo'],
                'id' => (int) $filtros['entidad_id'],
            ];
        }

        if ($scope !== null) {
            // Modo scope con raíz opcional (mini-alcance de pestañas):
            // scope=grupos&banca_id=X | scope=taquillas&banca_id=X | scope=taquillas&grupo_id=Y
            $raiz = null;
            if ($entidadGenerica !== null) {
                abort(422, 'El modo scope no admite filtros de entidad genérica.');
            }

            if (count($entidadLegacy) === 1) {
                if ($scope === 'bancas') {
                    abort(422, 'El alcance de bancas no admite filtro de entidad raíz.');
                }

                if ($scope === 'masters') {
                    abort(422, 'El alcance de masters no admite filtro de entidad raíz.');
                }

                $raiz = [
                    'tipo' => str_replace('_id', '', (string) array_key_first($entidadLegacy)),
                    'id' => (int) reset($entidadLegacy),
                ];
            } elseif (count($entidadLegacy) > 1) {
                abort(422, 'Solo puede combinar scope con un único filtro de entidad raíz.');
            }

            return $this->listarLimitesPorScope($user, $scope, $raiz);
        }

        if ($entidadGenerica !== null && $entidadLegacy !== []) {
            abort(422, 'Debe indicar la entidad de una sola forma: genérica o legacy.');
        }

        if ($entidadGenerica !== null) {
            $tipo = $entidadGenerica['tipo'];
            $entidadId = $entidadGenerica['id'];
        } elseif (count($entidadLegacy) === 1) {
            $tipo = str_replace('_id', '', (string) array_key_first($entidadLegacy));
            $entidadId = (int) $entidadLegacy[array_key_first($entidadLegacy)];
        } else {
            abort(422, 'Debe indicar exactamente una entidad (banca_id, grupo_id, taquilla_id o entidad_tipo/entidad_id).');
        }

        $juegos = Juego::where('active', true)
            ->with('tipoJuego:id,codigo,nombre,limites_schema')
            ->orderBy('id')
            ->get(['id', 'name', 'slug', 'type', 'tipo_id'])
            ->map(fn (Juego $juego): array => [
                'id' => $juego->id,
                'name' => $juego->name,
                'slug' => $juego->slug,
                'type' => $juego->type,
                'tipo_id' => $juego->tipo_id,
                'tipo' => $juego->tipoJuego !== null ? [
                    'codigo' => $juego->tipoJuego->codigo,
                    'nombre' => $juego->tipoJuego->nombre,
                    'limites_schema' => $juego->tipoJuego->limites_schema,
                ] : null,
            ]);
        $claves = collect($juegos)
            ->flatMap(fn ($juego) => [$juego['id'].':bs', $juego['id'].':usd'])
            ->all();

        $limites = array_fill_keys($claves, null);
        $origenes = array_fill_keys($claves, null);

        // Alcance del rol primero: fuera de la jerarquía del usuario la
        // intersección es vacía (se responde la matriz sin valores, nunca
        // se amplía el alcance).
        if (! $this->entidadDentroDelAlcance($user, $tipo, $entidadId)) {
            return response()->json([
                'data' => [
                    'juegos' => $juegos,
                    'limites' => $limites,
                    'origen' => $origenes,
                ],
            ]);
        }

        [$filas, $filasPadre] = $this->filasDeEntidad($tipo, $entidadId);

        foreach ($filas as $fila) {
            $clave = $fila->juego_id.':'.$fila->moneda;
            $limites[$clave] = $this->serializarLimite($fila);
        }

        // Origen: solo para celdas SIN fila propia en esta entidad; se
        // resuelve el ancestro más cercano con fila para el juego/moneda.
        foreach ($claves as $clave) {
            if ($limites[$clave] !== null) {
                continue; // fila propia: sin origen que heredar
            }

            $padre = $filasPadre[$clave] ?? null;
            if (! $padre) {
                continue;
            }

            $origenes[$clave] = [
                'nivel' => $padre->entidad_tipo,
                'entidad_id' => (int) $padre->entidad_id,
                'valor' => $this->valoresPresentes($padre),
            ];
        }

        return response()->json([
            'data' => [
                'juegos' => $juegos,
                'limites' => $limites,
                'origen' => $origenes,
            ],
        ]);
    }

    /**
     * Upsert de límites para un juego.
     * PUT /api/limites/{juego}
     *
     * super_master/master/banca escriben según su alcance; el rol grupo
     * solo dentro de su subárbol (su grupo y sus taquillas); el rol agencia
     * solo su propia agencia y sus taquillas. Un campo de límite con `null`
     * explícito elimina la fila (heredar del padre).
     *
     * La escritura y `game.limits_updated` (P0) comparten transacción: si la
     * evidencia no se persiste, el límite no cambia.
     */
    public function updateLimites(Request $request, Juego $juego)
    {
        $user = $request->user();

        if (! $user->hasAnyRole([Rol::SuperMaster->value, Rol::Master->value, Rol::Banca->value, Rol::Grupo->value, Rol::Agencia->value]) && ! $this->alcance->esActorDeSistema($user)) {
            return response()->json(['message' => 'No tienes permiso para configurar límites.'], 403);
        }

        $request->validate([
            'banca_id' => 'nullable|exists:bancas,id',
            'grupo_id' => 'nullable|exists:grupos,id',
            'taquilla_id' => 'nullable|exists:taquillas,id',
            'entidad_tipo' => ['nullable', Rule::in(JuegoLimite::TIPOS)],
            'entidad_id' => 'nullable|integer|min:1',
            'juego_id' => 'nullable|integer',
            'moneda' => ['required', Rule::in(['bs', 'usd'])],
            'limite_minimo' => 'nullable|numeric|min:0',
            'limite_maximo' => 'nullable|numeric|min:0',
            'limite_tiempo' => 'nullable|integer|min:0',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        // El juego de la ruta es la única fuente: un `juego_id` distinto en el
        // cuerpo permitiría validar la restrictividad contra otro padre.
        if ($request->filled('juego_id') && (int) $request->input('juego_id') !== (int) $juego->id) {
            abort(422, 'El juego_id del cuerpo no coincide con el juego de la ruta.');
        }

        // El schema del tipo de juego manda sobre las claves aceptadas.
        $this->limites->validarClavesEsquema(['juego_id' => $juego->id] + $request->all());

        [$tipo, $entidadId] = $this->resolverEntidadObjetivo($request->all());

        if ($this->modeloEntidad($tipo, $entidadId) === null) {
            abort(422, 'La entidad indicada no existe.');
        }

        $this->assertCadenaLegacyConsistente($request);

        // Verificar alcance de escritura ANTES de validar restrictividad:
        // un actor fuera de alcance recibe 403 y nunca 422 con datos del
        // padre ajeno (spec limites, "Autorización antes que validación").
        $this->authorizeEscrituraEntidad($user, $tipo, $entidadId);

        // Validar jerarquía de restricción: hijo ≤ padre
        $this->limites->validarRestrictividad(
            $tipo,
            $entidadId,
            (int) $juego->id,
            (string) $request->moneda,
            $request->limite_minimo,
            $request->limite_maximo,
            $request->limite_tiempo,
        );

        $reasonRaw = $request->input('reason_code');
        $reason = is_string($reasonRaw) ? AuditReason::tryFrom($reasonRaw) : null;
        $reasonTextRaw = $request->input('reason_text');
        $reasonText = is_string($reasonTextRaw) ? $reasonTextRaw : null;

        // Clave natural de la fila (juego × entidad × moneda): identifica el
        // límite antes y después del upsert.
        $clave = [
            'juego_id' => $juego->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidadId,
            'moneda' => $request->moneda,
        ];

        $antes = JuegoLimite::where($clave)->first();
        $before = $this->snapshotLimite($antes);

        // P0 fail-closed: el upsert/borrado del límite se revierte si la
        // evidencia de auditoría no se puede persistir.
        [$limite, $isNew] = DB::transaction(function () use (
            $clave,
            $request,
            $antes,
            $before,
            $reason,
            $reasonText
        ): array {
            $item = array_merge($clave, $request->only([
                'limite_minimo', 'limite_maximo', 'limite_tiempo',
            ]));

            $resultados = [];
            $this->limites->aplicarItemLimite($item, null, $resultados);

            // Un null explícito elimina la fila (heredar del padre): se
            // vuelve a leer para reflejar el estado final.
            $despues = JuegoLimite::where($clave)->first();
            $after = $this->snapshotLimite($despues);
            $modelo = $despues ?? $antes;

            if ($modelo !== null) {
                $event = (new AuditEventData(
                    action: AuditAction::GameLimitsUpdated,
                    entityType: 'juego_limite',
                    // Si la fila se eliminó, entity_id conserva el id de la
                    // fila borrada (último id conocido) y `context.deleted`
                    // marca que ya no existe.
                    entityId: (int) $modelo->id,
                    scope: $this->scopeResolver->forModel($modelo),
                    before: $before,
                    after: $after,
                    context: $despues === null && $antes !== null ? ['deleted' => true] : [],
                ))->withReason($reason, $reasonText);

                $this->audit->critical(AuditAction::GameLimitsUpdated, $event);
            }

            return [$despues ?? $antes, $antes === null && $despues !== null];
        });

        return response()->json($limite, $isNew ? 201 : 200);
    }

    /**
     * Upsert masivo atómico de límites.
     * POST /api/limites/batch
     *
     * Mismos roles que PUT /api/limites/{juego}: la agencia solo puede
     * apuntar a su propia agencia o a sus taquillas, ya sea en modo scope o
     * con la entidad explícita en cada ítem.
     */
    public function batchLimites(Request $request)
    {
        $user = $request->user();

        if (! $user->hasAnyRole([Rol::SuperMaster->value, Rol::Master->value, Rol::Banca->value, Rol::Grupo->value, Rol::Agencia->value]) && ! $this->alcance->esActorDeSistema($user)) {
            return response()->json(['message' => 'No tienes permiso para configuración masiva de límites.'], 403);
        }

        $request->validate([
            'scope' => 'nullable|array',
            'scope.tipo' => 'required_with:scope|in:super_master,master,banca,grupo,agencia,taquilla,masters,bancas,grupos,agencias,taquillas',
            'scope.id' => 'nullable|integer|min:1',
            'limites' => 'required|array|min:1',
            'limites.*.juego_id' => 'required|exists:juegos,id',
            'limites.*.entidad_tipo' => ['nullable', Rule::in(JuegoLimite::TIPOS)],
            'limites.*.entidad_id' => 'nullable|integer|min:1',
            'limites.*.banca_id' => 'nullable|exists:bancas,id',
            'limites.*.grupo_id' => 'nullable|exists:grupos,id',
            'limites.*.taquilla_id' => 'nullable|exists:taquillas,id',
            'limites.*.moneda' => ['required', Rule::in(['bs', 'usd'])],
            'limites.*.limite_minimo' => 'nullable|numeric|min:0',
            'limites.*.limite_maximo' => 'nullable|numeric|min:0',
            'limites.*.limite_tiempo' => 'nullable|integer|min:0',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $scope = $request->scope;
        $objetivos = null;

        if ($scope) {
            // Modo scope por tipo (plural): sin id = todas las entidades del tipo
            // visibles para el rol; con id = intersección por raíz (mini-alcance):
            //   grupos+id(banca) → grupos de esa banca
            //   taquillas+id(banca) → taquillas de esa banca
            //   taquillas+id(grupo) → taquillas de ese grupo
            // Modo scope con raíz singular (banca/grupo/taquilla + id): fan-out
            // de esa entidad hacia sus descendientes (banca → grupos+taquillas).
            if (in_array($scope['tipo'], ['masters', 'bancas', 'grupos', 'agencias', 'taquillas'], true)) {
                // El nivel masters no admite raíz: sin guarda, el id se
                // ignoraría y el alcance se ampliaría a todos los masters
                // visibles del rol.
                if ($scope['tipo'] === 'masters' && ! empty($scope['id'])) {
                    abort(422, 'El alcance de masters no admite filtro de entidad raíz.');
                }

                $objetivos = $this->expandirTipoAlcance($user, $scope['tipo'], ! empty($scope['id']) ? (int) $scope['id'] : null);
            } else {
                if (empty($scope['id'])) {
                    return response()->json([
                        'message' => 'El scope con tipo singular requiere un id de entidad.',
                    ], 422);
                }
                $objetivos = $this->expandirAlcance($user, $scope['tipo'], (int) $scope['id']);
            }

            // Modo scope: los ítems NO llevan entidades explícitas
            foreach ($request->limites as $item) {
                if (isset($item['banca_id']) || isset($item['grupo_id']) || isset($item['taquilla_id']) || isset($item['entidad_tipo']) || isset($item['entidad_id'])) {
                    return response()->json([
                        'message' => 'Cuando se usa scope, los ítems no deben incluir la entidad.',
                    ], 422);
                }
            }

            // Cada objetivo expandido debe estar dentro del alcance de
            // escritura del rol (subárbol propio).
            foreach ($objetivos as $objetivo) {
                $this->authorizeEscrituraEntidad($user, (string) $objetivo['nivel'], (int) $objetivo['id']);
            }
        } else {
            // Modo legacy: autorizar el alcance de CADA ítem antes de
            // cualquier validación de datos (tope/restrictividad). Así un
            // ítem de otro subárbol recibe 403 y nunca 422.
            foreach ($request->limites as $item) {
                [$tipoItem, $entidadItem] = $this->resolverEntidadObjetivo($item);
                $this->authorizeEscrituraEntidad($user, $tipoItem, $entidadItem);
            }
        }

        // Tope por tipo de juego (animalitos 16, tripletas 25): valida cada
        // ítem antes de persistir, después de autorizar el alcance.
        $this->limites->validarItems($request->limites);

        $reasonRaw = $request->input('reason_code');
        $reason = is_string($reasonRaw) ? AuditReason::tryFrom($reasonRaw) : null;
        $reasonTextRaw = $request->input('reason_text');
        $reasonText = is_string($reasonTextRaw) ? $reasonTextRaw : null;

        // Estado anterior y posterior completo de las claves afectadas: el
        // batch puede tocar cientos de filas y la evidencia tiene que permitir
        // reconstruir el estado previo para un rollback de datos.
        $resumen = $this->clavesAfectadasBatch($request->limites, $objetivos);
        $claves = $resumen['claves'];
        $totalClaves = $resumen['total'];
        // La evidencia solo puede quedar incompleta si el lote supera las
        // claves que caben en las páginas que conserva la redacción.
        $truncado = $totalClaves > self::AUDITORIA_CLAVES_POR_PAGINA * self::AUDITORIA_PAGINAS_MAXIMAS;

        $juegoIds = collect($request->limites)->pluck('juego_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $antes = $this->resumenLimites($claves, $juegoIds);

        $resultados = [];

        DB::transaction(function () use (
            $request,
            $objetivos,
            &$resultados,
            $claves,
            $juegoIds,
            $antes,
            $scope,
            $totalClaves,
            $truncado,
            $reason,
            $reasonText
        ): void {
            foreach ($request->limites as $item) {
                $item['juego_id'] = (int) $item['juego_id'];

                if ($objetivos === null) {
                    // Modo legacy: el alcance ya se autorizó por ítem antes
                    // de la validación; aquí solo queda restrictividad.
                    [$tipoItem, $entidadItem] = $this->resolverEntidadObjetivo($item);

                    $this->limites->validarRestrictividad(
                        $tipoItem,
                        $entidadItem,
                        $item['juego_id'],
                        $item['moneda'],
                        $item['limite_minimo'] ?? null,
                        $item['limite_maximo'] ?? null,
                        $item['limite_tiempo'] ?? null,
                    );

                    $this->limites->aplicarItemLimite($item, null, $resultados);

                    continue;
                }

                // Modo scope: aplicar a cada entidad expandida (padre-primero)
                foreach ($objetivos as $objetivo) {
                    $this->limites->aplicarItemLimite($item, $objetivo, $resultados);
                }
            }

            // Sin fila de auditoría no hay commit: el resumen posterior y su
            // evento se emiten dentro de la misma transacción del lote, así
            // que un fallo de escritura revierte el batch completo.
            $despues = $this->resumenLimites($claves, $juegoIds);

            $event = (new AuditEventData(
                action: AuditAction::GameLimitsBatchUpdated,
                entityType: 'juego_limite',
                entityId: null,
                scope: $this->scopeDeBatch($scope),
                before: $antes,
                after: $despues,
                context: [
                    'count' => $totalClaves,
                    'tracked' => count($claves),
                    'truncated' => $truncado,
                    'scope' => ! empty($scope) ? [
                        'tipo' => (string) ($scope['tipo'] ?? ''),
                        'id' => isset($scope['id']) ? (int) $scope['id'] : null,
                    ] : null,
                ],
            ))->withReason($reason, $reasonText);

            $this->audit->criticalPersisted(AuditAction::GameLimitsBatchUpdated, $event);
        });

        return response()->json($resultados, 201);
    }

    /**
     * Expandir un alcance por tipo (plural). Sin id: TODAS las entidades del
     * tipo visibles para el rol. Con id (raíz): intersección por raíz para el
     * mini-alcance de las pestañas de entidad:
     *   grupos + id(banca) → grupos de esa banca
     *   taquillas + id(banca) → taquillas de esa banca
     *   taquillas + id(grupo) → taquillas de ese grupo
     *
     * El tipo `masters` no admite raíz: el alcance es siempre el de todos los
     * masters visibles para el rol.
     *
     * @return array<int, array{nivel: string, id: int}>
     */
    private function expandirTipoAlcance($user, string $tipo, ?int $raizId = null): array
    {
        $singular = rtrim($tipo, 's'); // masters→master, bancas→banca, grupos→grupo, taquillas→taquilla

        if ($raizId !== null) {
            // Intersección por raíz: primero el alcance de rol, luego la raíz.
            $entidades = $this->entidadesVisiblesPorTipo($user, $singular, $this->resolverRaiz($singular, $tipo, $raizId));

            return $this->objetivosDesdeEntidades($entidades, $singular);
        }

        $ids = $this->alcance->idsPorTipo($user, $singular);

        $objetivos = collect($ids)
            ->filter()
            ->map(fn ($id) => ['nivel' => $singular, 'id' => (int) $id])
            ->values()
            ->all();

        if (count($objetivos) > 500) {
            abort(422, 'El alcance supera las 500 entidades. Reduzca el nivel de configuración.');
        }

        return $objetivos;
    }

    /**
     * Resolver la raíz de un alcance plural con id: para grupos la raíz es una
     * banca; para taquillas puede ser una banca o un grupo (se infiere).
     */
    private function resolverRaiz(string $singular, string $tipo, int $raizId): ?array
    {
        if ($singular === 'grupo') {
            return ['tipo' => 'banca', 'id' => $raizId];
        }

        if ($singular === 'taquilla') {
            if (Banca::whereKey($raizId)->exists()) {
                return ['tipo' => 'banca', 'id' => $raizId];
            }
            if (Grupo::whereKey($raizId)->exists()) {
                return ['tipo' => 'grupo', 'id' => $raizId];
            }
            abort(422, 'La raíz del alcance de taquillas debe ser una banca o un grupo.');
        }

        if ($singular === 'agencia') {
            if (Grupo::whereKey($raizId)->exists()) {
                return ['tipo' => 'grupo', 'id' => $raizId];
            }
            if (Banca::whereKey($raizId)->exists()) {
                return ['tipo' => 'banca', 'id' => $raizId];
            }
            abort(422, 'La raíz del alcance de agencias debe ser una banca o un grupo.');
        }

        return null;
    }

    /**
     * Convertir entidades visibles en objetivos {nivel, id} con guard de escala.
     */
    private function objetivosDesdeEntidades($entidades, string $singular): array
    {
        $objetivos = $entidades
            ->map(fn ($entidad) => ['nivel' => $singular, 'id' => (int) $entidad->id])
            ->values()
            ->all();

        if (count($objetivos) > 500) {
            abort(422, 'El alcance supera las 500 entidades. Reduzca el nivel de configuración.');
        }

        return $objetivos;
    }

    /**
     * Expandir un alcance a la lista de entidades objetivo (padre-primero).
     * banca → banca + grupos + taquillas; grupo → grupo + taquillas; taquilla → taquilla.
     *
     * @return array<int, array{nivel: string, id: int}>
     */
    private function expandirAlcance($user, string $tipo, int $id): array
    {
        $modelo = $this->modeloEntidad($tipo, $id);

        if ($modelo === null || ! $this->alcance->puedeGestionar($user, $tipo, $modelo)) {
            $this->alcance->denegar('No tienes acceso a la entidad raíz del alcance.');
        }

        $objetivos = [['nivel' => $tipo, 'id' => $id]];

        foreach ($this->jerarquia->descendientes(new EntidadRef($tipo, $id)) as $descendiente) {
            $objetivos[] = ['nivel' => $descendiente->tipo, 'id' => $descendiente->id];
        }

        if (count($objetivos) > 500) {
            abort(422, 'El alcance supera las 500 entidades. Reduzca el nivel de configuración.');
        }

        return $objetivos;
    }

    /**
     * Eliminar un límite configurado.
     * DELETE /api/limites/{limite}
     *
     * super_master/master eliminan cualquier límite; banca solo los de su
     * banca; grupo solo los de su grupo o sus taquillas; agencia solo los de
     * su agencia o sus taquillas.
     * El modelo se resuelve por binding implícito (404 si no existe).
     */
    public function destroyLimite(Request $request, JuegoLimite $limite)
    {
        $user = $request->user();

        if (! $user->hasAnyRole([Rol::SuperMaster->value, Rol::Master->value, Rol::Banca->value, Rol::Grupo->value, Rol::Agencia->value]) && ! $this->alcance->esActorDeSistema($user)) {
            return response()->json(['message' => 'No tienes permiso para eliminar límites.'], 403);
        }

        $this->authorizeEscrituraEntidad($user, (string) $limite->entidad_tipo, (int) $limite->entidad_id);

        $validated = $request->validate([
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $reason = AuditReason::from($validated['reason_code']);
        $reasonText = $validated['reason_text'] ?? null;

        // Snapshot y scope ANTES del borrado: la fila ya no existirá para
        // reconstruir la evidencia.
        $before = $this->snapshotLimite($limite);
        $scope = $this->scopeResolver->forModel($limite);
        $entityId = (int) $limite->id;

        // Sin fila de auditoría no hay commit: el borrado y su evidencia
        // comparten transacción, así que un fallo de escritura conserva el
        // límite. El motivo es obligatorio y ya fue validado antes de mutar.
        DB::transaction(function () use ($limite, $before, $scope, $entityId, $reason, $reasonText): void {
            $limite->delete();

            $event = (new AuditEventData(
                action: AuditAction::GameLimitDeleted,
                entityType: 'juego_limite',
                entityId: $entityId,
                scope: $scope,
                before: $before,
                after: null,
            ))->withReason($reason, $reasonText);

            $this->audit->criticalPersisted(AuditAction::GameLimitDeleted, $event);
        });

        return response()->json(['message' => 'Límite eliminado correctamente.']);
    }

    // ==================================================
    // MÉTODOS PRIVADOS DE AUTORIZACIÓN Y VALIDACIÓN
    // ==================================================

    /**
     * Resolver el modelo de una entidad de la jerarquía.
     */
    private function modeloEntidad(string $tipo, int $id): ?Model
    {
        return match ($tipo) {
            'super_master' => SuperMaster::find($id),
            'master' => Master::find($id),
            'banca' => Banca::find($id),
            'grupo' => Grupo::find($id),
            'agencia' => Agencia::find($id),
            'taquilla' => Taquilla::find($id),
            default => null,
        };
    }

    /**
     * Resolver la entidad objetivo de un payload: genérica o legacy.
     *
     * @return array{0: string, 1: int}
     */
    private function resolverEntidadObjetivo(array $data): array
    {
        $tieneGenerica = ! empty($data['entidad_tipo']) || ! empty($data['entidad_id']);
        $tieneLegacy = ! empty($data['banca_id']) || ! empty($data['grupo_id']) || ! empty($data['taquilla_id']);

        if ($tieneGenerica && $tieneLegacy) {
            abort(422, 'Debe indicar la entidad de una sola forma: genérica o legacy.');
        }

        if ($tieneGenerica) {
            if (empty($data['entidad_tipo']) || empty($data['entidad_id'])) {
                abort(422, 'Los campos entidad_tipo y entidad_id deben enviarse juntos.');
            }

            $tipo = (string) $data['entidad_tipo'];

            if (! in_array($tipo, JuegoLimite::TIPOS, true)) {
                abort(422, 'El tipo de entidad no es válido.');
            }

            return [$tipo, (int) $data['entidad_id']];
        }

        if (! empty($data['taquilla_id'])) {
            return ['taquilla', (int) $data['taquilla_id']];
        }

        if (! empty($data['grupo_id'])) {
            return ['grupo', (int) $data['grupo_id']];
        }

        if (! empty($data['banca_id'])) {
            return ['banca', (int) $data['banca_id']];
        }

        abort(422, 'Debe indicar la entidad objetivo del límite.');
    }

    /**
     * Autorizar la escritura de un límite según la entidad objetivo.
     */
    private function authorizeEscrituraEntidad($user, string $tipo, int $id): void
    {
        $modelo = $this->modeloEntidad($tipo, $id);

        if ($modelo === null || ! $this->alcance->puedeGestionar($user, $tipo, $modelo)) {
            abort(403, 'No tienes acceso a esta entidad.');
        }
    }

    /**
     * Si el payload usa columnas legacy, verificar que la cadena
     * banca → grupo → taquilla sea coherente.
     */
    private function assertCadenaLegacyConsistente(Request $request): void
    {
        if ($request->filled('entidad_tipo') || $request->filled('entidad_id')) {
            return;
        }

        $bancaId = $request->filled('banca_id') ? (int) $request->banca_id : null;
        $grupoId = $request->filled('grupo_id') ? (int) $request->grupo_id : null;
        $taquillaId = $request->filled('taquilla_id') ? (int) $request->taquilla_id : null;

        if ($bancaId !== null && $grupoId !== null) {
            $grupoPropio = Grupo::whereKey($grupoId)->where('banca_id', $bancaId)->exists();

            if (! $grupoPropio) {
                abort(403, 'No tienes acceso a este grupo.');
            }
        }

        if ($taquillaId !== null) {
            $taquillaPropia = Taquilla::whereKey($taquillaId)
                ->when($bancaId !== null, fn ($q) => $q->whereHas('grupo', fn ($g) => $g->where('banca_id', $bancaId)))
                ->when($grupoId !== null, fn ($q) => $q->where('grupo_id', $grupoId))
                ->exists();

            if (! $taquillaPropia) {
                abort(403, 'No tienes acceso a esta taquilla.');
            }
        }
    }

    /**
     * Filtrar límites por una entidad legacy y su subárbol (compatibilidad).
     */
    private function filtrarLimitesPorEntidad($query, string $tipo, int $id): void
    {
        if ($tipo === 'taquilla') {
            $this->whereLimitesPorEntidad($query, ['taquilla' => [$id]]);

            return;
        }

        if ($tipo === 'grupo') {
            $this->whereLimitesPorEntidad($query, [
                'grupo' => [$id],
                'agencia' => Agencia::where('grupo_id', $id)->pluck('id')->all(),
                'taquilla' => Taquilla::where('grupo_id', $id)->pluck('id')->all(),
            ]);

            return;
        }

        $grupos = Grupo::where('banca_id', $id)->pluck('id')->all();

        $this->whereLimitesPorEntidad($query, [
            'banca' => [$id],
            'grupo' => $grupos,
            'agencia' => Agencia::whereIn('grupo_id', $grupos)->pluck('id')->all(),
            'taquilla' => Taquilla::whereIn('grupo_id', $grupos)->pluck('id')->all(),
        ]);
    }

    /**
     * @param  array<string, array<int, int>>  $porTipo
     */
    private function whereLimitesPorEntidad($query, array $porTipo): void
    {
        $porTipo = array_filter($porTipo, fn (array $ids): bool => $ids !== []);

        if ($porTipo === []) {
            $query->whereRaw('1=0');

            return;
        }

        $query->where(function ($q) use ($porTipo): void {
            $primero = true;

            foreach ($porTipo as $tipo => $ids) {
                $metodo = $primero ? 'where' : 'orWhere';
                $q->{$metodo}(function ($sub) use ($tipo, $ids): void {
                    $sub->where('entidad_tipo', $tipo)
                        ->whereIn('entidad_id', array_values(array_unique($ids)));
                });
                $primero = false;
            }
        });
    }

    /**
     * Verificar que el usuario tenga acceso a la banca.
     */
    private function authorizeBancaLimitAccess($user, int $bancaId): void
    {
        if ($user->hasRole('super_master')) {
            $banca = Banca::find($bancaId);

            if (! $banca || ! $this->alcance->alcanceDeEntidad($user, 'banca', $banca)) {
                abort(403, 'No tienes acceso a esta banca.');
            }

            return;
        }

        if ($user->hasRole('master')) {
            if (! $user->masterCanAccessBanca($bancaId)) {
                abort(403, 'No tienes acceso a esta banca.');
            }

            return;
        }

        if ($user->hasRole('banca') && $user->ambito()->bancaId() == $bancaId) {
            return;
        }

        abort(403, 'No tienes acceso a esta banca.');
    }

    /**
     * Verificar el alcance de ESCRITURA de un límite para el rol.
     *
     * - super_master: todo.
     * - master: bancas que administra.
     * - banca: su propia banca y, dentro de ella, solo sus grupos y las
     *   taquillas de esos grupos (subárbol propio).
     * - grupo: su propio grupo y sus taquillas (nunca nivel banca ni otro
     *   grupo/taquilla).
     * - agencia: su propia agencia y sus taquillas (nunca ancestros ni otro
     *   local/taquilla).
     */
    // La autorización de escritura de límites vive en
    // authorizeEscrituraEntidad(): valida la entidad objetivo contra la
    // política de gestión de la jerarquía.

    /**
     * Verificar que el grupo/taquilla del payload cuelguen exactamente de la
     * banca autorizada. Evita que un actor con acceso a una banca persista
     * un límite con grupo/taquilla de otra banca (cadena incoherente).
     */
    private function assertLimiteChainWithinBanca(int $bancaId, ?int $grupoId, ?int $taquillaId): void
    {
        // El grupo del payload debe pertenecer a la banca.
        if ($grupoId !== null) {
            $grupoPropio = Grupo::whereKey($grupoId)
                ->where('banca_id', $bancaId)
                ->exists();

            if (! $grupoPropio) {
                abort(403, 'No tienes acceso a este grupo.');
            }
        }

        // La taquilla debe colgar de la banca y, si se indicó grupo,
        // pertenecer exactamente a ese grupo.
        if ($taquillaId !== null) {
            $taquillaPropia = Taquilla::whereKey($taquillaId)
                ->whereHas('grupo', fn ($q) => $q->where('banca_id', $bancaId))
                ->when($grupoId !== null, fn ($q) => $q->where('grupo_id', $grupoId))
                ->exists();

            if (! $taquillaPropia) {
                abort(403, 'No tienes acceso a esta taquilla.');
            }
        }
    }

    /**
     * ¿La fila de límite pertenece al subárbol del rol grupo (su grupo o
     * una de sus taquillas)? El nivel banca queda fuera.
     */
    private function limiteDentroDelGrupo($user, JuegoLimite $limite): bool
    {
        if ($limite->grupo_id !== null) {
            return (int) $limite->grupo_id === (int) $user->ambito()->grupoId();
        }

        if ($limite->taquilla_id !== null) {
            return Taquilla::whereKey($limite->taquilla_id)
                ->where('grupo_id', $user->ambito()->grupoId())
                ->exists();
        }

        return false;
    }

    /**
     * El rol grupo solo expande dentro de su subárbol: su propio grupo y
     * sus taquillas. Cualquier objetivo a nivel banca u otra entidad ⇒ 403.
     *
     * @param  array<int, array{nivel: string, id: int}>  $objetivos
     */
    private function assertObjetivosDentroDelGrupo($user, array $objetivos): void
    {
        foreach ($objetivos as $objetivo) {
            if ($objetivo['nivel'] === 'grupo' && (int) $objetivo['id'] === (int) $user->ambito()->grupoId()) {
                continue;
            }

            if ($objetivo['nivel'] === 'taquilla') {
                continue; // se valida en bloque abajo
            }

            abort(403, 'No tienes acceso a la entidad raíz del alcance.');
        }

        $taquillaIds = collect($objetivos)
            ->where('nivel', 'taquilla')
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        if ($taquillaIds->isEmpty()) {
            return;
        }

        $propias = Taquilla::whereIn('id', $taquillaIds)
            ->where('grupo_id', $user->ambito()->grupoId())
            ->count();

        if ($propias !== $taquillaIds->count()) {
            abort(403, 'No tienes acceso a la entidad raíz del alcance.');
        }
    }

    /**
     * ¿La entidad consultada está dentro de la jerarquía visible del rol?
     *
     * Delega en el contrato de visibilidad por entidad del servicio
     * (`alcanceDeEntidad`). Desde D-02 el super_master también resuelve por
     * árbol; un id inexistente queda fuera de alcance.
     */
    private function entidadDentroDelAlcance($user, string $tipo, int $entidadId): bool
    {
        $modelo = $this->modeloEntidad($tipo, $entidadId);

        return $modelo !== null
            && $this->alcance->alcanceDeEntidad($user, $tipo, $modelo);
    }

    /**
     * Filas propias de la entidad y filas de sus ancestros en consultas
     * constantes (sin N+1 por juego). Devuelve [filasPropias, filasPadre].
     */
    private function filasDeEntidad(string $tipo, int $entidadId): array
    {
        $propias = JuegoLimite::paraEntidad($tipo, $entidadId)->deJuegosActivos()->get();

        $ancestros = $this->jerarquia->ancestros(new EntidadRef($tipo, $entidadId));
        $filasPadre = [];

        foreach ($ancestros as $ancestro) {
            $filas = JuegoLimite::paraEntidad($ancestro->tipo, $ancestro->id)->deJuegosActivos()->get();

            foreach ($filas as $fila) {
                $clave = $fila->juego_id.':'.$fila->moneda;

                if (! isset($filasPadre[$clave])) {
                    $filasPadre[$clave] = $fila;
                }
            }
        }

        return [$propias, $filasPadre];
    }

    /**
     * Modo scope: matriz de límites de TODAS las entidades del tipo visibles
     * para el rol, indexada por "entidad_id:juego_id:moneda". Las filas se
     * traen en UNA consulta whereIn sobre la columna del nivel (sin N+1 por
     * entidad); las celdas sin fila propia quedan null. `mixto` marca cada
     * juego×moneda donde unas entidades tienen fila propia y otras no.
     */
    private function listarLimitesPorScope($user, string $scope, ?array $raiz = null): JsonResponse
    {
        $tipo = substr($scope, 0, -1); // masters → master, bancas → banca, grupos → grupo, taquillas → taquilla
        $entidades = $this->entidadesVisiblesPorTipo($user, $tipo, $raiz);
        $ids = $entidades->pluck('id');

        $juegos = Juego::where('active', true)
            ->with('tipoJuego:id,codigo,nombre,limites_schema')
            ->orderBy('id')
            ->get(['id', 'name', 'slug', 'type', 'tipo_id'])
            ->map(fn (Juego $juego): array => [
                'id' => $juego->id,
                'name' => $juego->name,
                'slug' => $juego->slug,
                'type' => $juego->type,
                'tipo_id' => $juego->tipo_id,
                'tipo' => $juego->tipoJuego !== null ? [
                    'codigo' => $juego->tipoJuego->codigo,
                    'nombre' => $juego->tipoJuego->nombre,
                    'limites_schema' => $juego->tipoJuego->limites_schema,
                ] : null,
            ]);
        $clavesJuego = collect($juegos)
            ->flatMap(fn ($juego) => [$juego['id'].':bs', $juego['id'].':usd'])
            ->all();

        $limites = [];
        $filasPorClave = [];

        foreach ($entidades as $entidad) {
            $prefijo = $entidad->id.':';
            foreach ($clavesJuego as $clave) {
                $limites[$prefijo.$clave] = null;
            }
        }

        if ($entidades->isNotEmpty()) {
            $query = JuegoLimite::where('entidad_tipo', $tipo)
                ->whereIn('entidad_id', $ids)
                ->deJuegosActivos();

            foreach ($query->get() as $fila) {
                $clave = $fila->juego_id.':'.$fila->moneda;
                $limites[$fila->entidad_id.':'.$clave] = $this->serializarLimite($fila);
                $filasPorClave[$clave] = ($filasPorClave[$clave] ?? 0) + 1;
            }
        }

        // mixto: true solo cuando las entidades del alcance NO coinciden en
        // si tienen fila propia para ese juego×moneda (unas sí, otras no).
        $total = $entidades->count();
        $mixto = [];
        foreach ($clavesJuego as $clave) {
            $conFila = $filasPorClave[$clave] ?? 0;
            $mixto[$clave] = $conFila > 0 && $conFila < $total;
        }

        return response()->json([
            'data' => [
                'juegos' => $juegos,
                'entidades' => $entidades->map(fn ($entidad) => [
                    'id' => (int) $entidad->id,
                    'name' => $entidad->name,
                    'tipo' => $tipo,
                ])->values(),
                'limites' => $limites,
                'mixto' => $mixto,
            ],
        ]);
    }

    /**
     * Entidades del tipo consultado visibles para el rol (`JUEGO_VIS`).
     *
     * Delega en `AlcanceService::entidadesVisibles`; el orden y las ramas
     * viven en el servicio, no en el controller.
     */
    private function entidadesVisiblesPorTipo($user, string $tipo, ?array $raiz = null): Collection
    {
        return $this->alcance->entidadesVisibles($user, $tipo, $raiz);
    }

    /**
     * Serializar una fila de límite con valores numéricos (la bd guarda
     * decimales; el cast decimal:2 los expone como string).
     */
    private function serializarLimite(JuegoLimite $limite): array
    {
        return [
            'id' => (int) $limite->id,
            'limite_minimo' => $limite->limite_minimo !== null ? (float) $limite->limite_minimo : null,
            'limite_maximo' => $limite->limite_maximo !== null ? (float) $limite->limite_maximo : null,
            'limite_tiempo' => $limite->limite_tiempo !== null ? (int) $limite->limite_tiempo : null,
        ];
    }

    /**
     * Solo los campos no nulos de una fila padre, para el origen heredado.
     */
    private function valoresPresentes(JuegoLimite $limite): array
    {
        $valores = [];

        foreach (['limite_minimo', 'limite_maximo'] as $campo) {
            if ($limite->{$campo} !== null) {
                $valores[$campo] = (float) $limite->{$campo};
            }
        }

        if ($limite->limite_tiempo !== null) {
            $valores['limite_tiempo'] = (int) $limite->limite_tiempo;
        }

        return $valores;
    }

    // ==================================================
    // HELPERS DE AUDITORÍA DE LÍMITES
    // ==================================================

    /**
     * Snapshot seguro de una fila de límite para evidencia: solo campos de
     * negocio (sin id ni timestamps) con los decimales como float.
     *
     * @return array<string, mixed>|null
     */
    private function snapshotLimite(?JuegoLimite $limite): ?array
    {
        if ($limite === null) {
            return null;
        }

        return [
            'juego_id' => (int) $limite->juego_id,
            'entidad_tipo' => $limite->entidad_tipo,
            'entidad_id' => (int) $limite->entidad_id,
            'banca_id' => $limite->banca_id,
            'grupo_id' => $limite->grupo_id,
            'agencia_id' => $limite->agencia_id,
            'taquilla_id' => $limite->taquilla_id,
            'moneda' => $limite->moneda,
            'limite_minimo' => $limite->limite_minimo !== null ? (float) $limite->limite_minimo : null,
            'limite_maximo' => $limite->limite_maximo !== null ? (float) $limite->limite_maximo : null,
            'limite_tiempo' => $limite->limite_tiempo !== null ? (int) $limite->limite_tiempo : null,
        ];
    }

    /**
     * Claves afectadas por un batch, derivadas de los ítems y de los
     * objetivos expandidos. Se siguen TODAS: la evidencia del lote guarda el
     * estado anterior completo para que un rollback de datos sea posible.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array{nivel: string, id: int}>|null  $objetivos
     * @return array{claves: array<string, array<string, mixed>>, total: int, truncado: bool}
     */
    private function clavesAfectadasBatch(array $items, ?array $objetivos): array
    {
        $claves = [];
        $total = 0;

        foreach ($items as $item) {
            $juegoId = (int) ($item['juego_id'] ?? 0);
            $moneda = (string) ($item['moneda'] ?? '');

            if ($objetivos === null) {
                [$tipo, $entidadId] = $this->resolverEntidadObjetivo($item);
                $cadenasItem = [['nivel' => $tipo, 'id' => $entidadId]];
            } else {
                $cadenasItem = $objetivos;
            }

            foreach ($cadenasItem as $cadena) {
                $clave = $juegoId.'|'.$cadena['nivel'].'|'.(int) $cadena['id'].'|'.$moneda;

                if (isset($claves[$clave])) {
                    continue;
                }

                $total++;

                $claves[$clave] = [
                    'juego_id' => $juegoId,
                    'entidad_tipo' => $cadena['nivel'],
                    'entidad_id' => (int) $cadena['id'],
                    'moneda' => $moneda,
                ];
            }
        }

        return [
            'claves' => $claves,
            'total' => $total,
            'truncado' => $total > count($claves),
        ];
    }

    /**
     * Estado completo de las filas afectadas por un batch, repartido en
     * páginas: cada página lleva los snapshots de las claves que tenían fila y
     * las claves que no tenían fila (revertir esas es borrar la fila que el
     * lote creó).
     *
     * @param  array<string, array<string, mixed>>  $claves
     * @param  array<int, int>  $juegoIds
     * @return array{count: int, total: int, paginas: array<int, array{items: array<int, array<string, mixed>>, claves_sin_fila: array<int, array<string, mixed>>}>}
     */
    private function resumenLimites(array $claves, array $juegoIds): array
    {
        if ($claves === [] || $juegoIds === []) {
            return ['count' => 0, 'total' => 0, 'paginas' => []];
        }

        $porTipo = [];
        foreach ($claves as $clave) {
            $porTipo[$clave['entidad_tipo']][] = $clave['entidad_id'];
        }

        $filas = JuegoLimite::whereIn('juego_id', $juegoIds)
            ->where(function ($query) use ($porTipo): void {
                $primero = true;

                foreach ($porTipo as $tipo => $ids) {
                    $metodo = $primero ? 'where' : 'orWhere';
                    $query->{$metodo}(function ($sub) use ($tipo, $ids): void {
                        $sub->where('entidad_tipo', $tipo)
                            ->whereIn('entidad_id', array_values(array_unique($ids)));
                    });
                    $primero = false;
                }
            })
            ->get();

        $encontradas = [];

        foreach ($filas as $fila) {
            $clave = (int) $fila->juego_id.'|'.$fila->entidad_tipo.'|'.(int) $fila->entidad_id.'|'.$fila->moneda;

            if (isset($claves[$clave])) {
                $encontradas[$clave] = $this->snapshotLimite($fila);
            }
        }

        $paginas = [];
        $pagina = ['items' => [], 'claves_sin_fila' => []];
        $enPagina = 0;
        $conFila = 0;

        foreach ($claves as $clave => $datos) {
            if ($enPagina === self::AUDITORIA_CLAVES_POR_PAGINA) {
                $paginas[] = $pagina;

                if (count($paginas) >= self::AUDITORIA_PAGINAS_MAXIMAS) {
                    break;
                }

                $pagina = ['items' => [], 'claves_sin_fila' => []];
                $enPagina = 0;
            }

            if (isset($encontradas[$clave])) {
                $pagina['items'][] = $encontradas[$clave];
                $conFila++;
            } else {
                $pagina['claves_sin_fila'][] = $datos;
            }

            $enPagina++;
        }

        if ($enPagina > 0 && count($paginas) < self::AUDITORIA_PAGINAS_MAXIMAS) {
            $paginas[] = $pagina;
        }

        return [
            'count' => $conFila,
            'total' => count($claves),
            'paginas' => $paginas,
        ];
    }

    /**
     * Scope de la evidencia del batch: raíz del request cuando el alcance es
     * singular (banca/grupo/taquilla); vacío para alcances plurales.
     */
    private function scopeDeBatch(?array $scope): AuditScope
    {
        $tipo = $scope['tipo'] ?? null;
        $id = isset($scope['id']) ? (int) $scope['id'] : null;

        if (! is_string($tipo) || $id === null) {
            return new AuditScope;
        }

        // Los scopes plurales son alcances masivos, no una entidad raíz.
        if (in_array($tipo, ['masters', 'bancas', 'grupos', 'agencias', 'taquillas'], true)) {
            return new AuditScope;
        }

        $modelo = $this->modeloEntidad($tipo, $id);

        return $modelo !== null ? $this->scopeResolver->forModel($modelo) : new AuditScope;
    }
}
