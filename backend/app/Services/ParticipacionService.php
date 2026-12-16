<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Participacion;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\NodoParticipacion;
use Lotto\Kernel\Participaciones\Domain\PoliticaParticipacion;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;

/**
 * Resuelve el árbol de participación por la cadena actual.
 *
 * La fila por juego reemplaza a la global; si no hay fila para el juego, se
 * usa la global. La raíz puede ser el super_master (total del sistema = 100%)
 * o una entidad con su porcentaje asignado (subárbol).
 */
final class ParticipacionService
{
    public const TIPOS = ['super_master', 'master', 'banca', 'grupo', 'agencia', 'taquilla'];

    public function __construct(
        private readonly PoliticaParticipacion $politica = new PoliticaParticipacion,
    ) {}

    public function arbol(EntidadRef $raiz, ?int $juegoId, DateTimeImmutable $fecha): NodoParticipacion
    {
        $mapa = $this->mapaPorcentajes($juegoId, $fecha);

        return $this->nodo($raiz, $this->asignadoDe($raiz, $mapa), $mapa, $juegoId);
    }

    /**
     * Asigna el porcentaje de un hijo directo.
     *
     * El padre debe ser el padre actual del hijo; la suma de hijos no puede
     * superar el porcentaje asignado al padre. Escribe historial: cierra la
     * fila vigente e inserta la nueva.
     *
     * @throws \InvalidArgumentException
     */
    public function asignar(
        EntidadRef $padre,
        EntidadRef $hijo,
        ?int $juegoId,
        Porcentaje $porcentaje,
        int $actorId,
        ?string $reasonCode = null,
        ?string $reasonText = null,
    ): NodoParticipacion {
        $padreModel = $this->entidad($padre);

        if ($padreModel === null) {
            throw new \InvalidArgumentException('La entidad padre no existe.');
        }

        $esHijoDirecto = false;

        foreach ($this->hijosDe($padre, $padreModel) as [$hijoRef]) {
            if ($hijoRef->igualA($hijo)) {
                $esHijoDirecto = true;
                break;
            }
        }

        if (! $esHijoDirecto) {
            throw new \InvalidArgumentException('La entidad no es hija directa del padre.');
        }

        $modeloHijo = $this->entidad($hijo);

        if ($modeloHijo === null) {
            throw new ParticipacionAsignacionInvalida('La entidad hija no existe.');
        }

        // El diseño exige validar el estado activo: un hijo inactivo no
        // recibe asignación hasta reactivarlo.
        if (! (bool) $modeloHijo->getAttribute('active')) {
            throw new ParticipacionAsignacionInvalida(
                'No se puede asignar participación a una entidad inactiva.',
            );
        }

        $ahora = new DateTimeImmutable('now');
        $mapa = $this->mapaPorcentajes($juegoId, $ahora);
        $asignadoPadre = $this->asignadoDe($padre, $mapa);

        $otros = [];

        foreach ($this->hijosDe($padre, $padreModel) as [$hijoRef]) {
            if (! $hijoRef->igualA($hijo)) {
                $otros[] = $this->porcentajeDe($mapa, $padre, $hijoRef);
            }
        }

        $decision = $this->politica->validarAsignacion($asignadoPadre, $porcentaje, ...$otros);

        if ($decision->esDenegado()) {
            $sumaOtrosBps = 0;

            foreach ($otros as $otro) {
                $sumaOtrosBps += $otro->bps;
            }

            throw new ParticipacionAsignacionInvalida(
                $decision->motivo() ?? 'Asignación inválida.',
                max(0, $asignadoPadre->bps - $sumaOtrosBps),
                [],
            );
        }

        // Un hijo no puede quedar por debajo de lo que ya reparte a sus
        // propios hijos (los nietos no se reescriben automáticamente).
        $sumaNietosBps = 0;
        $hijosAfectados = [];

        foreach ($this->hijosDe($hijo, $modeloHijo) as [$nietoRef]) {
            $nietoBps = $this->porcentajeDe($mapa, $hijo, $nietoRef)->bps;
            $sumaNietosBps += $nietoBps;

            if ($nietoBps > 0) {
                $hijosAfectados[] = [
                    'entidad' => ['tipo' => $nietoRef->tipo, 'id' => $nietoRef->id],
                    'porcentaje_bps' => $nietoBps,
                ];
            }
        }

        if ($porcentaje->bps < $sumaNietosBps) {
            throw new ParticipacionAsignacionInvalida(
                'El porcentaje no puede ser menor que la suma ya asignada a sus hijos directos.',
                null,
                $hijosAfectados,
            );
        }

        DB::transaction(function () use ($padre, $hijo, $juegoId, $porcentaje, $actorId, $ahora, $reasonCode, $reasonText): void {
            $anterior = Participacion::query()
                ->where('padre_tipo', $padre->tipo)
                ->where('padre_id', $padre->id)
                ->where('hijo_tipo', $hijo->tipo)
                ->where('hijo_id', $hijo->id)
                ->where('juego_id', $juegoId)
                ->whereNull('vigente_hasta')
                ->orderByDesc('id')
                ->first();

            $porcentajeAnteriorBps = $anterior !== null ? (int) $anterior->porcentaje_bps : null;

            Participacion::query()
                ->where('padre_tipo', $padre->tipo)
                ->where('padre_id', $padre->id)
                ->where('hijo_tipo', $hijo->tipo)
                ->where('hijo_id', $hijo->id)
                ->where('juego_id', $juegoId)
                ->whereNull('vigente_hasta')
                ->update(['vigente_hasta' => $ahora, 'updated_by' => $actorId]);

            if (! $porcentaje->esCero()) {
                Participacion::create([
                    'padre_tipo' => $padre->tipo,
                    'padre_id' => $padre->id,
                    'hijo_tipo' => $hijo->tipo,
                    'hijo_id' => $hijo->id,
                    'juego_id' => $juegoId,
                    'porcentaje_bps' => $porcentaje->bps,
                    'porcentaje_anterior_bps' => $porcentajeAnteriorBps,
                    'reason_code' => $reasonCode,
                    'reason_text' => $reasonText,
                    'vigente_desde' => $ahora,
                    'vigente_hasta' => null,
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                ]);
            }
        });

        return $this->arbol($padre, $juegoId, $ahora);
    }

