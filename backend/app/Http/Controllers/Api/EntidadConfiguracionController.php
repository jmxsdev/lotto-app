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
use App\Models\ConfiguracionEntidad;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Services\ConfiguracionEntidadService;
use App\Support\Scope\AlcanceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;

final class EntidadConfiguracionController extends Controller
{
    public function __construct(
        private readonly ConfiguracionEntidadService $configuracion,
        private readonly AlcanceService $alcance,
        private readonly AuditRecorder $recorder,
        private readonly AuditScopeResolver $scopeResolver,
    ) {}

    public function show(Request $request, string $tipo, int $id)
    {
        $entidad = $this->entidad($tipo, $id);

        if (! $this->alcance->alcanceDeEntidad($request->user(), $tipo, $entidad)) {
            abort(403, 'No tienes acceso a esta entidad.');
        }

        return response()->json($this->configuracion->obtener($tipo, $entidad));
    }

    public function update(Request $request, string $tipo, int $id)
    {
        $entidad = $this->entidad($tipo, $id);

        if (! $this->alcance->puedeGestionar($request->user(), $tipo, $entidad)) {
            abort(403, 'No tienes permiso para configurar esta entidad.');
        }

        $validated = $request->validate([
            'valores' => 'required|array',
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $this->validarClavesPorNivel($tipo, array_keys($validated['valores']));

        $antes = $this->configuracion->obtener($tipo, $entidad);

        $despues = DB::transaction(function () use ($tipo, $entidad, $validated, $request, $antes): array {
            $despues = $this->configuracion->guardar(
                $tipo,
                $entidad,
                $validated['valores'],
                $request->user(),
                AuditReason::from($validated['reason_code']),
                $validated['reason_text'] ?? null,
            );

            $event = (new AuditEventData(
                action: AuditAction::EntityConfigUpdated,
                entityType: $tipo,
                entityId: (int) $entidad->getKey(),
                scope: $this->scopeResolver->forModel($entidad),
                before: $antes['propios'],
                after: $despues['propios'],
                context: ['claves' => array_keys($validated['valores'])],
            ))->withReason(
                AuditReason::from($validated['reason_code']),
                $validated['reason_text'] ?? null,
            );

            $this->recorder->critical(AuditAction::EntityConfigUpdated, $event);

            return $despues;
        });

        return response()->json($despues);
    }

    /**
     * Elimina el override propio de una clave y vuelve a heredar.
     *
     * El catálogo cerrado de auditoría no tiene una acción específica para
     * este borrado, así que se audita como `EntityConfigUpdated` (cambio de
     * configuración) con el motivo obligatorio que exige su política.
     */
    public function destroy(Request $request, string $tipo, int $id, string $clave)
    {
        $entidad = $this->entidad($tipo, $id);

        if (! $this->alcance->puedeGestionar($request->user(), $tipo, $entidad)) {
            abort(403, 'No tienes permiso para configurar esta entidad.');
        }

        $validated = $request->validate([
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $fila = ConfiguracionEntidad::query()
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', (int) $entidad->getKey())
            ->where('clave', $clave)
            ->first();

        if ($fila === null) {
            abort(404, 'La entidad no tiene una configuración propia para esa clave.');
        }

        $antes = $this->configuracion->obtener($tipo, $entidad);

        $despues = DB::transaction(function () use ($tipo, $entidad, $clave, $validated, $request, $antes): array {
            $despues = $this->configuracion->guardar(
                $tipo,
                $entidad,
                [$clave => null],
                $request->user(),
                AuditReason::from($validated['reason_code']),
                $validated['reason_text'] ?? null,
            );

            $event = (new AuditEventData(
                action: AuditAction::EntityConfigUpdated,
                entityType: $tipo,
                entityId: (int) $entidad->getKey(),
                scope: $this->scopeResolver->forModel($entidad),
                before: $antes['propios'],
                after: $despues['propios'],
                context: ['claves' => [$clave], 'borrado' => true],
            ))->withReason(
                AuditReason::from($validated['reason_code']),
                $validated['reason_text'] ?? null,
            );

            $this->recorder->critical(AuditAction::EntityConfigUpdated, $event);

            return $despues;
        });

        return response()->json($despues);
    }

    /**
     * S3: cada nivel solo puede configurar las claves que le asigna la matriz.
     * El servicio valida el catálogo general; acá se restringe por nivel.
     *
     * @param  array<int, string>  $claves
     */
    private function validarClavesPorNivel(string $tipo, array $claves): void
    {
        $permitidas = match ($tipo) {
            'agencia' => [ParametroConfiguracion::TiempoEliminacion->value],
            'taquilla' => [],
            default => null,
        };

        if ($permitidas === null) {
            return;
        }

        $errores = [];

        foreach ($claves as $clave) {
            if (in_array($clave, $permitidas, true)) {
                continue;
            }

            $errores["valores.{$clave}"] = match ($tipo) {
                'taquilla' => 'La taquilla no configura parámetros propios: los gestiona su nivel superior.',
                default => "El nivel {$tipo} solo puede configurar: ".implode(', ', $permitidas).'.',
            };
        }

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    private function entidad(string $tipo, int $id): Model
    {
        return match ($tipo) {
            'super_master' => SuperMaster::findOrFail($id),
            'master' => Master::findOrFail($id),
            'banca' => Banca::findOrFail($id),
            'grupo' => Grupo::findOrFail($id),
            'agencia' => Agencia::findOrFail($id),
            'taquilla' => Taquilla::findOrFail($id),
            default => abort(404, 'Tipo de entidad no soportado.'),
        };
    }
}
