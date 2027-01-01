<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Http\Controllers\Controller;
use App\Models\Banca;
use App\Models\Master;
use App\Models\Operador;
use App\Models\User;
use App\Services\ConfiguracionEntidadService;
use App\Services\JuegoLimiteService;
use App\Services\MarcaDesactivacionAncestroService;
use App\Services\MovimientoEntidadService;
use App\Services\ParticipacionMovimientoService;
use App\Services\PerfilEntidadService;
use App\Support\Scope\AlcanceService;
use App\Support\Scope\UsuariosPorOperador;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

class BancaController extends Controller
{
    /**
     * Safe banca attributes captured in audit before/after payloads.
     *
     * Timestamps, the soft-delete marker and internal columns are excluded.
     *
     * @var array<int, string>
     */
    private const BANCA_AUDIT_FIELDS = [
        'name', 'code', 'config', 'monedas_permitidas', 'vigencia_premios',
        'tiempo_eliminacion', 'active', 'created_by', 'master_id', 'rif',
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

    public function index(Request $request)
    {
        $user = $request->user();

        $query = Banca::query()
            ->withCount('grupos')
            ->with(['master', 'perfilEntidad', 'configuracionesEntidad']);

        // Scoping jerárquico por rol (fuente única: AlcanceService, ENTIDADES).
        // master ve solo las bancas que administra; sin bancas ve NADA.
        $query = $this->alcance->applyToEntidades(
            $query,
            $user,
            'banca',
            'No tienes permiso para ver bancas.'
        );

        $bancas = $query->get();

        // Los usuarios de una banca son los que operan su subárbol.
        $bancas->each(fn (Banca $banca) => $banca->setAttribute(
            'users_count',
            $this->usuariosDeBanca($banca)->count(),
        ));

        return response()->json($bancas);
    }

    public function store(Request $request)
    {
        $authUser = $request->user();

        if ($authUser->hasRole('banca')) {
            return response()->json(['message' => 'No puedes crear bancas.'], 403);
        }

        // D-02: el super solo crea bancas bajo masters de su árbol; sin
        // operador activo no tiene árbol. Se verifica antes de validar:
        // un actor fuera de alcance recibe 403, nunca 422.
        if ($authUser->hasRole('super_master')) {
            $this->autorizarMasterDeSuper(
                $authUser,
                $request->filled('master_id') ? (int) $request->master_id : null,
            );
        }

        $creadorEsMaster = $authUser->hasRole('master');

        $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|unique:bancas,code',
            'config' => 'nullable|array',
            'active' => 'boolean',
            'monedas_permitidas' => 'sometimes|array',
            'monedas_permitidas.bs' => 'boolean',
            'monedas_permitidas.usd' => 'boolean',
            'vigencia_premios' => 'nullable|integer|min:1',
            'tiempo_eliminacion' => 'nullable|integer|min:1|max:120',
            // Toda banca tiene master: el creador que no es master debe
            // indicar uno; el creador master queda con su propia entidad.
            'master_id' => $creadorEsMaster
                ? ['nullable', 'exists:masters,id']
                : ['required', 'exists:masters,id'],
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
        ]);

        // Si el creador es un master, la banca queda administrada por su
        // entidad master; si no, se usa el master_id del request. Un creador
        // master sin entidad asociada se rechaza con 422 antes de escribir.
        $masterId = $creadorEsMaster ? $this->alcance->masterIdDe($authUser) : $request->master_id;

        if ($masterId === null) {
            throw ValidationException::withMessages([
                'master_id' => 'El creador no tiene una entidad master asociada.',
            ]);
        }

        $banca = null;
        $user = null;
        [$reason, $reasonText] = $this->auditReason($request);

