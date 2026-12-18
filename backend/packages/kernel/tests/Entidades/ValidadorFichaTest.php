<?php

namespace Lotto\Kernel\Tests\Entidades;

use Lotto\Kernel\Entidades\Domain\FichaContacto;
use Lotto\Kernel\Entidades\Domain\FichaFiscal;
use Lotto\Kernel\Entidades\Domain\PerfilEntidad;
use Lotto\Kernel\Entidades\Domain\ValidadorFicha;
use PHPUnit\Framework\TestCase;

final class ValidadorFichaTest extends TestCase
{
    private ValidadorFicha $validador;

    protected function setUp(): void
    {
        $this->validador = new ValidadorFicha;
    }

    public function test_perfil_valido(): void
    {
        $perfil = $this->perfil(
            email: 'banca@example.com',
            telefono: '0414-1234567',
            rif: 'J-30468971-3',
            razonSocial: 'Banca Ejemplo, C.A.',
            direccionFiscal: 'Av. Principal, Torre 1',
            pais: 'VE',
            regimenFiscal: 'ordinario',
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertTrue($resultado->esValido());
        $this->assertSame([], $resultado->errores());
    }

    public function test_perfil_sin_campos_opcionales_es_valido(): void
    {
        $perfil = new PerfilEntidad(
            nombre: 'Banca',
            codigo: 'BT001',
            contacto: new FichaContacto,
            fiscal: new FichaFiscal,
        );

        $this->assertTrue($this->validador->validarPerfil($perfil)->esValido());
    }

    public function test_email_y_telefono_invalidos(): void
    {
        $perfil = $this->perfil(
            email: 'no-es-email',
            telefono: 'abc',
            rif: 'J-30468971-3',
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertArrayHasKey('email', $resultado->errores());
        $this->assertArrayHasKey('telefono', $resultado->errores());
    }

    public function test_rif_invalido(): void
    {
        $perfil = $this->perfil(rif: '123');

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertArrayHasKey('rif', $resultado->errores());
    }

    public function test_rif_con_digito_verificador_incorrecto_se_rechaza(): void
    {
        $perfil = $this->perfil(rif: 'J-30468971-4');

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertSame('El RIF no es válido.', $resultado->errores()['rif']);
    }

    public function test_rif_sin_guiones_es_valido(): void
    {
        $perfil = $this->perfil(rif: 'J304689713');

        $this->assertTrue($this->validador->validarPerfil($perfil)->esValido());
    }

    public function test_nombre_y_codigo_obligatorios(): void
    {
        $perfil = new PerfilEntidad(
            nombre: '   ',
            codigo: '',
            contacto: new FichaContacto,
            fiscal: new FichaFiscal,
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertArrayHasKey('nombre', $resultado->errores());
        $this->assertArrayHasKey('codigo', $resultado->errores());
    }

    public function test_patron_de_rif_inyectable(): void
    {
        $validador = new ValidadorFicha('/^\d{10}$/', exigirDigitoVerificadorRif: false);
        $perfil = $this->perfil(rif: '1234567890');

        $this->assertTrue($validador->validarPerfil($perfil)->esValido());
    }

    public function test_longitudes_excedidas_se_rechazan(): void
    {
        $perfil = new PerfilEntidad(
            nombre: 'Banca',
            codigo: 'BT001',
            contacto: new FichaContacto(
                email: 'banca@example.com',
                telefono: '0414-1234567',
                direccion: str_repeat('a', 256),
                estado: str_repeat('b', 101),
            ),
            fiscal: new FichaFiscal(
                rif: 'J-30468971-3',
                razonSocial: str_repeat('c', 256),
            ),
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertArrayHasKey('direccion', $resultado->errores());
        $this->assertArrayHasKey('estado', $resultado->errores());
        $this->assertArrayHasKey('razon_social', $resultado->errores());
    }

    public function test_direccion_fiscal_excede_longitud_maxima(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            direccionFiscal: str_repeat('d', 256),
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertSame(
            'El campo supera la longitud máxima permitida.',
            $resultado->errores()['direccion_fiscal'],
        );
    }

    public function test_caracteres_de_control_se_rechazan(): void
    {
        $perfil = new PerfilEntidad(
            nombre: 'Banca',
            codigo: 'BT001',
            contacto: new FichaContacto(estado: "Zulia\x00"),
            fiscal: new FichaFiscal,
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertArrayHasKey('estado', $resultado->errores());
    }

    public function test_direccion_fiscal_con_caracteres_de_control_se_rechaza(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            direccionFiscal: "Av. Principal\x00",
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertSame(
            'El campo contiene caracteres no permitidos.',
            $resultado->errores()['direccion_fiscal'],
        );
    }

    public function test_razon_social_y_direccion_fiscal_rechazan_marcado_html(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            razonSocial: '<script>alert(1)</script>',
            direccionFiscal: 'Av. <b>Principal</b>',
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertSame(
            'El campo contiene caracteres no permitidos.',
            $resultado->errores()['razon_social'],
        );
        $this->assertSame(
            'El campo contiene caracteres no permitidos.',
            $resultado->errores()['direccion_fiscal'],
        );
    }

    public function test_razon_social_vacia_se_rechaza(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            razonSocial: '   ',
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertSame('El campo no puede estar vacío.', $resultado->errores()['razon_social']);
    }

    public function test_pais_fuera_del_catalogo_se_rechaza(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            pais: 'CO',
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertSame('El país no está permitido.', $resultado->errores()['pais']);
    }

    public function test_regimen_fiscal_fuera_del_catalogo_se_rechaza(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            regimenFiscal: 'inventado',
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertSame('El régimen fiscal no está permitido.', $resultado->errores()['regimen_fiscal']);
    }

    public function test_pais_y_regimen_fiscal_validos_del_catalogo_por_defecto(): void
    {
        foreach (['ordinario', 'formal', 'especial'] as $regimen) {
            $perfil = $this->perfil(
                rif: 'J-30468971-3',
                pais: 'VE',
                regimenFiscal: $regimen,
            );

            $this->assertTrue(
                $this->validador->validarPerfil($perfil)->esValido(),
                "Régimen válido rechazado: {$regimen}",
            );
        }
    }

    public function test_pais_con_caracteres_de_control_se_rechaza(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            pais: "VE\x00",
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertArrayHasKey('pais', $resultado->errores());
    }

    public function test_regimen_fiscal_con_caracteres_de_control_se_rechaza(): void
    {
        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            regimenFiscal: "ordinario\n",
        );

        $resultado = $this->validador->validarPerfil($perfil);

        $this->assertFalse($resultado->esValido());
        $this->assertArrayHasKey('regimen_fiscal', $resultado->errores());
    }

    public function test_catalogos_de_pais_y_regimen_son_inyectables(): void
    {
        $validador = new ValidadorFicha(
            paisesPermitidos: ['VE', 'CO'],
            regimenesFiscalesPermitidos: ['ordinario', 'especial'],
        );

        $perfil = $this->perfil(
            rif: 'J-30468971-3',
            pais: 'CO',
            regimenFiscal: 'especial',
        );

        $this->assertTrue($validador->validarPerfil($perfil)->esValido());
    }

    public function test_campos_requeridos_por_tipo_son_inyectables(): void
    {
        $validador = new ValidadorFicha('/^[VEJG]-?\d{8}-?\d$/i', ['banca' => ['rif']]);

        $sinRif = new PerfilEntidad(
            nombre: 'Banca',
            codigo: 'BT001',
            contacto: new FichaContacto,
            fiscal: new FichaFiscal,
        );

        $this->assertFalse($validador->validarPerfil($sinRif, 'banca')->esValido());
        $this->assertArrayHasKey('rif', $validador->validarPerfil($sinRif, 'banca')->errores());

        // Sin tipo de entidad no se aplican requeridos: contrato actual intacto.
        $this->assertTrue($validador->validarPerfil($sinRif)->esValido());

        $conRif = new PerfilEntidad(
            nombre: 'Banca',
            codigo: 'BT001',
            contacto: new FichaContacto,
            fiscal: new FichaFiscal(rif: 'J-30468971-3'),
        );

        $this->assertTrue($validador->validarPerfil($conRif, 'banca')->esValido());
    }

    private function perfil(
        ?string $email = null,
        ?string $telefono = null,
        ?string $razonSocial = null,
        ?string $direccionFiscal = null,
        ?string $pais = null,
        ?string $regimenFiscal = null,
        ?string $rif = null,
    ): PerfilEntidad {
        return new PerfilEntidad(
            nombre: 'Banca',
            codigo: 'BT001',
            contacto: new FichaContacto(email: $email, telefono: $telefono),
            fiscal: new FichaFiscal(
                rif: $rif,
                razonSocial: $razonSocial,
                direccionFiscal: $direccionFiscal,
                pais: $pais,
                regimenFiscal: $regimenFiscal,
            ),
        );
    }
}
