<?php

namespace Lotto\KernelLaravel\Console;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEventData;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Exceptions\AuditWriteException;
use App\Models\AuditEvent;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Identidad\Domain\Excepcion\EntidadYaTieneOperadorActivo;
use Lotto\Kernel\Identidad\Domain\Rol;
use PDOException;
use Throwable;

/**
 * Alta de un super_master por CLI: usuario + entidad + operador activo +
 * auditoría en una sola transacción.
 *
 * Es el único camino que crea un super_master (HTTP lo deniega por rango). La
 * credencial inicial sale de `SUPER_MASTER_INITIAL_PASSWORD`, sin default: si
 * falta o está vacía no se crea nada, y el secreto nunca llega a la salida, al
 * log ni a la auditoría.
 */
final class ProvisionSuperMasterCommand extends Command
{
    protected $signature = 'super-master:provision
        {--name= : Nombre del super_master}
        {--email= : Email del usuario super_master}
        {--reason= : Motivo del alta, en texto libre}';

    protected $description = 'Crea un super_master completo (usuario, entidad, operador activo y auditoría) en una sola transacción';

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
            Log::error('No se pudo validar el alta de super_master.', ['exception' => $excepcion::class]);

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
            $this->error('Falta una credencial inicial válida: definí SUPER_MASTER_INITIAL_PASSWORD (mínimo 8 caracteres) en el entorno del comando.');

            return self::FAILURE;
        }

        $contexto = app(AuditContext::class);
        $contexto->reset();
        $contexto->forSystem('command:super-master:provision', null, null, 'command');

        try {
            $entidad = DB::transaction(fn (): SuperMaster => $this->crearArbol($datos, $credencial));
        } catch (ValidationException $excepcion) {
            foreach ($excepcion->errors() as $mensajes) {
                foreach ($mensajes as $mensaje) {
                    $this->error($mensaje);
                }
            }

            return self::FAILURE;
        } catch (EntidadYaTieneOperadorActivo) {
            $this->error('La entidad ya tiene un operador activo: no se creó nada.');

            return self::FAILURE;
        } catch (AuditWriteException $excepcion) {
            Log::error('No se pudo registrar la auditoría del alta de super_master.', ['exception' => $excepcion::class]);

            $this->error('No se creó nada: la auditoría del alta no quedó registrada.');

            return self::FAILURE;
        } catch (QueryException $excepcion) {
            Log::error('No se pudo crear el super_master.', ['exception' => $excepcion::class]);

            $this->error('No se pudo crear el super_master: la base de datos rechazó la operación. No se creó nada.');

            return self::FAILURE;
        } catch (Throwable $excepcion) {
            Log::error('No se pudo crear el super_master.', ['exception' => $excepcion::class]);

            $this->error('No se pudo crear el super_master. No se creó nada.');

            return self::FAILURE;
        } finally {
            $contexto->reset();
        }

        $this->info("Super master creado: {$datos['email']} (entidad {$entidad->code}).");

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
    private function crearArbol(array $datos, string $credencial): SuperMaster
    {
        $usuario = User::create([
            'name' => $datos['name'],
            'email' => $datos['email'],
            'password' => Hash::make($credencial),
            'active' => true,
        ]);

        $codigo = 'SM-'.$usuario->id;

        if (SuperMaster::query()->where('code', $codigo)->exists()) {
            throw ValidationException::withMessages([
                'code' => ["Ya existe una entidad super_master con el código {$codigo}."],
            ]);
        }

        if (Operador::query()->where('user_id', $usuario->id)->exists()) {
            throw ValidationException::withMessages([
                'user_id' => ['El usuario ya tiene un operador asignado.'],
            ]);
        }

        $entidad = SuperMaster::create([
            'name' => $datos['name'],
            'code' => $codigo,
            'active' => true,
            'created_by' => null,
        ]);

        Operador::create([
            'user_id' => $usuario->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $entidad->id,
            'active' => true,
        ]);

        $usuario->syncRoles([Rol::SuperMaster->value]);

        $evento = app(AuditRecorder::class)->record(
            AuditAction::UserCreated,
            new AuditEventData(
                action: AuditAction::UserCreated,
                entityType: 'user',
                entityId: (int) $usuario->id,
                scope: app(AuditScopeResolver::class)->forModel($usuario),
                after: $this->snapshotSinSecretos($usuario, $entidad),
                reasonText: $datos['reason'],
            ),
        );

        $this->exigirEventoDeAuditoriaPersistido($evento);

        return $entidad;
    }

    /**
     * El alta de máximo privilegio no puede quedar sin rastro de auditoría.
     *
     * El recorder puede devolver `null` (auditoría deshabilitada o escritura
     * degradada que falló en silencio) o un evento sin persistir; en ambos casos
     * se aborta la transacción para que no queden usuario, entidad, operador ni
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
     * tokens, más el rol y la referencia a la entidad creada.
     *
     * @return array<string, mixed>
     */
    private function snapshotSinSecretos(User $usuario, SuperMaster $entidad): array
    {
        return Arr::except($usuario->getAttributes(), [
            'password',
            'remember_token',
            'created_at',
            'updated_at',
        ]) + [
            'roles' => $usuario->getRoleNames()->all(),
            'entidad' => [
                'tipo' => 'super_master',
                'id' => (int) $entidad->id,
                'code' => $entidad->code,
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
        $valor = getenv('SUPER_MASTER_INITIAL_PASSWORD');

        if (! is_string($valor) || trim($valor) === '' || mb_strlen($valor) < 8) {
            return null;
        }

        return $valor;
    }
}
