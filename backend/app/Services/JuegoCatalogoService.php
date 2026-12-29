<?php

namespace App\Services;

use App\Models\Juego;
use App\Models\JuegoOpcion;

/**
 * Genera el catálogo de juegos como arreglo JSON: contrato estable para el
 * front/taquilla (docs/juegos.json). La resolución de opciones usa EXACTAMENTE
 * la misma semántica que JuegoController::opciones: filas de juego_opciones si
 * existen, si no fallback al plugin vía JuegoPluginManager::getPlugin().
 *
 * Contrato v2: los premios viajan solo en el bloque canónico `premios`
 * ({base, modalidades, comodines} desde `config.premios`); los espejos
 * legacy de v1 (`premio_multiplo`, `comodines`, `modalidades` sueltos) ya
 * no se exportan. `active` y `vendible` (= active) reflejan el estado de
 * venta/liquidación del juego.
 *
 * Los ids exportados conservan el contrato histórico (D9): el id 3 quedó
 * como hueco cuando `terminal-activo` salió del catálogo y los ids no se
 * renumeran, para no romper a la taquilla. El mapeo es por posición de
 * siembra (el tercero exporta 4, el cuarto 5, …), así una BD nueva sin el
 * hueco físico produce el mismo archivo que una histórica con el hueco real.
 */
class JuegoCatalogoService
{
    public function __construct(private JuegoPluginManager $plugins) {}

    /**
     * @return array{version: int, juegos: array<int, array<string, mixed>>}
     */
    public function generar(): array
    {
        $juegos = Juego::orderBy('id')->get();

        return [
            'version' => 2,
            'juegos' => $juegos->map(fn (Juego $juego, int $indice) => [
                // Hueco histórico del id 3 (D9): ver docblock de la clase.
                'id' => $indice < 2 ? $indice + 1 : $indice + 2,
                'slug' => $juego->slug,
                'nombre' => $juego->name,
                'tipo' => $juego->type,
                'premios' => $juego->config['premios'] ?? null,
                'active' => (bool) $juego->active,
                'vendible' => (bool) $juego->active,
                'horarios' => $this->obtenerHorarios($juego),
                'opciones' => $this->obtenerOpciones($juego),
            ])->values()->all(),
        ];
    }

    /**
     * Horarios normalizados a H:i (la columna TIME devuelve "08:00:00")
     * y ordenados ascendentemente. Fallback al plugin si no hay filas.
     *
     * @return array<int, string>
     */
    private function obtenerHorarios(Juego $juego): array
    {
        $horarios = $juego->horarios()
            ->pluck('hora')
            ->map(fn (?string $hora) => $this->normalizarHora($hora))
            ->filter()
            ->sort()
            ->values()
            ->all();

        if (empty($horarios)) {
            $plugin = $this->plugins->getPlugin($juego);
            if ($plugin) {
                $horarios = collect($plugin->obtenerHorarios())
                    ->map(fn (?string $hora) => $this->normalizarHora($hora))
                    ->filter()
                    ->sort()
                    ->values()
                    ->all();
            }
        }

        return $horarios;
    }

    /**
     * Opciones del juego con la misma semántica que JuegoController::opciones:
     * filas de juego_opciones si existen (orden sort_order -> numero); si no,
     * las del plugin tal como las devuelve. Siempre mapeadas a {numero,label,value}.
     *
     * @return array<int, array{numero: int|null, label: string, value: string, icono: string|null}>
     */
    private function obtenerOpciones(Juego $juego): array
    {
        $opciones = $juego->opciones()->orderBy('numero')->get();

        if ($opciones->isEmpty()) {
            $plugin = $this->plugins->getPlugin($juego);
            if (! $plugin) {
                return [];
            }

            return array_map(
                fn (array $opcion) => $this->mapearOpcion($opcion),
                $plugin->obtenerOpciones()
            );
        }

        return $opciones
            ->map(fn (JuegoOpcion $opcion) => $this->mapearOpcion($opcion))
            ->values()
            ->all();
    }

    /**
     * @param  JuegoOpcion|array<string, mixed>  $opcion
     * @return array{numero: int|null, label: string, value: string, icono: string|null}
     */
    private function mapearOpcion(JuegoOpcion|array $opcion): array
    {
        if ($opcion instanceof JuegoOpcion) {
            return [
                'numero' => $opcion->numero,
                'label' => $opcion->label,
                'value' => $opcion->value,
                'icono' => config('iconos-animales')[$opcion->value] ?? null,
            ];
        }

        return [
            'numero' => $opcion['numero'] ?? null,
            'label' => $opcion['label'] ?? '',
            'value' => $opcion['value'] ?? '',
            'icono' => config('iconos-animales')[$opcion['value'] ?? ''] ?? null,
        ];
    }

    private function normalizarHora(?string $hora): ?string
    {
        if ($hora === null || trim($hora) === '') {
            return null;
        }

        $hora = trim($hora);

        if (preg_match('/^\d{2}:\d{2}/', $hora, $match) === 1) {
            return $match[0];
        }

        return $hora;
    }
}
