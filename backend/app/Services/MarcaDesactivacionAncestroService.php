<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Grupo;
use App\Models\Taquilla;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Marca de desactivación por ancestro.
 *
 * Registra qué ancestro alcanzó a cada descendiente con su corte, sin tocar el
 * flag propio: el activo efectivo se sigue resolviendo en runtime con la cadena
 * de flags propios (`ActivacionEfectivaService`).
 *
 * Es el único camino de escritura de la marca: los controladores de toggle la
 * invocan dentro de la misma transacción del toggle y de su auditoría, y la
 * marca nunca llega desde el request ni por mass-assignment.
 */
class MarcaDesactivacionAncestroService
{
    public const TIPO_BANCA = 'banca';

    public const TIPO_GRUPO = 'grupo';

    public const TIPO_AGENCIA = 'agencia';

    /**
     * Entidades que pueden recibir la marca de un ancestro.
     *
     * @var array<int, class-string>
     */
    private const DESCENDIENTES = [Grupo::class, Agencia::class, Taquilla::class];

    /**
     * Aplica o limpia la marca del ancestro según el estado que deja su toggle
     * y devuelve el contexto de auditoría con el origen y el conteo.
     *
     * @return array{desactivado_por_tipo: string, desactivado_por_id: int, marcas_aplicadas?: int, marcas_limpiadas?: int}
     */
    public function registrarToggle(string $tipo, int $id, bool $quedaActivo): array
    {
        $this->assertTipoValido($tipo);

        if ($quedaActivo) {
            return [
                'desactivado_por_tipo' => $tipo,
                'desactivado_por_id' => $id,
                'marcas_limpiadas' => $this->limpiarMarcas($tipo, $id),
            ];
        }

        return [
            'desactivado_por_tipo' => $tipo,
            'desactivado_por_id' => $id,
            'marcas_aplicadas' => $this->sellarSubarbol($tipo, $id),
        ];
    }

    /**
     * Sella con el par (tipo, id) del ancestro a todo descendiente de su
     * subárbol que no tenga marca previa. Nunca sobrescribe la marca de otro
     * ancestro ni escribe el flag propio.
     */
    public function sellarSubarbol(string $tipo, int $id): int
    {
        $this->assertTipoValido($tipo);

        return match ($tipo) {
            self::TIPO_BANCA => $this->sellarSubarbolDeBanca($id),
            self::TIPO_GRUPO => $this->sellarSubarbolDeGrupo($id),
            self::TIPO_AGENCIA => $this->sellarSubarbolDeAgencia($id),
        };
    }

    /**
     * Limpia las marcas (tipo, id) dondequiera que estén, sin tocar el flag
     * propio ni las marcas de otros ancestros.
     */
    public function limpiarMarcas(string $tipo, int $id): int
    {
        $this->assertTipoValido($tipo);

        $limpiadas = 0;

        foreach (self::DESCENDIENTES as $modelo) {
            $limpiadas += $modelo::query()
                ->where('desactivado_por_tipo', $tipo)
                ->where('desactivado_por_id', $id)
                ->update([
                    'desactivado_por_tipo' => null,
                    'desactivado_por_id' => null,
                ]);
        }

        return $limpiadas;
    }

    private function sellarSubarbolDeBanca(int $bancaId): int
    {
        $grupoIds = Grupo::query()->where('banca_id', $bancaId)->pluck('id');

        return $this->sellar(Grupo::query()->where('banca_id', $bancaId), self::TIPO_BANCA, $bancaId)
            + $this->sellar(Agencia::query()->whereIn('grupo_id', $grupoIds), self::TIPO_BANCA, $bancaId)
            + $this->sellar(Taquilla::query()->whereIn('grupo_id', $grupoIds), self::TIPO_BANCA, $bancaId);
    }

    private function sellarSubarbolDeGrupo(int $grupoId): int
    {
        return $this->sellar(Agencia::query()->where('grupo_id', $grupoId), self::TIPO_GRUPO, $grupoId)
            + $this->sellar(Taquilla::query()->where('grupo_id', $grupoId), self::TIPO_GRUPO, $grupoId);
    }

    private function sellarSubarbolDeAgencia(int $agenciaId): int
    {
        return $this->sellar(Taquilla::query()->where('agencia_id', $agenciaId), self::TIPO_AGENCIA, $agenciaId);
    }

    /**
     * @param  Builder<Model>  $descendientes
     */
    private function sellar(Builder $descendientes, string $tipo, int $id): int
    {
        return $descendientes
            ->whereNull('desactivado_por_tipo')
            ->whereNull('desactivado_por_id')
            ->update([
                'desactivado_por_tipo' => $tipo,
                'desactivado_por_id' => $id,
            ]);
    }

    private function assertTipoValido(string $tipo): void
    {
        if (! in_array($tipo, [self::TIPO_BANCA, self::TIPO_GRUPO, self::TIPO_AGENCIA], true)) {
            throw new InvalidArgumentException(
                "El tipo de ancestro [{$tipo}] no puede originar una marca de desactivación."
            );
        }
    }
}
