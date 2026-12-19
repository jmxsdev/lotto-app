<?php

namespace Lotto\KernelLaravel\Auditoria;

use App\Models\AuditEvent;
use App\Models\User;
use App\Services\AuditQueryService;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lotto\Kernel\Auditoria\Domain\CalculadorCadenaHash;
use Throwable;

/**
 * Adaptador de lectura y verificación de la auditoría.
 *
 * La consulta delega siempre en `AuditQueryService`, que aplica el alcance por
 * rol/árbol y re-redacta los payloads: el adaptador no expone ninguna lectura
 * que saltee ese alcance. La verificación de la cadena delega el hash en el
 * calculador del kernel y recorre `audit_events` en solo lectura, con el mismo
 * criterio que el comando `audit:verify`.
 */
final class ConsultorEventosAuditoria
{
    private const FECHA_SOLA = '/^\d{4}-\d{2}-\d{2}$/';

    public function __construct(
        private readonly AuditQueryService $consulta,
        private readonly CalculadorCadenaHash $hasher,
    ) {}

    /**
     * Consulta acotada por alcance y filtros, en orden `occurred_at DESC, id DESC`.
     *
     * @param  array<string, mixed>  $filtros
     */
    public function consultar(User $actor, array $filtros): Builder
    {
        return $this->consulta->query($actor, $filtros);
    }

    /**
     * Página por cursor con el envelope de lectura redactado.
     *
     * @param  array<string, mixed>  $filtros
     * @return array{data: array<int, array<string, mixed>>, next_cursor: ?string, prev_cursor: ?string}
     */
    public function paginar(
        User $actor,
        array $filtros,
        int $porPagina = AuditQueryService::DEFAULT_PER_PAGE,
        ?string $cursor = null,
    ): array {
        return $this->consulta->page($actor, $filtros, $porPagina, $cursor);
    }

    /**
     * Envelope de lectura de un evento, con los payloads re-redactados.
     *
     * @return array<string, mixed>
     */
    public function serializar(AuditEvent $evento): array
    {
        return $this->consulta->toArray($evento);
    }

    /**
     * Recorre la cadena de hash y devuelve el mismo vocabulario que el comando
     * de verificación.
     *
     * Con la cadena deshabilitada no hay nada que declarar: `hash_chain` es
     * `false`, `ok` queda en `null` y no se recorre ningún evento. `desde` y
     * `hasta` aceptan `Y-m-d` (America/Caracas) o ISO-8601, igual que el
     * comando; con rango, la primera fila se compara contra el hash de la fila
     * anterior al rango, nunca contra `null`.
     *
     * @return array{ok: ?bool, hash_chain: bool, checked: int, first_broken_id: ?int}
     */
    public function verificarCadena(?string $desde = null, ?string $hasta = null): array
    {
        if (! (bool) config('audit.hash_chain', false)) {
            return [
                'ok' => null,
                'hash_chain' => false,
                'checked' => 0,
                'first_broken_id' => null,
            ];
        }

        [$checked, $primerIdRoto] = $this->recorrerCadena(
            $this->limite($desde, false),
            $this->limite($hasta, true),
        );

        return [
            'ok' => $primerIdRoto === null,
            'hash_chain' => true,
            'checked' => $checked,
            'first_broken_id' => $primerIdRoto,
        ];
    }

    /**
     * @return array{0: int, 1: int|null}
     */
    private function recorrerCadena(?CarbonImmutable $desde, ?CarbonImmutable $hasta): array
    {
        $query = DB::table('audit_events')
            ->when($desde !== null, fn ($builder) => $builder->where('occurred_at', '>=', $desde->format('Y-m-d H:i:s')))
            ->when($hasta !== null, fn ($builder) => $builder->where('occurred_at', '<=', $hasta->format('Y-m-d H:i:s')));

        $primera = (clone $query)->orderBy('id')->first();

        if ($primera === null) {
            return [0, null];
        }

        $anterior = DB::table('audit_events')
            ->where('id', '<', $primera->id)
            ->orderByDesc('id')
            ->first();

        $prevEsperado = $anterior?->hash;
        $checked = 0;
        $primerIdRoto = null;
        $lote = max(1, (int) config('audit.retention.chunk', 1000));

        $query->orderBy('id')->chunkById($lote, function (Collection $filas) use (&$prevEsperado, &$checked, &$primerIdRoto): bool {
            foreach ($filas as $fila) {
                $checked++;

                if (! hash_equals((string) ($prevEsperado ?? ''), (string) ($fila->prev_hash ?? ''))) {
                    $primerIdRoto = (int) $fila->id;

                    return false;
                }

                $hash = $this->hasher->hash($prevEsperado, $this->filaParaHash($fila));

                if (! hash_equals((string) ($fila->hash ?? ''), $hash)) {
                    $primerIdRoto = (int) $fila->id;

                    return false;
                }

                $prevEsperado = $fila->hash;
            }

            return true;
        });

        return [$checked, $primerIdRoto];
    }

