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
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Services\PerfilEntidadService;
use App\Support\Scope\AlcanceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class EntidadPerfilController extends Controller
{
    public function __construct(
        private readonly PerfilEntidadService $perfil,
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

        return response()->json($this->perfil->obtener($tipo, $entidad));
    }

    public function update(Request $request, string $tipo, int $id)
    {
        $entidad = $this->entidad($tipo, $id);

        if (! $this->alcance->puedeGestionar($request->user(), $tipo, $entidad)) {
            abort(403, 'No tienes permiso para editar esta entidad.');
        }

        $validated = $request->validate([
            'contacto' => ['nullable', 'array:email,telefono,direccion,estado,municipio'],
            'contacto.email' => 'nullable|string',
            'contacto.telefono' => 'nullable|string',
            'contacto.direccion' => 'nullable|string',
            'contacto.estado' => 'nullable|string',
            'contacto.municipio' => 'nullable|string',
            'fiscal' => ['nullable', 'array:rif,razon_social,razonSocial,direccion_fiscal,direccionFiscal,pais,regimen_fiscal,regimenFiscal'],
            'fiscal.rif' => 'nullable|string',
            'fiscal.razon_social' => 'nullable|string',
            'fiscal.razonSocial' => 'nullable|string',
            'fiscal.direccion_fiscal' => 'nullable|string',
            'fiscal.direccionFiscal' => 'nullable|string',
            'fiscal.pais' => 'nullable|string',
            'fiscal.regimen_fiscal' => 'nullable|string',
            'fiscal.regimenFiscal' => 'nullable|string',
            'reason_code' => ['nullable', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $antes = $this->perfil->obtener($tipo, $entidad);

        $despues = DB::transaction(function () use ($tipo, $entidad, $validated, $request, $antes): array {
            $despues = $this->perfil->guardar(
                $tipo,
                $entidad,
                $validated,
                $request->user(),
            );

            $cambios = $this->cambios($antes['perfil'], $despues['perfil']);

            if ($cambios !== []) {
                $reason = isset($validated['reason_code'])
                    ? AuditReason::from($validated['reason_code'])
                    : null;

                $event = (new AuditEventData(
                    action: AuditAction::EntityProfileUpdated,
                    entityType: $tipo,
                    entityId: (int) $entidad->getKey(),
                    scope: $this->scopeResolver->forModel($entidad),
                    before: $cambios['before'],
                    after: $cambios['after'],
                ))->withReason($reason, $validated['reason_text'] ?? null);

                $this->recorder->critical(AuditAction::EntityProfileUpdated, $event);
            }

            return $despues;
        });

        return response()->json($despues);
    }

    /**
     * Solo los campos que efectivamente cambiaron, aplanados por campo.
     * El AuditRedactor enmascara email/teléfono/RIF por nombre de clave.
     *
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     * @return array{before: array<string, mixed>, after: array<string, mixed>}|array{}
     */
    private function cambios(array $antes, array $despues): array
    {
        $aplanar = static function (array $perfil): array {
            $plano = [];

            foreach (['contacto', 'fiscal'] as $seccion) {
                foreach (($perfil[$seccion] ?? []) as $campo => $valor) {
                    $plano[$campo] = $valor;
                }
            }

            $plano['nombre'] = $perfil['nombre'] ?? null;
            $plano['codigo'] = $perfil['codigo'] ?? null;

            return $plano;
        };

        $antesPlano = $aplanar($antes);
        $despuesPlano = $aplanar($despues);

        $before = [];
        $after = [];

        foreach ($despuesPlano as $campo => $valor) {
            $anterior = $antesPlano[$campo] ?? null;

            if ($anterior === $valor) {
                continue;
            }

            $before[$campo] = $anterior;
            $after[$campo] = $valor;
        }

        return $before === [] ? [] : ['before' => $before, 'after' => $after];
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
