<?php

namespace Tests\Feature;

use App\Support\Scope\AlcanceService;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Tests\TestCase;

/**
 * Invariantes arquitectónicas del alcance jerárquico (issue #85).
 *
 * Scan estático conservador: no valida comportamiento, sino que la jerarquía
 * `taquilla → grupo → banca` y `taquilla → agencia → grupo → banca` siga
 * centralizada en `App\Support\Scope\AlcanceService` y que ningún archivo
 * vuelva a dispersar los helpers de master que vivían en el modelo `User`.
 *
 * No prohíbe `hasRole`/`hasAnyRole` en controllers: la autorización de acción
 * puntual es legítima (ver docs/dev/alcance-jerarquico.md §7).
 */
class ArquitecturaAlcanceTest extends TestCase
{
    /**
     * La política pura solo puede ser consumida por la fachada.
     *
     * @var array<int, string>
     */
    private const ARCHIVOS_CON_POLITICA_PURA = [
        'app/Support/Scope/AlcanceService.php',
    ];

    /**
     * Resolvers Eloquent permitidos dentro de `app/`: solo la fachada.
     *
     * Las definiciones viven en el paquete `lotto/kernel-laravel`
     * (`Lotto\KernelLaravel\Persistencia`), fuera de este escaneo.
     *
     * @var array<string, array<int, string>>
     */
    private const ARCHIVOS_CON_RESOLVERS = [
        'ResolverActor' => [
            'app/Support/Scope/AlcanceService.php',
        ],
        'ResolverNodo' => [
            'app/Support/Scope/AlcanceService.php',
        ],
    ];

    public function test_alcance_service_existe_y_es_final(): void
    {
        $this->assertFileExists(app_path('Support/Scope/AlcanceService.php'));

        $reflexion = new ReflectionClass(AlcanceService::class);

        $this->assertTrue(
            $reflexion->isFinal(),
            'AlcanceService debe ser final: es la única implementación del alcance jerárquico.',
        );
    }

    public function test_los_helpers_de_master_no_existen_fuera_de_alcance_service(): void
    {
        // Los helpers de master salieron del modelo `User`: las bancas del
        // master se resuelven desde las raíces del actor puro en
        // AlcanceService. Ningún nombre viejo puede reaparecer en `app/`.
        $fragmentos = [
            'masterBancaIds',
            'masterBancaScope',
            'masterBancaChainScope',
            'masterBancaGroupScope',
            'master_entity_id',
        ];

        foreach ($fragmentos as $fragmento) {
            $archivos = $this->archivosQueContienen(app_path(), $fragmento);

            $this->assertSame(
                [],
                $archivos,
                "El helper {$fragmento} no debe existir en ningún archivo de app/; "
                .'encontrado en: '.(implode(', ', $archivos) ?: '(ninguno)'),
            );
        }
    }

    public function test_la_politica_pura_solo_se_usa_desde_la_capa_de_alcance(): void
    {
        $archivos = $this->archivosQueContienen(app_path(), 'PoliticaAlcance');

        $this->assertSame(
            self::ARCHIVOS_CON_POLITICA_PURA,
            $archivos,
            'PoliticaAlcance solo puede usarse desde AlcanceService; encontrado en: '
            .implode(', ', $archivos),
        );
    }

    public function test_los_resolvers_solo_se_usan_desde_la_capa_de_alcance(): void
    {
        foreach (self::ARCHIVOS_CON_RESOLVERS as $resolver => $permitidos) {
            $archivos = $this->archivosQueContienen(app_path(), $resolver);

            $this->assertSame(
                $permitidos,
                $archivos,
                "{$resolver} solo puede usarse desde la capa de alcance; encontrado en: "
                .implode(', ', $archivos),
            );
        }
    }

    /**
     * Archivos PHP que contienen el fragmento indicado.
     *
     * @return array<int, string> rutas relativas a la raíz del repo, ordenadas
     */
    private function archivosQueContienen(string $directorio, string $aguja): array
    {
        $encontrados = [];

        foreach ($this->archivosPhp($directorio) as $ruta) {
            $contenido = file_get_contents($ruta);

            if ($contenido !== false && str_contains($contenido, $aguja)) {
                $encontrados[] = $this->rutaRelativa($ruta);
            }
        }

        sort($encontrados);

        return $encontrados;
    }

    /**
     * @return array<int, string>
     */
    private function archivosPhp(string $directorio): array
    {
        $archivos = [];

        $iterador = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directorio, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $archivo */
        foreach ($iterador as $archivo) {
            if ($archivo->isFile() && $archivo->getExtension() === 'php') {
                $archivos[] = $archivo->getPathname();
            }
        }

        return $archivos;
    }

    private function rutaRelativa(string $ruta): string
    {
        return str_replace('\\', '/', substr($ruta, strlen(base_path()) + 1));
    }
}
