<?php

/**
 * Verificador de privilegios por rol de lotto-app (PostgreSQL).
 *
 * No consulta catálogos para declarar que un permiso existe: se conecta con
 * cada rol y ejecuta de verdad la operación que debe permitirse o denegarse.
 * El resultado esperado se compara con el código SQLSTATE real de PostgreSQL,
 * nunca con el texto del error.
 *
 * Uso:
 *   DB_APP_PASSWORD=... DB_MIGRATIONS_PASSWORD=... DB_RETENTION_PASSWORD=... \
 *   php backend/database/sql/verificar_privilegios_de_roles.php
 *
 * Variables de conexión: DB_HOST/PGHOST, DB_PORT/PGPORT, DB_DATABASE/PGDATABASE.
 * Nombres de rol: DB_APP_ROLE, DB_MIGRATIONS_ROLE, DB_RETENTION_ROLE
 * (por defecto, los de config/database.php).
 *
 * Sale con código 1 si alguna comprobación no se cumple.
 */

declare(strict_types=1);

final class VerificadorDePrivilegios
{
    /** @var array<int, array{etiqueta: string, ok: bool, detalle: string}> */
    private array $resultados = [];

    public function __construct(
        private readonly string $host,
        private readonly string $puerto,
        private readonly string $base,
        private readonly array $roles,
    ) {}

    public function ejecutar(): int
    {
        $this->conectarComo('aplicacion', $this->roles['aplicacion']['nombre'], $this->roles['aplicacion']['password']);
        $this->conectarComo('migraciones', $this->roles['migraciones']['nombre'], $this->roles['migraciones']['password']);
        $this->conectarComo('retencion', $this->roles['retencion']['nombre'], $this->roles['retencion']['password']);

        $this->verificarCuentaDeAplicacion();
        $this->verificarCuentaDeRetencion();
        $this->verificarCuentaDeMigraciones();
        $this->limpiarEventosDePrueba();

        return $this->reportar();
    }

    /**
     * Las filas de prueba se borran por la única vía autorizada: la cuenta de
     * retención, dentro de su transacción.
     */
    private function limpiarEventosDePrueba(): void
    {
        $pdo = $this->conexiones['retencion'];

        $pdo->beginTransaction();
        $pdo->exec("SET LOCAL audit.retention = 'on'");
        $pdo->exec("DELETE FROM audit_events WHERE action = 'verificador_de_privilegios'");
        $pdo->commit();
    }

    private function conectarComo(string $alias, string $rol, string $password): void
    {
        if ($rol === '' || $password === '') {
            throw new RuntimeException("Falta el nombre o la contraseña del rol de {$alias}.");
        }

        $this->conexiones[$alias] = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $this->host, $this->puerto, $this->base),
            $rol,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /** @var array<string, PDO> */
    private array $conexiones = [];

    private function verificarCuentaDeAplicacion(): void
    {
        $pdo = $this->conexiones['aplicacion'];

        $this->comprobar('aplicación: no es superusuario', function () use ($pdo): bool {
            return $this->consultar($pdo, 'SELECT rolsuper::text FROM pg_roles WHERE rolname = current_user') === 'false';
        });

        $this->comprobar('aplicación: no es miembro del rol de retención', function () use ($pdo): bool {
            return $this->consultar(
                $pdo,
                'SELECT pg_has_role(current_user, ?, \'MEMBER\')::text',
                [$this->roles['retencion']['nombre']],
            ) === 'false';
        });

        $this->comprobar('aplicación: lee audit_events', function () use ($pdo): bool {
            $pdo->query('SELECT count(*) FROM audit_events');

            return true;
        });

        $this->comprobar('aplicación: escribe en el resto del esquema', function () use ($pdo): bool {
            $pdo->exec('UPDATE users SET name = name WHERE id = (SELECT min(id) FROM users)');

            return true;
        });

        $this->comprobar('aplicación: inserta en audit_events', function () use ($pdo): bool {
            $this->insertarEvento($pdo);

            return true;
        });

        $this->comprobarDenegado('aplicación: no puede actualizar audit_events', '42501', function () use ($pdo): void {
            $pdo->exec("UPDATE audit_events SET action = 'verificador' WHERE id = (SELECT max(id) FROM audit_events)");
        });

        $this->comprobarDenegado('aplicación: no puede borrar audit_events', '42501', function () use ($pdo): void {
            $pdo->exec('DELETE FROM audit_events WHERE id = (SELECT max(id) FROM audit_events)');
        });

        $this->comprobarDenegado(
            'aplicación: el bypass de retención no le sirve para borrar',
            '42501',
            function () use ($pdo): void {
                $pdo->beginTransaction();
                $pdo->exec("SET LOCAL audit.retention = 'on'");
                $pdo->exec('DELETE FROM audit_events WHERE id = (SELECT max(id) FROM audit_events)');
            },
        );

        $this->comprobarDenegado('aplicación: no puede crear tablas', '42501', function () use ($pdo): void {
            $pdo->exec('CREATE TABLE verificador_de_privilegios (id integer)');
        });

        $this->comprobarDenegado('aplicación: no puede alterar audit_events', '42501', function () use ($pdo): void {
            $pdo->exec('ALTER TABLE audit_events ADD COLUMN verificador integer');
        });

        $this->comprobarDenegado('aplicación: no puede crear triggers', '42501', function () use ($pdo): void {
            $pdo->exec(
                'CREATE TRIGGER verificador_de_privilegios BEFORE INSERT ON audit_events '
                .'FOR EACH ROW EXECUTE FUNCTION audit_events_rechaza_actualizacion()'
            );
        });
    }

