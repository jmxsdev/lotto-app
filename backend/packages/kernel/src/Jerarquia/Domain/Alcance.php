<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;

/**
 * Alcance de visibilidad de un actor.
 *
 * - Global: solo para el principal de sistema.
 * - Subarbol(raices): el actor ve los árboles que cuelgan de esas raíces.
 * - Vacio: no ve nada.
 */
final readonly class Alcance
{
    private const GLOBAL = 'global';

    private const SUBARBOL = 'subarbol';

    private const VACIO = 'vacio';

    /**
     * @param  NodoId[]  $raices
     */
    private function __construct(
        private string $tipo,
        private array $raices = [],
    ) {}

    public static function para(Actor $actor): self
    {
        if ($actor->esSistema()) {
            return self::global();
        }

        $raices = $actor->raices();

        return $raices === [] ? self::vacio() : self::subarbol(...$raices);
    }

    public static function subarbol(NodoId ...$raices): self
    {
        if ($raices === []) {
            return self::vacio();
        }

        foreach ($raices as $raiz) {
            if ($raiz->nivel !== Nivel::SuperMaster) {
                throw new \InvalidArgumentException('Las raíces del alcance deben ser super_master.');
            }
        }

        return new self(self::SUBARBOL, $raices);
    }

    public static function vacio(): self
    {
        return new self(self::VACIO);
    }

    public function esGlobal(): bool
    {
        return $this->tipo === self::GLOBAL;
    }

    public function esSubarbol(): bool
    {
        return $this->tipo === self::SUBARBOL;
    }

    public function esVacio(): bool
    {
        return $this->tipo === self::VACIO;
    }

    /**
     * @return NodoId[]
     */
    public function raices(): array
    {
        return $this->raices;
    }

    /**
     * ¿El nodo es una de las raíces del alcance (o el alcance es global)?
     */
    public function incluyeRaiz(NodoId $nodo): bool
    {
        if ($this->esGlobal()) {
            return true;
        }

        if ($this->esVacio()) {
            return false;
        }

        foreach ($this->raices as $raiz) {
            if ($raiz->es($nodo)) {
                return true;
            }
        }

        return false;
    }

    private static function global(): self
    {
        return new self(self::GLOBAL);
    }
}
