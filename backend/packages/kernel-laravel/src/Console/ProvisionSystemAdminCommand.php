<?php

namespace Lotto\KernelLaravel\Console;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEventData;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Exceptions\AuditWriteException;
use App\Models\AuditEvent;
use App\Models\SystemAdmin;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PDOException;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Alta del principal de sistema por CLI: usuario + fila de sistema + rol
 * `system_admin` + auditoría en una sola transacción.
 *
 * Es el único camino que crea un principal de sistema: no hay alta por HTTP y
 * el rol no está en la whitelist de roles de negocio. El principal queda fuera
 * de todo árbol: sin fila en `operadores` y sin rol de negocio. La credencial
 * inicial sale de `SYSTEM_ADMIN_INITIAL_PASSWORD`, sin default: si falta o está
 * vacía no se crea nada, y el secreto nunca llega a la salida, al log ni a la
 * auditoría.
 */
final class ProvisionSystemAdminCommand extends Command
{
    protected $signature = 'system-admin:provision
        {--name= : Nombre del principal de sistema}
        {--email= : Email del usuario principal de sistema}
        {--reason= : Motivo del alta, en texto libre}';

    protected $description = 'Crea un principal de sistema completo (usuario, registro de sistema, rol y auditoría) en una sola transacción';

    public function handle(): int
    {
        $datos = [
            'name' => trim((string) $this->option('name')),
            'email' => trim((string) $this->option('email')),
            'reason' => trim((string) $this->option('reason')),
        ];

        try {
            $errores = $this->erroresDeValidacion($datos);
        } catch (PDOException $excepcion) {
            Log::error('No se pudo validar el alta del principal de sistema.', ['exception' => $excepcion::class]);

            $this->error('No se pudo validar el alta: la base de datos no respondió. No se creó nada.');

            return self::FAILURE;
        }

        if ($errores !== []) {
            foreach ($errores as $mensaje) {
                $this->error($mensaje);
            }

            return self::FAILURE;
        }

        $credencial = $this->credencialInicial();

        if ($credencial === null) {
            $this->error('Falta una credencial inicial válida: definí SYSTEM_ADMIN_INITIAL_PASSWORD (mínimo 8 caracteres) en el entorno del comando.');

            return self::FAILURE;
        }

        $contexto = app(AuditContext::class);
        $contexto->reset();
        $contexto->forSystem('command:system-admin:provision', null, null, 'command');

        try {
            $fila = DB::transaction(fn (): SystemAdmin => $this->crearPrincipal($datos, $credencial));
        } catch (ValidationException $excepcion) {
            foreach ($excepcion->errors() as $mensajes) {
                foreach ($mensajes as $mensaje) {
                    $this->error($mensaje);
                }
            }

            return self::FAILURE;
        } catch (AuditWriteException $excepcion) {
            Log::error('No se pudo registrar la auditoría del alta del principal de sistema.', ['exception' => $excepcion::class]);

            $this->error('No se creó nada: la auditoría del alta no quedó registrada.');

            return self::FAILURE;
        } catch (QueryException $excepcion) {
            Log::error('No se pudo crear el principal de sistema.', ['exception' => $excepcion::class]);

            $this->error('No se pudo crear el principal de sistema: la base de datos rechazó la operación. No se creó nada.');

            return self::FAILURE;
        } catch (Throwable $excepcion) {
            Log::error('No se pudo crear el principal de sistema.', ['exception' => $excepcion::class]);

            $this->error('No se pudo crear el principal de sistema. No se creó nada.');

            return self::FAILURE;
        } finally {
            $contexto->reset();
        }

        $this->info("Principal de sistema creado: {$datos['email']}.");

        return self::SUCCESS;
    }

    /**
     * Reglas del alta, incluida la unicidad del email, que consulta la base.
     *
     * @param  array{name: string, email: string, reason: string}  $datos
     * @return list<string>
     */
    private function erroresDeValidacion(array $datos): array
    {
        $validator = Validator::make($datos, [
            'name' => ['required', 'string'],
            'email' => ['required', 'email', 'unique:users,email'],
            'reason' => ['required', 'string'],
        ]);

        return $validator->fails() ? $validator->errors()->all() : [];
    }

    /**
     * @param  array{name: string, email: string, reason: string}  $datos
     */
    private function crearPrincipal(array $datos, string $credencial): SystemAdmin
    {
        $usuario = User::create([
            'name' => $datos['name'],
            'email' => $datos['email'],
            'password' => Hash::make($credencial),
            'active' => true,
        ]);

        $fila = SystemAdmin::create([
            'user_id' => $usuario->id,
        ]);

        Role::firstOrCreate(['name' => 'system_admin', 'guard_name' => 'api']);

        $usuario->syncRoles(['system_admin']);

        $evento = app(AuditRecorder::class)->record(
            AuditAction::UserCreated,
            new AuditEventData(
                action: AuditAction::UserCreated,
                entityType: 'user',
                entityId: (int) $usuario->id,
                scope: app(AuditScopeResolver::class)->forModel($usuario),
                after: $this->snapshotSinSecretos($usuario, $fila),
                reasonText: $datos['reason'],
            ),
        );

        $this->exigirEventoDeAuditoriaPersistido($evento);

        return $fila;
    }

    /**
     * El alta de máximo privilegio no puede quedar sin rastro de auditoría.
     *
     * El recorder puede devolver `null` (auditoría deshabilitada o escritura
     * degradada que falló en silencio) o un evento sin persistir; en ambos casos
     * se aborta la transacción para que no queden usuario, fila de sistema ni
     * rol creados.
     */
    private function exigirEventoDeAuditoriaPersistido(?AuditEvent $evento): void
    {
        $persistido = $evento instanceof AuditEvent
            && $evento->exists
            && $evento->getKey() !== null
            && AuditEvent::query()->whereKey($evento->getKey())->exists();

        if (! $persistido) {
            throw new AuditWriteException('El evento de auditoría del alta no quedó persistido.');
        }
    }

    /**
     * Snapshot del alta sin secretos: atributos del usuario sin password ni
     * tokens, más el rol y la referencia al registro de sistema creado.
     *
     * @return array<string, mixed>
     */
    private function snapshotSinSecretos(User $usuario, SystemAdmin $fila): array
    {
        return Arr::except($usuario->getAttributes(), [
            'password',
            'remember_token',
            'created_at',
            'updated_at',
        ]) + [
            'roles' => $usuario->getRoleNames()->all(),
            'system_admin' => [
                'tipo' => 'system_admin',
                'id' => (int) $fila->id,
                'user_id' => (int) $usuario->id,
            ],
        ];
    }

    /**
     * Credencial inicial del entorno del proceso, sin default.
     *
     * Se lee con `getenv()` y no con `env()`: el valor tiene que venir del
     * entorno real del comando, también cuando la configuración está cacheada.
     */
    private function credencialInicial(): ?string
    {
        $valor = getenv('SYSTEM_ADMIN_INITIAL_PASSWORD');

        if (! is_string($valor) || trim($valor) === '' || mb_strlen($valor) < 8) {
            return null;
        }

        return $valor;
    }
}
