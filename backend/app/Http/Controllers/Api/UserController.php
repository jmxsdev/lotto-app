<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Http\Controllers\Controller;
use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Scope\AlcanceService;
use App\Support\Scope\UsuariosPorOperador;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Identidad\Domain\Excepcion\EntidadYaTieneOperadorActivo;
use Lotto\Kernel\Identidad\Domain\Excepcion\RolInmutable;

class UserController extends Controller
{
    public function __construct(
        private readonly AlcanceService $alcance,
    ) {}

    /**
     * Listar usuarios (filtrados según jerarquía y opcionalmente por entidad).
     * GET /api/users?banca_id=&grupo_id=&taquilla_id=
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $filtros = $request->validate([
            'banca_id' => 'nullable|integer|exists:bancas,id',
            'grupo_id' => 'nullable|integer|exists:grupos,id',
            'taquilla_id' => 'nullable|integer|exists:taquillas,id',
            'agencia_id' => 'nullable|integer|exists:agencias,id',
            'role' => ['nullable', Rule::in(['super_master', 'master', 'banca', 'grupo', 'agencia', 'taquilla'])],
        ]);

        // Scoping jerárquico por rol (fuente única: AlcanceService, ENTIDADES).
        // super_master ve todo; master/banca/grupo incluyen además los usuarios
        // que crearon (`created_by`); agencia ve su local; taquilla solo se ve
        // a sí misma. Los roles sin listado permitido se deniegan con 403.
        $query = $this->alcance->applyToUsuarios(
            User::query(),
            $user,
            'No tienes permisos para ver usuarios.'
        );

        // Filtros explícitos por entidad (validados previamente).
        // Se aplican DESPUÉS del alcance jerárquico: intersectan, nunca amplían.
        // Un filtro fuera del alcance del rol devuelve lista vacía (no hay fuga de datos).
        // El vínculo del usuario listado sale de su operador activo, no de columnas.
        foreach (['banca_id', 'grupo_id', 'agencia_id', 'taquilla_id'] as $clave) {
            if (isset($filtros[$clave])) {
                $this->filtrarPorEntidadDelOperador($query, substr($clave, 0, -3), (int) $filtros[$clave]);
            }
        }

        // Filtro por rol: intersección con el alcance jerárquico (nunca amplía).
        // Un master que filtre role=master solo vería masters de su árbol.
        if (isset($filtros['role'])) {
            $query->role($filtros['role']);
        }

        $users = $query->with('roles', 'bancas', 'operador.entidad')->get();

        $this->exponerEntidadesDeLosUsuarios($users);

        return response()->json($users);
    }

    /**
     * Crear un nuevo usuario.
     * Acepta vínculos de entidad (banca_id/grupo_id/taquilla_id) con
     * autorización jerárquica y derivación automática de la cadena. El usuario
     * nace con el operador activo de la entidad que se le asigna.
     */
    public function store(Request $request, AuditRecorder $recorder)
    {
        $user = $request->user();

        $request->validate([
            'user_name' => 'required|string|max:255',
            'user_email' => 'required|email|unique:users,email',
            'user_password' => 'required|string|min:8',
            'role' => ['required', Rule::in(['super_master', 'master', 'banca', 'grupo', 'agencia', 'taquilla'])],
            'active' => 'boolean',
            'banca_id' => 'nullable|exists:bancas,id',
            'grupo_id' => 'nullable|exists:grupos,id',
            'agencia_id' => 'nullable|exists:agencias,id',
            'taquilla_id' => 'nullable|exists:taquillas,id',
        ]);

        // Un master se vincula por su operador, nunca por las columnas *_id.
        $this->rejectMasterEntityBindings($request);

        // Derivar la cadena de vínculos (taquilla → grupo → banca)
        $bindings = $this->deriveEntityBindings($request);

        $data = [
            'created_by' => $user->id,
            'name' => $request->user_name,
            'email' => $request->user_email,
            'password' => Hash::make($request->user_password),
            'active' => $request->active ?? true,
        ];

        // Consistencia rol ↔ vínculo de entidad
        $this->validateRoleBindings($request->role, $bindings);

        // Verificar que el usuario autenticado pueda asignar este rol y vínculos
        $this->authorizeEntityBinding($user, $bindings, $request->role);

        // Destino del alta de un master: el super del actor, nunca el payload.
        $superDelActor = $request->role === 'master'
            ? $this->superEntityOfActor($user)
            : null;

        // Una entidad tiene un solo operador activo: el alta de un usuario
        // para una entidad ya operada se rechaza antes de escribir nada.
        if ($superDelActor === null) {
            $this->rechazarEntidadYaOperada($request->role, $bindings);
        }

        $newUser = DB::transaction(function () use ($request, $data, $bindings, $recorder, $user, $superDelActor) {
            $newUser = User::create($data);

            if ($superDelActor !== null) {
                $this->createMasterEntity($newUser, $superDelActor, $user);
            } else {
                $this->vincularOperador($newUser, $request->role, $bindings);
            }

            $newUser->syncRoles([$request->role]);

            // P0 fail-closed: the audit row shares the transaction with the
            // account, so a write failure rolls the user back.
            $recorder->record(AuditAction::UserCreated, new AuditEventData(
                action: AuditAction::UserCreated,
                entityType: 'user',
                entityId: (int) $newUser->id,
                scope: app(AuditScopeResolver::class)->forModel($newUser),
                after: $this->auditUserSnapshot($newUser),
            ));

            return $newUser;
        });

        return response()->json($newUser->load('roles', 'operador.entidad'), 201);
    }

