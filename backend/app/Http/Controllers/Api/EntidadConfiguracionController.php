<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Services\ConfiguracionEntidadService;
use App\Support\Scope\AlcanceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

final class EntidadConfiguracionController extends Controller
{
    public function __construct(
        private readonly ConfiguracionEntidadService $configuracion,
        private readonly AlcanceService $alcance,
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
        ]);

        $this->configuracion->guardar(
            $tipo,
            $entidad,
            $validated['valores'],
            $request->user(),
        );

        return response()->json($this->configuracion->obtener($tipo, $entidad));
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
