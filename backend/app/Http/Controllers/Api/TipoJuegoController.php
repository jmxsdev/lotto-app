<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TipoJuego;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Catálogo de tipos de juego (F3b-05c).
 *
 * El sistema define los tipos y su `limites_schema`; el panel de límites
 * construye las columnas desde ese schema. No contiene lógica de lotería ni
 * de deportivas.
 */
final class TipoJuegoController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            TipoJuego::query()
                ->withCount('juegos')
                ->orderBy('codigo')
                ->get(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'codigo' => ['required', 'string', 'max:64', 'unique:tipos_juego,codigo'],
            'nombre' => ['required', 'string', 'max:120'],
            'activo' => ['boolean'],
            'limites_schema' => ['nullable', 'array'],
            'limites_schema.*.key' => ['required', 'string', 'max:64'],
            'limites_schema.*.label' => ['required', 'string', 'max:120'],
            'limites_schema.*.type' => ['nullable', 'string', 'max:32'],
            'limites_schema.*.source' => ['nullable', 'string', 'max:32'],
        ]);

        $tipo = TipoJuego::create($validated);

        return response()->json($tipo, 201);
    }

    public function update(Request $request, TipoJuego $tipoJuego): JsonResponse
    {
        $validated = $request->validate([
            'codigo' => ['sometimes', 'string', 'max:64', Rule::unique('tipos_juego', 'codigo')->ignore($tipoJuego->id)],
            'nombre' => ['sometimes', 'string', 'max:120'],
            'activo' => ['boolean'],
            'limites_schema' => ['nullable', 'array'],
            'limites_schema.*.key' => ['required', 'string', 'max:64'],
            'limites_schema.*.label' => ['required', 'string', 'max:120'],
            'limites_schema.*.type' => ['nullable', 'string', 'max:32'],
            'limites_schema.*.source' => ['nullable', 'string', 'max:32'],
        ]);

        $tipoJuego->update($validated);

        return response()->json($tipoJuego->fresh());
    }
}
