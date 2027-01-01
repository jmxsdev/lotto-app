<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Http\Controllers\Controller;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Operador;
use App\Models\User;
use App\Services\ConfiguracionEntidadService;
use App\Services\JuegoLimiteService;
use App\Services\MarcaDesactivacionAncestroService;
use App\Services\MovimientoEntidadService;
use App\Services\ParticipacionMovimientoService;
use App\Services\PerfilEntidadService;
use App\Support\Scope\AlcanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

class GrupoController extends Controller
{
    /**
     * Safe grupo attributes captured in audit before/after payloads.
     *
     * Timestamps, the soft-delete marker and internal columns are excluded.
     *
     * @var array<int, string>
     */
    private const GRUPO_AUDIT_FIELDS = [
        'name', 'code', 'banca_id', 'active', 'monedas_permitidas',
        'vigencia_premios', 'tiempo_eliminacion', 'created_by', 'rif',
        'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    private const CAMPOS_CONFIGURACION = [
        'monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion',
    ];

    private const CAMPOS_PERFIL = [
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    public function __construct(
        private readonly AlcanceService $alcance,
        private readonly AuditRecorder $audit,
        private readonly AuditScopeResolver $scopeResolver,
        private readonly ConfiguracionEntidadService $configuracion,
        private readonly PerfilEntidadService $perfil,
        private readonly MarcaDesactivacionAncestroService $marcas,
        private readonly MovimientoEntidadService $movimientos,
        private readonly ParticipacionMovimientoService $participacionesMovimiento,
    ) {}

    /**
     * Listar grupos (filtrados según jerarquía)
     */
    public function index(Request $request)
    {
        // Scoping jerárquico por rol (fuente única: AlcanceService, ENTIDADES).
        // master ve solo los grupos de sus bancas; sin bancas ve NADA.
        $query = $this->alcance->applyToEntidades(
            Grupo::query(),
            $request->user(),
            'grupo',
            'No tienes permiso para ver grupos.'
        );

        $grupos = $query->with(['banca', 'perfilEntidad', 'configuracionesEntidad'])->get();

        return response()->json($grupos);
    }

    /**
     * Crear un nuevo grupo
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|unique:grupos,code',
            'banca_id' => 'required|exists:bancas,id',
            'active' => 'boolean',
            'user_name' => 'required|string|max:255',
            'user_email' => 'required|email|unique:users,email',
            'user_password' => 'required|string|min:8',
            'monedas_permitidas' => 'sometimes|array',
            'monedas_permitidas.bs' => 'boolean',
            'monedas_permitidas.usd' => 'boolean',
            'vigencia_premios' => 'nullable|integer|min:1',
            'tiempo_eliminacion' => 'nullable|integer|min:1|max:120',
            'rif' => 'nullable|string|max:20',
            'email' => 'nullable|email',
            'telefono' => 'nullable|string|max:30',
            'direccion' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:100',
            'municipio' => 'nullable|string|max:100',
            // Create mode: límites iniciales persistidos en la misma transacción
            'limites' => 'nullable|array',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        // Verificar que el usuario tenga acceso a la banca
        $this->authorizeBancaAccess($user, $request->banca_id);

        $grupo = null;
        $userCreado = null;
        [$reason, $reasonText] = $this->auditReason($request);

        DB::transaction(function () use ($request, $user, &$grupo, &$userCreado, $reason, $reasonText) {
            $grupo = Grupo::create([
                'name' => $request->name,
                'code' => $request->code,
                'banca_id' => $request->banca_id,
                'active' => $request->active ?? true,
                'created_by' => $user->id,
            ]);

            // La configuración inicial se valida contra el padre efectivo; si
            // supera el techo, la transacción revierte.
            $this->configuracion->guardarOverrides('grupo', $grupo, array_filter([
                'monedas_permitidas' => $request->input('monedas_permitidas'),
                'vigencia_premios' => $request->input('vigencia_premios'),
                'tiempo_eliminacion' => $request->input('tiempo_eliminacion'),
            ], static fn (mixed $valor): bool => $valor !== null), $user, $reason, $reasonText);

            $camposPerfil = $this->camposDePerfil($request->all());

            if (array_filter($camposPerfil, static fn (mixed $valor): bool => $valor !== null) !== []) {
                $this->perfil->guardarCampos('grupo', $grupo, $camposPerfil, $user);
            }

            // P1 best-effort: creation evidence never blocks the entity.
            $this->audit->record(AuditAction::GrupoCreated, (new AuditEventData(
                action: AuditAction::GrupoCreated,
                entityType: 'grupo',
                entityId: (int) $grupo->id,
                scope: $this->scopeResolver->forModel($grupo),
                after: $this->grupoSnapshot($grupo),
            ))->withReason($reason, $reasonText));

            $userCreado = User::create([
                'created_by' => $user->id,
                'name' => $request->user_name,
                'email' => $request->user_email,
                'password' => Hash::make($request->user_password),
                'active' => $request->active ?? true,
            ]);

            $userCreado->assignRole('grupo');

            // El usuario nace como operador activo del grupo recién creado.
            Operador::create([
                'user_id' => $userCreado->id,
                'entidad_tipo' => 'grupo',
                'entidad_id' => $grupo->id,
                'active' => true,
            ]);

            $userCreado->unsetRelation('operador');

            // P0 fail-closed: the generated operator shares the transaction
            // with the grupo, so a failed insert rolls everything back.
            $this->audit->record(AuditAction::UserCreated, (new AuditEventData(
                action: AuditAction::UserCreated,
                entityType: 'user',
                entityId: (int) $userCreado->id,
                scope: $this->scopeResolver->forModel($userCreado),
                after: $this->grupoUserSnapshot($userCreado),
            ))->withReason($reason, $reasonText));

            // Límites iniciales (create mode): atómicos con la entidad.
            // Cualquier error de validación/restrictividad revierte TODO.
            if (! empty($request->limites)) {
                app(JuegoLimiteService::class)->validarItems($request->limites);
                app(JuegoLimiteService::class)->persistirParaEntidad($request->limites, 'grupo', $grupo->id);
            }
        });

        return response()->json([
            'grupo' => $grupo->load(['banca', 'perfilEntidad', 'configuracionesEntidad']),
            'user' => $userCreado->load('roles'),
        ], 201);
    }

    /**
     * Mostrar un grupo específico
     */
    public function show(Grupo $grupo)
    {
        $user = auth()->user();

        // Lectura acotada al alcance del rol (fuente única: AlcanceService, ENTIDADES).
        $this->authorizeGrupoAccess($user, $grupo);

        return response()->json($grupo->load([
            'banca', 'taquillas', 'perfilEntidad', 'configuracionesEntidad',
        ]));
    }

    /**
     * Actualizar un grupo
     */
    public function update(Request $request, Grupo $grupo)
    {
        $user = auth()->user();

        // Escritura acotada al alcance de gestión del rol (AlcanceService, ENTIDADES).
        $this->authorizeGestion($user, $grupo);

        $request->validate([
            'name' => 'sometimes|string|max:255',
            'code' => ['sometimes', 'string', Rule::unique('grupos')->ignore($grupo->id)],
            'banca_id' => 'sometimes|exists:bancas,id',
            'active' => 'boolean',
            'monedas_permitidas' => 'sometimes|array',
            'monedas_permitidas.bs' => 'boolean',
            'monedas_permitidas.usd' => 'boolean',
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

        if ($request->has('banca_id')) {
            $this->authorizeBancaAccess($user, $request->banca_id);
        }

        $data = $request->only(['name', 'code', 'banca_id', 'active', 'monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion', 'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio']);

        $valoresConfiguracion = array_intersect_key($data, array_flip(self::CAMPOS_CONFIGURACION));
        $valoresPerfil = array_intersect_key($data, array_flip(self::CAMPOS_PERFIL));
        $data = array_diff_key($data, array_flip([
            ...self::CAMPOS_CONFIGURACION, ...self::CAMPOS_PERFIL,
        ]));

        $before = $this->grupoSnapshot($grupo);
        $bancaIdBefore = $grupo->banca_id !== null ? (int) $grupo->banca_id : null;
        [$reason, $reasonText] = $this->auditReason($request);

        // Cambiar de banca es un movimiento de entidad: validación + recuento
        // atómicos dentro del servicio, en la misma transacción del update.
        $nuevaBancaId = null;
        $moverBanca = false;

        if (array_key_exists('banca_id', $data)) {
            $nuevaBancaId = (int) $data['banca_id'];
            $moverBanca = $bancaIdBefore !== $nuevaBancaId;
            unset($data['banca_id']);
        }

        DB::transaction(function () use ($grupo, $data, $valoresConfiguracion, $valoresPerfil, $before, $bancaIdBefore, $reason, $reasonText, $user, $moverBanca, $nuevaBancaId): void {
            if ($moverBanca) {
                $this->movimientos->moverGrupo($grupo, $nuevaBancaId);

                // Diseño participaciones §C: mover el grupo revalida su
                // participación contra el disponible de la nueva banca.
                $this->participacionesMovimiento->mover(
                    new EntidadRef('grupo', (int) $grupo->id),
                    new EntidadRef('banca', $nuevaBancaId),
                    $grupo,
                    $reason,
                    $reasonText,
                    (int) $user->id,
                );
            }

            if ($data !== []) {
                $grupo->update($data);
            }

            if ($valoresConfiguracion !== []) {
                $this->configuracion->guardarOverrides('grupo', $grupo, $valoresConfiguracion, $user, $reason, $reasonText);
            }

            if ($valoresPerfil !== []) {
                $this->perfil->guardarCampos('grupo', $grupo, $valoresPerfil, $user);
            }

            $grupo->unsetRelation('perfilEntidad');
            $grupo->unsetRelation('configuracionesEntidad');

            $after = $this->grupoSnapshot($grupo);
            $auditedKeys = array_values(array_intersect(
                $this->clavesCambiadas($before, $after),
                self::GRUPO_AUDIT_FIELDS,
            ));

            if ($auditedKeys !== []) {
                // Sin fila de auditoría no hay commit: la edición del grupo y
                // su evidencia comparten transacción.
                $this->audit->criticalPersisted(AuditAction::GrupoUpdated, (new AuditEventData(
                    action: AuditAction::GrupoUpdated,
                    entityType: 'grupo',
                    entityId: (int) $grupo->id,
                    scope: $this->scopeResolver->forModel($grupo),
                    before: Arr::only($before, $auditedKeys),
                    after: Arr::only($after, $auditedKeys),
                ))->withReason($reason, $reasonText));
            }

            // P0 fail-closed: moving a grupo to another banca changes access and
            // requires a reason; a missing reason or write failure rolls back.
            if ($moverBanca) {
                $this->audit->critical(AuditAction::GrupoBancaChanged, (new AuditEventData(
                    action: AuditAction::GrupoBancaChanged,
                    entityType: 'grupo',
                    entityId: (int) $grupo->id,
                    scope: $this->scopeResolver->forModel($grupo),
                    before: ['banca_id' => $bancaIdBefore],
                    after: ['banca_id' => $grupo->banca_id !== null ? (int) $grupo->banca_id : null],
                ))->withReason($reason, $reasonText));
            }
        });

        return response()->json($grupo->load(['banca', 'perfilEntidad', 'configuracionesEntidad']));
    }

    /**
     * Alternar el estado activo de un grupo.
     * PATCH /api/grupos/{grupo}/toggle
     * No propaga cambios a las agencias hijas: el activo efectivo se resuelve en runtime.
     * Sella o limpia la marca de desactivación por ancestro en su subárbol.
     */
    public function toggle(Request $request, Grupo $grupo)
    {
        $user = auth()->user();

        // Escritura acotada al alcance de gestión del rol (AlcanceService, ENTIDADES).
        $this->authorizeGestion($user, $grupo);

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $activeBefore = (bool) $grupo->active;
        $activeAfter = ! $activeBefore;
        [$reason, $reasonText] = $this->auditReason($request);

        // P0 fail-closed: a missing/invalid reason or a write failure rolls the
        // toggle back (the recorder throws AuditValidationException/AuditWriteException).
        DB::transaction(function () use ($grupo, $activeBefore, $activeAfter, $reason, $reasonText): void {
            $grupo->update(['active' => $activeAfter]);

            $contexto = $this->marcas->registrarToggle(
                MarcaDesactivacionAncestroService::TIPO_GRUPO,
                (int) $grupo->id,
                $activeAfter,
            );

            $this->audit->critical(AuditAction::GrupoToggled, (new AuditEventData(
                action: AuditAction::GrupoToggled,
                entityType: 'grupo',
                entityId: (int) $grupo->id,
                scope: $this->scopeResolver->forModel($grupo),
                before: ['active' => $activeBefore],
                after: ['active' => $activeAfter],
                context: $contexto,
            ))->withReason($reason, $reasonText));
        });

        return response()->json($grupo->load('banca'));
    }

    /**
     * Eliminar un grupo
     */
    public function destroy(Request $request, Grupo $grupo)
    {
        $user = auth()->user();

        // Escritura acotada al alcance de gestión del rol (AlcanceService, ENTIDADES).
        $this->authorizeGestion($user, $grupo);

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        // Verificar que no tenga taquillas asociadas (opcional)
        if ($grupo->taquillas()->count() > 0) {
            return response()->json(['message' => 'No se puede eliminar el grupo porque tiene taquillas asociadas.'], 422);
        }

        if ($grupo->agencias()->count() > 0) {
            return response()->json(['message' => 'No se puede eliminar el grupo porque tiene agencias asociadas.'], 422);
        }

        $before = $this->grupoSnapshot($grupo);
        $scope = $this->scopeResolver->forModel($grupo);
        [$reason, $reasonText] = $this->auditReason($request);

        // P0 fail-closed: a missing/invalid reason or a write failure keeps the
        // grupo alive (the soft delete rolls back with the transaction).
        DB::transaction(function () use ($grupo, $before, $scope, $reason, $reasonText): void {
            $grupo->delete();

            $this->audit->critical(AuditAction::GrupoDeleted, (new AuditEventData(
                action: AuditAction::GrupoDeleted,
                entityType: 'grupo',
                entityId: (int) $grupo->id,
                scope: $scope,
                before: $before,
            ))->withReason($reason, $reasonText));
        });

        return response()->json(['message' => 'Grupo eliminado correctamente.']);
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
     * Safe grupo snapshot: no timestamps, no soft-delete marker, no secrets.
     *
     * @return array<string, mixed>
     */
    private function grupoSnapshot(Grupo $grupo): array
    {
        return $grupo->only(self::GRUPO_AUDIT_FIELDS);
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
     * Safe snapshot of the operator generated alongside a grupo. Roles come
     * from Spatie; the password hash is never read here.
     *
     * @return array<string, mixed>
     */
    private function grupoUserSnapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'active' => (bool) $user->active,
            'banca_id' => $user->ambito()->bancaId(),
            'grupo_id' => $user->ambito()->grupoId(),
            'created_by' => $user->created_by,
            'roles' => $user->getRoleNames()->all(),
        ];
    }

    // --- Métodos de validación ---

    /**
     * Validar que las monedas del grupo no habiliten una moneda
     * que la banca tiene deshabilitada.
     */

    // --- Métodos de autorización ---

    private function authorizeBancaAccess($user, $bancaId)
    {
        // Super Master solo dentro de su árbol (D-02)
        if ($user->hasRole('super_master')) {
            $banca = Banca::find($bancaId);

            if (! $banca || ! $this->alcance->puedeGestionar($user, 'banca', $banca)) {
                abort(403, 'No tienes acceso a esta banca.');
            }

            return;
        }

        // Master solo puede gestionar sus bancas
        if ($user->hasRole('master')) {
            if (! $this->alcance->puedeAccederABanca($user, (int) $bancaId)) {
                abort(403, 'No tienes acceso a esta banca.');
            }

            return;
        }

        // Banca solo puede gestionar su propia banca
        if ($user->hasRole('banca')) {
            if (! $user->ambito()->bancaId() || $user->ambito()->bancaId() != $bancaId) {
                abort(403, 'No tienes acceso a esta banca.');
            }

            return;
        }

        // Otros roles no pueden
        abort(403, 'No tienes permiso para gestionar esta banca.');
    }

    /**
     * Lectura acotada al alcance del rol (fuente única: AlcanceService, ENTIDADES).
     */
    private function authorizeGrupoAccess($user, Grupo $grupo): void
    {
        if (! $this->alcance->alcanceDeEntidad($user, 'grupo', $grupo)) {
            abort(403, 'No tienes acceso a este grupo.');
        }
    }

    /**
     * Escritura acotada al alcance de gestión del rol (AlcanceService, ENTIDADES).
     */
    private function authorizeGestion($user, Grupo $grupo): void
    {
        if (! $this->alcance->puedeGestionar($user, 'grupo', $grupo)) {
            abort(403, 'No tienes acceso a este grupo.');
        }
    }
}