    /**
     * Mostrar un usuario específico
     */
    public function show(User $user)
    {
        $this->authorize('view', $user);

        $user->load('roles', 'operador.entidad');

        $this->exponerEntidadesDeLosUsuarios(collect([$user]));

        return response()->json($user);
    }

    /**
     * Actualizar un usuario
     */
    public function update(Request $request, User $user, AuditRecorder $recorder)
    {
        $currentUser = auth()->user();

        // El rol de un principal de sistema no se degrada por HTTP: es un
        // error de dominio (rol inmutable), no de autorización, y se responde
        // antes de autorizar la edición para que cualquier actor reciba la
        // misma respuesta y el set de roles quede intacto.
        $this->rechazarDegradacionDePrincipalDeSistema($request, $user);

        try {
            $this->authorize('update', $user);
        } catch (AuthorizationException $e) {
            // La policy ya denegó. Si el intento es desactivar a un
            // super_master, el rechazo se responde con el contrato JSON de la
            // API; el resto de las denegaciones conserva su respuesta actual.
            if ($this->intentaDesactivar($request) && $user->hasRole('super_master')) {
                return $this->rechazoDeAutorizacion();
            }

            // Un principal de sistema es intocable para otro actor: la
            // denegación de la policy se responde con el mismo contrato JSON.
            if ($user->hasRole('system_admin')) {
                return $this->rechazoDeAutorizacion();
            }

            throw $e;
        }

        $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|unique:users,email,'.$user->id,
            'password' => 'sometimes|string|min:8',
            'role' => ['sometimes', Rule::in($this->rolesAdmitidosEnEdicion($user))],
            'active' => 'boolean',
            'banca_id' => 'nullable|exists:bancas,id',
            'grupo_id' => 'nullable|exists:grupos,id',
            'agencia_id' => 'nullable|exists:agencias,id',
            'taquilla_id' => 'nullable|exists:taquillas,id',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $data = $request->only(['name', 'email', 'active']);

        // Derivar los nuevos vínculos de entidad si se enviaron
        $bindings = $this->deriveEntityBindings($request);

        $finalRole = $request->input('role', $user->primaryRole());

        // Sin rol efectivo (ni en el request ni en Spatie) no se puede validar
        // ni autorizar la operación: fail-closed.
        if ($finalRole === null) {
            abort(403, 'El usuario no tiene un rol asignado.');
        }

        // Snapshot del set completo de roles actuales: la comparación con el rol
        // pedido es por set, no por pertenencia.
        $rolesBefore = $this->rolesActuales($user);

        // Única lectura de "¿se pide un rol distinto del actual?". El rol de un
        // usuario no cambia una vez asignado: cualquier diferencia con el set
        // actual es un error de dominio y el set queda intacto (sin colapsar);
        // reenviar el mismo rol es no-op. El rol inicial solo se fija en el alta.
        $rolSolicitado = $this->rolSolicitado($request);
        $rolDistintoDelActual = $rolSolicitado !== null && $rolesBefore !== [$rolSolicitado];

        if ($rolDistintoDelActual) {
            throw new RolInmutable($rolesBefore, $rolSolicitado);
        }

        // Con el rol ya validado, solo los vínculos pueden cambiar: primero la
        // autorización jerárquica (`canAssign` impide pares, superiores y mover
        // al usuario fuera del subárbol del actor) y después la consistencia
        // del vínculo con el rol.
        if ($bindings !== []) {
            $this->authorizeEntityBinding($currentUser, $bindings, $finalRole, $user);
        }

        if ($rolSolicitado !== null || $bindings !== []) {
            $this->validateRoleBindings($finalRole, $bindings, $user);
        }

        // Nadie desactiva a un super_master por HTTP. La denegación sale por la
        // vía de autorización de la policy y ocurre antes de abrir la
        // transacción: el rechazo no muta al usuario ni deja eventos de
        // auditoría, tampoco en una solicitud mixta con otros campos válidos.
        // `active` ausente o con forma activante no dispara el guard.
        if ($this->intentaDesactivar($request)) {
            try {
                $this->authorize('deactivate', $user);
            } catch (AuthorizationException $e) {
                return $this->rechazoDeAutorizacion();
            }
        }

        $passwordChanging = $request->filled('password');
        if ($passwordChanging) {
            $data['password'] = Hash::make($request->password);
        }

        // Snapshot before the mutation: `getOriginal()` resyncs on save.
        $beforeAttributes = $user->getAttributes();
        $activeBefore = (bool) $user->active;

        $reasonRaw = $request->input('reason_code');
        $reason = is_string($reasonRaw) ? AuditReason::tryFrom($reasonRaw) : null;
        $reasonTextRaw = $request->input('reason_text');
        $reasonText = is_string($reasonTextRaw) ? $reasonTextRaw : null;

        // P0 fail-closed: every event shares the transaction with the user
        // update, so a write failure (or a missing required reason) rolls the
        // whole mutation back.
        DB::transaction(function () use (
            $user,
            $data,
            $bindings,
            $finalRole,
            $recorder,
            $passwordChanging,
            $beforeAttributes,
            $activeBefore,
            $reason,
            $reasonText
        ): void {
            $operadorAntes = $this->entidadDelOperador($user);

            if ($bindings !== []) {
                $this->moverOperador($user, $finalRole, $bindings);
            }

            $user->update($data);

            $scope = app(AuditScopeResolver::class)->forModel($user);
            $entityId = (int) $user->id;

            // `user.updated` solo cubre cambios de identidad y de vínculo; el
            // estado de activación y la contraseña tienen sus propios eventos.
            // El rol no cambia acá: la invariante se impone antes de abrir la
            // transacción.
            $changes = $user->getChanges();
            $auditedKeys = array_intersect(array_keys($changes), ['name', 'email']);

            $operadorDespues = $this->entidadDelOperador($user);
            $movioOperador = $operadorAntes !== $operadorDespues;

            if ($auditedKeys !== [] || $movioOperador) {
                $before = Arr::only($beforeAttributes, $auditedKeys);
                $after = Arr::only($changes, $auditedKeys);

                if ($movioOperador) {
                    $before['entidad'] = $operadorAntes;
                    $after['entidad'] = $operadorDespues;
                }

                $event = (new AuditEventData(
                    action: AuditAction::UserUpdated,
                    entityType: 'user',
                    entityId: $entityId,
                    scope: $scope,
                    before: $before,
                    after: $after,
                ))->withReason($reason, $reasonText);

                $recorder->record(AuditAction::UserUpdated, $event);
            }

            if ($user->wasChanged('active')) {
                $activated = (bool) $user->active;
                $action = $activated ? AuditAction::UserActivated : AuditAction::UserDeactivated;

                $event = (new AuditEventData(
                    action: $action,
                    entityType: 'user',
                    entityId: $entityId,
                    scope: $scope,
                    before: ['active' => $activeBefore],
                    after: ['active' => $activated],
                ))->withReason($reason, $reasonText);

                $recorder->record($action, $event);
            }

            if ($passwordChanging) {
                $event = (new AuditEventData(
                    action: AuditAction::UserPasswordResetByAdmin,
                    entityType: 'user',
                    entityId: $entityId,
                    scope: $scope,
                    context: ['password_changed' => true],
                ))->withReason($reason, $reasonText);

                $recorder->record(AuditAction::UserPasswordResetByAdmin, $event);
            }
        });

        return response()->json($user->load('roles', 'operador.entidad'));
    }

