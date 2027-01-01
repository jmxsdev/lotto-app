<?php

namespace App\Services;

use App\Models\Participacion;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\NodoParticipacion;
use Lotto\Kernel\Participaciones\Domain\Participacion as ParticipacionDominio;
use Lotto\Kernel\Participaciones\Domain\PoliticaParticipacion;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;

/**
 * Resuelve el árbol de participación por la cadena actual.
 *
 * La fila por juego reemplaza a la global; si no hay fila para el juego, se
 * usa la global. Cada porcentaje guardado es relativo a la participación del
 * padre: si el super_master tiene 100%, un master al 10% tiene 10% del total
 * y una banca al 5% de ese master tiene 0,5% efectivo del total. La raíz
 * puede ser el super_master (total del sistema = 100%) o una entidad con su
 * porcentaje asignado (subárbol). La navegación del árbol (padre, hijos,
 * ancestros, cadenas) vive en `ArbolEntidadesService`; este servicio solo
 * resuelve y asigna porcentajes.
 */
final class ParticipacionService
{
    public function __construct(
        private readonly PoliticaParticipacion $politica = new PoliticaParticipacion,
        private readonly ArbolEntidadesService $arbol = new ArbolEntidadesService,
    ) {}

    public function arbol(EntidadRef $raiz, ?int $juegoId, DateTimeImmutable $fecha): NodoParticipacion
    {
        $mapa = $this->mapaPorcentajes($juegoId, $fecha);

        return $this->nodo($raiz, $this->asignadoDe($raiz, $mapa), $mapa, $juegoId);
    }

    /**
     * Asigna el porcentaje de un hijo directo.
     *
     * El padre debe ser el padre actual del hijo; la suma de los hijos
     * directos no puede superar el 100% de la participación del padre. El
     * porcentaje puede guardarse aunque el padre no tenga participación
     * efectiva todavía: queda latente y recibe monto cuando un ancestro
     * recupere participación. Escribe historial: cierra la fila vigente e
     * inserta la nueva.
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
        $padreModel = $this->arbol->entidad($padre);

        if ($padreModel === null) {
            throw new \InvalidArgumentException('La entidad padre no existe.');
        }

        $esHijoDirecto = false;

        foreach ($this->arbol->hijosDe($padre, $padreModel) as [$hijoRef]) {
            if ($hijoRef->igualA($hijo)) {
                $esHijoDirecto = true;
                break;
            }
        }

        if (! $esHijoDirecto) {
            throw new \InvalidArgumentException('La entidad no es hija directa del padre.');
        }

        $modeloHijo = $this->arbol->entidad($hijo);

        if ($modeloHijo === null) {
            throw new ParticipacionAsignacionInvalida('La entidad hija no existe.');
        }

        $ahora = new DateTimeImmutable('now');
        $mapa = $this->mapaPorcentajes($juegoId, $ahora);

        $otros = [];

        foreach ($this->arbol->hijosDe($padre, $padreModel) as [$hijoRef]) {
            if (! $hijoRef->igualA($hijo)) {
                $otros[] = $this->porcentajeDe($mapa, $padre, $hijoRef);
            }
        }

        $decision = $this->politica->validarAsignacion($porcentaje, ...$otros);

        if ($decision->esDenegado()) {
            $sumaOtrosBps = 0;

            foreach ($otros as $otro) {
                $sumaOtrosBps += $otro->bps;
            }

            throw new ParticipacionAsignacionInvalida(
                $decision->motivo() ?? 'Asignación inválida.',
                max(0, Porcentaje::TOTAL_BPS - $sumaOtrosBps),
                [],
            );
        }

        // Bajar o subir el porcentaje de un hijo no reescribe los porcentajes
        // de sus propios hijos: como son relativos, el monto de todo el
        // subárbol se escala al cambiar el ancestro. Si el padre no tiene
        // participación efectiva, la configuración queda latente.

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
            $modelo = $this->arbol->entidad($hijo->entidad);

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
                ...array_map(static fn (NodoParticipacion $h): Porcentaje => $h->asignado, $nodo->hijos),
            ),
            'hijos' => $hijos,
        ];
    }

    /**
     * Mapa de participaciones vigentes como objetos de dominio, por clave
     * padre|hijo. La fila por juego reemplaza a la global.
     *
     * @return array<string, ParticipacionDominio>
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
            $dominio = $this->dominioDe($fila);
            $clave = $this->claveFila($dominio->padre->tipo, $dominio->padre->id, $dominio->hijo->tipo, $dominio->hijo->id);

            if ($dominio->juegoId === null) {
                $global[$clave] = $dominio;
            } else {
                $porJuego[$clave] = $dominio;
            }
        }

        return $porJuego + $global;
    }

    private function dominioDe(Participacion $fila): ParticipacionDominio
    {
        return new ParticipacionDominio(
            padre: new EntidadRef($fila->padre_tipo, (int) $fila->padre_id),
            hijo: new EntidadRef($fila->hijo_tipo, (int) $fila->hijo_id),
            juegoId: $fila->juego_id === null ? null : (int) $fila->juego_id,
            porcentaje: Porcentaje::desdeBps((int) $fila->porcentaje_bps),
            vigenteDesde: $this->fechaDe($fila->vigente_desde),
            vigenteHasta: $fila->vigente_hasta !== null ? $this->fechaDe($fila->vigente_hasta) : null,
        );
    }

    private function fechaDe(mixed $valor): DateTimeImmutable
    {
        return $valor instanceof \DateTimeInterface
            ? new DateTimeImmutable($valor->format('Y-m-d H:i:s'))
            : new DateTimeImmutable((string) $valor);
    }

    /**
     * @param  array<string, ParticipacionDominio>  $mapa
     */
    private function nodo(EntidadRef $entidad, Porcentaje $asignado, array $mapa, ?int $juegoId): NodoParticipacion
    {
        $modelo = $this->arbol->entidad($entidad);

        if ($modelo === null) {
            throw new \InvalidArgumentException("Entidad {$entidad->clave()} no encontrada.");
        }

        $hijos = [];

        foreach ($this->arbol->hijosDe($entidad, $modelo) as [$hijoRef, $hijoModelo]) {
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
     * @param  array<string, ParticipacionDominio>  $mapa
     */
    private function porcentajeDe(array $mapa, EntidadRef $padre, EntidadRef $hijo): Porcentaje
    {
        $fila = $mapa[$this->claveFila($padre->tipo, $padre->id, $hijo->tipo, $hijo->id)] ?? null;

        return $fila !== null
            ? $fila->porcentaje
            : Porcentaje::cero();
    }

    /**
     * @param  array<string, ParticipacionDominio>  $mapa
     */
    private function asignadoDe(EntidadRef $entidad, array $mapa): Porcentaje
    {
        if ($entidad->tipo === 'super_master') {
            return Porcentaje::cien();
        }

        $padre = $this->arbol->padreDe($entidad);

        return $padre !== null
            ? $this->porcentajeDe($mapa, $padre, $entidad)
            : Porcentaje::cero();
    }

    public function politica(): PoliticaParticipacion
    {
        return $this->politica;
    }

    private function claveFila(string $padreTipo, int $padreId, string $hijoTipo, int $hijoId): string
    {
        return $padreTipo.':'.$padreId.'|'.$hijoTipo.':'.$hijoId;
    }
}
