<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Panel existente con el principal de sistema.
 *
 * Verificación estructural sobre las fuentes del panel (mismo patrón que los
 * tests de panel vigentes): la página de login admite el rol del principal de
 * sistema, `can()` lo trata como a `super_master` y el layout le muestra todos
 * los menús, sin quitarle ningún menú a los roles de negocio.
 */
final class PrincipalDeSistemaPanelTest extends TestCase
{
    private function fuente(string $relativa): string
    {
        $ruta = base_path('../panel/src/'.$relativa);

        $this->assertFileExists($ruta);

        return File::get($ruta);
    }

    public function test_la_pagina_de_login_admite_el_rol_del_principal_de_sistema(): void
    {
        $fuente = $this->fuente('pages/login.astro');

        $this->assertSame(
            1,
            preg_match('/const ROLES_PERMITIDOS = \[(.*?)\];/', $fuente, $coincidencia),
            'La página de login debe declarar su whitelist de roles de panel.'
        );

        $this->assertStringContainsString("'system_admin'", $coincidencia[1]);
    }

    public function test_can_trata_al_principal_de_sistema_como_a_super_master(): void
    {
        $fuente = $this->fuente('utils/api.ts');

        $inicio = strpos($fuente, 'export function can(');

        $this->assertNotFalse($inicio, 'El panel debe exponer `can()`.');

        $cuerpo = substr($fuente, $inicio);

        $this->assertStringContainsString("'system_admin'", $cuerpo);
        $this->assertMatchesRegularExpression(
            "/user\.role === 'system_admin'[^\n]*return true/",
            $cuerpo,
            '`can()` debe dejar pasar siempre al principal de sistema.'
        );
    }

    public function test_el_layout_muestra_todos_los_menus_para_el_principal_de_sistema(): void
    {
        $condiciones = $this->condicionesDeMenu($this->fuente('layouts/AdminLayout.astro'));

        $menus = [
            'Masters', 'Bancas', 'Grupos', 'Agencias', 'Taquillas', 'Juegos',
            'Mi entidad', 'Límites', 'Tasas', 'Configuraciones', 'Clave operativa', 'Logs',
        ];

        foreach ($menus as $menu) {
            $this->assertArrayHasKey($menu, $condiciones, "El layout debe seguir condicionando el menú {$menu}.");
            $this->assertStringContainsString(
                "'system_admin'",
                $condiciones[$menu],
                "El menú {$menu} debe mostrarse para el principal de sistema."
            );
        }

        // La auditoría se muestra por permiso efectivo: `can()` ya deja pasar al
        // principal de sistema.
        $this->assertStringContainsString(
            "can('view_audit')",
            $this->fuente('layouts/AdminLayout.astro')
        );
    }

    public function test_los_menus_de_cada_rol_de_negocio_no_cambian(): void
    {
        $condiciones = $this->condicionesDeMenu($this->fuente('layouts/AdminLayout.astro'));

        $rolesVigentes = [
            'Masters' => ['super_master'],
            'Bancas' => ['super_master', 'master'],
            'Grupos' => ['super_master', 'master', 'banca'],
            'Agencias' => ['super_master', 'master', 'banca', 'grupo'],
            'Taquillas' => ['super_master', 'master', 'banca', 'grupo', 'agencia'],
            'Juegos' => ['super_master', 'master'],
            'Mi entidad' => ['super_master', 'master', 'banca', 'grupo', 'agencia'],
            'Límites' => ['super_master', 'master', 'banca', 'grupo'],
            'Tasas' => ['super_master', 'master'],
            'Configuraciones' => ['super_master', 'master'],
            'Clave operativa' => ['super_master', 'master', 'banca', 'grupo', 'agencia'],
            'Logs' => ['super_master', 'master'],
        ];

        foreach ($rolesVigentes as $menu => $roles) {
            foreach ($roles as $rol) {
                $this->assertStringContainsString(
                    "'{$rol}'",
                    $condiciones[$menu],
                    "El menú {$menu} debe seguir mostrándose para el rol {$rol}."
                );
            }
        }

        // Ningún rol de negocio gana menús que hoy no tiene.
        $this->assertStringNotContainsString("'taquilla'", $condiciones['Logs']);
        $this->assertStringNotContainsString("'banca'", $condiciones['Masters']);
        $this->assertStringNotContainsString("'agencia'", $condiciones['Límites']);
    }

    /**
     * Condición de visibilidad de cada menú condicionado por rol.
     *
     * @return array<string, string>
     */
    private function condicionesDeMenu(string $fuente): array
    {
        $coincidencias = [];

        preg_match_all(
            "/if \(([^\n]*?)\) (?:sidebarNav\.appendChild\(addLink\(|entidades\.push\(\{\s*label:\s*)'([^']+)'/",
            $fuente,
            $coincidencias,
            PREG_SET_ORDER,
        );

        $condiciones = [];

        foreach ($coincidencias as $coincidencia) {
            $condiciones[$coincidencia[2]] = $coincidencia[1];
        }

        return $condiciones;
    }
}
