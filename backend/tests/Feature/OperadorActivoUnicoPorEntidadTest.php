<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\EntidadesRaizSeeder;
use Database\Seeders\OperadoresSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UsersSeeder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Identidad\Domain\Excepcion\EntidadYaTieneOperadorActivo;
use Tests\TestCase;

/**
 * Una entidad tiene como máximo un operador activo.
 *
 * La regla se comprueba al persistir, antes de que la base de datos rechace
 * el segundo activo por su índice único: el llamador recibe la excepción de
 * dominio (que la API responde como 422 con `errors.operador`), nunca un
 * error crudo de base de datos, y nada se muta: el incumbente sigue activo
 * e intacto y el usuario nuevo no gana ninguna fila.
 *
 * Es un rechazo, no un reemplazo: activar nunca desactiva al incumbente.
 */
final class OperadorActivoUnicoPorEntidadTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private const NIVELES = ['super_master', 'master', 'banca', 'grupo', 'agencia', 'taquilla'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_primera_activacion_funciona_en_cada_nivel(): void
    {
        foreach (self::NIVELES as $tipo) {
            $entidad = $this->entidadDe($tipo);
            $usuario = User::factory()->create();

            $operador = $this->activar($usuario, $tipo, (int) $entidad->id);

            $this->assertTrue($operador->active, "La primera activación de {$tipo} debe ser activa.");
            $this->assertSame(1, $this->activosDe($tipo, (int) $entidad->id));
            $this->assertSame($usuario->id, $operador->user_id);
        }
    }

    public function test_segunda_activacion_se_rechaza_en_cada_nivel_sin_mutar_nada(): void
    {
        foreach (self::NIVELES as $tipo) {
            $entidad = $this->entidadDe($tipo);
            $incumbenteUsuario = User::factory()->create();
            $incumbente = $this->activar($incumbenteUsuario, $tipo, (int) $entidad->id);
            $nuevo = User::factory()->create();

            try {
                $this->activar($nuevo, $tipo, (int) $entidad->id);
                $this->fail("Activar un segundo operador activo para {$tipo} debía rechazarse.");
            } catch (EntidadYaTieneOperadorActivo $excepcion) {
                $this->assertNotSame('', $excepcion->getMessage());
                $this->assertSame($tipo, $excepcion->entidadTipo());
                $this->assertSame((int) $entidad->id, $excepcion->entidadId());
            }

            $this->assertSame(1, $this->activosDe($tipo, (int) $entidad->id), "Solo puede quedar un activo en {$tipo}.");
            $this->assertSame(0, Operador::query()->where('user_id', $nuevo->id)->count(), 'El usuario rechazado no gana ninguna fila.');

            $incumbente->refresh();
            $this->assertTrue($incumbente->active);
            $this->assertSame($incumbenteUsuario->id, $incumbente->user_id);
            $this->assertSame($tipo, $incumbente->entidad_tipo);
            $this->assertSame((int) $entidad->id, (int) $incumbente->entidad_id);
        }
    }

    public function test_filas_inactivas_no_bloquean_una_nueva_activacion(): void
    {
        $entidad = $this->entidadDe('banca');

        foreach (range(1, 3) as $indice) {
            Operador::create([
                'user_id' => User::factory()->create()->id,
                'entidad_tipo' => 'banca',
                'entidad_id' => $entidad->id,
                'active' => false,
            ]);
        }

        $nuevo = $this->activar(User::factory()->create(), 'banca', (int) $entidad->id);

        $this->assertTrue($nuevo->active);
        $this->assertSame(1, $this->activosDe('banca', (int) $entidad->id));
        $this->assertSame(4, $this->filasDe('banca', (int) $entidad->id));
    }

    public function test_activar_a_otro_usuario_tras_desactivar_al_incumbente(): void
    {
        $entidad = $this->entidadDe('grupo');
        $incumbenteUsuario = User::factory()->create();
        $incumbente = $this->activar($incumbenteUsuario, 'grupo', (int) $entidad->id);

        $incumbente->update(['active' => false]);

        $nuevoUsuario = User::factory()->create();
        $nuevo = $this->activar($nuevoUsuario, 'grupo', (int) $entidad->id);

        $this->assertSame(1, $this->activosDe('grupo', (int) $entidad->id));
        $this->assertSame($nuevoUsuario->id, $nuevo->fresh()->user_id);
        $this->assertTrue($nuevo->fresh()->active);

        $incumbente->refresh();
        $this->assertFalse($incumbente->active);
        $this->assertSame($incumbenteUsuario->id, $incumbente->user_id);
        $this->assertSame('grupo', $incumbente->entidad_tipo);
        $this->assertSame((int) $entidad->id, (int) $incumbente->entidad_id);
        $this->assertSame(2, $this->filasDe('grupo', (int) $entidad->id));
    }

    public function test_reactivar_al_mismo_usuario_actualiza_su_unica_fila(): void
    {
        $entidad = $this->entidadDe('agencia');
        $usuario = User::factory()->create();

        $fila = Operador::create([
            'user_id' => $usuario->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $entidad->id,
            'active' => false,
        ]);

        $fila->update(['active' => true]);

        $this->assertSame(1, Operador::query()->where('user_id', $usuario->id)->count());
        $this->assertTrue($fila->refresh()->active);
        $this->assertSame(1, $this->activosDe('agencia', (int) $entidad->id));
        $this->assertSame(1, $this->filasDe('agencia', (int) $entidad->id));
    }

    public function test_reactivar_una_fila_inactiva_con_incumbente_activo_se_rechaza_sin_mutar_nada(): void
    {
        $entidad = $this->entidadDe('agencia');
        $incumbenteUsuario = User::factory()->create();
        $incumbente = $this->activar($incumbenteUsuario, 'agencia', (int) $entidad->id);

        $usuarioReactivado = User::factory()->create();
        $fila = Operador::create([
            'user_id' => $usuarioReactivado->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $entidad->id,
            'active' => false,
        ]);

        try {
            $fila->update(['active' => true]);
            $this->fail('Reactivar una fila inactiva con un incumbente activo debía rechazarse.');
        } catch (EntidadYaTieneOperadorActivo $excepcion) {
            $this->assertSame('agencia', $excepcion->entidadTipo());
            $this->assertSame((int) $entidad->id, $excepcion->entidadId());
        }

        $fila->refresh();
        $this->assertFalse($fila->active, 'La fila rechazada sigue inactiva.');
        $this->assertSame($usuarioReactivado->id, $fila->user_id);
        $this->assertSame('agencia', $fila->entidad_tipo);
        $this->assertSame((int) $entidad->id, (int) $fila->entidad_id);
        $this->assertSame(1, Operador::query()->where('user_id', $usuarioReactivado->id)->count());

        $incumbente->refresh();
        $this->assertTrue($incumbente->active, 'El incumbente sigue activo.');
        $this->assertSame($incumbenteUsuario->id, $incumbente->user_id);
        $this->assertSame('agencia', $incumbente->entidad_tipo);
        $this->assertSame((int) $entidad->id, (int) $incumbente->entidad_id);

        $this->assertSame(1, $this->activosDe('agencia', (int) $entidad->id));
        $this->assertSame(2, $this->filasDe('agencia', (int) $entidad->id));
    }

    public function test_mover_un_operador_activo_a_una_entidad_ya_ocupada_se_rechaza_sin_mutar_nada(): void
    {
        $origen = $this->entidadDe('banca');
        $destino = $this->entidadDe('banca');

        $incumbenteUsuario = User::factory()->create();
        $incumbente = $this->activar($incumbenteUsuario, 'banca', (int) $destino->id);

        $usuarioMovido = User::factory()->create();
        $movido = $this->activar($usuarioMovido, 'banca', (int) $origen->id);

        try {
            $movido->update(['entidad_tipo' => 'banca', 'entidad_id' => $destino->id]);
            $this->fail('Mover un operador activo a una entidad ya ocupada debía rechazarse.');
        } catch (EntidadYaTieneOperadorActivo $excepcion) {
            $this->assertSame('banca', $excepcion->entidadTipo());
            $this->assertSame((int) $destino->id, $excepcion->entidadId());
        }

        $movido->refresh();
        $this->assertTrue($movido->active, 'El operador rechazado sigue activo en su entidad de origen.');
        $this->assertSame($usuarioMovido->id, $movido->user_id);
        $this->assertSame('banca', $movido->entidad_tipo);
        $this->assertSame((int) $origen->id, (int) $movido->entidad_id);

        $incumbente->refresh();
        $this->assertTrue($incumbente->active, 'El incumbente de la entidad destino sigue activo.');
        $this->assertSame($incumbenteUsuario->id, $incumbente->user_id);
        $this->assertSame('banca', $incumbente->entidad_tipo);
        $this->assertSame((int) $destino->id, (int) $incumbente->entidad_id);

        $this->assertSame(1, $this->activosDe('banca', (int) $origen->id));
        $this->assertSame(1, $this->activosDe('banca', (int) $destino->id));
        $this->assertSame(1, $this->filasDe('banca', (int) $destino->id));
    }

    public function test_la_regla_es_por_tipo_y_entidad_y_no_por_id_solo(): void
    {
        $banca = Banca::factory()->create();
        $otraBanca = Banca::factory()->create();

        $this->activar(User::factory()->create(), 'banca', (int) $banca->id);
        $this->activar(User::factory()->create(), 'banca', (int) $otraBanca->id);

        $this->assertSame(1, $this->activosDe('banca', (int) $banca->id));
        $this->assertSame(1, $this->activosDe('banca', (int) $otraBanca->id));

        // Mismo id numérico que la banca activa, pero otro nivel: la clave de
        // la regla es (tipo, id), así que este operador es un activo distinto.
        $grupo = Grupo::query()->find($banca->id) ?? Grupo::query()->forceCreate([
            'id' => $banca->id,
            'name' => 'Grupo del mismo id',
            'code' => 'GP-'.$banca->id,
            'banca_id' => $banca->id,
            'active' => true,
        ]);

        $this->activar(User::factory()->create(), 'grupo', (int) $grupo->id);

        $this->assertSame(1, $this->activosDe('grupo', (int) $grupo->id));
        $this->assertSame(1, $this->activosDe('banca', (int) $banca->id));
    }

    public function test_guardar_de_nuevo_la_fila_ya_activa_no_se_rechaza(): void
    {
        $entidad = $this->entidadDe('taquilla');
        $usuario = User::factory()->create();
        $operador = $this->activar($usuario, 'taquilla', (int) $entidad->id);

        $operador->update(['active' => true]);

        Operador::query()->updateOrCreate(
            ['user_id' => $usuario->id],
            [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $entidad->id,
                'active' => true,
            ],
        );

        $this->assertSame(1, Operador::query()->where('user_id', $usuario->id)->count());
        $this->assertSame(1, $this->activosDe('taquilla', (int) $entidad->id));
        $this->assertSame(1, $this->filasDe('taquilla', (int) $entidad->id));
    }

    public function test_el_rechazo_no_depende_de_los_eventos_del_modelo(): void
    {
        // El seeder de artisan corre con los eventos del modelo apagados
        // (`WithoutModelEvents`): la regla no puede depender de ellos.
        $entidad = $this->entidadDe('banca');
        $incumbenteUsuario = User::factory()->create();
        $incumbente = $this->activar($incumbenteUsuario, 'banca', (int) $entidad->id);
        $nuevo = User::factory()->create();

        try {
            Operador::withoutEvents(fn () => $this->activar($nuevo, 'banca', (int) $entidad->id));
            $this->fail('Activar un segundo operador activo debía rechazarse aunque los eventos estén apagados.');
        } catch (EntidadYaTieneOperadorActivo $excepcion) {
            $this->assertSame('banca', $excepcion->entidadTipo());
        }

        $this->assertSame(0, Operador::query()->where('user_id', $nuevo->id)->count());
        $this->assertTrue($incumbente->refresh()->active);
        $this->assertSame(1, $this->activosDe('banca', (int) $entidad->id));
    }

    public function test_la_carrera_de_dos_activaciones_se_rechaza_con_la_excepcion_de_dominio(): void
    {
        $entidad = $this->entidadDe('banca');
        $incumbenteUsuario = User::factory()->create();
        $nuevo = User::factory()->create();

        $this->ocuparLaEntidadJustoAntesDeEscribir('banca', (int) $entidad->id, $incumbenteUsuario->id);

        try {
            $this->activar($nuevo, 'banca', (int) $entidad->id);
            $this->fail('La activación que llega segunda en una carrera debía rechazarse.');
        } catch (EntidadYaTieneOperadorActivo $excepcion) {
            $this->assertSame('banca', $excepcion->entidadTipo());
            $this->assertSame((int) $entidad->id, $excepcion->entidadId());

            $this->volverAlPuntoDeControlDeLaCarrera();
        }

        $this->assertSame(0, Operador::query()->where('user_id', $nuevo->id)->count(), 'El usuario rechazado no gana ninguna fila.');
        $this->assertSame(1, $this->activosDe('banca', (int) $entidad->id));
        $this->assertSame(
            $incumbenteUsuario->id,
            Operador::query()->where('entidad_tipo', 'banca')->where('entidad_id', $entidad->id)->where('active', true)->value('user_id'),
        );
    }

    public function test_la_carrera_al_reactivar_una_fila_se_rechaza_con_la_excepcion_de_dominio(): void
    {
        $entidad = $this->entidadDe('grupo');
        $incumbenteUsuario = User::factory()->create();
        $usuarioReactivado = User::factory()->create();

        $fila = Operador::create([
            'user_id' => $usuarioReactivado->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $entidad->id,
            'active' => false,
        ]);

        $this->ocuparLaEntidadJustoAntesDeEscribir('grupo', (int) $entidad->id, $incumbenteUsuario->id);

        try {
            $fila->update(['active' => true]);
            $this->fail('La reactivación que llega segunda en una carrera debía rechazarse.');
        } catch (EntidadYaTieneOperadorActivo $excepcion) {
            $this->assertSame('grupo', $excepcion->entidadTipo());
            $this->assertSame((int) $entidad->id, $excepcion->entidadId());

            $this->volverAlPuntoDeControlDeLaCarrera();
        }

        $this->assertFalse($fila->refresh()->active, 'La fila rechazada sigue inactiva.');
        $this->assertSame(1, $this->activosDe('grupo', (int) $entidad->id));
        $this->assertSame(
            $incumbenteUsuario->id,
            Operador::query()->where('entidad_tipo', 'grupo')->where('entidad_id', $entidad->id)->where('active', true)->value('user_id'),
        );
    }

    public function test_la_violacion_del_unico_de_usuario_sigue_siendo_un_error_de_base_de_datos(): void
    {
        $primera = $this->entidadDe('banca');
        $segunda = $this->entidadDe('banca');
        $usuario = User::factory()->create();

        $this->activar($usuario, 'banca', (int) $primera->id);

        DB::statement('SAVEPOINT violacion_del_unico_de_usuario');

        try {
            $this->activar($usuario, 'banca', (int) $segunda->id);
            $this->fail('Un usuario no puede tener dos filas de operador.');
        } catch (QueryException $excepcion) {
            // Sigue siendo un error de base de datos (no la excepción de
            // dominio): el único que se traduce es el de entidad activa.
            $this->assertStringContainsString('user_id', (string) ($excepcion->errorInfo[2] ?? ''));

            DB::statement('ROLLBACK TO SAVEPOINT violacion_del_unico_de_usuario');
        }

        $this->assertSame(1, Operador::query()->where('user_id', $usuario->id)->count());
        $this->assertSame(0, $this->activosDe('banca', (int) $segunda->id));
    }

    public function test_el_seeder_de_operadores_es_idempotente_al_recorrer(): void
    {
        $this->seed([
            UsersSeeder::class,
            EntidadesRaizSeeder::class,
            OperadoresSeeder::class,
        ]);

        $antes = Operador::query()
            ->orderBy('id')
            ->get(['user_id', 'entidad_tipo', 'entidad_id', 'active'])
            ->toArray();

        $this->seed(OperadoresSeeder::class);

        $despues = Operador::query()
            ->orderBy('id')
            ->get(['user_id', 'entidad_tipo', 'entidad_id', 'active'])
            ->toArray();

        $this->assertNotEmpty($antes);
        $this->assertSame($antes, $despues);
    }

    public function test_los_helpers_de_entidad_siguen_creando_su_operador_activo(): void
    {
        $superUsuario = User::factory()->withRole('super_master')->create();
        $super = $this->superEntityFor($superUsuario);

        $this->assertInstanceOf(SuperMaster::class, $super);
        $this->assertSame($super->id, $this->superEntityFor($superUsuario)->id);
        $this->assertTrue($superUsuario->fresh()->operador->active);

        $masterUsuario = User::factory()->withRole('master')->create();
        $master = $this->masterEntityFor($masterUsuario);

        $this->assertInstanceOf(Master::class, $master);
        $this->assertSame($master->id, $this->masterEntityFor($masterUsuario)->id);
        $this->assertTrue($masterUsuario->fresh()->operador->active);
    }

    public function test_crear_un_usuario_master_por_api_sigue_creando_su_operador_activo(): void
    {
        $this->seed([
            UsersSeeder::class,
            EntidadesRaizSeeder::class,
            OperadoresSeeder::class,
        ]);

        $actor = User::where('email', 'super@lotto.com')->firstOrFail();
        $actor->assignRole('super_master');

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Master Nuevo',
                'user_email' => 'master-nuevo@test.com',
                'user_password' => 'password123',
                'role' => 'master',
                'active' => true,
            ])
            ->assertStatus(201);

        $nuevo = User::where('email', 'master-nuevo@test.com')->firstOrFail();
        $operador = $nuevo->operador;

        $this->assertNotNull($operador);
        $this->assertTrue($operador->active);
        $this->assertSame('master', $operador->entidad_tipo);
        $this->assertInstanceOf(Master::class, $operador->entidad);
        $this->assertSame('M-'.$nuevo->id, $operador->entidad->code);
        $this->assertSame(1, $this->activosDe('master', (int) $operador->entidad_id));
    }

    public function test_la_base_de_datos_sigue_rechazando_un_segundo_activo_por_insert_crudo(): void
    {
        $entidad = $this->entidadDe('banca');
        $this->activar(User::factory()->create(), 'banca', (int) $entidad->id);

        $this->expectException(QueryException::class);

        DB::table('operadores')->insert([
            'user_id' => User::factory()->create()->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $entidad->id,
            'active' => true,
        ]);
    }

    public function test_el_rechazo_se_responde_422_con_error_de_operador(): void
    {
        $respuesta = app(ExceptionHandler::class)->render(
            Request::create('/api/v1/users', 'POST'),
            new EntidadYaTieneOperadorActivo('banca', 7),
        );

        $this->assertSame(422, $respuesta->getStatusCode());

        $cuerpo = json_decode($respuesta->getContent(), true);

        $this->assertIsArray($cuerpo);
        $this->assertArrayHasKey('message', $cuerpo);
        $this->assertNotSame('', $cuerpo['message']);
        $this->assertArrayHasKey('errors', $cuerpo);
        $this->assertArrayHasKey('operador', $cuerpo['errors']);
        $this->assertNotEmpty($cuerpo['errors']['operador']);
    }

    private function entidadDe(string $tipo): Model
    {
        return match ($tipo) {
            'super_master' => SuperMaster::factory()->create(),
            'master' => Master::factory()->create(),
            'banca' => Banca::factory()->create(),
            'grupo' => Grupo::factory()->create(),
            'agencia' => Agencia::factory()->create(),
            'taquilla' => Taquilla::factory()->create(),
        };
    }

    private function activar(User $usuario, string $tipo, int $entidadId): Operador
    {
        return Operador::create([
            'user_id' => $usuario->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidadId,
            'active' => true,
        ]);
    }

    /**
     * Simula la ventana de carrera entre el chequeo y la escritura: inserta un
     * operador activo para la entidad justo antes de que se ejecute el INSERT
     * o el UPDATE del modelo, cuando el chequeo previo ya se resolvió sin ver
     * al incumbente.
     *
     * Tras ocupar la entidad abre un punto de control: en PostgreSQL una
     * violación de unicidad aborta la transacción en curso y las aserciones
     * posteriores necesitan volver a un punto utilizable.
     */
    private function ocuparLaEntidadJustoAntesDeEscribir(string $tipo, int $entidadId, int $userId): void
    {
        $ocupada = false;

        DB::connection()->beforeExecuting(function (string $query) use (&$ocupada, $tipo, $entidadId, $userId): void {
            $sentencia = strtolower(ltrim($query));

            $esEscritura = str_starts_with($sentencia, 'insert into') || str_starts_with($sentencia, 'update');

            if ($ocupada || ! $esEscritura || ! str_contains($sentencia, 'operadores')) {
                return;
            }

            $ocupada = true;

            DB::table('operadores')->insert([
                'user_id' => $userId,
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidadId,
                'active' => true,
            ]);

            DB::statement('SAVEPOINT carrera_de_activacion');
        });
    }

    private function volverAlPuntoDeControlDeLaCarrera(): void
    {
        DB::statement('ROLLBACK TO SAVEPOINT carrera_de_activacion');
    }

    private function activosDe(string $tipo, int $entidadId): int
    {
        return Operador::query()
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', $entidadId)
            ->where('active', true)
            ->count();
    }

    private function filasDe(string $tipo, int $entidadId): int
    {
        return Operador::query()
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', $entidadId)
            ->count();
    }
}