    /**
     * Eliminar un usuario (super_master global; master/banca/grupo/agencia
     * solo dentro de su subárbol o sobre sus creados, siempre de rango menor).
     */
    public function destroy(Request $request, User $user, AuditRecorder $recorder)
    {
        $this->authorize('delete', $user);

        $reasonCode = $request->input('reason_code');
        $reasonText = $request->input('reason_text');

        // P0 fail-closed: a missing or invalid reason throws
        // AuditValidationException (422) inside the transaction, and the delete
        // rolls back so the user stays intact.
        DB::transaction(function () use ($user, $recorder, $reasonCode, $reasonText): void {
            $snapshot = $this->auditUserSnapshot($user);

            $user->delete();

            $event = (new AuditEventData(
                action: AuditAction::UserDeleted,
                entityType: 'user',
                entityId: (int) $user->id,
                scope: app(AuditScopeResolver::class)->forModel($user),
                before: $snapshot,
            ))->withReason(
                is_string($reasonCode) ? AuditReason::tryFrom($reasonCode) : null,
                is_string($reasonText) ? $reasonText : null,
            );

            $recorder->record(AuditAction::UserDeleted, $event);
        });

        return response()->json(['message' => 'Usuario eliminado correctamente.']);
    }

    // --- Métodos de autorización ---

