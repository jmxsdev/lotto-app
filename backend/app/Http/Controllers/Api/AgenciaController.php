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
use App\Models\User;
use App\Services\MarcaDesactivacionAncestroService;
use App\Services\MovimientoEntidadService;
use App\Services\ParticipacionMovimientoService;
use App\Services\PerfilEntidadService;
use App\Support\Scope\AlcanceService;
use App\Support\Scope\UsuariosPorOperador;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * CRUD de agencias (locales físicos) con alcance jerárquico por rol.
 *
 * super_master/master: todas; banca: agencias de su banca; grupo: agencias
 * de su grupo; agencia: solo su propio local. La agencia edita su propia
 * ficha (datos de contacto/fiscales) pero no gestiona identidad ni
 * pertenencia: code/grupo_id/active son inmutables y store/toggle/destroy
 * siguen bloqueados (403).
 */
class AgenciaController extends Controller
{
    /**
     * Safe agencia attributes captured in audit before/after payloads.
     *
     * Timestamps, the soft-delete marker and internal columns are excluded.
     *
     * @var array<int, string>
     */
    private const AGENCIA_AUDIT_FIELDS = [
        'name', 'code', 'grupo_id', 'active', 'created_by',
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    private const CAMPOS_PERFIL = [
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    public function __construct(
        private readonly AlcanceService $alcance,
        private readonly AuditRecorder $audit,
        private readonly AuditScopeResolver $scopeResolver,
        private readonly PerfilEntidadService $perfil,
        private readonly MarcaDesactivacionAncestroService $marcas,
        private readonly MovimientoEntidadService $movimientos,
        private readonly ParticipacionMovimientoService $participacionesMovimiento,
    ) {}

    /**
     * Listar agencias según el alcance del rol.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Scoping jerárquico por rol (fuente única: AlcanceService, ENTIDADES).
        // master ve solo los locales de sus bancas; sin bancas ve NADA.
        $query = $this->alcance->applyToEntidades(
            Agencia::query(),
            $user,
            'agencia',
            'No tienes permiso para ver agencias.'
        );

        return response()->json(
            $query->with(['grupo.banca', 'perfilEntidad'])->orderBy('name')->get(),
        );
    }

    /**
     * Crear una agencia (local) dentro del alcance del rol.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $this->authorizeGestion($user);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|unique:agencias,code',
            'grupo_id' => 'required|exists:grupos,id',
            'active' => 'boolean',
            'rif' => 'nullable|string|max:20',
            'email' => 'nullable|email',
            'telefono' => 'nullable|string|max:30',
            'direccion' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:100',
            'municipio' => 'nullable|string|max:100',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $this->authorizeGrupoAccess($user, $validated['grupo_id']);

        [$reason, $reasonText] = $this->auditReason($request);

        $agencia = DB::transaction(function () use ($validated, $user, $reason, $reasonText): Agencia {
            $agencia = Agencia::create([
                'name' => $validated['name'],
                'code' => $validated['code'],
                'grupo_id' => $validated['grupo_id'],
                'active' => $validated['active'] ?? true,
                'created_by' => $user->id,
            ]);

            $camposPerfil = $this->camposDePerfil($validated);

            if (array_filter($camposPerfil, static fn (mixed $valor): bool => $valor !== null) !== []) {
                $this->perfil->guardarCampos('agencia', $agencia, $camposPerfil, $user);
            }

            // P1 best-effort: creation evidence never blocks the entity.
            $this->audit->record(AuditAction::AgenciaCreated, (new AuditEventData(
                action: AuditAction::AgenciaCreated,
                entityType: 'agencia',
                entityId: (int) $agencia->id,
                scope: $this->scopeResolver->forModel($agencia),
                after: $this->agenciaSnapshot($agencia),
            ))->withReason($reason, $reasonText));

            return $agencia;
        });

        return response()->json($agencia->load(['grupo.banca', 'perfilEntidad']), 201);
    }

    /**
     * Mostrar una agencia dentro del alcance del rol.
     */
    public function show(Request $request, Agencia $agencia)
    {
        $this->authorizeAgenciaAccess($request->user(), $agencia);

        return response()->json($agencia->load(['grupo.banca', 'perfilEntidad']));
    }

    /**
     * Actualizar una agencia dentro del alcance del rol.
     *
     * La agencia solo edita su PROPIA ficha y solo campos de contacto/
     * fiscales; code/grupo_id/active son inmutables (403). Los demás roles
     * conservan la gestión completa dentro de su alcance.
     */
    public function update(Request $request, Agencia $agencia)
    {
        $user = $request->user();

        $this->authorizeAgenciaAccess($user, $agencia);

        if ($user->hasRole('agencia')) {
            // Identidad y pertenencia no se reasignan desde la ficha propia.
            if ($request->hasAny(['code', 'grupo_id', 'active'])) {
                abort(403, 'No puedes modificar code, grupo_id ni active de tu agencia.');
            }

            $validated = $request->validate([
                'name' => 'sometimes|string|max:255',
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
            $valoresPerfil = $this->camposDePerfil($data);
            $data = array_diff_key($data, array_flip(self::CAMPOS_PERFIL));
            $before = $this->agenciaSnapshot($agencia);
            [$reason, $reasonText] = $this->auditReason($request);

            // Sin fila de auditoría no hay commit: la autoedición de la
            // agencia y su evidencia comparten transacción.
            DB::transaction(function () use ($agencia, $data, $valoresPerfil, $before, $reason, $reasonText, $user): void {
                if ($data !== []) {
                    $agencia->update($data);
                }

                if ($valoresPerfil !== []) {
                    $this->perfil->guardarCampos('agencia', $agencia, $valoresPerfil, $user);
                }

                $agencia->unsetRelation('perfilEntidad');

                $cambios = $this->clavesCambiadas($before, $this->agenciaSnapshot($agencia));

                $this->recordAgenciaUpdated($agencia, $before, $reason, $reasonText, $cambios);
            });

            return response()->json($agencia->load(['grupo.banca', 'perfilEntidad']));
        }

        $this->authorizeGestion($user, $agencia);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'code' => ['sometimes', 'string', Rule::unique('agencias')->ignore($agencia->id)],
            'grupo_id' => 'sometimes|exists:grupos,id',
            'active' => 'boolean',
            'rif' => 'nullable|string|max:20',
            'email' => 'nullable|email',
            'telefono' => 'nullable|string|max:30',
            'direccion' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:100',
            'municipio' => 'nullable|string|max:100',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        if (isset($validated['grupo_id'])) {
            $this->authorizeGrupoAccess($user, $validated['grupo_id']);
        }

        $data = Arr::except($validated, ['reason_code', 'reason_text']);
        $valoresPerfil = $this->camposDePerfil($data);
        $data = array_diff_key($data, array_flip(self::CAMPOS_PERFIL));
        $before = $this->agenciaSnapshot($agencia);
        $grupoIdBefore = $agencia->grupo_id !== null ? (int) $agencia->grupo_id : null;
        $bancaIdBefore = $this->scopeResolver->forModel($agencia)->bancaId;
        [$reason, $reasonText] = $this->auditReason($request);

        // Cambiar de grupo es un movimiento de entidad: validación + recuento
        // atómicos dentro del servicio, en la misma transacción del update.
        $nuevoGrupoId = null;
        $moverGrupo = false;

        if (array_key_exists('grupo_id', $data)) {
            $nuevoGrupoId = (int) $data['grupo_id'];
            $moverGrupo = $grupoIdBefore !== $nuevoGrupoId;
            unset($data['grupo_id']);
        }

        DB::transaction(function () use ($agencia, $data, $valoresPerfil, $before, $grupoIdBefore, $bancaIdBefore, $reason, $reasonText, $user, $moverGrupo, $nuevoGrupoId): void {
            if ($moverGrupo) {
                $this->movimientos->moverAgencia($agencia, $nuevoGrupoId);

                // Diseño participaciones §C: mover la agencia revalida su
                // participación contra el disponible del nuevo grupo.
                $this->participacionesMovimiento->mover(
                    new EntidadRef('agencia', (int) $agencia->id),
                    new EntidadRef('grupo', $nuevoGrupoId),
                    $agencia,
                    $reason,
                    $reasonText,
                    (int) $user->id,
                );
            }

            if ($data !== []) {
                $agencia->update($data);
            }

            if ($valoresPerfil !== []) {
                $this->perfil->guardarCampos('agencia', $agencia, $valoresPerfil, $user);
            }

            $agencia->unsetRelation('perfilEntidad');

            $cambios = $this->clavesCambiadas($before, $this->agenciaSnapshot($agencia));

            // Sin fila de auditoría no hay commit: la edición de la agencia y
            // su evidencia comparten transacción.
            $this->recordAgenciaUpdated($agencia, $before, $reason, $reasonText, $cambios);

            // P0 fail-closed: moving an agencia to another grupo changes its
            // banca chain and requires a reason; a missing reason or write
            // failure rolls the whole update back.
            if ($moverGrupo) {
                $agencia->unsetRelation('grupo');
                $scopeAfter = $this->scopeResolver->forModel($agencia);

                $this->audit->critical(AuditAction::AgenciaBancaChanged, (new AuditEventData(
                    action: AuditAction::AgenciaBancaChanged,
                    entityType: 'agencia',
                    entityId: (int) $agencia->id,
                    scope: $scopeAfter,
                    before: ['grupo_id' => $grupoIdBefore, 'banca_id' => $bancaIdBefore],
                    after: [
                        'grupo_id' => $agencia->grupo_id !== null ? (int) $agencia->grupo_id : null,
                        'banca_id' => $scopeAfter->bancaId,
                    ],
                ))->withReason($reason, $reasonText));
            }
        });

        return response()->json($agencia->load(['grupo.banca', 'perfilEntidad']));
    }

    /**
     * Alternar el estado activo de una agencia (local).
     * Sella o limpia la marca de desactivación por ancestro en sus taquillas.
     */
    public function toggle(Request $request, Agencia $agencia)
    {
        $user = $request->user();

        $this->authorizeGestion($user, $agencia);
        $this->authorizeAgenciaAccess($user, $agencia);

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $activeBefore = (bool) $agencia->active;
        $activeAfter = ! $activeBefore;
        [$reason, $reasonText] = $this->auditReason($request);

        // P0 fail-closed: a missing/invalid reason or a write failure rolls the
        // toggle back (the recorder throws AuditValidationException/AuditWriteException).
        DB::transaction(function () use ($agencia, $activeBefore, $activeAfter, $reason, $reasonText): void {
            $agencia->update(['active' => $activeAfter]);

            $contexto = $this->marcas->registrarToggle(
                MarcaDesactivacionAncestroService::TIPO_AGENCIA,
                (int) $agencia->id,
                $activeAfter,
            );

            $this->audit->critical(AuditAction::AgenciaToggled, (new AuditEventData(
                action: AuditAction::AgenciaToggled,
                entityType: 'agencia',
                entityId: (int) $agencia->id,
                scope: $this->scopeResolver->forModel($agencia),
                before: ['active' => $activeBefore],
                after: ['active' => $activeAfter],
                context: $contexto,
            ))->withReason($reason, $reasonText));
        });

        return response()->json($agencia->load(['grupo.banca', 'perfilEntidad']));
    }

    /**
     * Eliminar (soft delete) un local con CASCADA (decisión del cliente tras
     * el WARNING de verify: la taquilla SIEMPRE tiene local asignado, nunca
     * se deja con agencia_id null):
     * - Taquillas del local: SOFT-DELETE (conservan agencia_id; el historial
     *   de apuestas/pagos/cierres queda intacto y trazable en reportes).
     * - Usuarios rol taquilla del local: se DESACTIVAN (active=false) y
     *   conservan agencia_id (User no usa SoftDeletes; se conserva el registro).
     * - El local se soft-deletea. Todo en una transacción.
     * Permisos intactos: authorizeGestion + authorizeAgenciaAccess ya acotan
     * quién puede borrar el local (roles sin permiso → 403).
     */
    public function destroy(Request $request, Agencia $agencia)
    {
        $user = $request->user();

        $this->authorizeGestion($user, $agencia);
        $this->authorizeAgenciaAccess($user, $agencia);

        $request->validate([
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        $before = $this->agenciaSnapshot($agencia);
        $scope = $this->scopeResolver->forModel($agencia);
        [$reason, $reasonText] = $this->auditReason($request);

        DB::transaction(function () use ($agencia, $before, $scope, $reason, $reasonText): void {
            // Usuarios rol taquilla del local: se resuelven antes de la cascada
            // (las taquillas soft-deleted ya no cuentan como entidades vivas).
            $usuariosDelLocal = UsuariosPorOperador::deEntidad('agencia', [(int) $agencia->id])
                ->role('taquilla')
                ->pluck('id');

            // CASCADA: soft-delete de las taquillas del local (conservan agencia_id)
            $agencia->taquillas()->delete();

            // Usuarios rol taquilla del local: se desactivan (no se borran)
            User::query()->whereKey($usuariosDelLocal)->update(['active' => false]);

            $agencia->delete();

            // P0 fail-closed: a missing/invalid reason or a write failure rolls
            // the whole cascade back (taquillas, users and the agencia).
            $this->audit->critical(AuditAction::AgenciaDeleted, (new AuditEventData(
                action: AuditAction::AgenciaDeleted,
                entityType: 'agencia',
                entityId: (int) $agencia->id,
                scope: $scope,
                before: $before,
            ))->withReason($reason, $reasonText));
        });

        return response()->json(['message' => 'Agencia eliminada correctamente.']);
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
     * Record the `agencia.updated` event for the fields that actually
     * changed, when at least one auditable field changed.
     *
     * The row must be persisted: without it the surrounding transaction rolls
     * back and the client receives the recorder's own error.
     *
     * @param  array<int, string>|null  $cambios  Claves ya capturadas cuando el
     *                                            update se partió en varias
     *                                            escrituras (move + resto).
     */
    private function recordAgenciaUpdated(
        Agencia $agencia,
        array $before,
        ?AuditReason $reason,
        ?string $reasonText,
        ?array $cambios = null,
    ): void {
        $auditedKeys = array_values(array_intersect(
            $cambios ?? array_keys($agencia->getChanges()),
            self::AGENCIA_AUDIT_FIELDS,
        ));

        if ($auditedKeys === []) {
            return;
        }

        $agencia->unsetRelation('grupo');

        $this->audit->criticalPersisted(AuditAction::AgenciaUpdated, (new AuditEventData(
            action: AuditAction::AgenciaUpdated,
            entityType: 'agencia',
            entityId: (int) $agencia->id,
            scope: $this->scopeResolver->forModel($agencia),
            before: Arr::only($before, $auditedKeys),
            after: Arr::only($this->agenciaSnapshot($agencia), $auditedKeys),
        ))->withReason($reason, $reasonText));
    }

    /**
     * Safe agencia snapshot: no timestamps, no soft-delete marker, no secrets.
     *
     * @return array<string, mixed>
     */
    private function agenciaSnapshot(Agencia $agencia): array
    {
        return $agencia->only(self::AGENCIA_AUDIT_FIELDS);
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

    // --- Autorización ---

    /**
     * La agencia (local) no gestiona agencias: solo lectura de su propio local.
     * Los demás roles gestionan solo dentro de su alcance (AlcanceService).
     */
    private function authorizeGestion($user, ?Agencia $agencia = null): void
    {
        if ($user->hasRole('agencia')) {
            abort(403, 'No tienes permisos para gestionar agencias.');
        }

        if ($agencia !== null && ! $this->alcance->puedeGestionar($user, 'agencia', $agencia)) {
            abort(403, 'No tienes acceso a esta agencia.');
        }
    }

    private function authorizeGrupoAccess($user, int $grupoId): void
    {
        $grupo = Grupo::find($grupoId);
        if (! $grupo) {
            abort(404, 'Grupo no encontrado.');
        }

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

        if ($user->hasRole('banca')) {
            if (! $user->ambito()->bancaId() || $user->ambito()->bancaId() != $grupo->banca_id) {
                abort(403, 'No tienes acceso a este grupo.');
            }

            return;
        }

        if ($user->hasRole('grupo')) {
            if (! $user->ambito()->grupoId() || $user->ambito()->grupoId() != $grupo->id) {
                abort(403, 'No tienes acceso a este grupo.');
            }

            return;
        }

        abort(403, 'No tienes permiso para acceder a este grupo.');
    }

    private function authorizeAgenciaAccess($user, Agencia $agencia): void
    {
        // Lectura acotada al alcance del rol (fuente única: AlcanceService, ENTIDADES).
        if (! $this->alcance->alcanceDeEntidad($user, 'agencia', $agencia)) {
            abort(403, 'No tienes acceso a esta agencia.');
        }
    }
}
