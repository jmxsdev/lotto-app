<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Support\Scope\AlcanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MasterController extends Controller
{
    public function __construct(
        private readonly AlcanceService $alcance,
    ) {}

    /**
     * Lista entidades master con su usuario operador y sus bancas.
     *
     * El super_master ve los masters de su árbol; un master ve solo su propia
     * entidad; el principal de sistema ve los masters de todos los árboles. El
     * panel usa este endpoint para el select de master de una banca y para la
     * página de masters. Otros roles con `view_users` no listan masters.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($this->alcance->esActorDeSistema($user)) {
            $query = Master::query();
        } elseif ($user->hasRole('super_master')) {
            $super = $user->operador?->entidad;

            $query = $super instanceof SuperMaster
                ? Master::query()->where('super_master_id', $super->id)
                : Master::query()->whereRaw('1=0');
        } elseif ($user->hasRole('master') && $this->alcance->masterIdDe($user) !== null) {
            $query = Master::query()->whereKey($this->alcance->masterIdDe($user));
        } else {
            abort(403, 'No tienes permiso para listar masters.');
        }

        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));

        $masters = $query
            ->with([
                'operador.user.roles',
                'bancas' => fn ($q) => $q->select('id', 'master_id', 'name', 'code'),
            ])
            ->orderBy('name')
            ->paginate($perPage);

        $masters->getCollection()->transform(fn (Master $master): array => [
            'id' => $master->id,
            'name' => $master->name,
            'code' => $master->code,
            'user_active' => (bool) ($master->operador?->user?->active ?? false),
            'entity_active' => (bool) $master->active,
            'user' => $master->operador?->user,
            'bancas' => $master->bancas,
        ]);

        return response()->json($masters);
    }
}
