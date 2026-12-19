<?php

namespace App\Services;

use App\Exceptions\ClaveCierreInvalidaException;
use App\Exceptions\ClaveOperativaBloqueadaException;
use App\Models\ClaveOperativa;
use App\Models\IntentoClaveOperativa;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Lotto\Kernel\ClaveOperativa\Domain\EstadoIntentos;
use Lotto\Kernel\ClaveOperativa\Domain\FormatoClave;
use Lotto\Kernel\ClaveOperativa\Domain\PoliticaIntentos;
use Lotto\Kernel\ClaveOperativa\Domain\ResolutorClaveEfectiva;
use Lotto\Kernel\ClaveOperativa\Domain\TipoClave;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use RuntimeException;
use Throwable;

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
        private readonly ParticipacionService $participaciones,
        private readonly PoliticaIntentos $politica = new PoliticaIntentos(5, 15),
        private readonly FormatoClave $formato = new FormatoClave(4, 8),
        private readonly ResolutorClaveEfectiva $resolutor = new ResolutorClaveEfectiva,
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

        return $this->validarContra($efectiva, $entidad, $tipo, $clave, $actor);
    }

    /**
     * Valida contra una clave ya resuelta. Los intentos/lockout se cuentan por
     * el contexto de la operación (p. ej. la taquilla que se está cerrando),
     * aunque la clave pertenezca a un ancestro.
     *
     * @return array{valida: true, origen: array{tipo: string, id: int}}
     */
    private function validarContra(
        ClaveOperativa $efectiva,
        EntidadRef $contexto,
        TipoClave $tipo,
        string $clave,
        User $actor,
    ): array {
        $ahora = new DateTimeImmutable('now');

        // El contador de intentos se lee y se escribe bajo el lock de su fila:
        // dos validaciones simultáneas sobre la misma entidad se serializan en
        // lugar de leer ambas el mismo valor y perder un intento fallido. El
        // contador se confirma igual que la transacción, y la excepción de
        // negocio se lanza después: un intento fallido no se pierde por
        // revertir la transacción que lo registró.
        $resultado = DB::transaction(function () use ($efectiva, $contexto, $tipo, $clave, $actor, $ahora): array|Throwable {
            $intento = $this->intentoBloqueado($actor, $contexto, $tipo);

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

                return new ClaveOperativaBloqueadaException($estado->bloqueadaHasta);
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
                return new ClaveOperativaBloqueadaException($nuevo->bloqueadaHasta);
            }

            return new RuntimeException(
                'Clave incorrecta. Intentos restantes: '.$this->politica->restantes($nuevo).'.',
            );
        });

        if ($resultado instanceof Throwable) {
            throw $resultado;
        }

        return $resultado;
    }

    /**
     * Fila de intentos del actor sobre el contexto, bloqueada para escritura.
     *
     * La primera validación la crea; si otra sesión la crea en el mismo
     * instante, la violación del único se resuelve volviendo a leerla con el
     * lock ya tomado.
     */
    private function intentoBloqueado(User $actor, EntidadRef $contexto, TipoClave $tipo): IntentoClaveOperativa
    {
        $clave = [
            'user_id' => $actor->id,
            'entidad_tipo' => $contexto->tipo,
            'entidad_id' => $contexto->id,
            'tipo' => $tipo->value,
        ];

        $intento = IntentoClaveOperativa::query()->where($clave)->lockForUpdate()->first();

        if ($intento !== null) {
            return $intento;
        }

        try {
            return DB::transaction(fn (): IntentoClaveOperativa => IntentoClaveOperativa::create(
                $clave + ['intentos_fallidos' => 0, 'bloqueada_hasta' => null],
            ));
        } catch (QueryException $excepcion) {
            if (! $this->esViolacionDeUnico($excepcion)) {
                throw $excepcion;
            }
        }

        return IntentoClaveOperativa::query()->where($clave)->lockForUpdate()->firstOrFail();
    }

    private function esViolacionDeUnico(QueryException $excepcion): bool
    {
        $codigo = (string) ($excepcion->errorInfo[0] ?? '');
        $codigoNumerico = (int) ($excepcion->errorInfo[1] ?? 0);

        return $codigo === '23505' || $codigoNumerico === 1062;
    }

    /**
     * Cadena de ancestros de una taquilla, del más cercano al más lejano.
     *
     * Reutiliza `ParticipacionService::padreDe`, que ya resuelve la taquilla
     * legacy sin agencia usando el grupo como padre directo.
     *
     * @return list<EntidadRef>
     */
    public function cadenaParaCierre(EntidadRef $taquilla): array
    {
        $cadena = [];
        $vistos = [];
        $actual = $this->participaciones->padreDe($taquilla);

        while ($actual !== null && ! isset($vistos[$actual->clave()])) {
            $vistos[$actual->clave()] = true;
            $cadena[] = $actual;
            $actual = $this->participaciones->padreDe($actual);
        }

        return $cadena;
    }

    /**
     * Primera clave activa de la cadena de ancestros de la taquilla.
     */
    public function claveEfectivaParaCierre(EntidadRef $taquilla, TipoClave $tipo): ?ClaveOperativa
    {
        $cadena = $this->cadenaParaCierre($taquilla);

        if ($cadena === []) {
            return null;
        }

        $claves = ClaveOperativa::query()
            ->where('tipo', $tipo->value)
            ->where('activa', true)
            ->where(function ($query) use ($cadena): void {
                foreach ($cadena as $ref) {
                    $query->orWhere(function ($sub) use ($ref): void {
                        $sub->where('entidad_tipo', $ref->tipo)->where('entidad_id', $ref->id);
                    });
                }
            })
            ->get();

        if ($claves->isEmpty()) {
            return null;
        }

        $porEntidad = [];
        foreach ($claves as $clave) {
            $porEntidad[$clave->entidad_tipo.':'.$clave->entidad_id] = $clave;
        }

        $owner = $this->resolutor->resolver(
            $cadena,
            array_fill_keys(array_keys($porEntidad), true),
        );

        return $owner !== null ? ($porEntidad[$owner->clave()] ?? null) : null;
    }

    /**
     * Valida la clave de cierre de una taquilla contra el ancestro más cercano
     * con clave activa. Devuelve el origen (entidad dueña de la clave).
     *
     * @return array{valida: true, origen: array{tipo: string, id: int}}
     */
    public function validarParaCierre(EntidadRef $taquilla, TipoClave $tipo, string $clave, User $actor): array
    {
        $efectiva = $this->claveEfectivaParaCierre($taquilla, $tipo);

        if ($efectiva === null) {
            throw new ClaveCierreInvalidaException(
                ClaveCierreInvalidaException::SIN_CLAVE,
                null,
                null,
                null,
                'No hay una clave de cierre configurada para esta taquilla ni sus ancestros.',
            );
        }

        try {
            return $this->validarContra($efectiva, $taquilla, $tipo, $clave, $actor);
        } catch (ClaveOperativaBloqueadaException $e) {
            throw new ClaveCierreInvalidaException(
                ClaveCierreInvalidaException::LOCKOUT,
                $efectiva->entidad_tipo,
                (int) $efectiva->entidad_id,
                $e->bloqueadaHasta,
                $e->getMessage(),
            );
        } catch (RuntimeException $e) {
            throw new ClaveCierreInvalidaException(
                ClaveCierreInvalidaException::CLAVE_INCORRECTA,
                $efectiva->entidad_tipo,
                (int) $efectiva->entidad_id,
                null,
                $e->getMessage(),
            );
        }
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