        DB::transaction(function () use ($request, $authUser, &$banca, &$user, $reason, $reasonText, $masterId) {
            $banca = Banca::create([
                'name' => $request->name,
                'code' => $request->code,
                'config' => $request->config,
                'active' => $request->active ?? true,
                'created_by' => $authUser->id,
                'master_id' => $masterId,
            ]);

            // La configuración inicial se valida contra el padre efectivo; si
            // supera el techo, la transacción revierte.
            $this->configuracion->guardarOverrides('banca', $banca, array_filter([
                'monedas_permitidas' => $request->input('monedas_permitidas'),
                'vigencia_premios' => $request->input('vigencia_premios'),
                'tiempo_eliminacion' => $request->input('tiempo_eliminacion'),
            ], static fn (mixed $valor): bool => $valor !== null), $authUser, $reason, $reasonText);

            $camposPerfil = $this->camposDePerfil($request->all());

            if (array_filter($camposPerfil, static fn (mixed $valor): bool => $valor !== null) !== []) {
                $this->perfil->guardarCampos('banca', $banca, $camposPerfil, $authUser);
            }

            // P1 best-effort: creation evidence never blocks the entity.
            $this->audit->record(AuditAction::BancaCreated, (new AuditEventData(
                action: AuditAction::BancaCreated,
                entityType: 'banca',
                entityId: (int) $banca->id,
                scope: $this->scopeResolver->forModel($banca),
                after: $this->bancaSnapshot($banca),
            ))->withReason($reason, $reasonText));

            $user = User::create([
                'created_by' => $authUser->id,
                'name' => $request->user_name,
                'email' => $request->user_email,
                'password' => Hash::make($request->user_password),
                'active' => $request->active ?? true,
            ]);

            $user->assignRole('banca');

            // El usuario nace como operador activo de la banca recién creada.
            Operador::create([
                'user_id' => $user->id,
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'active' => true,
            ]);

            $user->unsetRelation('operador');

            // P0 fail-closed: the generated operator shares the transaction
            // with the banca, so a failed insert rolls everything back.
            $this->audit->record(AuditAction::UserCreated, (new AuditEventData(
                action: AuditAction::UserCreated,
                entityType: 'user',
                entityId: (int) $user->id,
                scope: $this->scopeResolver->forModel($user),
                after: $this->bancaUserSnapshot($user),
            ))->withReason($reason, $reasonText));

            // Límites iniciales (create mode): atómicos con la entidad.
            // Cualquier error de validación/restrictividad revierte TODO.
            if (! empty($request->limites)) {
                app(JuegoLimiteService::class)->validarItems($request->limites);
                app(JuegoLimiteService::class)->persistirParaEntidad($request->limites, 'banca', $banca->id);
            }
        });

