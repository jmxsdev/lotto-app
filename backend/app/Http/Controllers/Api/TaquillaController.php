<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Http\Controllers\Controller;
use App\Models\Agencia;
use App\Models\Grupo;
use App\Models\Operador;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\ConfiguracionEntidadService;
use App\Services\JuegoLimiteService;
use App\Services\MovimientoEntidadService;
use App\Services\ParticipacionMovimientoService;
use App\Services\PerfilEntidadService;
use App\Support\Scope\AlcanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

class TaquillaController extends Controller
{
    /**
     * Safe taquilla attributes captured in audit before/after payloads.
     *
     * Timestamps, the soft-delete marker, internal columns and the device
     * secrets (`mac_address`, `device_fingerprint`) are excluded. The
     * `activation_code` stays so the recorder masks it on write.
     *
     * @var array<int, string>
     */
    private const TAQUILLA_AUDIT_FIELDS = [
        'name', 'code', 'grupo_id', 'agencia_id', 'activation_code', 'active',
        'vigencia_premios', 'tiempo_eliminacion', 'created_by',
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    private const CAMPOS_CONFIGURACION = ['vigencia_premios', 'tiempo_eliminacion'];

    private const CAMPOS_PERFIL = [
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    public function __construct(
        private readonly AlcanceService $alcance,
        private readonly AuditRecorder $audit,
        private readonly AuditScopeResolver $scopeResolver,
        private readonly ConfiguracionEntidadService $configuracion,
        private readonly PerfilEntidadService $perfil,
        private readonly MovimientoEntidadService $movimientos,
        private readonly ParticipacionMovimientoService $participacionesMovimiento,
    ) {}

    /**
     * Listar taquillas (filtradas según jerarquía)
     */
    public function index(Request $request)
    {
        // Scoping jerárquico por rol (fuente única: AlcanceService, ENTIDADES).
        // master ve solo las taquillas de sus bancas; sin bancas ve NADA.
        $query = $this->alcance->applyToEntidades(
            Taquilla::query(),
            $request->user(),
            'taquilla',
            'No tienes permiso para ver taquillas.'
        );

        // Orden descendente: la taquilla recién creada aparece primero.
        $taquillas = $query
            ->with(['grupo.banca', 'perfilEntidad', 'configuracionesEntidad'])
            ->orderByDesc('id')
            ->get();

        return response()->json($taquillas);
    }

    /**
     * Crear una nueva taquilla
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $rules = [
            'name' => 'required|string|max:255',
            'code' => 'required|string|unique:taquillas,code',
            // Defensa en profundidad (espejo de la regla del update): la API
            // genera el código en servidor e ignora el del cliente, pero si un
            // cliente enviara uno, debe ser único (nunca 500 por colisión).
            'activation_code' => 'nullable|string|unique:taquillas,activation_code',
            'grupo_id' => ['required', Rule::exists('grupos', 'id')->whereNull('deleted_at')],
            // Decisión del cliente: una taquilla SIEMPRE tiene un local asignado.
            // El rol agencia lo deriva de su sesión (merge más abajo); el resto
            // de roles (super/master/grupo/banca) deben enviarlo.
            'agencia_id' => ['required', Rule::exists('agencias', 'id')->whereNull('deleted_at')],
            'active' => 'boolean',
            'vigencia_premios' => 'nullable|integer|min:1',
            'tiempo_eliminacion' => 'nullable|integer|min:1|max:120',
            'rif' => 'nullable|string|max:20',
            'email' => 'nullable|email',
            'telefono' => 'nullable|string|max:30',
            'direccion' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:100',
            'municipio' => 'nullable|string|max:100',
            'user_name' => 'required|string|max:255',
            'user_email' => 'required|email|unique:users,email',
            'user_password' => 'required|string|min:8',
            // Create mode: límites iniciales persistidos en la misma transacción
            'limites' => 'nullable|array',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ];

        // La agencia (local) crea taquillas solo en su local: agencia_id y
        // grupo_id se derivan de su agencia (no editables; valores ajenos → 403).
        if ($user->hasRole('agencia')) {
            if (! $user->ambito()->agenciaId()) {
                return response()->json(['message' => 'No tienes una agencia asociada.'], 403);
            }
            $agencia = Agencia::find($user->ambito()->agenciaId());
            if (! $agencia) {
                return response()->json(['message' => 'Agencia no encontrada.'], 403);
            }
            if ($request->filled('agencia_id') && (int) $request->agencia_id !== (int) $user->ambito()->agenciaId()) {
                return response()->json(['message' => 'No tienes acceso a esta agencia.'], 403);
            }
            if ($request->filled('grupo_id') && (int) $request->grupo_id !== (int) $agencia->grupo_id) {
                return response()->json(['message' => 'No tienes acceso a esta agencia.'], 403);
            }
            $request->merge([
                'agencia_id' => $agencia->id,
                'grupo_id' => $agencia->grupo_id,
            ]);
            $rules['grupo_id'] = ['nullable', Rule::exists('grupos', 'id')->whereNull('deleted_at')];
        }

        $request->validate($rules);

        // Verificar acceso al grupo
        $this->authorizeGrupoAccess($user, $request->grupo_id);

        // Verificar acceso al local (si se indicó)
        $this->authorizeAgenciaAccess($user, $request->input('agencia_id'));

        // El local debe pertenecer al grupo indicado (consistencia jerárquica)
        $this->validarLocalPerteneceAlGrupo($request->input('agencia_id'), (int) $request->grupo_id);

        $grupo = Grupo::find($request->grupo_id);

        // Invariante de jerarquía: el grupo debe tener una banca viva para
        // poder derivar la banca del usuario taquilla. Un grupo sin banca
        // (o con la banca soft-deleted) es inconsistente → 422, nunca 500.
        if ($grupo->banca === null) {
            abort(422, 'El grupo no tiene una banca válida.');
        }

        // La API genera SIEMPRE el código de activación en servidor (P7):
        // cualquier valor enviado por el cliente se ignora. El panel enviaba
        // códigos hardcodeados que ya existían en prod → colisión de unique
        // (taquillas_activation_code_unique, UniqueConstraintViolationException).
        $activationCode = Str::random(16);

        $taquilla = null;
        $userCreado = null;
        [$reason, $reasonText] = $this->auditReason($request);

        DB::transaction(function () use ($request, $user, $activationCode, $reason, $reasonText, &$taquilla, &$userCreado) {
            $taquilla = Taquilla::create([
                'name' => $request->name,
                'code' => $request->code,
                'grupo_id' => $request->grupo_id,
                'agencia_id' => $request->input('agencia_id'),
                'activation_code' => $activationCode,
                // Nacimiento inactivo: el único camino legítimo a true es
                // /activar (código + MAC) o el toggle manual. El payload
                // `active` se sigue validando por compatibilidad, pero se ignora.
                'active' => false,
                'created_by' => $user->id,
            ]);

            // La configuración inicial se valida contra el padre efectivo; si
            // supera el techo, la transacción revierte.
            $this->configuracion->guardarOverrides('taquilla', $taquilla, array_filter([
                'vigencia_premios' => $request->input('vigencia_premios'),
                'tiempo_eliminacion' => $request->input('tiempo_eliminacion'),
            ], static fn (mixed $valor): bool => $valor !== null), $user, $reason, $reasonText);

            $camposPerfil = $this->camposDePerfil($request->all());

            if (array_filter($camposPerfil, static fn (mixed $valor): bool => $valor !== null) !== []) {
                $this->perfil->guardarCampos('taquilla', $taquilla, $camposPerfil, $user);
            }

            $userCreado = User::create([
                'created_by' => $user->id,
                'name' => $request->user_name,
                'email' => $request->user_email,
                'password' => Hash::make($request->user_password),
                'active' => $request->active ?? true,
            ]);

            $userCreado->assignRole('taquilla');

            // El usuario nace como operador activo de la taquilla recién creada.
            Operador::create([
                'user_id' => $userCreado->id,
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'active' => true,
            ]);

            $userCreado->unsetRelation('operador');

            // P0 fail-closed: the generated taquilla operator shares the
            // transaction with the taquilla and its limits, so a failed insert
            // rolls everything back.
            $this->audit->record(AuditAction::UserCreated, (new AuditEventData(
                action: AuditAction::UserCreated,
                entityType: 'user',
                entityId: (int) $userCreado->id,
                scope: $this->scopeResolver->forModel($userCreado),
                after: $this->taquillaUserSnapshot($userCreado),
            ))->withReason($reason, $reasonText));

            // P1 best-effort: creation evidence never blocks the taquilla.
            $this->audit->record(AuditAction::TaquillaCreated, (new AuditEventData(
                action: AuditAction::TaquillaCreated,
                entityType: 'taquilla',
                entityId: (int) $taquilla->id,
                scope: $this->scopeResolver->forModel($taquilla),
                after: $this->taquillaSnapshot($taquilla),
            ))->withReason($reason, $reasonText));

            // Límites iniciales (create mode): atómicos con la entidad.
            // Cualquier error de validación/restrictividad revierte TODO.
            if (! empty($request->limites)) {
                app(JuegoLimiteService::class)->validarItems($request->limites);
                app(JuegoLimiteService::class)->persistirParaEntidad($request->limites, 'taquilla', $taquilla->id);
            }
        });

        return response()->json([
            'taquilla' => $taquilla->load(['grupo.banca', 'perfilEntidad', 'configuracionesEntidad']),
            'user' => $userCreado->load('roles'),
        ], 201);
    }

    /**
     * Mostrar una taquilla específica
     */
    public function show(Taquilla $taquilla)
    {
        $user = auth()->user();

        $this->authorizeTaquillaAccess($user, $taquilla);

        return response()->json($taquilla->load([
            'grupo.banca', 'perfilEntidad', 'configuracionesEntidad',
        ]));
    }

    /**
     * Actualizar una taquilla
     */
    public function update(Request $request, Taquilla $taquilla)
    {
        $user = auth()->user();

        $this->authorizeTaquillaAccess($user, $taquilla);

        $request->validate([
            'name' => 'sometimes|string|max:255',
            'code' => ['sometimes', 'string', Rule::unique('taquillas')->ignore($taquilla->id)],
            'grupo_id' => ['sometimes', Rule::exists('grupos', 'id')->whereNull('deleted_at')],
            // Decisión del cliente: el local no se puede desasignar (si el campo
            // viene, debe ser un local real y no null); los PUT parciales de
            // otras pestañas (sin el campo) siguen siendo válidos.
            'agencia_id' => ['sometimes', 'required', Rule::exists('agencias', 'id')->whereNull('deleted_at')],
            'mac_address' => 'nullable|string',
            'activation_code' => 'nullable|string|unique:taquillas,activation_code,'.$taquilla->id,
            'active' => 'boolean',
            'vigencia_premios' => 'nullable|integer|min:1',
            'tiempo_eliminacion' => 'nullable|integer|min:1|max:120',
            'rif' => 'nullable|string|max:20',
            'email' => 'nullable|email',
            'telefono' => 'nullable|string|max:30',
            'direccion' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:100',
            'municipio' => 'nullable|string|max:100',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        if ($request->has('grupo_id')) {
            $this->authorizeGrupoAccess($user, $request->grupo_id);
        }

        // Asignar/desasignar el local (agencia_id) con la misma autorización
        // jerárquica que el store (F1): el rol agencia solo su local.
        if ($request->has('agencia_id')) {
            $this->authorizeAgenciaAccess($user, $request->input('agencia_id'));

            // El local debe pertenecer al grupo efectivo (el indicado o el actual)
            $grupoEfectivo = $request->filled('grupo_id') ? (int) $request->grupo_id : (int) $taquilla->grupo_id;
            $this->validarLocalPerteneceAlGrupo($request->input('agencia_id'), $grupoEfectivo);
        }

        $data = $request->only(['name', 'code', 'grupo_id', 'mac_address', 'activation_code', 'active', 'vigencia_premios', 'tiempo_eliminacion', 'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio']);

        $valoresConfiguracion = array_intersect_key($data, array_flip(self::CAMPOS_CONFIGURACION));
        $valoresPerfil = array_intersect_key($data, array_flip(self::CAMPOS_PERFIL));
        $data = array_diff_key($data, array_flip([
            ...self::CAMPOS_CONFIGURACION, ...self::CAMPOS_PERFIL,
        ]));

        // El local se asigna explícitamente; la validación (sometimes|required)
        // impide desasignarlo con null (decisión del cliente: la taquilla
        // siempre tiene local).
        if ($request->has('agencia_id')) {
            $data['agencia_id'] = $request->input('agencia_id');
        }

        // NULL = hereda del padre (columna nullable)
        $before = $this->taquillaSnapshot($taquilla);
        $grupoIdBefore = $taquilla->grupo_id !== null ? (int) $taquilla->grupo_id : null;
        $agenciaIdBefore = $taquilla->agencia_id !== null ? (int) $taquilla->agencia_id : null;
        [$reason, $reasonText] = $this->auditReason($request);

        // Cambiar grupo y/o local es un movimiento de entidad: validación +
        // recuento atómicos dentro del servicio, en la misma transacción.
        $nuevoGrupoId = $grupoIdBefore;
        $nuevaAgenciaId = $agenciaIdBefore;
        $moverPadres = false;

        if (array_key_exists('grupo_id', $data)) {
            $nuevoGrupoId = (int) $data['grupo_id'];
            $moverPadres = $moverPadres || $grupoIdBefore !== $nuevoGrupoId;
            unset($data['grupo_id']);
        }

        if (array_key_exists('agencia_id', $data)) {
            $nuevaAgenciaId = $data['agencia_id'] !== null ? (int) $data['agencia_id'] : null;
            $moverPadres = $moverPadres || $agenciaIdBefore !== $nuevaAgenciaId;
            unset($data['agencia_id']);
        }

        DB::transaction(function () use ($taquilla, $data, $valoresConfiguracion, $valoresPerfil, $before, $grupoIdBefore, $agenciaIdBefore, $reason, $reasonText, $user, $moverPadres, $nuevoGrupoId, $nuevaAgenciaId): void {
            if ($moverPadres) {
                $this->movimientos->moverTaquilla($taquilla, $nuevoGrupoId, $nuevaAgenciaId);

                $agenciaDestino = $taquilla->agencia_id !== null ? (int) $taquilla->agencia_id : null;

                if ($agenciaDestino !== null) {
                    // Diseño participaciones §C: mover la taquilla revalida su
                    // participación contra el disponible del nuevo local.
                    $this->participacionesMovimiento->mover(
                        new EntidadRef('taquilla', (int) $taquilla->id),
                        new EntidadRef('agencia', $agenciaDestino),
                        $taquilla,
                        $reason,
                        $reasonText,
                        (int) $user->id,
                    );
                }
            }

            if ($data !== []) {
                $taquilla->update($data);
            }

            if ($valoresConfiguracion !== []) {
                $this->configuracion->guardarOverrides('taquilla', $taquilla, $valoresConfiguracion, $user, $reason, $reasonText);
            }

            if ($valoresPerfil !== []) {
                $this->perfil->guardarCampos('taquilla', $taquilla, $valoresPerfil, $user);
            }

            $taquilla->unsetRelation('grupo');
            $taquilla->unsetRelation('perfilEntidad');
            $taquilla->unsetRelation('configuracionesEntidad');

            $cambios = $this->clavesCambiadas($before, $this->taquillaSnapshot($taquilla));

            // Sin fila de auditoría no hay commit: la edición de la taquilla y
            // su evidencia comparten transacción.
            $this->recordTaquillaUpdated($taquilla, $before, $reason, $reasonText, $cambios);

            // P0 fail-closed: moving the taquilla to another grupo and/or
            // agencia changes its hierarchy/access chain and requires a reason;
            // a missing reason or write failure rolls the whole update back.
            if ($moverPadres) {
                $this->audit->critical(AuditAction::TaquillaGroupChanged, (new AuditEventData(
                    action: AuditAction::TaquillaGroupChanged,
                    entityType: 'taquilla',
                    entityId: (int) $taquilla->id,
                    scope: $this->scopeResolver->forModel($taquilla),
                    before: ['grupo_id' => $grupoIdBefore, 'agencia_id' => $agenciaIdBefore],
                    after: [
                        'grupo_id' => $taquilla->grupo_id !== null ? (int) $taquilla->grupo_id : null,
                        'agencia_id' => $taquilla->agencia_id !== null ? (int) $taquilla->agencia_id : null,
                    ],
                ))->withReason($reason, $reasonText));
            }
        });

        return response()->json($taquilla->load([
            'grupo.banca', 'perfilEntidad', 'configuracionesEntidad',
        ]));
    }

    /**
     * Alternar el estado activo de una taquilla (máquina).
     * PATCH /api/taquillas/{taquilla}/toggle
     * No desregistra el dispositivo: MAC y huella permanecen intactos,
     * por lo que al reactivar no se requiere re-activación.
     */
    public function toggle(Request $request, Taquilla $taquilla)
    {
        $user = auth()->user();

        $this->authorizeTaquillaAccess($user, $taquilla);

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $activeBefore = (bool) $taquilla->active;
        $activeAfter = ! $activeBefore;
        [$reason, $reasonText] = $this->auditReason($request);

        // P0 fail-closed: a missing/invalid reason or a write failure rolls the
        // toggle back (the recorder throws AuditValidationException/AuditWriteException).
        DB::transaction(function () use ($taquilla, $activeBefore, $activeAfter, $reason, $reasonText): void {
            $taquilla->update(['active' => $activeAfter]);

            $this->audit->critical(AuditAction::TaquillaToggled, (new AuditEventData(
                action: AuditAction::TaquillaToggled,
                entityType: 'taquilla',
                entityId: (int) $taquilla->id,
                scope: $this->scopeResolver->forModel($taquilla),
                before: ['active' => $activeBefore],
                after: ['active' => $activeAfter],
            ))->withReason($reason, $reasonText));
        });

        return response()->json($taquilla->load([
            'grupo.banca', 'perfilEntidad', 'configuracionesEntidad',
        ]));
    }

    /**
     * Eliminar una taquilla
     */
    public function destroy(Request $request, Taquilla $taquilla)
    {
        $user = auth()->user();

        $this->authorizeTaquillaAccess($user, $taquilla);

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        // Verificar que no tenga apuestas (opcional)
        if ($taquilla->apuestas()->count() > 0) {
            return response()->json(['message' => 'No se puede eliminar la taquilla porque tiene apuestas asociadas.'], 422);
        }

        $before = $this->taquillaSnapshot($taquilla);
        $scope = $this->scopeResolver->forModel($taquilla);
        [$reason, $reasonText] = $this->auditReason($request);

        // P0 fail-closed: a missing/invalid reason or a write failure keeps the
        // taquilla alive (the soft delete rolls back with the transaction).
        DB::transaction(function () use ($taquilla, $before, $scope, $reason, $reasonText): void {
            $taquilla->delete();

            $this->audit->critical(AuditAction::TaquillaDeleted, (new AuditEventData(
                action: AuditAction::TaquillaDeleted,
                entityType: 'taquilla',
                entityId: (int) $taquilla->id,
                scope: $scope,
                before: $before,
            ))->withReason($reason, $reasonText));
        });

        return response()->json(['message' => 'Taquilla eliminada correctamente.']);
    }

    // --- Métodos de auditoría ---

    /**
     * @return array{0: AuditReason|null, 1: string|null}
     */
    private function auditReason(Request $request): array
    {
        $code = $request->input('reason_code');
        $text = $request->input('reason_text');

        return [
            is_string($code) ? AuditReason::tryFrom($code) : null,
            is_string($text) ? $text : null,
        ];
    }

    /**
     * Record the `taquilla.updated` event for the fields that actually
     * changed, when at least one auditable field changed.
     *
     * The row must be persisted: without it the surrounding transaction rolls
     * back and the client receives the recorder's own error.
     *
     * @param  array<int, string>|null  $cambios  Claves ya capturadas cuando el
     *                                            update se partió en varias
     *                                            escrituras (move + resto).
     */
    private function recordTaquillaUpdated(
        Taquilla $taquilla,
        array $before,
        ?AuditReason $reason,
        ?string $reasonText,
        ?array $cambios = null,
    ): void {
        $auditedKeys = array_values(array_intersect(
            $cambios ?? array_keys($taquilla->getChanges()),
            self::TAQUILLA_AUDIT_FIELDS,
        ));

        if ($auditedKeys === []) {
            return;
        }

        $this->audit->criticalPersisted(AuditAction::TaquillaUpdated, (new AuditEventData(
            action: AuditAction::TaquillaUpdated,
            entityType: 'taquilla',
            entityId: (int) $taquilla->id,
            scope: $this->scopeResolver->forModel($taquilla),
            before: Arr::only($before, $auditedKeys),
            after: Arr::only($this->taquillaSnapshot($taquilla), $auditedKeys),
        ))->withReason($reason, $reasonText));
    }

    /**
     * Safe taquilla snapshot: no timestamps, no soft-delete marker, no device
     * secrets. `activation_code` is included so the recorder masks it on write.
     *
     * @return array<string, mixed>
     */
    private function taquillaSnapshot(Taquilla $taquilla): array
    {
        return $taquilla->only(self::TAQUILLA_AUDIT_FIELDS);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function camposDePerfil(array $datos): array
    {
        return array_intersect_key($datos, array_flip(self::CAMPOS_PERFIL));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<int, string>
     */
    private function clavesCambiadas(array $before, array $after): array
    {
        $cambios = [];

        foreach ($before as $campo => $valor) {
            if (! array_key_exists($campo, $after) || $after[$campo] !== $valor) {
                $cambios[] = $campo;
            }
        }

        return $cambios;
    }

    /**
     * Safe snapshot of the operator generated alongside a taquilla. Roles come
     * from Spatie; the password hash is never read here.
     *
     * @return array<string, mixed>
     */
    private function taquillaUserSnapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'active' => (bool) $user->active,
            'banca_id' => $user->ambito()->bancaId(),
            'grupo_id' => $user->ambito()->grupoId(),
            'agencia_id' => $user->ambito()->agenciaId(),
            'taquilla_id' => $user->ambito()->taquillaId(),
            'created_by' => $user->created_by,
            'roles' => $user->getRoleNames()->all(),
        ];
    }

    // --- Métodos de autorización ---

    /**
     * Validar que el local (agencia_id) pertenezca al grupo indicado.
     * Un local de otro grupo es un estado inconsistente de la jerarquía.
     */
    private function validarLocalPerteneceAlGrupo(?int $agenciaId, int $grupoId): void
    {
        if ($agenciaId === null) {
            return;
        }

        $agencia = Agencia::find($agenciaId);
        if (! $agencia) {
            abort(422, 'El local no existe o fue eliminado.');
        }

        if ((int) $agencia->grupo_id !== $grupoId) {
            abort(422, 'El local no pertenece al grupo indicado.');
        }
    }

    private function authorizeGrupoAccess($user, $grupoId)
    {
        $grupo = Grupo::find($grupoId);
        if (! $grupo) {
            abort(404, 'Grupo no encontrado.');
        }

        // Super Master solo dentro de su árbol (D-02)
        if ($user->hasRole('super_master')) {
            if (! $this->alcance->puedeGestionar($user, 'grupo', $grupo)) {
                abort(403, 'No tienes acceso a este grupo.');
            }

            return;
        }

        // Master solo accede a grupos de sus bancas
        if ($user->hasRole('master')) {
            if ($grupo->banca_id === null || ! $this->alcance->puedeAccederABanca($user, (int) $grupo->banca_id)) {
                abort(403, 'No tienes acceso a este grupo.');
            }

            return;
        }

        // Banca solo puede acceder a grupos de su banca
        if ($user->hasRole('banca')) {
            if (! $user->ambito()->bancaId() || $user->ambito()->bancaId() != $grupo->banca_id) {
                abort(403, 'No tienes acceso a este grupo.');
            }

            return;
        }

        // Grupo solo puede acceder a su propio grupo
        if ($user->hasRole('grupo')) {
            if (! $user->ambito()->grupoId() || $user->ambito()->grupoId() != $grupo->id) {
                abort(403, 'No tienes acceso a este grupo.');
            }

            return;
        }

        // Agencia solo puede acceder al grupo de su local
        if ($user->hasRole('agencia')) {
            if (! $user->ambito()->agenciaId() || ! $grupo->agencias()->where('id', $user->ambito()->agenciaId())->exists()) {
                abort(403, 'No tienes acceso a este grupo.');
            }

            return;
        }

        abort(403, 'No tienes permiso para acceder a este grupo.');
    }

    /**
     * Verificar que el local (agencia_id) esté dentro del alcance del rol.
     */
    private function authorizeAgenciaAccess($user, ?int $agenciaId)
    {
        if ($agenciaId === null) {
            return;
        }

        $agencia = Agencia::find($agenciaId);
        if (! $agencia) {
            abort(404, 'Agencia no encontrada.');
        }

        // Super Master solo dentro de su árbol (D-02)
        if ($user->hasRole('super_master')) {
            if (! $this->alcance->puedeGestionar($user, 'agencia', $agencia)) {
                abort(403, 'No tienes acceso a esta agencia.');
            }

            return;
        }

        // Master solo accede a locales de sus bancas
        if ($user->hasRole('master')) {
            $bancaId = $agencia->grupo?->banca_id;
            if ($bancaId === null || ! $this->alcance->puedeAccederABanca($user, (int) $bancaId)) {
                abort(403, 'No tienes acceso a esta agencia.');
            }

            return;
        }

        // Banca solo accede a locales de su banca
        if ($user->hasRole('banca')) {
            if (! $user->ambito()->bancaId() || $user->ambito()->bancaId() != $agencia->grupo?->banca_id) {
                abort(403, 'No tienes acceso a esta agencia.');
            }

            return;
        }

        // Grupo solo accede a locales de su grupo
        if ($user->hasRole('grupo')) {
            if (! $user->ambito()->grupoId() || $user->ambito()->grupoId() != $agencia->grupo_id) {
                abort(403, 'No tienes acceso a esta agencia.');
            }

            return;
        }

        // Agencia solo accede a su propio local
        if ($user->hasRole('agencia')) {
            if (! $user->ambito()->agenciaId() || $user->ambito()->agenciaId() != $agencia->id) {
                abort(403, 'No tienes acceso a esta agencia.');
            }

            return;
        }

        abort(403, 'No tienes permiso para acceder a esta agencia.');
    }

    /**
     * Acotar la taquilla al alcance del actor (fuente única: AlcanceService).
     *
     * Lectura (`show`) y escritura (`update`/`toggle`/`destroy`) comparten la
     * misma matriz en este contrato: la que aplicaba el chequeo local
     * super_master|master|banca|grupo|agencia. Por eso ambas delegan en
     * `alcanceDeEntidad('taquilla')` y no en `puedeGestionar()`.
     *
     * La variante agencia→grupo de la jerarquía (regla `CIERRE_ITEM`, expuesta
     * por `puedeOperarTaquilla`/`TaquillaPolicy::operar`) NO se aplica aquí:
     * incorporarla a la escritura permitiría a una agencia operar taquillas de
     * otra agencia del mismo grupo, rompiendo la regla de #84/F1 ("la agencia
     * solo gestiona su local"). Se preserva sin ampliarla ni restringirla.
     *
     * El mensaje es el único que puede alcanzar un rol habilitado en la ruta
     * `taquillas` (super_master|master|banca|grupo|agencia); el fallback
     * "No tienes permiso para acceder a esta taquilla." solo era alcanzable
     * por roles que el middleware de ruta ya rechaza.
     */
    private function authorizeTaquillaAccess($user, Taquilla $taquilla): void
    {
        if (! $this->alcance->alcanceDeEntidad($user, 'taquilla', $taquilla)) {
            $this->alcance->denegar('No tienes acceso a esta taquilla.');
        }
    }
}