    private function verificarCuentaDeRetencion(): void
    {
        $pdo = $this->conexiones['retencion'];

        $this->comprobar('retención: no es superusuario', function () use ($pdo): bool {
            return $this->consultar($pdo, 'SELECT rolsuper::text FROM pg_roles WHERE rolname = current_user') === 'false';
        });

        $this->comprobar('retención: lee audit_events', function () use ($pdo): bool {
            $pdo->query('SELECT count(*) FROM audit_events');

            return true;
        });

        $this->comprobarDenegado('retención: no puede insertar en audit_events', '42501', function () use ($pdo): void {
            $this->insertarEvento($pdo);
        });

        $this->comprobarDenegado('retención: no puede actualizar audit_events', '42501', function () use ($pdo): void {
            $pdo->exec("UPDATE audit_events SET action = 'verificador' WHERE id = (SELECT max(id) FROM audit_events)");
        });

        $this->comprobarDenegado('retención: no puede leer otras tablas', '42501', function () use ($pdo): void {
            $pdo->query('SELECT count(*) FROM users');
        });

        $this->comprobarDenegado('retención: no puede crear tablas', '42501', function () use ($pdo): void {
            $pdo->exec('CREATE TABLE verificador_de_privilegios (id integer)');
        });

        $this->comprobarDenegado(
            'retención: sin bypass no borra (trigger append-only)',
            'P0001',
            function () use ($pdo): void {
                $pdo->exec('DELETE FROM audit_events WHERE id = (SELECT max(id) FROM audit_events)');
            },
        );

        $this->comprobar('retención: borra dentro de su transacción autorizada', function () use ($pdo): bool {
            $pdo->beginTransaction();
            $pdo->exec("SET LOCAL audit.retention = 'on'");
            $pdo->exec('DELETE FROM audit_events WHERE action = \'verificador_de_privilegios\'');
            $pdo->commit();

            return $this->consultar($pdo, "SELECT count(*) FROM audit_events WHERE action = 'verificador_de_privilegios'") === '0';
        });
    }

    private function verificarCuentaDeMigraciones(): void
    {
        $pdo = $this->conexiones['migraciones'];

        $this->comprobar('migraciones: no es superusuario', function () use ($pdo): bool {
            return $this->consultar($pdo, 'SELECT rolsuper::text FROM pg_roles WHERE rolname = current_user') === 'false';
        });

        $this->comprobar('migraciones: crea y borra objetos', function () use ($pdo): bool {
            $pdo->exec('DROP TABLE IF EXISTS verificador_de_privilegios');
            $pdo->exec('CREATE TABLE verificador_de_privilegios (id integer)');
            $pdo->exec('ALTER TABLE verificador_de_privilegios ADD COLUMN nota text');
            $pdo->exec('DROP TABLE verificador_de_privilegios');

            return true;
        });

        $this->comprobarDenegado(
            'migraciones: el bypass de retención tampoco le sirve para borrar',
            'P0001',
            function () use ($pdo): void {
                $this->insertarEvento($pdo);
                $pdo->beginTransaction();
                $pdo->exec("SET LOCAL audit.retention = 'on'");
                $pdo->exec("DELETE FROM audit_events WHERE action = 'verificador_de_privilegios'");
            },
        );
    }