    /**
     * ¿El request trae `active` con un valor que dejaría al usuario inactivo?
     *
     * La regla `boolean` solo acepta `true`, `false`, `1`, `0`, `"1"` y `"0"`:
     * las formas activantes son `true`, `1` y `"1"`. Cualquier otro valor se
     * trata como desactivante para que un valor inesperado no esquive el guard.
     */
    private function intentaDesactivar(Request $request): bool
    {
        if (! $request->has('active')) {
            return false;
        }

        return ! in_array($request->input('active'), [true, 1, '1'], true);
    }

    /**
     * Set completo de roles actuales del usuario, ordenado.
     *
     * @return array<int, string>
     */
    private function rolesActuales(User $user): array
    {
        return $user->getRoleNames()->sort()->values()->all();
    }

    /**
     * Rol pedido en la request, o null cuando no se pide ninguno.
     */
    private function rolSolicitado(Request $request): ?string
    {
        return $request->filled('role') ? (string) $request->role : null;
    }

    /**
     * Roles que la validación de `role` admite al editar un usuario.
     *
     * Son los roles de negocio de la whitelist vigente y, cuando el destino es
     * un principal de sistema, su propio rol: reenviar el mismo rol es un
     * no-op que no debe morir en validación. Cualquier otro rol —incluido
     * `system_admin` sobre un usuario de negocio— sigue fuera de la whitelist
     * y se responde 422.
     *
     * @return array<int, string>
     */
    private function rolesAdmitidosEnEdicion(User $user): array
    {
        $roles = ['super_master', 'master', 'banca', 'grupo', 'agencia', 'taquilla'];

        if ($user->hasRole('system_admin')) {
            $roles[] = 'system_admin';
        }

        return $roles;
    }

