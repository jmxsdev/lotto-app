<?php

namespace App\Services;

use App\Exceptions\ClaveOperativaBloqueadaException;
use App\Models\ClaveOperativa;
use App\Models\IntentoClaveOperativa;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Lotto\Kernel\ClaveOperativa\Domain\EstadoIntentos;
use Lotto\Kernel\ClaveOperativa\Domain\FormatoClave;
use Lotto\Kernel\ClaveOperativa\Domain\PoliticaIntentos;
use Lotto\Kernel\ClaveOperativa\Domain\TipoClave;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use RuntimeException;

/**
 * Clave operativa por entidad, no heredable.
 *
 * La clave pertenece a la entidad que la usa (p. ej. la taquilla) y la define
 * una entidad superior. `efectiva()` solo consulta la fila propia: si no hay
 * clave activa, la operación falla; no se sube a buscar la del padre. No se
 * guarda ni se devuelve el hash.
 */
final class ClaveOperativaService
{
    public function __construct(
        private readonly PoliticaIntentos $politica = new PoliticaIntentos(5, 15),
        private readonly FormatoClave $formato = new FormatoClave(4, 8),
    ) {}

    /**
     * @return array{configurada: bool, origen: array{tipo: string, id: int}|null, bloqueada_hasta: string|null}
     */
    public function estado(EntidadRef $entidad, TipoClave $tipo, User $actor): array
    {
        $clave = $this->efectiva($entidad, $tipo);
        $intento = $this->intento($actor, $entidad, $tipo);

        return [
            'configurada' => $clave !== null,
            'origen' => $clave !== null
                ? ['tipo' => $clave->entidad_tipo, 'id' => (int) $clave->entidad_id]
                : null,
            'bloqueada_hasta' => $intento?->bloqueada_hasta?->toIso8601String(),
        ];
    }

    /**
     * @return array{configurada: bool, origen: array{tipo: string, id: int}|null, bloqueada_hasta: string|null}
     */
    public function configurar(
        EntidadRef $entidad,
        TipoClave $tipo,
        string $claveNueva,
        ?string $claveActual,
        User $actor,
    ): array {
        if (! $this->formato->validar($claveNueva)) {
            throw new InvalidArgumentException($this->formato->descripcion());
        }

        $propia = $this->propia($entidad, $tipo);

        if ($propia !== null && $propia->activa) {
            if ($claveActual === null || $claveActual === '') {
                throw new InvalidArgumentException('La clave actual es obligatoria.');
            }

            if (! Hash::check($claveActual, $propia->hash)) {
                throw new InvalidArgumentException('La clave actual no coincide.');
            }
        }

        ClaveOperativa::updateOrCreate(
            [
                'entidad_tipo' => $entidad->tipo,
                'entidad_id' => $entidad->id,
                'tipo' => $tipo->value,
            ],
            [
                'hash' => Hash::make($claveNueva),
                'activa' => true,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ],
        );

        return $this->estado($entidad, $tipo, $actor);
    }

    /**
     * @return array{valida: true, origen: array{tipo: string, id: int}}
     */
    public function validar(EntidadRef $entidad, TipoClave $tipo, string $clave, User $actor): array
    {
        $efectiva = $this->efectiva($entidad, $tipo);

        if ($efectiva === null) {
            throw new RuntimeException('No hay una clave operativa configurada para esta entidad.');
        }

        $ahora = new DateTimeImmutable('now');
        $intento = IntentoClaveOperativa::firstOrCreate(
            [
                'user_id' => $actor->id,
                'entidad_tipo' => $entidad->tipo,
                'entidad_id' => $entidad->id,
                'tipo' => $tipo->value,
            ],
            [
                'intentos_fallidos' => 0,
                'bloqueada_hasta' => null,
            ],
        );

        $estado = new EstadoIntentos(
            (int) $intento->intentos_fallidos,
            $intento->bloqueada_hasta?->toDateTimeImmutable(),
        );
        $estado = $this->politica->evaluar($estado, $ahora);

        if ($estado->bloqueadaHasta !== null && $estado->bloqueadaHasta > $ahora) {
            $intento->update([
                'intentos_fallidos' => $estado->intentos,
                'bloqueada_hasta' => $estado->bloqueadaHasta,
            ]);

            throw new ClaveOperativaBloqueadaException($estado->bloqueadaHasta);
        }

        if (Hash::check($clave, $efectiva->hash)) {
            $intento->update(['intentos_fallidos' => 0, 'bloqueada_hasta' => null]);

            return [
                'valida' => true,
                'origen' => ['tipo' => $efectiva->entidad_tipo, 'id' => (int) $efectiva->entidad_id],
            ];
        }

        $nuevo = $this->politica->registrarFallo($estado, $ahora);

        $intento->update([
            'intentos_fallidos' => $nuevo->intentos,
            'bloqueada_hasta' => $nuevo->bloqueadaHasta,
        ]);

        if ($nuevo->bloqueadaHasta !== null) {
            throw new ClaveOperativaBloqueadaException($nuevo->bloqueadaHasta);
        }

        throw new RuntimeException(
            'Clave incorrecta. Intentos restantes: '.$this->politica->restantes($nuevo).'.',
        );
    }

    /**
     * @return array{configurada: bool, origen: array{tipo: string, id: int}|null, bloqueada_hasta: string|null}
     */
    public function reset(EntidadRef $entidad, TipoClave $tipo, User $actor): array
    {
        ClaveOperativa::query()
            ->where('entidad_tipo', $entidad->tipo)
            ->where('entidad_id', $entidad->id)
            ->where('tipo', $tipo->value)
            ->delete();

        return $this->estado($entidad, $tipo, $actor);
    }

    /**
     * Desactiva la clave sin borrarla. Un padre puede hacerlo sobre su hijo.
     *
     * @return array{configurada: bool, origen: array{tipo: string, id: int}|null, bloqueada_hasta: string|null}
     */
    public function desactivar(EntidadRef $entidad, TipoClave $tipo, User $actor): array
    {
        ClaveOperativa::query()
            ->where('entidad_tipo', $entidad->tipo)
            ->where('entidad_id', $entidad->id)
            ->where('tipo', $tipo->value)
            ->update(['activa' => false, 'updated_by' => $actor->id]);

        return $this->estado($entidad, $tipo, $actor);
    }

    public function efectiva(EntidadRef $entidad, TipoClave $tipo): ?ClaveOperativa
    {
        // La clave no es heredable: solo la propia entidad. La define una
        // entidad superior para su taquilla/entidad asociada.
        return ClaveOperativa::query()
            ->where('entidad_tipo', $entidad->tipo)
            ->where('entidad_id', $entidad->id)
            ->where('tipo', $tipo->value)
            ->where('activa', true)
            ->first();
    }

    private function propia(EntidadRef $entidad, TipoClave $tipo): ?ClaveOperativa
    {
        return ClaveOperativa::query()
            ->where('entidad_tipo', $entidad->tipo)
            ->where('entidad_id', $entidad->id)
            ->where('tipo', $tipo->value)
            ->first();
    }

    private function intento(User $actor, EntidadRef $entidad, TipoClave $tipo): ?IntentoClaveOperativa
    {
        return IntentoClaveOperativa::query()
            ->where('user_id', $actor->id)
            ->where('entidad_tipo', $entidad->tipo)
            ->where('entidad_id', $entidad->id)
            ->where('tipo', $tipo->value)
            ->first();
    }
}