        return response()->json([
            'banca' => $banca,
            'user' => $user->load('roles'),
        ], 201);
    }

    public function show(Banca $banca)
    {
        // Lectura acotada al alcance del rol (fuente única: AlcanceService, ENTIDADES).
        if (! $this->alcance->alcanceDeEntidad(auth()->user(), 'banca', $banca)) {
            return response()->json(['message' => 'No tienes permiso para ver esta banca.'], 403);
        }

        return response()->json($banca->load([
            'grupos', 'master', 'perfilEntidad', 'configuracionesEntidad',
        ])->setRelation(
            'users',
            $this->usuariosDeBanca($banca)->get(),
        ));
    }

    public function update(Request $request, Banca $banca)
    {
        $user = $request->user();

        // Escritura acotada al alcance de gestión del rol (AlcanceService, ENTIDADES).
        if (! $this->alcance->puedeGestionar($user, 'banca', $banca)) {
            return response()->json(['message' => 'No tienes permiso para modificar esta banca.'], 403);
        }

        if ($user->hasRole('banca')) {
            // Identidad y pertenencia no se reasignan desde la ficha propia.
            if ($request->hasAny(['code', 'master_id', 'active'])) {
                abort(403, 'No puedes modificar code, master_id ni active de tu banca.');
            }

            $validated = $request->validate([
                'name' => 'sometimes|string|max:255',
                'config' => 'nullable|array',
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

            $data = Arr::except($validated, ['reason_code', 'reason_text']);
        } else {
            $request->validate([
                'name' => 'sometimes|string|max:255',
                'code' => ['sometimes', 'string', Rule::unique('bancas')->ignore($banca->id)],
                'config' => 'nullable|array',
                'active' => 'boolean',
                'monedas_permitidas' => 'sometimes|array',
                'monedas_permitidas.bs' => 'boolean',
                'monedas_permitidas.usd' => 'boolean',
                'vigencia_premios' => 'nullable|integer|min:1',
                'tiempo_eliminacion' => 'nullable|integer|min:1|max:120',
                // Desvincular desaparece: presente y nulo → 422; omitido → la
                // banca conserva su master.
                'master_id' => ['sometimes', 'required', 'exists:masters,id'],
                'rif' => 'nullable|string|max:20',
                'email' => 'nullable|email',
                'telefono' => 'nullable|string|max:30',
                'direccion' => 'nullable|string|max:255',
                'estado' => 'nullable|string|max:100',
                'municipio' => 'nullable|string|max:100',
                'reason_code' => 'nullable|string|max:64',
                'reason_text' => 'nullable|string|max:500',
            ]);

            $data = $request->only(['name', 'code', 'config', 'active', 'monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion', 'master_id', 'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio']);
        }

        $valoresConfiguracion = array_intersect_key($data, array_flip(self::CAMPOS_CONFIGURACION));
        $valoresPerfil = array_intersect_key($data, array_flip(self::CAMPOS_PERFIL));
        $data = array_diff_key($data, array_flip([
            ...self::CAMPOS_CONFIGURACION, ...self::CAMPOS_PERFIL,
        ]));

        $before = $this->bancaSnapshot($banca);
        [$reason, $reasonText] = $this->auditReason($request);

        // El cambio de master es un movimiento de entidad: el servicio valida
        // destino/configuración/ventas y recalcula contadores en la MISMA
        // transacción que el resto del update. La validación ya rechazó el
        // destino nulo, así que aquí solo llega un master destino o nada.
        $nuevoMasterId = null;
        $moverMaster = false;

        if (array_key_exists('master_id', $data)) {
            $nuevoMasterId = (int) $data['master_id'];
            $moverMaster = (int) $banca->master_id !== $nuevoMasterId;
            unset($data['master_id']);
        }

        // D-02: el super solo mueve/reasigna bancas a masters de su árbol.
        if ($moverMaster && $user->hasRole('super_master')) {
            $this->autorizarMasterDeSuper($user, $nuevoMasterId);
        }

        // El destino también debe caer dentro del alcance de gestión del actor:
        // un master de otro árbol, o fuera del alcance del rol del actor, se
        // rechaza antes de abrir la transacción, sin tocar banca, contadores,
        // configuración ni auditoría. Un destino inexistente ya lo rechazó la
        // validación (422); si desapareciera entre la validación y este punto,
        // el movimiento lo sigue rechazando con su propio 422.
        if ($moverMaster) {
            $destino = Master::find($nuevoMasterId);

            if ($destino !== null && ! $this->alcance->puedeGestionar($user, 'master', $destino)) {
                return response()->json(['message' => 'No tienes permiso para modificar esta banca.'], 403);
            }
        }

        // Sin fila de auditoría no hay commit: la edición de la banca y su
        // evidencia comparten transacción.
        DB::transaction(function () use ($banca, $data, $valoresConfiguracion, $valoresPerfil, $before, $reason, $reasonText, $user, $moverMaster, $nuevoMasterId): void {
            if ($moverMaster) {
                $this->movimientos->moverBanca($banca, (int) $nuevoMasterId);

                // Diseño participaciones §C: el movimiento revalida la
                // participación vigente contra el nuevo master en la misma
                // transacción (422 con maximo_permitido_bps si no cabe).
                if ($nuevoMasterId !== null) {
                    $this->participacionesMovimiento->mover(
                        new EntidadRef('banca', (int) $banca->id),
                        new EntidadRef('master', $nuevoMasterId),
                        $banca,
                        $reason,
                        $reasonText,
                        (int) $user->id,
                    );
                }
            }

            if ($data !== []) {
                $banca->update($data);
            }

            if ($valoresConfiguracion !== []) {
                $this->configuracion->guardarOverrides('banca', $banca, $valoresConfiguracion, $user, $reason, $reasonText);
            }

            if ($valoresPerfil !== []) {
                $this->perfil->guardarCampos('banca', $banca, $valoresPerfil, $user);
            }

            $banca->unsetRelation('perfilEntidad');
            $banca->unsetRelation('configuracionesEntidad');

            $after = $this->bancaSnapshot($banca);
            $auditedKeys = array_values(array_intersect(
                $this->clavesCambiadas($before, $after),
                self::BANCA_AUDIT_FIELDS,
            ));

            if ($auditedKeys === []) {
                return;
            }

            $event = (new AuditEventData(
                action: AuditAction::BancaUpdated,
                entityType: 'banca',
                entityId: (int) $banca->id,
                scope: $this->scopeResolver->forModel($banca),
                before: Arr::only($before, $auditedKeys),
                after: Arr::only($after, $auditedKeys),
            ))->withReason($reason, $reasonText);

            $this->audit->criticalPersisted(AuditAction::BancaUpdated, $event);
        });

        return response()->json($banca);
    }

    /**
     * Alternar el estado activo de una banca.
     * PATCH /api/bancas/{banca}/toggle
     * No propaga cambios a entidades hijas: el activo efectivo se resuelve en runtime.
     * Sella o limpia la marca de desactivación por ancestro en su subárbol.
     */
    public function toggle(Request $request, Banca $banca)
    {
        $user = $request->user();

        // Gestión acotada (fuente única: AlcanceService, ENTIDADES).
        if (! $this->alcance->puedeGestionar($user, 'banca', $banca)) {
            return response()->json(['message' => 'No tienes permiso para modificar esta banca.'], 403);
        }

        if ($user->hasRole('banca')) {
            return response()->json(['message' => 'No puedes alternar el estado de tu propia banca.'], 403);
        }

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $activeBefore = (bool) $banca->active;
        $activeAfter = ! $activeBefore;
        [$reason, $reasonText] = $this->auditReason($request);

        // P0 fail-closed: a missing/invalid reason or a write failure rolls the
        // toggle back (the recorder throws AuditValidationException/AuditWriteException).
        DB::transaction(function () use ($banca, $activeBefore, $activeAfter, $reason, $reasonText): void {
            $banca->update(['active' => $activeAfter]);

            $contexto = $this->marcas->registrarToggle(
                MarcaDesactivacionAncestroService::TIPO_BANCA,
                (int) $banca->id,
                $activeAfter,
            );

            $event = (new AuditEventData(
                action: AuditAction::BancaToggled,
                entityType: 'banca',
                entityId: (int) $banca->id,
                scope: $this->scopeResolver->forModel($banca),
                before: ['active' => $activeBefore],
                after: ['active' => $activeAfter],
                context: $contexto,
            ))->withReason($reason, $reasonText);

            $this->audit->critical(AuditAction::BancaToggled, $event);
        });

        return response()->json($banca);
    }

    public function destroy(Request $request, Banca $banca)
    {
        $user = $request->user();

        // Gestión acotada (fuente única: AlcanceService, ENTIDADES).
        if (! $this->alcance->puedeGestionar($user, 'banca', $banca)) {
            return response()->json(['message' => 'No tienes permiso para eliminar esta banca.'], 403);
        }

        if ($user->hasRole('banca')) {
            return response()->json(['message' => 'No puedes eliminar tu propia banca.'], 403);
        }

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        if ($banca->grupos()->count() > 0) {
            return response()->json(['message' => 'No se puede eliminar la banca porque tiene grupos asociados.'], 422);
        }

        if ($this->usuariosDeBanca($banca)->exists()) {
            return response()->json(['message' => 'No se puede eliminar la banca porque tiene usuarios asociados.'], 422);
        }

        $before = $this->bancaSnapshot($banca);
        $scope = $this->scopeResolver->forModel($banca);
        [$reason, $reasonText] = $this->auditReason($request);

        // P0 fail-closed: a missing/invalid reason or a write failure keeps the
        // banca alive (the soft delete rolls back with the transaction).
        DB::transaction(function () use ($banca, $before, $scope, $reason, $reasonText): void {
            $banca->delete();

            $event = (new AuditEventData(
                action: AuditAction::BancaDeleted,
                entityType: 'banca',
                entityId: (int) $banca->id,
                scope: $scope,
                before: $before,
            ))->withReason($reason, $reasonText);

            $this->audit->critical(AuditAction::BancaDeleted, $event);
        });

        return response()->json(['message' => 'Banca eliminada correctamente.']);
    }

    // --- Helpers de auditoría ---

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
     * D-02: un super_master sin operador activo no tiene árbol (fail-closed)
     * y solo puede ubicar bancas bajo masters de su propio árbol.
     */
    private function autorizarMasterDeSuper(User $super, ?int $masterId): void
    {
        if ($super->operador === null) {
            abort(403, 'No tienes acceso a este master.');
        }

        if ($masterId === null) {
            return;
        }

        $master = Master::find($masterId);

        // Un master inexistente lo reporta la validación (422 exists), no
        // esta guarda; uno existente pero ajeno es 403 de alcance.
        if ($master !== null && ! $this->alcance->puedeGestionar($super, 'master', $master)) {
            abort(403, 'No tienes acceso a este master.');
        }
    }

    /**
     * Safe banca snapshot: no timestamps, no soft-delete marker, no secrets.
     *
     * @return array<string, mixed>
     */
    private function bancaSnapshot(Banca $banca): array
    {
        return $banca->only(self::BANCA_AUDIT_FIELDS);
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
     * Safe snapshot of the operator generated alongside a banca. Roles come
     * from Spatie; the password hash is never read here.
     *
     * @return array<string, mixed>
     */
    private function bancaUserSnapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'active' => (bool) $user->active,
            'banca_id' => $user->ambito()->bancaId(),
            'created_by' => $user->created_by,
            'roles' => $user->getRoleNames()->all(),
        ];
    }

    /**
     * Usuarios que operan la banca o alguna de sus entidades descendientes.
     *
     * @return Builder<User>
     */
    private function usuariosDeBanca(Banca $banca): Builder
    {
        return UsuariosPorOperador::deEntidad('banca', [(int) $banca->id]);
    }
}