    private function insertarEvento(PDO $pdo): void
    {
        $pdo->exec(
            'INSERT INTO audit_events (event_uuid, schema_version, occurred_at, actor_type, action, entity_type, entity_id) '
            ."VALUES (gen_random_uuid()::text, 1, now(), 'system', 'verificador_de_privilegios', 'verificador', 0)"
        );
    }

    /**
     * @param  array<int, mixed>  $parametros
     */
    private function consultar(PDO $pdo, string $sql, array $parametros = []): string
    {
        $sentencia = $pdo->prepare($sql);
        $sentencia->execute($parametros);

        return (string) $sentencia->fetchColumn();
    }

    private function comprobar(string $etiqueta, callable $operacion): void
    {
        try {
            $ok = $operacion() === true;
            $detalle = $ok ? '' : 'la operación no se completó como se esperaba';
        } catch (PDOException $excepcion) {
            $ok = false;
            $detalle = $this->codigo($excepcion).': '.$excepcion->getMessage();
        }

        $this->resultados[] = ['etiqueta' => $etiqueta, 'ok' => $ok, 'detalle' => $detalle];
    }

    private function comprobarDenegado(string $etiqueta, string $codigoEsperado, callable $operacion): void
    {
        try {
            $operacion();
            $this->resultados[] = [
                'etiqueta' => $etiqueta,
                'ok' => false,
                'detalle' => 'la operación se ejecutó y debía ser denegada',
            ];
        } catch (PDOException $excepcion) {
            $codigo = $this->codigo($excepcion);

            $this->resultados[] = [
                'etiqueta' => $etiqueta,
                'ok' => $codigo === $codigoEsperado,
                'detalle' => $codigo === $codigoEsperado
                    ? ''
                    : sprintf('se esperaba %s y llegó %s: %s', $codigoEsperado, $codigo, $excepcion->getMessage()),
            ];
        }

        if ($this->conexiones['aplicacion']->inTransaction()) {
            $this->conexiones['aplicacion']->rollBack();
        }

        if ($this->conexiones['retencion']->inTransaction()) {
            $this->conexiones['retencion']->rollBack();
        }

        if ($this->conexiones['migraciones']->inTransaction()) {
            $this->conexiones['migraciones']->rollBack();
        }
    }

    private function codigo(PDOException $excepcion): string
    {
        return (string) ($excepcion->errorInfo[0] ?? '');
    }

    private function reportar(): int
    {
        $fallos = 0;

        foreach ($this->resultados as $resultado) {
            if (! $resultado['ok']) {
                $fallos++;
            }

            printf(
                "%s %s%s\n",
                $resultado['ok'] ? '[OK]   ' : '[FALLA]',
                $resultado['etiqueta'],
                $resultado['detalle'] === '' ? '' : ' — '.$resultado['detalle'],
            );
        }

        printf("\n%d comprobaciones, %d fallas.\n", count($this->resultados), $fallos);

        return $fallos === 0 ? 0 : 1;
    }
}

$entorno = static function (string ...$nombres): string {
    foreach ($nombres as $nombre) {
        $valor = getenv($nombre);

        if ($valor !== false && $valor !== '') {
            return $valor;
        }
    }

    return '';
};

$roles = [
    'aplicacion' => [
        'nombre' => $entorno('DB_APP_ROLE') ?: 'lotto_app',
        'password' => $entorno('DB_APP_PASSWORD'),
    ],
    'migraciones' => [
        'nombre' => $entorno('DB_MIGRATIONS_ROLE') ?: 'lotto_migraciones',
        'password' => $entorno('DB_MIGRATIONS_PASSWORD'),
    ],
    'retencion' => [
        'nombre' => $entorno('DB_RETENTION_ROLE') ?: 'lotto_retencion',
        'password' => $entorno('DB_RETENTION_PASSWORD'),
    ],
];

$verificador = new VerificadorDePrivilegios(
    $entorno('DB_HOST', 'PGHOST') ?: '127.0.0.1',
    $entorno('DB_PORT', 'PGPORT') ?: '5432',
    $entorno('DB_DATABASE', 'PGDATABASE') ?: 'lotto_db',
    $roles,
);

exit($verificador->ejecutar());