    /**
     * Reconstruye la fila exacta que se hasheó al escribir, con la forma de
     * `AuditEventData::toRow()`. El hasher ordena las claves, pero los tipos de
     * los valores deben coincidir: los enteros siguen siendo enteros y el JSON
     * se decodifica a array.
     *
     * @return array<string, mixed>
     */
    private function filaParaHash(object $fila): array
    {
        return [
            'event_uuid' => (string) $fila->event_uuid,
            'schema_version' => (int) $fila->schema_version,
            'occurred_at' => (string) $fila->occurred_at,
            'actor_type' => (string) $fila->actor_type,
            'actor_id' => $fila->actor_id === null ? null : (int) $fila->actor_id,
            'actor_label' => $fila->actor_label === null ? null : (string) $fila->actor_label,
            'actor_roles' => $this->decodificarJson($fila->actor_roles),
            'action' => (string) $fila->action,
            'entity_type' => $fila->entity_type === null ? null : (string) $fila->entity_type,
            'entity_id' => $fila->entity_id === null ? null : (int) $fila->entity_id,
            'banca_id' => $fila->banca_id === null ? null : (int) $fila->banca_id,
            'grupo_id' => $fila->grupo_id === null ? null : (int) $fila->grupo_id,
            'agencia_id' => $fila->agencia_id === null ? null : (int) $fila->agencia_id,
            'taquilla_id' => $fila->taquilla_id === null ? null : (int) $fila->taquilla_id,
            'before' => $this->decodificarJson($fila->before),
            'after' => $this->decodificarJson($fila->after),
            'context' => $this->decodificarJson($fila->context),
            'reason_code' => $fila->reason_code === null ? null : (string) $fila->reason_code,
            'reason_text' => $fila->reason_text === null ? null : (string) $fila->reason_text,
            'ip' => $fila->ip === null ? null : (string) $fila->ip,
            'user_agent' => $fila->user_agent === null ? null : (string) $fila->user_agent,
            'request_id' => $fila->request_id === null ? null : (string) $fila->request_id,
            'job_id' => $fila->job_id === null ? null : (string) $fila->job_id,
        ];
    }

    private function decodificarJson(mixed $valor): mixed
    {
        if ($valor === null || is_array($valor) || ! is_string($valor)) {
            return $valor;
        }

        $decodificado = json_decode($valor, true);

        return json_last_error() === JSON_ERROR_NONE ? $decodificado : $valor;
    }

    /**
     * Convierte un límite `Y-m-d` (America/Caracas) o ISO-8601 a UTC.
     */
    private function limite(?string $valor, bool $finDelDia): ?CarbonImmutable
    {
        if ($valor === null || trim($valor) === '') {
            return null;
        }

        $valor = trim($valor);

        try {
            if (preg_match(self::FECHA_SOLA, $valor) === 1) {
                $fecha = CarbonImmutable::createFromFormat(
                    'Y-m-d H:i:s',
                    $valor.' '.($finDelDia ? '23:59:59' : '00:00:00'),
                    new DateTimeZone('America/Caracas'),
                );

                if ($fecha === false) {
                    throw new InvalidArgumentException('Fecha inválida.');
                }

                return $fecha->setTimezone('UTC');
            }

            return CarbonImmutable::parse($valor)->setTimezone('UTC');
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                "Fecha inválida [{$valor}]: usa Y-m-d (America/Caracas) o ISO-8601.",
                0,
                $exception,
            );
        }
    }
}