    /**
     * El rol de un principal de sistema no se degrada por HTTP: pedir un rol
     * distinto del suyo es un error de dominio de rol inmutable, con el set de
     * roles intacto y sin eventos de auditoría.
     */
    private function rechazarDegradacionDePrincipalDeSistema(Request $request, User $user): void
    {
        if (! $user->hasRole('system_admin')) {
            return;
        }

        $rolSolicitado = $this->rolSolicitado($request);
        $rolesBefore = $this->rolesActuales($user);

        if ($rolSolicitado !== null && $rolesBefore !== [$rolSolicitado]) {
            throw new RolInmutable($rolesBefore, $rolSolicitado);
        }
    }

    /**
     * Contrato JSON de la API para una denegación de la policy.
     *
     * La excepción de autorización se convierte a `AccessDeniedHttpException`
     * antes de los render callbacks globales, así que el cuerpo se normaliza
     * acá: 403 con `{"message":"No autorizado."}`.
     */
    private function rechazoDeAutorizacion(): JsonResponse
    {
        return response()->json(['message' => 'No autorizado.'], 403);
    }

    /**
     * Autorizar la creación/asignación de un usuario con un rol y unos
     * vínculos de entidad, delegando en `UserPolicy`.
     *
     * `canCreate` cubre el alta; `canAssign` cubre la edición de un usuario
     * existente (cambio de rol o de vínculos).
     */
    private function authorizeEntityBinding($currentUser, array $data, string $role, ?User $existing = null)
    {
        $policy = app(UserPolicy::class);

        $allowed = $existing === null
            ? $policy->canCreate($currentUser, $role, $data)
            : $policy->canAssign($currentUser, $role, $data, $existing);

        if (! $allowed) {
            abort(403, 'No tienes permisos para gestionar usuarios con ese rol o vínculo.');
        }
    }

    // --- Helpers de auditoría ---

    /**
     * Safe snapshot for user audit events: excludes secrets and timestamps and
     * appends the Spatie role names. The recorder still redacts PII on write.
     *
     * @return array<string, mixed>
     */
    private function auditUserSnapshot(User $user): array
    {
        return Arr::except($user->getAttributes(), [
            'password',
            'remember_token',
            'updated_at',
            'created_at',
        ]) + ['roles' => $user->getRoleNames()->all()];
    }

    // --- Helpers de vínculos ---

    /**
     * Deriva la cadena de vínculos a partir de lo enviado:
     * taquilla_id → agencia_id + banca_id + grupo_id;
     * agencia_id → banca_id + grupo_id; grupo_id → banca_id.
     * Limpia los vínculos inferiores cuando se vincula a un nivel superior.
     */
    private function deriveEntityBindings(Request $request): array
    {
        if ($request->filled('taquilla_id')) {
            $taquilla = Taquilla::find($request->taquilla_id);

            return [
                'taquilla_id' => $taquilla->id,
                'agencia_id' => $taquilla->agencia_id,
                'grupo_id' => $taquilla->grupo_id,
                'banca_id' => $taquilla->grupo->banca_id,
            ];
        }

        if ($request->filled('agencia_id')) {
            $agencia = Agencia::with('grupo')->find($request->agencia_id);

            return [
                'taquilla_id' => null,
                'agencia_id' => $agencia->id,
                'grupo_id' => $agencia->grupo_id,
                'banca_id' => $agencia->grupo?->banca_id,
            ];
        }

        if ($request->filled('grupo_id')) {
            $grupo = Grupo::find($request->grupo_id);

            return [
                'taquilla_id' => null,
                'agencia_id' => null,
                'grupo_id' => $grupo->id,
                'banca_id' => $grupo->banca_id,
            ];
        }

        if ($request->filled('banca_id')) {
            return [
                'taquilla_id' => null,
                'agencia_id' => null,
                'grupo_id' => null,
                'banca_id' => $request->banca_id,
            ];
        }

        return [];
    }

