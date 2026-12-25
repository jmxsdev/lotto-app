<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ApuestaService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JuegoAnimalitosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PR 2 — eliminacion-apuestas.
 *
 * Ventana de eliminación configurable por agencia (tiempo_eliminacion,
 * default 5 minutos): ApuestaPolicy y TicketController leen el valor
 * efectivo de la agencia.
 */
class EliminacionApuestasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(JuegoAnimalitosSeeder::class);

        // D-01: el super solo ve su subárbol; las entidades manuales de estos
        // tests deben colgar de un master de ese super.
        $this->superEntityFor(User::where('email', 'super@lotto.com')->firstOrFail());
    }

    private function superUser(): User
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        return $super;
    }

    /**
     * Crea una agencia con su jerarquía y un ticket pendiente cuya apuesta
     * tiene created_at desplazado N minutos al pasado.
     */
    private function crearTicketConApuesta(?int $tiempoEliminacion, int $antiguedadMinutos): Ticket
    {
        $banca = Banca::create(['name' => 'Banca Elim', 'code' => 'BELIM', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $grupo = Grupo::create(['name' => 'Grupo Elim', 'code' => 'GELIM', 'banca_id' => $banca->id, 'active' => true]);

        $taquilla = Taquilla::create([
            'name' => 'Agencia Elim',
            'code' => 'TELIM',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        if ($tiempoEliminacion !== null) {
            $this->definirConfiguracion($taquilla, ['tiempo_eliminacion' => $tiempoEliminacion]);
        }

        $juego = Juego::where('slug', 'lotto-activo')->first();

        $ticket = Ticket::create([
            'taquilla_id' => $taquilla->id,
            'total_bs' => 1000,
            'total_usd' => 0,
            'estado' => 'pendiente',
        ]);

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'ticket_id' => $ticket->id,
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1000,
            'estado' => 'pendiente',
        ]);
        $apuesta->created_at = now()->subMinutes($antiguedadMinutos);
        $apuesta->save();

        return $ticket;
    }

    public function test_tiempo_eliminacion_default_cinco_minutos()
    {
        $grupo = Grupo::factory()->create();
        $local = Agencia::factory()->create(['grupo_id' => $grupo->id, 'active' => true]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/taquillas', [
                'name' => 'Agencia Default',
                'code' => 'TDFLT',
                'grupo_id' => $grupo->id,
                'agencia_id' => $local->id,
                'user_name' => 'Usuario Default',
                'user_email' => 'default-elim@lotto.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(201);
        $taquilla = Taquilla::where('code', 'TDFLT')->first();

        // Sin override: hereda; el valor efectivo es el default del sistema (5)
        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'clave' => 'tiempo_eliminacion',
        ]);

        $efectivo = app(ApuestaService::class)
            ->getEffectiveTiempoEliminacion($taquilla->id);
        $this->assertEquals(5, $efectivo);
    }

    public function test_tiempo_hereda_de_grupo_cuando_taquilla_no_configurada()
    {
        $banca = Banca::create(['name' => 'Banca T', 'code' => 'BCT', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $this->definirConfiguracion($banca, ['tiempo_eliminacion' => 15]);
        $grupo = Grupo::create(['name' => 'Grupo T', 'code' => 'GCT', 'banca_id' => $banca->id, 'active' => true]);
        $this->definirConfiguracion($grupo, ['tiempo_eliminacion' => 10]);
        $taquilla = Taquilla::create(['name' => 'Agencia T', 'code' => 'TCT', 'grupo_id' => $grupo->id, 'active' => true]);

        $service = app(ApuestaService::class);
        $this->assertEquals(10, $service->getEffectiveTiempoEliminacion($taquilla->id));
    }

    public function test_tiempo_hereda_de_banca_cuando_grupo_y_taquilla_no_configurados()
    {
        $banca = Banca::create(['name' => 'Banca B', 'code' => 'BCB', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $this->definirConfiguracion($banca, ['tiempo_eliminacion' => 15]);
        $grupo = Grupo::create(['name' => 'Grupo B', 'code' => 'GCB', 'banca_id' => $banca->id, 'active' => true]);
        $taquilla = Taquilla::create(['name' => 'Agencia B', 'code' => 'TCB', 'grupo_id' => $grupo->id, 'active' => true]);

        $service = app(ApuestaService::class);
        $this->assertEquals(15, $service->getEffectiveTiempoEliminacion($taquilla->id));
    }

    public function test_grupo_no_puede_exceder_tiempo_de_la_banca()
    {
        $banca = Banca::create(['name' => 'Banca R', 'code' => 'BCR', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $this->definirConfiguracion($banca, ['tiempo_eliminacion' => 10]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/grupos', [
                'name' => 'Grupo Exceso',
                'code' => 'GEXC',
                'banca_id' => $banca->id,
                'tiempo_eliminacion' => 15,
                'user_name' => 'Usuario Grupo',
                'user_email' => 'grupo-exceso@lotto.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('tiempo_eliminacion');
        $this->assertStringContainsString(
            'no puede ser mayor',
            (string) $response->json('errors.tiempo_eliminacion.0'),
        );
    }

    public function test_taquilla_no_puede_exceder_tiempo_del_grupo()
    {
        $banca = Banca::create(['name' => 'Banca Q', 'code' => 'BCQ', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $this->definirConfiguracion($banca, ['tiempo_eliminacion' => 20]);
        $grupo = Grupo::create(['name' => 'Grupo Q', 'code' => 'GCQ', 'banca_id' => $banca->id, 'active' => true]);
        $this->definirConfiguracion($grupo, ['tiempo_eliminacion' => 10]);
        $local = Agencia::factory()->create(['grupo_id' => $grupo->id, 'active' => true]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/taquillas', [
                'name' => 'Agencia Exceso',
                'code' => 'TEXC',
                'grupo_id' => $grupo->id,
                'agencia_id' => $local->id,
                'tiempo_eliminacion' => 15,
                'user_name' => 'Usuario Agencia',
                'user_email' => 'agencia-exceso@lotto.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('tiempo_eliminacion');
        $this->assertStringContainsString(
            'no puede ser mayor',
            (string) $response->json('errors.tiempo_eliminacion.0'),
        );
    }

    public function test_apuesta_dentro_ventana_se_puede_eliminar()
    {
        $ticket = $this->crearTicketConApuesta(null, 3);
        $apuesta = $ticket->apuestas()->firstOrFail();

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'prueba']);

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Ticket anulado correctamente.');

        $this->assertSoftDeleted('apuestas', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseHas('apuestas', [
            'id' => $apuesta->id,
            'estado' => 'anulada',
        ]);
        $this->assertDatabaseHas('tickets', [
            'id' => $ticket->id,
            'estado' => 'anulada',
        ]);

        // WU3-A: la anulación deja una devolución espejo de la venta. La
        // fixture no crea `ingreso`, así que el método cae al fallback.
        $this->assertDatabaseHas('pagos', [
            'apuesta_id' => $apuesta->id,
            'tipo' => 'devolucion',
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'moneda' => 'bs',
            'metodo_pago' => 'efectivo',
        ]);
    }

    public function test_apuesta_fuera_ventana_no_se_puede_eliminar()
    {
        $ticket = $this->crearTicketConApuesta(null, 8);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'prueba']);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'El ticket excedió los 5 minutos para ser anulado.');

        $this->assertDatabaseHas('apuestas', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseMissing('pagos', ['tipo' => 'devolucion']);
    }

    public function test_ventana_configurable_respetada()
    {
        // Agencia con ventana de 10 minutos permite eliminar una apuesta de 7
        $ticket = $this->crearTicketConApuesta(10, 7);
        $apuesta = $ticket->apuestas()->firstOrFail();

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'prueba']);

        $response->assertStatus(200);
        $this->assertSoftDeleted('apuestas', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseHas('apuestas', [
            'id' => $apuesta->id,
            'estado' => 'anulada',
        ]);
        $this->assertDatabaseHas('pagos', [
            'apuesta_id' => $apuesta->id,
            'tipo' => 'devolucion',
        ]);
    }

    public function test_mensaje_ticket_dinamico()
    {
        // Agencia con ventana de 10 minutos; apuesta de 12 → mensaje dinámico
        $ticket = $this->crearTicketConApuesta(10, 12);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'prueba']);

        $response->assertStatus(422);
        $this->assertStringContainsString('10 minutos', $response->json('message'));
    }

    /**
     * WU1: el motivo `sorteo_ocurrido` se mapea a un único mensaje, byte a byte.
     */
    public function test_sorteo_ocurrido_devuelve_el_mensaje_byte_identico()
    {
        $ticket = $this->crearTicketConApuesta(null, 3);
        $ticket->apuestas()->first()->update(['sorteo_hora' => now()->subMinute()]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'prueba']);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'El sorteo de una o mas jugadas ya ocurrio, no se puede anular.');

        $this->assertNotSoftDeleted('apuestas', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseMissing('pagos', ['tipo' => 'devolucion']);
    }

    /**
     * WU1: una línea no `pendiente` (código `estado`) usa el mensaje genérico.
     */
    public function test_linea_no_pendiente_devuelve_el_mensaje_generico()
    {
        $ticket = $this->crearTicketConApuesta(null, 3);
        $ticket->apuestas()->first()->update(['estado' => 'ganadora']);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'prueba']);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'No se puede anular el ticket.');

        $this->assertNotSoftDeleted('apuestas', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseMissing('pagos', ['tipo' => 'devolucion']);
    }

    /**
     * WU1/WU3-A: el código `sin_ownership` se mapea a `No autorizado.` y el
     * servicio de anulación lo expone con status 403 (D13).
     *
     * Se usa un usuario `grupo` ajeno (rol permitido por la ruta y sin
     * verificación MAC) para ejercitar la ownership de la policy; un rol
     * `agencia` es bloqueado antes por el middleware de la ruta con 403.
     */
    public function test_ticket_de_otro_grupo_devuelve_no_autorizado()
    {
        $ticket = $this->crearTicketConApuesta(null, 3);

        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Banca Ajena', 'code' => 'BAJENA', 'active' => true]);
        $otroGrupo = Grupo::create([
            'name' => 'Grupo Ajeno',
            'code' => 'GAJENO',
            'banca_id' => $otraBanca->id,
            'active' => true,
        ]);
        $user = User::factory()->create([
            'grupo_id' => $otroGrupo->id,
            'banca_id' => $otraBanca->id,
        ]);
        $user->assignRole('grupo');

        $response = $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'prueba']);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'No autorizado.');

        $this->assertNotSoftDeleted('apuestas', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseMissing('pagos', ['tipo' => 'devolucion']);
    }
}
