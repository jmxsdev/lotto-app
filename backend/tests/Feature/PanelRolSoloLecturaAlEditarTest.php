<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * El panel trata el rol de un usuario como de solo lectura al editarlo: el
 * rol solo viaja en el alta, porque el backend no cambia el rol de un usuario
 * que ya lo tiene asignado.
 *
 * Verificación estructural sobre las cuatro páginas con flujo de alta y
 * edición de usuario: el cuerpo del PUT no lleva `role`, el cuerpo del POST
 * sí, y el selector de rol queda deshabilitado al editar.
 */
class PanelRolSoloLecturaAlEditarTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    private function paginasConEnvioDeUsuario(): array
    {
        return [
            'usuarios' => ['usuarios.astro', "f.addEventListener('submit'"],
            'bancas' => ['bancas/detalle.astro', "document.getElementById('user-form').addEventListener('submit'"],
            'grupos' => ['grupos/detalle.astro', "document.getElementById('user-form').addEventListener('submit'"],
            'taquillas' => ['taquillas/detalle.astro', "document.getElementById('user-form').addEventListener('submit'"],
        ];
    }

    private function fuente(string $pagina): string
    {
        $ruta = base_path('../panel/src/pages/'.$pagina);

        $this->assertFileExists($ruta);

        return File::get($ruta);
    }

    /**
     * Código del submit de usuario, desde el listener hasta el PUT.
     */
    private function envio(string $pagina, string $ancla): string
    {
        $fuente = $this->fuente($pagina);

        $inicio = strpos($fuente, $ancla);
        $this->assertNotFalse($inicio, "{$pagina}: no se encontró el submit del formulario de usuario.");

        $fin = strpos($fuente, "apiFetch('PUT'", $inicio);
        $this->assertNotFalse($fin, "{$pagina}: el submit del formulario de usuario no llega a un PUT.");

        return substr($fuente, $inicio, $fin - $inicio);
    }

    /**
     * Todo lo que se ejecuta antes de la rama de creación: el cuerpo inicial y
     * la rama de edición (`if (editId|userEditId) { ... }`).
     */
    private function ladoDeEdicion(string $envio, string $pagina): string
    {
        $apertura = preg_match('/if \((?:editId|userEditId)\) \{/', $envio, $coincidencia, PREG_OFFSET_CAPTURE);
        $this->assertSame(1, $apertura, "{$pagina}: el submit no separa la edición de la creación.");

        $creacion = strpos($envio, '} else {', $coincidencia[0][1]);
        $this->assertNotFalse($creacion, "{$pagina}: el submit no tiene rama de creación.");

        return substr($envio, 0, $creacion);
    }

    private function ramaDeCreacion(string $envio, string $pagina): string
    {
        $inicio = strpos($envio, '} else {');
        $this->assertNotFalse($inicio, "{$pagina}: el submit no tiene rama de creación.");

        return substr($envio, $inicio);
    }

    public function test_la_edicion_de_usuario_no_envia_el_rol(): void
    {
        foreach ($this->paginasConEnvioDeUsuario() as $nombre => [$pagina, $ancla]) {
            $ladoDeEdicion = $this->ladoDeEdicion($this->envio($pagina, $ancla), $pagina);

            $this->assertDoesNotMatchRegularExpression(
                '/\brole\s*:/',
                $ladoDeEdicion,
                "{$nombre}: el cuerpo de la edición no debe incluir la clave `role`.",
            );

            $this->assertStringNotContainsString(
                'body.role',
                $ladoDeEdicion,
                "{$nombre}: la edición de usuario no debe asignar el rol en el PUT.",
            );
        }
    }

    public function test_el_alta_de_usuario_sigue_enviando_el_rol_inicial(): void
    {
        foreach ($this->paginasConEnvioDeUsuario() as $nombre => [$pagina, $ancla]) {
            $envio = $this->envio($pagina, $ancla);

            $this->assertStringContainsString(
                'body.role =',
                $this->ramaDeCreacion($envio, $pagina),
                "{$nombre}: el alta de usuario debe seguir enviando el rol inicial.",
            );

            $this->assertSame(
                1,
                substr_count($envio, 'body.role'),
                "{$nombre}: el rol solo debe enviarse una vez, en el alta.",
            );
        }
    }

    public function test_la_edicion_no_pide_razon_de_cambio_de_rol(): void
    {
        foreach ($this->paginasConEnvioDeUsuario() as $nombre => [$pagina, $ancla]) {
            $this->assertStringNotContainsString(
                'role: body.role',
                $this->envio($pagina, $ancla),
                "{$nombre}: la edición no debe pedir razón de cambio de rol.",
            );
        }
    }

    public function test_el_selector_de_rol_queda_deshabilitado_al_editar(): void
    {
        $conSelector = [
            'usuarios' => 'usuarios.astro',
            'bancas' => 'bancas/detalle.astro',
            'grupos' => 'grupos/detalle.astro',
        ];

        foreach ($conSelector as $nombre => $pagina) {
            $this->assertMatchesRegularExpression(
                '/(?:f\.role|roleSel)\.disabled = !!u;/',
                $this->fuente($pagina),
                "{$nombre}: el selector de rol debe quedar deshabilitado al editar un usuario.",
            );
        }

        // La página de taquillas no ofrece selector: el rol se muestra como texto.
        $this->assertStringNotContainsString('id="user-role"', $this->fuente('taquillas/detalle.astro'));
    }
}
