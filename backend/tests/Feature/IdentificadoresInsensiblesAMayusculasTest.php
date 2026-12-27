<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Los identificadores y códigos que la base compara sin distinguir mayúsculas.
 *
 * Por cada columna del inventario se afirma lo mismo: sigue siendo `citext`
 * (una variante de caso se encuentra), conserva su límite de longitud original
 * (un valor más largo se rechaza) y, donde había un único, la variante de
 * caso sigue chocando contra él. La búsqueda de tickets y de apuestas se
 * comprueba contra los endpoints HTTP reales, no replicando su expresión.
 */
class IdentificadoresInsensiblesAMayusculasTest extends TestCase
{
    use RefreshDatabase;

    /**
     * tabla, columna, límite de longitud, ¿tiene único?, índice esperado,
     * columnas que deben variar en la segunda fila y fila de prueba.
     *
     * @var array<int, array<string, mixed>>
     */
    private const INVENTARIO = [
        ['tabla' => 'users', 'columna' => 'email', 'limite' => 191, 'unico' => 'users_email_unique', 'variar' => []],
        ['tabla' => 'tickets', 'columna' => 'ticket_code', 'limite' => 20, 'unico' => 'tickets_ticket_code_unique', 'variar' => []],
        ['tabla' => 'apuestas', 'columna' => 'ticket_code', 'limite' => 20, 'unico' => null, 'variar' => []],
        ['tabla' => 'juegos', 'columna' => 'slug', 'limite' => 191, 'unico' => 'juegos_slug_unique', 'variar' => []],
        ['tabla' => 'tipos_juego', 'columna' => 'codigo', 'limite' => 64, 'unico' => 'tipos_juego_codigo_unique', 'variar' => []],
        ['tabla' => 'configuraciones', 'columna' => 'key', 'limite' => 191, 'unico' => 'configuraciones_key_unique', 'variar' => []],
        ['tabla' => 'configuraciones_entidad', 'columna' => 'clave', 'limite' => 64, 'unico' => 'configuracion_entidad_unique', 'variar' => []],
        ['tabla' => 'releases', 'columna' => 'version', 'limite' => 191, 'unico' => 'releases_version_unique', 'variar' => []],
        ['tabla' => 'personal_access_tokens', 'columna' => 'token', 'limite' => 64, 'unico' => 'personal_access_tokens_token_unique', 'variar' => []],
        ['tabla' => 'bancas', 'columna' => 'code', 'limite' => 191, 'unico' => 'bancas_code_unique', 'variar' => []],
        ['tabla' => 'grupos', 'columna' => 'code', 'limite' => 191, 'unico' => 'grupos_code_unique', 'variar' => []],
        ['tabla' => 'agencias', 'columna' => 'code', 'limite' => 191, 'unico' => 'agencias_code_unique', 'variar' => []],
        ['tabla' => 'taquillas', 'columna' => 'code', 'limite' => 191, 'unico' => 'taquillas_code_unique', 'variar' => ['activation_code', 'device_fingerprint']],
        ['tabla' => 'taquillas', 'columna' => 'activation_code', 'limite' => 191, 'unico' => 'taquillas_activation_code_unique', 'variar' => ['code', 'device_fingerprint']],
        ['tabla' => 'taquillas', 'columna' => 'device_fingerprint', 'limite' => 191, 'unico' => 'taquillas_device_fingerprint_unique', 'variar' => ['code', 'activation_code']],
        ['tabla' => 'masters', 'columna' => 'code', 'limite' => 191, 'unico' => 'masters_super_master_id_code_unique', 'variar' => []],
        ['tabla' => 'super_masters', 'columna' => 'code', 'limite' => 191, 'unico' => 'super_masters_code_unique', 'variar' => []],
        ['tabla' => 'audit_events', 'columna' => 'event_uuid', 'limite' => 64, 'unico' => 'audit_events_event_uuid_unique', 'variar' => []],
        ['tabla' => 'permissions', 'columna' => 'name', 'limite' => 100, 'unico' => 'permissions_name_guard_name_unique', 'variar' => []],
        ['tabla' => 'permissions', 'columna' => 'guard_name', 'limite' => 100, 'unico' => 'permissions_name_guard_name_unique', 'variar' => []],
        ['tabla' => 'roles', 'columna' => 'name', 'limite' => 100, 'unico' => 'roles_name_guard_name_unique', 'variar' => []],
        ['tabla' => 'roles', 'columna' => 'guard_name', 'limite' => 100, 'unico' => 'roles_name_guard_name_unique', 'variar' => []],
        ['tabla' => 'juego_opciones', 'columna' => 'value', 'limite' => 191, 'unico' => 'juego_opciones_juego_id_value_unique', 'variar' => []],
        ['tabla' => 'resultados', 'columna' => 'hora_sorteo', 'limite' => 191, 'unico' => 'resultados_juego_fecha_hora_unique', 'variar' => []],
        ['tabla' => 'claves_operativas', 'columna' => 'tipo', 'limite' => 32, 'unico' => 'clave_operativa_unique', 'variar' => []],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_todas_las_columnas_del_inventario_son_citext_con_su_limite_de_longitud(): void
    {
        $this->assertCount(25, self::INVENTARIO);

        foreach (self::INVENTARIO as $caso) {
            $this->assertSame(
                'citext',
                $this->tipoDe($caso['tabla'], $caso['columna']),
                "{$caso['tabla']}.{$caso['columna']} debe seguir comparándose sin distinguir mayúsculas.",
            );

            $this->assertTrue(
                $this->tieneRestriccionDeLongitud($caso['tabla'], $caso['columna'], $caso['limite']),
                "{$caso['tabla']}.{$caso['columna']} debe conservar su límite de {$caso['limite']} caracteres.",
            );
        }
    }

    public function test_cada_columna_rechaza_un_valor_mas_largo_que_su_limite(): void
    {
        foreach (self::INVENTARIO as $caso) {
            $largo = str_repeat('x', $caso['limite'] + 1);

            DB::statement('SAVEPOINT limite_de_longitud');

            try {
                if ($caso['tabla'] === 'audit_events') {
                    // `audit_events` es de solo agregado: el límite se prueba
                    // con un INSERT, no con un UPDATE.
                    $fila = $this->filaDePrueba($caso['tabla']);
                    $fila[$caso['columna']] = $largo;

                    DB::table($caso['tabla'])->insert($fila);
                } else {
                    $fila = $this->filaDePrueba($caso['tabla']);
                    $id = $this->insertarFila($caso, $fila, $this->valorBase($caso), false);

                    DB::table($caso['tabla'])->where('id', $id)->update([$caso['columna'] => $largo]);
                }

                $this->fail("{$caso['tabla']}.{$caso['columna']} aceptó un valor más largo que su límite.");
            } catch (QueryException $excepcion) {
                $this->assertStringContainsString(
                    $caso['tabla'].'_'.$caso['columna'].'_longitud_maxima',
                    $excepcion->getMessage(),
                );

                DB::statement('ROLLBACK TO SAVEPOINT limite_de_longitud');
            }
        }
    }

    public function test_cada_columna_encuentra_su_valor_en_otro_caso(): void
    {
        foreach (self::INVENTARIO as $caso) {
            $valor = $this->valorBase($caso);
            $this->insertarFila($caso, $this->filaDePrueba($caso['tabla']), $valor, false);

            $this->assertSame(
                1,
                DB::table($caso['tabla'])->where($caso['columna'], Str::upper($valor))->count(),
                "{$caso['tabla']}.{$caso['columna']} debe encontrarse sin importar el caso.",
            );
        }
    }

    public function test_los_unicos_insensibles_rechazan_la_variante_de_caso(): void
    {
        foreach (self::INVENTARIO as $caso) {
            if ($caso['unico'] === null) {
                continue;
            }

            $valor = $this->valorBase($caso);
            $fila = $this->filaDePrueba($caso['tabla']);

            $this->insertarFila($caso, $fila, $valor, false);

            DB::statement('SAVEPOINT unico_insensible');

            try {
                $this->insertarFila($caso, $fila, Str::upper($valor), true);
                $this->fail("El único de {$caso['tabla']}.{$caso['columna']} debía rechazar la variante de caso.");
            } catch (QueryException $excepcion) {
                $this->assertSame('23505', (string) ($excepcion->errorInfo[0] ?? ''), $excepcion->getMessage());
                $this->assertStringContainsString($caso['unico'], $excepcion->getMessage());

                DB::statement('ROLLBACK TO SAVEPOINT unico_insensible');
            }
        }
    }

    public function test_la_busqueda_de_tickets_ignora_mayusculas_en_el_endpoint(): void
    {
        $this->crearTicket('ABCD1234');

        $respuesta = $this->actingAs($this->usuarioConAlcance(), 'sanctum')
            ->getJson('/api/v1/tickets?ticket_code=abcd1234')
            ->assertOk();

        $codigos = array_column($respuesta->json('data.data') ?? [], 'ticket_code');

        $this->assertContains('ABCD1234', $codigos);
    }

    public function test_la_busqueda_de_apuestas_ignora_mayusculas_en_el_endpoint(): void
    {
        $this->crearApuesta('EFGH5678');

        $respuesta = $this->actingAs($this->usuarioConAlcance(), 'sanctum')
            ->getJson('/api/v1/apuestas/historial?ticket_code=efgh5678')
            ->assertOk();

        $codigos = array_column($respuesta->json('data.data') ?? [], 'ticket_code');

        $this->assertContains('EFGH5678', $codigos);
    }

    private function usuarioConAlcance(): User
    {
        return User::where('email', 'super@lotto.com')->firstOrFail();
    }

    private function crearTicket(string $codigo): int
    {
        return (int) DB::table('tickets')->insertGetId([
            'ticket_code' => $codigo,
            'taquilla_id' => $this->idDe('taquillas'),
            'estado' => 'pendiente',
        ]);
    }

    private function crearApuesta(string $codigo): int
    {
        return (int) DB::table('apuestas')->insertGetId([
            'ticket_code' => $codigo,
            'taquilla_id' => $this->idDe('taquillas'),
            'juego_id' => $this->idDe('juegos'),
            'exchange_rate_applied' => 1,
            'total_bs_equivalent' => 1,
        ]);
    }

    private function valorBase(array $caso): string
    {
        return Str::lower(Str::random(max(4, min(12, (int) $caso['limite'] - 2))));
    }

    /**
     * Inserta una fila para la columna del caso. La segunda fila de un mismo
     * caso cambia las columnas que la tabla tiene como único independientes,
     * para que el choque solo pueda venir por la columna que se prueba.
     *
     * @param  array<string, mixed>  $fila
     */
    private function insertarFila(array $caso, array $fila, string $valor, bool $variarUnicos): int
    {
        $fila[$caso['columna']] = $valor;

        if ($variarUnicos) {
            foreach ($caso['variar'] as $columna) {
                $fila[$columna] = $fila[$columna].'-'.Str::lower(Str::random(6));
            }
        }

        return (int) DB::table($caso['tabla'])->insertGetId($fila);
    }

    /**
     * @return array<string, mixed>
     */
    private function filaDePrueba(string $tabla): array
    {
        return match ($tabla) {
            'users' => [
                'name' => 'Usuaria de prueba',
                'email' => 'prueba@identificadores.test',
                'password' => 'secreto-de-prueba',
            ],
            'tickets' => [
                'ticket_code' => 'TICKET'.Str::upper(Str::random(8)),
                'taquilla_id' => $this->idDe('taquillas'),
                'estado' => 'pendiente',
            ],
            'apuestas' => [
                'ticket_code' => 'APUESTA'.Str::upper(Str::random(6)),
                'taquilla_id' => $this->idDe('taquillas'),
                'juego_id' => $this->idDe('juegos'),
                'exchange_rate_applied' => 1,
                'total_bs_equivalent' => 1,
            ],
            'juegos' => [
                'name' => 'Juego de prueba',
                'type' => 'animalitos',
                'slug' => 'juego-'.Str::lower(Str::random(8)),
            ],
            'tipos_juego' => [
                'nombre' => 'Tipo de prueba',
                'codigo' => 'tipo-'.Str::lower(Str::random(8)),
            ],
            'configuraciones' => [
                'key' => 'clave-'.Str::lower(Str::random(8)),
                'value' => json_encode(['origen' => 'prueba']),
            ],
            'configuraciones_entidad' => [
                'entidad_tipo' => 'banca',
                'entidad_id' => $this->idDe('bancas'),
                'clave' => 'clave-'.Str::lower(Str::random(8)),
            ],
            'releases' => [
                'version' => 'version-'.Str::lower(Str::random(8)),
                'file_path' => '/tmp/release',
                'sha256' => hash('sha256', Str::random(16)),
            ],
            'personal_access_tokens' => [
                'name' => 'token de prueba',
                'tokenable_type' => 'App\\Models\\User',
                'tokenable_id' => $this->idDe('users'),
                'token' => hash('sha256', Str::random(24)),
            ],
            'bancas' => [
                'name' => 'Banca de prueba',
                'code' => 'BANCA'.Str::upper(Str::random(8)),
                'master_id' => $this->idDe('masters'),
            ],
            'grupos' => [
                'name' => 'Grupo de prueba',
                'code' => 'GRUPO'.Str::upper(Str::random(8)),
                'banca_id' => $this->idDe('bancas'),
            ],
            'agencias' => [
                'name' => 'Agencia de prueba',
                'code' => 'AGENCIA'.Str::upper(Str::random(8)),
                'grupo_id' => $this->idDe('grupos'),
            ],
            'taquillas' => [
                'name' => 'Taquilla de prueba',
                'code' => 'TAQUILLA'.Str::upper(Str::random(8)),
                'grupo_id' => $this->idDe('grupos'),
                'agencia_id' => $this->idDe('agencias'),
                'activation_code' => 'ACT'.Str::upper(Str::random(10)),
                'device_fingerprint' => 'huella-'.Str::lower(Str::random(10)),
            ],
            'masters' => [
                'name' => 'Master de prueba',
                'code' => 'MASTER'.Str::upper(Str::random(8)),
                'super_master_id' => $this->idDe('super_masters'),
            ],
            'super_masters' => [
                'name' => 'Super de prueba',
                'code' => 'SUPER'.Str::upper(Str::random(8)),
            ],
            'audit_events' => [
                'event_uuid' => (string) Str::uuid(),
                'schema_version' => 1,
                'occurred_at' => now()->utc()->format('Y-m-d H:i:s'),
                'actor_type' => 'system',
                'action' => 'game.updated',
                'entity_type' => 'juego',
                'entity_id' => $this->idDe('juegos'),
            ],
            'permissions' => [
                'name' => 'permiso-'.Str::lower(Str::random(8)),
                'guard_name' => 'web',
            ],
            'roles' => [
                'name' => 'rol-'.Str::lower(Str::random(8)),
                'guard_name' => 'web',
            ],
            'juego_opciones' => [
                'juego_id' => $this->idDe('juegos'),
                'value' => 'opcion-'.Str::lower(Str::random(8)),
                'label' => 'Opción de prueba',
            ],
            'resultados' => [
                'juego_id' => $this->idDe('juegos'),
                'fecha_sorteo' => now()->utc()->format('Y-m-d H:i:s'),
                'numeros_ganadores' => json_encode(['numeros' => [1, 2, 3]]),
                'hora_sorteo' => 'hora-'.Str::lower(Str::random(8)),
            ],
            'claves_operativas' => [
                'entidad_tipo' => 'banca',
                'entidad_id' => $this->idDe('bancas'),
                'tipo' => 'tipo-'.Str::lower(Str::random(8)),
                'hash' => 'hash-de-prueba',
            ],
        };
    }

    private function idDe(string $tabla): int
    {
        $id = DB::table($tabla)->orderBy('id')->value('id');

        $this->assertNotNull($id, "La tabla {$tabla} necesita al menos una fila sembrada.");

        return (int) $id;
    }

    private function tipoDe(string $tabla, string $columna): string
    {
        $fila = DB::selectOne(
            'SELECT udt_name FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            [$tabla, $columna],
        );

        return (string) ($fila->udt_name ?? '');
    }

    private function tieneRestriccionDeLongitud(string $tabla, string $columna, int $limite): bool
    {
        $definicion = DB::selectOne(
            'SELECT pg_get_constraintdef(con.oid) AS definicion
             FROM pg_constraint con
             JOIN pg_class rel ON rel.oid = con.conrelid
             WHERE con.contype = \'c\' AND rel.relname = ? AND con.conname = ?',
            [$tabla, $tabla.'_'.$columna.'_longitud_maxima'],
        );

        return $definicion !== null
            && str_contains((string) $definicion->definicion, 'char_length')
            && str_contains((string) $definicion->definicion, (string) $limite);
    }
}