    /**
     * Un usuario master no lleva vínculo de entidad en `users`: su vínculo es
     * el operador de la entidad `masters` que se crea con el alta.
     */
    private function rejectMasterEntityBindings(Request $request): void
    {
        if ($request->input('role') !== 'master') {
            return;
        }

        $presentes = array_values(array_filter(
            ['banca_id', 'grupo_id', 'agencia_id', 'taquilla_id'],
            fn (string $key): bool => $request->has($key),
        ));

        if ($presentes === []) {
            return;
        }

        throw ValidationException::withMessages(array_fill_keys(
            $presentes,
            "Un usuario con rol 'master' no puede vincularse a una entidad: su vínculo es su operador.",
        ));
    }

    /**
     * Entidad `SuperMaster` del actor a la que se cuelga el master creado.
     * Fail-closed: sin operador activo con entidad propia no hay árbol.
     */
    private function superEntityOfActor(User $actor): SuperMaster
    {
        $entidad = $actor->operador?->entidad;

        if (! $entidad instanceof SuperMaster) {
            abort(403, 'No tienes permisos para gestionar usuarios con ese rol o vínculo.');
        }

        return $entidad;
    }

    /**
     * Crea la entidad `masters` y su operador para el usuario master recién
     * creado. El código es determinista (`M-{user_id}`) como en el seeder de
     * entidades raíz, y la entidad cuelga del super del actor.
     */
    private function createMasterEntity(User $newUser, SuperMaster $super, User $actor): void
    {
        $master = Master::create([
            'super_master_id' => $super->id,
            'name' => $newUser->name,
            'code' => 'M-'.$newUser->id,
            'active' => true,
            'created_by' => $actor->id,
        ]);

        Operador::create([
            'user_id' => $newUser->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $master->id,
            'active' => true,
        ]);
    }

    /**
     * Valida que el rol requiera (y tenga) el vínculo de entidad correspondiente:
     * banca → banca_id, grupo → grupo_id, agencia → agencia_id, taquilla → taquilla_id.
     *
     * Con vínculos en el payload, el nivel del rol tiene que venir en él: no se
     * puede mover un usuario fuera de la entidad que su rol exige.
     *
     * @param  array<string, mixed>  $bindings
     */
    private function validateRoleBindings(string $role, array $bindings, ?User $existing = null): void
    {
        $required = match ($role) {
            'banca' => 'banca_id',
            'grupo' => 'grupo_id',
            'agencia' => 'agencia_id',
            'taquilla' => 'taquilla_id',
            default => null,
        };

        if ($required === null) {
            return;
        }

        $hasBinding = $bindings[$required] ?? null;

        if ($hasBinding === null && $bindings === []) {
            $hasBinding = $this->vinculoVigente($existing, $required);
        }

        if (! $hasBinding) {
            throw ValidationException::withMessages([
                $required => ["Un usuario con rol '{$role}' debe estar vinculado a una entidad."],
            ]);
        }
    }

    /**
     * Vínculo vigente del usuario con una entidad, derivado de su operador.
     */
    private function vinculoVigente(?User $user, string $clave): ?int
    {
        if ($user === null) {
            return null;
        }

        $ambito = $user->ambito();

        return match ($clave) {
            'banca_id' => $ambito->bancaId(),
            'grupo_id' => $ambito->grupoId(),
            'agencia_id' => $ambito->agenciaId(),
            'taquilla_id' => $ambito->taquillaId(),
            default => null,
        };
    }

    /**
     * Entidad que opera hoy el usuario, para el antes/después de la auditoría.
     *
     * @return array{tipo: string, id: int}|null
     */
    private function entidadDelOperador(User $user): ?array
    {
        $operador = $user->operador;

        if ($operador === null) {
            return null;
        }

        return [
            'tipo' => (string) $operador->entidad_tipo,
            'id' => (int) $operador->entidad_id,
        ];
    }

    /**
     * Rechaza el alta de un usuario para una entidad que ya tiene operador
     * activo: una entidad se opera con un único usuario.
     *
     * @param  array<string, mixed>  $bindings
     */
    private function rechazarEntidadYaOperada(string $rol, array $bindings): void
    {
        $entidadId = $bindings[$rol.'_id'] ?? null;

        if ($entidadId === null) {
            return;
        }

        $yaOperada = Operador::query()
            ->where('entidad_tipo', $rol)
            ->where('entidad_id', $entidadId)
            ->where('active', true)
            ->exists();

        if ($yaOperada) {
            throw new EntidadYaTieneOperadorActivo($rol, (int) $entidadId);
        }
    }

