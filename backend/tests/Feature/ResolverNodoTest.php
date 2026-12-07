<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\Scope\ResolverNodo;
use Database\Seeders\EntidadesRaizSeeder;
use Database\Seeders\OperadoresSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use Lotto\Kernel\Jerarquia\Domain\NodoJerarquico;
use Tests\TestCase;

final class ResolverNodoTest extends TestCase
{
    use RefreshDatabase;

    private ResolverNodo $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            UsersSeeder::class,
            EntidadesRaizSeeder::class,
            OperadoresSeeder::class,
        ]);

        $this->resolver = new ResolverNodo;
    }

    public function test_resuelve_la_cadena_de_cada_nivel(): void
    {
        $super = $this->para('super@lotto.com');
        $master = $this->para('master@lotto.com');
        $banca = $this->para('banca@lotto.com');
        $grupo = $this->para('grupo@lotto.com');
        $agencia = $this->para('agencia@lotto.com');

        $this->assertSame(Nivel::SuperMaster, $super->nivel());
        $this->assertNull($super->padre);

        $this->assertSame(Nivel::Master, $master->nivel());
        $this->assertSame((string) $super->id, (string) $master->padre);
        $this->assertSame([Nivel::SuperMaster], $this->nivelesDe($master));

        $this->assertSame(Nivel::Banca, $banca->nivel());
        $this->assertSame((string) $master->id, (string) $banca->padre);
        $this->assertSame([Nivel::SuperMaster, Nivel::Master], $this->nivelesDe($banca));

        $this->assertSame(Nivel::Grupo, $grupo->nivel());
        $this->assertSame((string) $banca->id, (string) $grupo->padre);
        $this->assertSame(
            [Nivel::SuperMaster, Nivel::Master, Nivel::Banca],
            $this->nivelesDe($grupo),
        );

        $this->assertSame(Nivel::Agencia, $agencia->nivel());
        $this->assertSame((string) $grupo->id, (string) $agencia->padre);
        $this->assertSame(
            [Nivel::SuperMaster, Nivel::Master, Nivel::Banca, Nivel::Grupo],
            $this->nivelesDe($agencia),
        );
    }

    public function test_taquilla_sin_agencia_no_tiene_nodo(): void
    {
        $this->assertNull($this->resolver->paraUsuario($this->user('taquilla@lotto.com')));
    }

    public function test_taquilla_con_agencia_resuelve_su_cadena(): void
    {
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update(['agencia_id' => $agencia->id]);

        $nodo = $this->para('taquilla@lotto.com');

        $this->assertSame(Nivel::Taquilla, $nodo->nivel());
        $this->assertSame(
            [Nivel::SuperMaster, Nivel::Master, Nivel::Banca, Nivel::Grupo, Nivel::Agencia],
            $this->nivelesDe($nodo),
        );
    }

    public function test_usuario_sin_operador_usa_sus_proyecciones(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $user = User::factory()->withRole('banca')->create(['banca_id' => $banca->id]);

        $nodo = $this->resolver->paraUsuario($user);

        $this->assertNotNull($nodo);
        $this->assertSame(Nivel::Banca, $nodo->nivel());
        $this->assertSame($banca->id, $nodo->id->id);
    }

    public function test_usuario_sin_operador_ni_proyeccion_no_tiene_nodo(): void
    {
        $user = User::factory()->withRole('master')->create();

        $this->assertNull($this->resolver->paraUsuario($user));
    }

    public function test_banca_sin_master_no_tiene_nodo(): void
    {
        $banca = Banca::factory()->make(['master_id' => null]);

        $this->assertNull($this->resolver->paraEntidad($banca));
    }

    public function test_grupo_sin_banca_no_tiene_nodo(): void
    {
        $grupo = Grupo::factory()->make(['banca_id' => null]);

        $this->assertNull($this->resolver->paraEntidad($grupo));
    }

    public function test_agencia_sin_grupo_no_tiene_nodo(): void
    {
        $agencia = Agencia::factory()->make(['grupo_id' => null]);

        $this->assertNull($this->resolver->paraEntidad($agencia));
    }

    public function test_limite_con_taquilla_sin_cadena_cae_al_grupo(): void
    {
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $juego = Juego::create([
            'name' => 'Juego Nodo '.uniqid(),
            'slug' => 'juego-nodo-'.uniqid(),
            'type' => 'bingo',
            'active' => true,
        ]);
        $limite = new JuegoLimite([
            'juego_id' => $juego->id,
            'banca_id' => Banca::where('code', 'BT001')->value('id'),
            'grupo_id' => Grupo::where('code', 'GT001')->value('id'),
            'taquilla_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_minimo' => 1,
        ]);

        $nodo = $this->resolver->paraRecurso($limite);

        $this->assertNotNull($nodo);
        $this->assertSame(Nivel::Grupo, $nodo->nivel());
    }

    public function test_padre_para_rol_desde_bindings(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();

        $padreBanca = $this->resolver->padreParaRol(Rol::Banca, ['banca_id' => $banca->id]);
        $padreGrupo = $this->resolver->padreParaRol(Rol::Grupo, ['grupo_id' => $grupo->id]);
        $padreAgencia = $this->resolver->padreParaRol(Rol::Agencia, ['agencia_id' => $agencia->id]);

        $this->assertNotNull($padreBanca);
        $this->assertSame(Nivel::Master, $padreBanca->nivel());
        $this->assertNotNull($padreGrupo);
        $this->assertSame(Nivel::Banca, $padreGrupo->nivel());
        $this->assertNotNull($padreAgencia);
        $this->assertSame(Nivel::Grupo, $padreAgencia->nivel());
    }

    public function test_padre_para_rol_usa_el_target_si_falta_el_binding(): void
    {
        $padre = $this->resolver->padreParaRol(Rol::Banca, [], $this->user('banca@lotto.com'));

        $this->assertNotNull($padre);
        $this->assertSame(Nivel::Master, $padre->nivel());
    }

    public function test_padre_para_rol_taquilla_sin_agencia_es_null(): void
    {
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        $this->assertNull(
            $this->resolver->padreParaRol(Rol::Taquilla, ['taquilla_id' => $taquilla->id]),
        );

        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla->update(['agencia_id' => $agencia->id]);

        $padre = $this->resolver->padreParaRol(Rol::Taquilla, ['taquilla_id' => $taquilla->id]);

        $this->assertNotNull($padre);
        $this->assertSame(Nivel::Agencia, $padre->nivel());
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function para(string $email): NodoJerarquico
    {
        $nodo = $this->resolver->paraUsuario($this->user($email));

        $this->assertNotNull($nodo);

        return $nodo;
    }

    /**
     * @return Nivel[]
     */
    private function nivelesDe(NodoJerarquico $nodo): array
    {
        return array_map(
            fn (NodoId $ancestro): Nivel => $ancestro->nivel,
            $nodo->cadena?->ancestros() ?? [],
        );
    }
}