    /**
     * @return array{entidad: EntidadRef, asignado: Porcentaje, retenido: Porcentaje, disponible: Porcentaje, hijos: array<int, array<string, mixed>>}
     */
    public function estado(EntidadRef $entidad, ?int $juegoId, DateTimeImmutable $fecha): array
    {
        $nodo = $this->arbol($entidad, $juegoId, $fecha);

        $hijos = array_map(function (NodoParticipacion $hijo): array {
            $modelo = $this->entidad($hijo->entidad);

            return [
                'entidad' => ['tipo' => $hijo->entidad->tipo, 'id' => $hijo->entidad->id],
                'nombre' => $modelo?->getAttribute('name'),
                'codigo' => $modelo?->getAttribute('code'),
                'porcentaje_bps' => $hijo->asignado->bps,
                'porcentaje' => $hijo->asignado->aPorcentaje(),
                'activa' => $hijo->activa,
            ];
        }, $nodo->hijos);

        return [
            'entidad' => $nodo->entidad,
            'asignado' => $nodo->asignado,
            'retenido' => $nodo->retenido($this->politica),
            'disponible' => $this->politica->disponible(
                $nodo->asignado,
                ...array_map(static fn (NodoParticipacion $h): Porcentaje => $h->asignado, $nodo->hijos),
            ),
            'hijos' => $hijos,
        ];
    }

    /**
     * @return array<string, Participacion>
     */
    private function mapaPorcentajes(?int $juegoId, DateTimeImmutable $fecha): array
    {
        $filas = Participacion::query()
            ->where('vigente_desde', '<=', $fecha)
            ->where(function ($query) use ($fecha): void {
                $query->whereNull('vigente_hasta')
                    ->orWhere('vigente_hasta', '>', $fecha);
            })
            ->where(function ($query) use ($juegoId): void {
                $query->whereNull('juego_id');

                if ($juegoId !== null) {
                    $query->orWhere('juego_id', $juegoId);
                }
            })
            ->get();

        $global = [];
        $porJuego = [];

        foreach ($filas as $fila) {
            $clave = $this->claveFila($fila->padre_tipo, (int) $fila->padre_id, $fila->hijo_tipo, (int) $fila->hijo_id);

            if ($fila->juego_id === null) {
                $global[$clave] = $fila;
            } else {
                $porJuego[$clave] = $fila;
            }
        }

        return $porJuego + $global;
    }

    /**
     * @param  array<string, Participacion>  $mapa
     */
    private function nodo(EntidadRef $entidad, Porcentaje $asignado, array $mapa, ?int $juegoId): NodoParticipacion
    {
        $modelo = $this->entidad($entidad);

        if ($modelo === null) {
            throw new \InvalidArgumentException("Entidad {$entidad->clave()} no encontrada.");
        }

        $hijos = [];

        foreach ($this->hijosDe($entidad, $modelo) as [$hijoRef, $hijoModelo]) {
            $hijos[] = $this->nodo(
                $hijoRef,
                $this->porcentajeDe($mapa, $entidad, $hijoRef),
                $mapa,
                $juegoId,
            );
        }

        return new NodoParticipacion(
            $entidad,
            $asignado,
            $hijos,
            (bool) $modelo->getAttribute('active'),
        );
    }

    /**
     * @param  array<string, Participacion>  $mapa
     */
    private function porcentajeDe(array $mapa, EntidadRef $padre, EntidadRef $hijo): Porcentaje
    {
        $fila = $mapa[$this->claveFila($padre->tipo, $padre->id, $hijo->tipo, $hijo->id)] ?? null;

        return $fila !== null
            ? Porcentaje::desdeBps((int) $fila->porcentaje_bps)
            : Porcentaje::cero();
    }

    /**
     * @param  array<string, Participacion>  $mapa
     */
    private function asignadoDe(EntidadRef $entidad, array $mapa): Porcentaje
    {
        if ($entidad->tipo === 'super_master') {
            return Porcentaje::cien();
        }

        $padre = $this->padreDe($entidad);

        return $padre !== null
            ? $this->porcentajeDe($mapa, $padre, $entidad)
            : Porcentaje::cero();
    }