    /**
     * El usuario recién creado nace como operador activo de la entidad de su rol.
     *
     * @param  array<string, mixed>  $bindings
     */
    private function vincularOperador(User $user, string $rol, array $bindings): void
    {
        $entidadId = $bindings[$rol.'_id'] ?? null;

        if ($entidadId === null) {
            throw ValidationException::withMessages([
                $rol.'_id' => ["Un usuario con rol '{$rol}' debe estar vinculado a una entidad."],
            ]);
        }

        Operador::create([
            'user_id' => $user->id,
            'entidad_tipo' => $rol,
            'entidad_id' => (int) $entidadId,
            'active' => true,
        ]);

        $user->unsetRelation('operador');
    }

    /**
     * Mueve el operador del usuario a la entidad de su rol. Una entidad que ya
     * tiene otro operador activo rechaza el movimiento y la transacción se
     * deshace entera.
     *
     * @param  array<string, mixed>  $bindings
     */
    private function moverOperador(User $user, string $rol, array $bindings): void
    {
        $entidadId = $bindings[$rol.'_id'] ?? null;

        if ($entidadId === null) {
            throw ValidationException::withMessages([
                $rol.'_id' => ["Un usuario con rol '{$rol}' debe estar vinculado a una entidad."],
            ]);
        }

        $entidadId = (int) $entidadId;

        $operador = Operador::query()
            ->where('user_id', $user->id)
            ->where('active', true)
            ->first();

        if ($operador === null) {
            Operador::create([
                'user_id' => $user->id,
                'entidad_tipo' => $rol,
                'entidad_id' => $entidadId,
                'active' => true,
            ]);

            $user->unsetRelation('operador');

            return;
        }

        $operador->fill([
            'entidad_tipo' => $rol,
            'entidad_id' => $entidadId,
        ])->save();

        $user->unsetRelation('operador');
    }

    /**
     * Expone en el payload las entidades del ámbito de cada usuario (banca,
     * grupo y taquilla), derivadas de su operador. El contrato de la API las
     * sigue incluyendo aunque ya no sean relaciones de `users`.
     *
     * @param  Collection<int, User>  $users
     */
    private function exponerEntidadesDeLosUsuarios(Collection $users): void
    {
        $ambitos = $users->mapWithKeys(fn (User $user) => [$user->id => $user->ambito()]);

        $bancas = $this->porId(Banca::class, $ambitos->map(fn ($ambito) => $ambito->bancaId()));
        $grupos = $this->porId(Grupo::class, $ambitos->map(fn ($ambito) => $ambito->grupoId()));
        $taquillas = $this->porId(Taquilla::class, $ambitos->map(fn ($ambito) => $ambito->taquillaId()));

        foreach ($users as $user) {
            $ambito = $ambitos[$user->id];

            $user->setRelation('banca', $bancas->get($ambito->bancaId()));
            $user->setRelation('grupo', $grupos->get($ambito->grupoId()));
            $user->setRelation('taquilla', $taquillas->get($ambito->taquillaId()));
        }
    }

    /**
     * @param  Collection<int, int|null>  $ids
     * @return Collection<int, Model>
     */
    private function porId(string $modelo, Collection $ids): Collection
    {
        $ids = $ids->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return $modelo::query()->whereKey($ids)->get()->keyBy(fn (Model $entidad) => $entidad->getKey());
    }

    /**
     * Acota el listado a los usuarios cuyo operador activo cae dentro de la
     * entidad filtrada (la propia o su descendencia).
     */
    private function filtrarPorEntidadDelOperador(Builder $query, string $tipo, int $id): void
    {
        UsuariosPorOperador::restringiendo($query, UsuariosPorOperador::entidades($tipo, [$id]));
    }
}
