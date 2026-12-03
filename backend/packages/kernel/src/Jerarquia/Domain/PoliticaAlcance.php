<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use Lotto\Kernel\Identidad\Domain\Rol;

/**
 * Política pura de alcance.
 *
 * No consulta la base de datos, no aborta y no conoce Laravel. El alcance de
 * un actor de negocio se calcula desde sus raíces efectivas (el nodo propio
 * del actor); el principal de sistema es el único con alcance global.
 */
final class PoliticaAlcance
{
    public function visibilidad(Actor $actor, Recurso $recurso): Alcance
    {
        $alcance = Alcance::para($actor);

        if ($alcance->esGlobal() || $alcance->esVacio()) {
            return $alcance;
        }

        return $this->enAlcance($recurso->nodo, $alcance) ? $alcance : Alcance::vacio();
    }

    public function puedeGestionar(Actor $actor, NodoJerarquico $nodo): Decision
    {
        return $this->decidir($actor, $nodo, 'gestionar');
    }

    public function puedeOperar(Actor $actor, NodoJerarquico $nodo): Decision
    {
        return $this->decidir($actor, $nodo, 'operar');
    }

    public function puedeCrear(Actor $actor, Rol $rol, NodoJerarquico $padre): Decision
    {
        if ($actor->esSistema()) {
            return Decision::permitido();
        }

        if ($rol === Rol::SuperMaster) {
            return Decision::denegado('El super_master solo se crea por provisioning.');
        }

        $alcance = Alcance::para($actor);

        if (! $this->enAlcance($padre, $alcance)) {
            return Decision::denegado('El padre está fuera del alcance del actor.');
        }

        if ($rol->nivel()->padre() !== $padre->nivel()) {
            return Decision::denegado('El rol no corresponde a un hijo del nivel del padre.');
        }

        if ($actor->nivel === null || $actor->nivel->jerarquia() < $padre->nivel()->jerarquia()) {
            return Decision::denegado('El actor no tiene nivel suficiente para crear en ese padre.');
        }

        return Decision::permitido();
    }

    private function decidir(Actor $actor, NodoJerarquico $nodo, string $accion): Decision
    {
        if ($actor->esSistema()) {
            return Decision::permitido();
        }

        $alcance = Alcance::para($actor);

        if (! $this->enAlcance($nodo, $alcance)) {
            return Decision::denegado('El nodo está fuera del alcance del actor.');
        }

        if ($actor->nivel === null || $actor->nivel->jerarquia() < $nodo->nivel()->jerarquia()) {
            return Decision::denegado("El actor no tiene nivel suficiente para {$accion} el nodo.");
        }

        return Decision::permitido();
    }

    private function enAlcance(NodoJerarquico $nodo, Alcance $alcance): bool
    {
        if ($alcance->esGlobal()) {
            return true;
        }

        if ($alcance->esVacio()) {
            return false;
        }

        foreach ($alcance->raices() as $raiz) {
            if ($nodo->id->es($raiz)) {
                return true;
            }
        }

        if ($nodo->cadena === null) {
            return false;
        }

        foreach ($alcance->raices() as $raiz) {
            if ($nodo->cadena->contiene($raiz)) {
                return true;
            }
        }

        return false;
    }
}