    public function padreDe(EntidadRef $entidad): ?EntidadRef
    {
        $modelo = $this->entidad($entidad);

        if ($modelo === null) {
            return null;
        }

        return match (true) {
            $modelo instanceof Master => $modelo->super_master_id !== null
                ? new EntidadRef('super_master', (int) $modelo->super_master_id)
                : null,
            $modelo instanceof Banca => $modelo->master_id !== null
                ? new EntidadRef('master', (int) $modelo->master_id)
                : null,
            $modelo instanceof Grupo => $modelo->banca_id !== null
                ? new EntidadRef('banca', (int) $modelo->banca_id)
                : null,
            $modelo instanceof Agencia => $modelo->grupo_id !== null
                ? new EntidadRef('grupo', (int) $modelo->grupo_id)
                : null,
            $modelo instanceof Taquilla => match (true) {
                $modelo->agencia_id !== null => new EntidadRef('agencia', (int) $modelo->agencia_id),
                // Taquilla legacy sin local: no se rompe la cadena; su padre
                // directo pasa a ser el grupo.
                $modelo->grupo_id !== null => new EntidadRef('grupo', (int) $modelo->grupo_id),
                default => null,
            },
            default => null,
        };
    }

    /**
     * @return array<int, array{0: EntidadRef, 1: Model}>
     */
    private function hijosDe(EntidadRef $entidad, Model $modelo): array
    {
        $hijos = match (true) {
            $modelo instanceof SuperMaster => Master::query()
                ->where('super_master_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Master $hijo): array => [new EntidadRef('master', (int) $hijo->id), $hijo]),
            $modelo instanceof Master => Banca::query()
                ->where('master_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Banca $hijo): array => [new EntidadRef('banca', (int) $hijo->id), $hijo]),
            $modelo instanceof Banca => Grupo::query()
                ->where('banca_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Grupo $hijo): array => [new EntidadRef('grupo', (int) $hijo->id), $hijo]),
            $modelo instanceof Grupo => collect()
                ->merge(
                    Agencia::query()
                        ->where('grupo_id', $modelo->id)
                        ->orderBy('id')
                        ->get()
                        ->map(fn (Agencia $hijo): array => [new EntidadRef('agencia', (int) $hijo->id), $hijo])
                )
                ->merge(
                    // Taquillas legacy sin agencia: cuelgan directo del grupo.
                    Taquilla::query()
                        ->where('grupo_id', $modelo->id)
                        ->whereNull('agencia_id')
                        ->orderBy('id')
                        ->get()
                        ->map(fn (Taquilla $hijo): array => [new EntidadRef('taquilla', (int) $hijo->id), $hijo])
                ),
            $modelo instanceof Agencia => Taquilla::query()
                ->where('agencia_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Taquilla $hijo): array => [new EntidadRef('taquilla', (int) $hijo->id), $hijo]),
            default => collect(),
        };

        return $hijos->all();
    }

    public function politica(): PoliticaParticipacion
    {
        return $this->politica;
    }

    /**
     * Ancestros de una entidad, del padre directo hacia la raíz.
     *
     * @return EntidadRef[]
     */
    public function ancestros(EntidadRef $entidad): array
    {
        $ancestros = [];
        $actual = $entidad;

        while (($padre = $this->padreDe($actual)) !== null) {
            $ancestros[] = $padre;
            $actual = $padre;
        }

        return $ancestros;
    }

    /**
     * @return EntidadRef[]
     */
    public function descendientes(EntidadRef $raiz): array
    {
        $modelo = $this->entidad($raiz);

        if ($modelo === null) {
            return [];
        }

        $descendientes = [];

        foreach ($this->hijosDe($raiz, $modelo) as [$hijoRef]) {
            $descendientes[] = $hijoRef;
            $descendientes = array_merge($descendientes, $this->descendientes($hijoRef));
        }

        return $descendientes;
    }

    public function tipoDe(Model $modelo): ?string
    {
        return match (true) {
            $modelo instanceof SuperMaster => 'super_master',
            $modelo instanceof Master => 'master',
            $modelo instanceof Banca => 'banca',
            $modelo instanceof Grupo => 'grupo',
            $modelo instanceof Agencia => 'agencia',
            $modelo instanceof Taquilla => 'taquilla',
            default => null,
        };
    }

    public function entidad(EntidadRef $entidad): ?Model
    {
        return match ($entidad->tipo) {
            'super_master' => SuperMaster::find($entidad->id),
            'master' => Master::find($entidad->id),
            'banca' => Banca::find($entidad->id),
            'grupo' => Grupo::find($entidad->id),
            'agencia' => Agencia::find($entidad->id),
            'taquilla' => Taquilla::find($entidad->id),
            default => null,
        };
    }

    private function claveFila(string $padreTipo, int $padreId, string $hijoTipo, int $hijoId): string
    {
        return $padreTipo.':'.$padreId.'|'.$hijoTipo.':'.$hijoId;
    }
}
